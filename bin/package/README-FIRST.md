# LATOC portable distribution (evaluation)

A private evaluation package. Do not redistribute it. If the file name contains
`UNAPPROVED-TEST`, it is an automated test build whose content rights review is
not finished: do not install it outside a disposable test, and do not share it.

This installs one fresh, dedicated WordPress site. It does not convert, adopt or
upgrade an existing site. The step-by-step operator guide is not part of this
build yet.

## Check what you received

1. Compare the ZIP's SHA256 with the value sent to you separately.
2. Unzip, enter the folder and run `sha256sum -c SHA256SUMS`.
3. `RELEASE.json` lists the versions and pinned checksums.

## What is inside

- `tools/` the guarded installer. Run `php tools/installer.php preflight --config=FILE`,
  then `install`, `verify` and `backup --name=NAME` the same way.
- `templates/` private configuration and mail policy examples. Copy them outside
  this folder and outside the web root, set mode 0600 and replace every value.
- `bundle/` the pinned plugins, content profile and manifest. Set `bundle` to
  this folder's absolute path and `manifest_sha256` to
  `bundle_manifest_sha256` from `RELEASE.json`.

## What you fetch yourself

- WordPress, the exact version and locale in `RELEASE.json`:
  `wp core download --version=VERSION --locale=en_US --path=NEW_DIRECTORY`. The
  installer refuses a copy that differs from the fingerprint pinned in the bundle
  (`wp core verify-checksums` is not reliable for 7.1.5).
- WP-CLI from the URL in `RELEASE.json`; check it with `sha512sum`.

## Licensing

First-party software is GPL-2.0-or-later (`LICENSE`); see
`THIRD_PARTY_NOTICES.md`. The software license does not cover ministry content,
Scripture, reading-plan editorial content, logos or images in this package.
Devotionals and licensed Bible text are not included.
