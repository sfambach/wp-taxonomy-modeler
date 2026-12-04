"""Run: python3 -m unittest discover tools/backup-pull"""

import hashlib
import io
import json
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
import urllib.error
import zipfile

sys.path.insert(0, os.path.dirname(__file__))
import taxmod_backup_pull as pull  # noqa: E402

HAS_AGE = shutil.which("age") is not None and shutil.which("age-keygen") is not None


def nightly_zip(path, tables=None, lie=None):
    tables = tables or {"taxmod_nodes": [{"id": 1}, {"id": 2}], "taxmod_records": [{"id": 9}]}
    counts = {name: len(rows) for name, rows in tables.items()}
    counts.update(lie or {})
    with zipfile.ZipFile(path, "w") as archive:
        for name, rows in tables.items():
            archive.writestr(f"tables/{name}.ndjson", "".join(json.dumps(row) + "\n" for row in rows))
        archive.writestr("manifest.json", json.dumps({"format": 1, "schema": 42, "plugin": "0.2.324", "tables": counts}))


class Answer(io.BytesIO):
    def __init__(self, body, headers=None):
        super().__init__(body)
        self.headers = headers or {}


class FakeOpener:
    def __init__(self, routes):
        self.routes = routes
        self.calls = []

    def __call__(self, request, timeout=0):
        path = request.full_url.split("https://site.test", 1)[-1]
        self.calls.append((request.get_method(), path, request.data))
        for prefix, answer in self.routes.items():
            if path.startswith(prefix):
                result = answer(request) if callable(answer) else answer
                if isinstance(result, Exception):
                    raise result
                return result
        raise urllib.error.HTTPError(request.full_url, 404, "not found", {}, None)


class RetentionTest(unittest.TestCase):
    def names(self, days):
        import datetime as dt
        start = dt.datetime(2026, 1, 1, 3, 0, 0)
        return [f"taeglich-{(start + dt.timedelta(days=n)):%Y%m%d-%H%M%S}-abc.zip.age" for n in range(days)]

    def test_keeps_seven_days_four_weeks_twelve_months(self):
        names = self.names(400)
        kept = pull.to_keep(names, days=7, weeks=4, months=12)
        newest = sorted(names)[-7:]
        self.assertTrue(set(newest) <= kept)
        self.assertLessEqual(len(kept), 7 + 4 + 12)
        months = {name[9:15] for name in kept}
        self.assertEqual(len(months), 12)

    def test_unknown_files_are_never_touched(self):
        self.assertEqual(pull.to_keep(["notes.txt", "taeglich-x.zip"], days=7), set())

    def test_prune_removes_old_copies_with_their_sidecar(self):
        with tempfile.TemporaryDirectory() as folder:
            for name in self.names(10):
                open(os.path.join(folder, name), "w").close()
                open(os.path.join(folder, name + ".sha256"), "w").close()
            open(os.path.join(folder, "keep-me.txt"), "w").close()
            removed = pull.prune(folder, pull.NIGHTLY, {"days": 3, "weeks": 0, "months": 0})
            self.assertEqual(len(removed), 7)
            self.assertEqual(len(os.listdir(folder)), 3 * 2 + 1)


class ProbeTest(unittest.TestCase):
    def test_counts_match(self):
        with tempfile.TemporaryDirectory() as folder:
            path = os.path.join(folder, "taeglich.zip")
            nightly_zip(path)
            self.assertEqual(pull.probe(path)["rows"], 3)

    def test_a_missing_row_fails(self):
        with tempfile.TemporaryDirectory() as folder:
            path = os.path.join(folder, "taeglich.zip")
            nightly_zip(path, lie={"taxmod_records": 2})
            with self.assertRaises(RuntimeError):
                pull.probe(path)


class AuthTest(unittest.TestCase):
    def test_both_forms(self):
        with tempfile.NamedTemporaryFile("w", delete=False) as handle:
            handle.write("# live\nstefan:abcd efgh\n")
        try:
            self.assertEqual(pull.read_auth(handle.name), ("stefan", "abcd efgh"))
            with open(handle.name, "w") as again:
                again.write("WP_USER=stefan\nexport WP_APP_PASSWORD='abcd efgh'\n")
            self.assertEqual(pull.read_auth(handle.name), ("stefan", "abcd efgh"))
        finally:
            os.unlink(handle.name)


@unittest.skipUnless(HAS_AGE, "needs age and age-keygen")
class PullTest(unittest.TestCase):
    def setUp(self):
        self.work = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.work)
        identity = os.path.join(self.work, "key.txt")
        subprocess.run(["age-keygen", "-o", identity], check=True, capture_output=True)
        recipients = os.path.join(self.work, "recipients.txt")
        with open(recipients, "w") as out:
            out.write(subprocess.run(["age-keygen", "-y", identity], check=True, capture_output=True, text=True).stdout)
        self.config = {
            "site": "https://site.test", "local_dir": os.path.join(self.work, "home"), "second_dir": os.path.join(self.work, "pcloud"),
            "recipients_file": recipients, "identity_file": identity, "keep": {"days": 7, "weeks": 4, "months": 12},
            "media_keep": {"weeks": 4, "months": 3}, "pause_seconds": 0,
        }
        self.zip = os.path.join(self.work, "src.zip")
        nightly_zip(self.zip)
        with open(self.zip, "rb") as handle:
            self.body = handle.read()
        self.name = "taeglich-20261203-020000-AbC123.zip"
        self.reports = []

    def site(self, sha=None, received=True):
        described = {"file": self.name, "at": "2026-12-03T02:00:00+00:00", "size": len(self.body), "sha256": sha or hashlib.sha256(self.body).hexdigest(), "stale": False}

        def report(request):
            self.reports.append(json.loads(request.data))
            return Answer(b"{}") if received else urllib.error.HTTPError(request.full_url, 404, "no", {}, None)

        opener = FakeOpener({pull.ABILITY: lambda r: Answer(json.dumps(described).encode()), pull.DOWNLOAD: lambda r: Answer(self.body), pull.RECEIVED: report})
        return pull.Site("https://site.test", "u", "p", opener), opener

    def test_fetches_checks_encrypts_mirrors_reports(self):
        site, opener = self.site()
        result = pull.pull(self.config, site)
        target = os.path.join(self.config["local_dir"], self.name + ".age")
        self.assertTrue(result["new"])
        self.assertEqual(result["copies"], ["strato", "local", "second"])
        self.assertTrue(os.path.exists(os.path.join(self.config["second_dir"], self.name + ".age")))
        with open(target, "rb") as handle:
            self.assertNotIn(b"manifest.json", handle.read())
        self.assertEqual(pull.verify(self.config, target)["rows"], 3)
        self.assertEqual(self.reports[0]["sha256"], hashlib.sha256(self.body).hexdigest())

    def test_a_copy_it_has_is_not_downloaded_again(self):
        site, _ = self.site()
        pull.pull(self.config, site)
        site, opener = self.site()
        self.assertFalse(pull.pull(self.config, site)["new"])
        self.assertNotIn(pull.DOWNLOAD, [path for _, path, _ in opener.calls])

    def test_a_wrong_checksum_keeps_nothing(self):
        site, _ = self.site(sha="0" * 64)
        with self.assertRaises(RuntimeError):
            pull.pull(self.config, site)
        self.assertEqual(os.listdir(self.config["local_dir"]), [])

    def test_an_older_site_without_the_route_still_pulls(self):
        site, _ = self.site(received=False)
        self.assertFalse(pull.pull(self.config, site)["reported"])

    def test_media_mirror_fetches_only_new_files(self):
        items = [{"id": 1, "source_url": "https://site.test/wp-content/uploads/2026/12/a.jpg"}, {"id": 2, "source_url": "https://site.test/wp-content/uploads/../etc/passwd"}]
        opener = FakeOpener({pull.MEDIA: lambda r: Answer(json.dumps(items).encode(), {"X-WP-TotalPages": "1"}), "/wp-content/uploads/2026/12/a.jpg": lambda r: Answer(b"jpeg")})
        site = pull.Site("https://site.test", "u", "p", opener)
        first = pull.media_pull(self.config, site, sleep=lambda s: None)
        self.assertEqual((first["files"], first["fetched"]), (1, 1))
        self.assertTrue(os.path.exists(os.path.join(self.config["second_dir"], first["archive"])))
        self.assertEqual(pull.media_pull(self.config, site, sleep=lambda s: None)["fetched"], 0)


if __name__ == "__main__":
    unittest.main()
