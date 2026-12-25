# LATOC portable distribution

Look at the file name of the ZIP:

- **`EVALUATION`**: a private copy for the invited evaluator. Go ahead. Please
  don't republish or reuse its content; see `CONTENT-NOTICE.md`.
- **`UNAPPROVED-TEST`**: an automated test build whose content is not cleared for
  sharing. **Stop:** don't install it outside a disposable test, and don't share it.

This installs one fresh, dedicated WordPress site. It does not convert, adopt or
upgrade an existing site. **Follow `OPERATOR-GUIDE.md`**; read its list of what
this version does not do before you put real people on the site.

## Check what you received

1. Compare the ZIP's SHA256 with the value the person who sent it gave you
   separately, not with one that came along with the ZIP.
2. Unzip, enter the folder and run `sha256sum -c SHA256SUMS`.
3. `RELEASE.json` lists the versions and pinned checksums.

## What is inside

- `tools/` the guarded installer. Run `php tools/installer.php preflight --config=FILE`,
  then `install`, `verify` and `backup --name=NAME` the same way.
- `templates/` private configuration and mail policy examples. Copy them outside
  this folder and outside the web root, set mode 0600 and replace every value.
- `OPERATOR-GUIDE.md` installing, keys, email, Bibles, backups, upgrades.
- `EVALUATOR-ACCEPTANCE.md` a step-by-step trial for an independent evaluator.
- `CONTENT-NOTICE.md` what you may and may not reuse.
- `bundle/` the pinned plugins, content profile and manifest. Set `bundle` to
  this folder's absolute path and `manifest_sha256` to
  `bundle_manifest_sha256` from `RELEASE.json`.

## What you fetch yourself

- WordPress, from the URL in `RELEASE.json`. Check it against `archive_sha256`
  with `sha256sum`, then unpack it into a new directory:
  `tar -xzf wordpress-VERSION.tar.gz -C NEW_DIRECTORY --strip-components=1`.
  Do not use `wp core download`: WP-CLI 2.11 cuts off some long file names in this
  archive, and the installer then refuses the copy.
- WP-CLI from the URL in `RELEASE.json`; check it with `sha512sum`.

## Licensing

First-party software is GPL-2.0-or-later (`LICENSE`); see
`THIRD_PARTY_NOTICES.md`, and `CONTENT-NOTICE.md` for everything else. The
software license does not cover ministry content, Scripture, reading-plan editorial content, logos or images in this package.
Devotionals and licensed Bible text are not included.
