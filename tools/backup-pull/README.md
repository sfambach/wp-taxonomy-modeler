# Taxmod backup pull (3-2-1)

Takes the newest nightly copy of the model off the live site, so it no longer lies only on the same server ([D-1700](../../docs/NewConcept/90-decision-log.md))
([D-1407](../../docs/NewConcept/90-decision-log.md), [D-1657](../../docs/NewConcept/90-decision-log.md)).
Python 3 (≥ 3.11), standard library, plus `age` for encryption.

```mermaid
flowchart LR
  S["Strato: nightly copy 03:00<br>(copy 1)"] -- "backup-latest + download<br>(app password)" --> P["backup pull 04:30<br>sha256 + row probe"]
  P -- "age, encrypted" --> L["Earth: ~/taxmod-sicherung<br>(copy 2)"]
  L -- "same files" --> C["pCloud folder<br>(copy 3, off-site)"]
  P -- "received" --> S
```

- **Three copies, two media, one off-site and encrypted:** Strato, the disk at home, the pCloud folder. Only
  encrypted files leave Strato; the key to open them never goes to pCloud.
- **Staggered:** the newest copy of each of the last 7 days, 4 ISO weeks and 12 months (`keep`). The second medium
  holds the same files.
- **It makes no copy on the live site.** It asks `taxmod/backup-latest` what the night made and downloads only a
  file it does not have yet. It writes nothing there but the pickup note (`backup-latest/received`).
- **Every new copy is checked before it is kept:** sha256 and size against the site's answer, then the
  restore probe — the manifest is readable and every table file holds as many rows as the manifest names.
- **Sundays with the media library:** originals of every media file into a plain mirror at home (new files only,
  a pause between downloads), then one encrypted tar for the second medium (`media_keep`: 4 weeks, 3 months).

## Set up (Earth)

```sh
mkdir -p ~/.local/share/taxmod-backup-pull ~/.config/taxmod-backup ~/.config/systemd/user
cp taxmod_backup_pull.py ~/.local/share/taxmod-backup-pull/
cp config.example.json ~/.config/taxmod-backup/config.json
age-keygen -o ~/.config/taxmod-backup/age-identity.txt          # the key: keep a copy off this PC (password manager / paper)
age-keygen -y ~/.config/taxmod-backup/age-identity.txt > ~/.config/taxmod-backup/age-recipients.txt
chmod 600 ~/.config/taxmod-backup/age-identity.txt ~/.config/taxmod/live-auth
```

`~/.config/taxmod/live-auth` holds the application password of an administrator, either `user:password` on one line
or `WP_USER=…` and `WP_APP_PASSWORD=…`.

```sh
python3 ~/.local/share/taxmod-backup-pull/taxmod_backup_pull.py              # once by hand
python3 ~/.local/share/taxmod-backup-pull/taxmod_backup_pull.py --verify     # restore probe of the newest copy
cp taxmod-backup-*.service taxmod-backup-*.timer ~/.config/systemd/user/
systemctl --user daemon-reload
systemctl --user enable --now taxmod-backup-pull.timer taxmod-backup-media.timer
loginctl enable-linger "$USER"
journalctl --user -u taxmod-backup-pull -n 20
```

## Restore

```sh
age -d -i ~/.config/taxmod-backup/age-identity.txt -o copy.zip ~/taxmod-sicherung/taeglich-….zip.age
```

Then **Taxmod › Backup › Restore** with `copy.zip`. Without the age key no copy can be opened, and values of
confidential fields also need the data key ([D-1514](../../docs/NewConcept/90-decision-log.md)).

## Restore test on the test system

Where the test system restores the newest nightly copy (`setup.sh`/`e2e.sh` on Earth), run this right after the restore, before a new version migrates:

```sh
php restore-report.php /path/to/wordpress /path/to/taeglich-….zip # «Restore ok · N tables · M rows · schema S», exit 1 when a count differs
```

So every gate run is also a restore test. The consistency check of the run (`stock_consistency`) follows as before.

## Tests

`python3 -m unittest discover tools/backup-pull`
