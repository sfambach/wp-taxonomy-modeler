#!/usr/bin/env python3
"""Taxmod backup pull: fetches the newest nightly copy (D-1407) from the live site, checks it, encrypts it and keeps
a staggered set of copies at home and on a second medium (3-2-1). Standard library plus the `age` command.

    python3 taxmod_backup_pull.py --config ~/.config/taxmod-backup/config.json            # nightly run
    python3 taxmod_backup_pull.py --config ... --media                                    # also mirror the media
    python3 taxmod_backup_pull.py --config ... --verify FILE                              # restore probe of one copy

It never asks the live site for a new copy: it reads what the night made (`taxmod/backup-latest`, D-1657) and
downloads it only when it does not have it yet.
"""

from __future__ import annotations

import argparse
import base64
import datetime as dt
import hashlib
import json
import logging
import os
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile

VERSION = "taxmod-backup-pull 0.1.0"
ABILITY = "/wp-json/wp-abilities/v1/abilities/taxmod/backup-latest/run"
DOWNLOAD = "/wp-json/taxmod/v1/backup-latest/download"
RECEIVED = "/wp-json/taxmod/v1/backup-latest/received"
MEDIA = "/wp-json/wp/v2/media"
NIGHTLY = re.compile(r"^taeglich-(\d{8})-(\d{6})-[A-Za-z0-9]+\.zip\.age$")
MEDIA_COPY = re.compile(r"^medien-(\d{8})\.tar\.age$")
CHUNK = 1 << 20

log = logging.getLogger("taxmod-backup-pull")


def expand(path: str | None) -> str | None:
    return os.path.expanduser(path) if path else None


def load_config(path: str) -> dict:
    with open(expand(path), encoding="utf-8") as handle:
        config = json.load(handle)
    for key in ("site", "auth_file", "recipients_file", "local_dir"):
        if not config.get(key):
            raise ValueError(f"config.json needs «{key}»")
    config["site"] = config["site"].rstrip("/")
    config.setdefault("second_dir", "")
    config.setdefault("identity_file", "")
    keep = {"days": 7, "weeks": 4, "months": 12}
    keep.update(config.get("keep") or {})
    config["keep"] = keep
    media_keep = {"weeks": 4, "months": 3}
    media_keep.update(config.get("media_keep") or {})
    config["media_keep"] = media_keep
    config.setdefault("pause_seconds", 1.0)
    for key in ("auth_file", "recipients_file", "local_dir", "second_dir", "identity_file"):
        config[key] = expand(config[key]) or ""
    return config


def read_auth(path: str) -> tuple[str, str]:
    """`user:application password` on one line, or WP_USER= / WP_APP_PASSWORD= lines (shell style)."""
    with open(path, encoding="utf-8") as handle:
        text = handle.read()
    pairs = dict(re.findall(r"^\s*(?:export\s+)?([A-Z_]+)=['\"]?(.*?)['\"]?\s*$", text, re.M))
    if pairs.get("WP_USER") and pairs.get("WP_APP_PASSWORD"):
        return pairs["WP_USER"], pairs["WP_APP_PASSWORD"]
    line = next((raw.strip() for raw in text.splitlines() if raw.strip() and not raw.lstrip().startswith("#")), "")
    if ":" not in line:
        raise ValueError(f"{path}: expected «user:application password» or WP_USER/WP_APP_PASSWORD")
    user, password = line.split(":", 1)
    return user.strip(), password.strip()


class Site:
    """The live site, read with an administrator's application password (D-1657)."""

    def __init__(self, base: str, user: str, password: str, opener=urllib.request.urlopen):
        self.base = base
        self.auth = "Basic " + base64.b64encode(f"{user}:{password}".encode()).decode()
        self.open = opener

    def request(self, path: str, method: str = "GET", body: dict | None = None, auth: bool = True):
        data = None if body is None else json.dumps(body).encode()
        url = path if path.startswith(("http://", "https://")) else self.base + path
        request = urllib.request.Request(url, data=data, method=method)
        request.add_header("User-Agent", VERSION)
        if auth:
            request.add_header("Authorization", self.auth)
        if data is not None:
            request.add_header("Content-Type", "application/json")
        return self.open(request, timeout=120)

    def json(self, path: str, method: str = "GET", body: dict | None = None, auth: bool = True):
        with self.request(path, method, body, auth) as answer:
            return json.load(answer), dict(answer.headers)

    def latest(self) -> dict:
        described, _ = self.json(ABILITY)
        for key in ("file", "sha256", "size"):
            if key not in described:
                raise RuntimeError(f"backup-latest answered without «{key}»: {described}")
        return described

    def download(self, target: str) -> str:
        digest = hashlib.sha256()
        with self.request(DOWNLOAD) as answer, open(target, "wb") as out:
            while True:
                piece = answer.read(CHUNK)
                if not piece:
                    break
                digest.update(piece)
                out.write(piece)
        return digest.hexdigest()

    def received(self, report: dict) -> bool:
        """Tells the modeller the copy arrived; an older modeller without the route is not an error."""
        try:
            self.json(RECEIVED, "POST", report)
            return True
        except urllib.error.HTTPError as error:
            if error.code == 404:
                log.warning("the site does not know %s yet; pickup not reported", RECEIVED)
                return False
            raise


def encrypt(plain: str, target: str, recipients_file: str) -> None:
    partial = target + ".part"
    subprocess.run(["age", "-R", recipients_file, "-o", partial, plain], check=True)
    os.replace(partial, target)


def decrypt(encrypted: str, target: str, identity_file: str) -> None:
    subprocess.run(["age", "-d", "-i", identity_file, "-o", target, encrypted], check=True)


def copy_date(name: str) -> dt.datetime | None:
    found = NIGHTLY.match(name)
    if found:
        return dt.datetime.strptime(found.group(1) + found.group(2), "%Y%m%d%H%M%S")
    found = MEDIA_COPY.match(name)
    if found:
        return dt.datetime.strptime(found.group(1), "%Y%m%d")
    return None


def to_keep(names: list[str], days: int = 0, weeks: int = 0, months: int = 0) -> set[str]:
    """Grandfather-father-son: the newest copy of each of the last `days` days, `weeks` ISO weeks and `months` months."""
    dated = sorted(((copy_date(name), name) for name in names if copy_date(name)), reverse=True)
    keep: set[str] = set()
    for count, bucket in ((days, lambda d: d.date()), (weeks, lambda d: d.isocalendar()[:2]), (months, lambda d: (d.year, d.month))):
        seen: list = []
        for when, name in dated:
            key = bucket(when)
            if key in seen:
                continue
            if len(seen) >= count:
                break
            seen.append(key)
            keep.add(name)
    return keep


def prune(folder: str, pattern: re.Pattern, keep: dict) -> list[str]:
    if not folder or not os.path.isdir(folder):
        return []
    names = [name for name in os.listdir(folder) if pattern.match(name)]
    kept = to_keep(names, keep.get("days", 0), keep.get("weeks", 0), keep.get("months", 0))
    removed = sorted(set(names) - kept)
    for name in removed:
        os.remove(os.path.join(folder, name))
        sidecar = os.path.join(folder, name + ".sha256")
        if os.path.exists(sidecar):
            os.remove(sidecar)
    return removed


def mirror(source: str, target: str, pattern: re.Pattern) -> list[str]:
    """Second medium: the same encrypted files as at home, nothing more, nothing less."""
    if not target:
        return []
    os.makedirs(target, exist_ok=True)
    wanted = {name for name in os.listdir(source) if pattern.match(name) or (name.endswith(".sha256") and pattern.match(name[:-7]))}
    copied = []
    for name in sorted(wanted):
        there = os.path.join(target, name)
        here = os.path.join(source, name)
        if not os.path.exists(there) or os.path.getsize(there) != os.path.getsize(here):
            shutil.copy2(here, there + ".part")
            os.replace(there + ".part", there)
            copied.append(name)
    for name in os.listdir(target):
        if (pattern.match(name) or name.endswith(".sha256")) and name not in wanted:
            os.remove(os.path.join(target, name))
    return copied


def probe(zip_path: str) -> dict:
    """Restore probe without a database: the manifest is readable and every table holds as many rows as it names."""
    with zipfile.ZipFile(zip_path) as archive:
        broken = archive.testzip()
        if broken:
            raise RuntimeError(f"damaged entry in the ZIP: {broken}")
        manifest = json.loads(archive.read("manifest.json"))
        tables = {str(name): int(count) for name, count in (manifest.get("tables") or {}).items()}
        if not tables:
            raise RuntimeError("the manifest names no table")
        wrong = {}
        for table, count in tables.items():
            rows = 0
            with archive.open(f"tables/{table}.ndjson") as lines:
                for line in lines:
                    if line.strip():
                        json.loads(line)
                        rows += 1
            if rows != count:
                wrong[table] = {"manifest": count, "file": rows}
        if wrong:
            raise RuntimeError(f"row counts differ from the manifest: {wrong}")
    return {"schema": manifest.get("schema"), "plugin": manifest.get("plugin"), "created_at": manifest.get("created_at"), "tables": len(tables), "rows": sum(tables.values())}


def pull(config: dict, site: Site) -> dict:
    os.makedirs(config["local_dir"], exist_ok=True)
    described = site.latest()
    name = described["file"] + ".age"
    if not NIGHTLY.match(name):
        raise RuntimeError(f"unexpected file name from the site: {described['file']}")
    if described.get("stale"):
        log.warning("%s", described.get("warning") or "the newest nightly copy is older than 36 hours")
    target = os.path.join(config["local_dir"], name)
    result = {"file": described["file"], "at": described.get("at"), "sha256": described["sha256"], "new": False, "stale": bool(described.get("stale"))}
    if not os.path.exists(target):
        with tempfile.TemporaryDirectory(prefix="taxmod-pull-") as work:
            plain = os.path.join(work, described["file"])
            got = site.download(plain)
            if got != described["sha256"] or os.path.getsize(plain) != int(described["size"]):
                raise RuntimeError(f"download does not match: sha256 {got} != {described['sha256']} or size differs")
            result["probe"] = probe(plain)
            encrypt(plain, target, config["recipients_file"])
        with open(target + ".sha256", "w", encoding="utf-8") as handle:
            handle.write(f"{described['sha256']}  {described['file']}\n")
        result["new"] = True
    result["removed"] = prune(config["local_dir"], NIGHTLY, config["keep"])
    result["second"] = mirror(config["local_dir"], config["second_dir"], NIGHTLY) if config["second_dir"] else []
    copies = ["strato", "local"] + (["second"] if config["second_dir"] and os.path.exists(os.path.join(config["second_dir"], name)) else [])
    result["copies"] = copies
    result["reported"] = site.received({"file": described["file"], "sha256": described["sha256"], "copies": copies, "agent": VERSION})
    return result


def media_pull(config: dict, site: Site, sleep=time.sleep) -> dict:
    """Weekly: originals of the media library into a plain mirror at home (only new files), then one encrypted tar
    for the second medium. Reads through the REST API and the files' own addresses; writes nothing on the site."""
    mirror_dir = os.path.join(config["local_dir"], "medien-spiegel")
    os.makedirs(mirror_dir, exist_ok=True)
    page, fetched, known = 1, 0, 0
    marker = "/wp-content/uploads/"
    while True:
        query = urllib.parse.urlencode({"per_page": 100, "page": page, "context": "edit", "_fields": "id,source_url"})
        try:
            items, headers = site.json(f"{MEDIA}?{query}")
        except urllib.error.HTTPError as error:
            if error.code == 400 and page > 1:
                break
            raise
        for item in items:
            url = item.get("source_url") or ""
            if marker not in url:
                continue
            relative = urllib.parse.unquote(url.split(marker, 1)[1])
            if relative.startswith("/") or ".." in relative.split("/"):
                continue
            path = os.path.join(mirror_dir, relative)
            known += 1
            if os.path.exists(path):
                continue
            os.makedirs(os.path.dirname(path), exist_ok=True)
            safe_url = urllib.parse.quote(url, safe=":/%?=&#~+@!$,;'()*")  # non-ASCII file names (e.g. «—»)
            with site.request(safe_url, auth=False) as answer, open(path + ".part", "wb") as out:
                shutil.copyfileobj(answer, out, CHUNK)
            os.replace(path + ".part", path)
            fetched += 1
            sleep(config["pause_seconds"])
        pages = int({k.lower(): v for k, v in headers.items()}.get("x-wp-totalpages", page))
        if page >= pages:
            break
        page += 1
        sleep(config["pause_seconds"])
    stamp = dt.date.today().strftime("%Y%m%d")
    target = os.path.join(config["local_dir"], f"medien-{stamp}.tar.age")
    if not os.path.exists(target):
        with tempfile.TemporaryDirectory(prefix="taxmod-media-") as work:
            plain = os.path.join(work, "medien.tar")
            with tarfile.open(plain, "w") as archive:
                archive.add(mirror_dir, arcname="uploads")
            encrypt(plain, target, config["recipients_file"])
    removed = prune(config["local_dir"], MEDIA_COPY, config["media_keep"])
    second = mirror(config["local_dir"], config["second_dir"], MEDIA_COPY) if config["second_dir"] else []
    return {"files": known, "fetched": fetched, "archive": os.path.basename(target), "removed": removed, "second": second}


def verify(config: dict, path: str) -> dict:
    if not path.endswith(".age"):
        return probe(path)
    if not config.get("identity_file"):
        raise ValueError("config.json needs «identity_file» to open an encrypted copy")
    with tempfile.TemporaryDirectory(prefix="taxmod-verify-") as work:
        plain = os.path.join(work, os.path.basename(path)[:-4])
        decrypt(path, plain, config["identity_file"])
        sidecar = path + ".sha256"
        if os.path.exists(sidecar):
            with open(sidecar, encoding="utf-8") as handle:
                expected = handle.read().split()[0]
            with open(plain, "rb") as handle:
                if hashlib.file_digest(handle, "sha256").hexdigest() != expected:
                    raise RuntimeError("decrypted copy does not match its sha256")
        return probe(plain)


def newest(folder: str) -> str:
    names = sorted((name for name in os.listdir(folder) if NIGHTLY.match(name)), key=lambda n: copy_date(n))
    if not names:
        raise RuntimeError(f"no nightly copy in {folder}")
    return os.path.join(folder, names[-1])


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--config", default="~/.config/taxmod-backup/config.json")
    parser.add_argument("--media", action="store_true", help="also mirror the media library (weekly)")
    parser.add_argument("--verify", nargs="?", const="newest", help="restore probe of FILE (default: newest local copy)")
    args = parser.parse_args(argv)
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    config = load_config(args.config)
    try:
        if args.verify:
            path = newest(config["local_dir"]) if args.verify == "newest" else expand(args.verify)
            result = verify(config, path)
            print(f"Restore-Probe ok: {os.path.basename(path)} · {result['tables']} Tabellen · {result['rows']} Zeilen · Schema {result['schema']}")
            return 0
        site = Site(config["site"], *read_auth(config["auth_file"]))
        result = pull(config, site)
        print(json.dumps(result, ensure_ascii=False))
        if args.media:
            print(json.dumps(media_pull(config, site), ensure_ascii=False))
        return 0
    except Exception as error:  # noqa: BLE001 — a timer job reports and fails, the journal keeps the reason
        log.error("%s", error)
        return 1


if __name__ == "__main__":
    sys.exit(main())
