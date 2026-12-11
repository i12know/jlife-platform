# Real-FluentSMTP test harness (opt-in, not part of CI)

The normal mail tests (`../test-mail-transport.php`) stand in for FluentSMTP's `wp_mail()`. That is fast, but on 2026-12-09 a run against the real plugin found four defects the stand-in had hidden (recursive `wp_mail()`, an empty connection reading "ready", the `FLUENTMAIL_SIMULATE_EMAILS` constant, and misleading legacy-rollback text). This harness keeps that check repeatable: it loads the **pinned, hash-verified FluentSMTP 2.5.0** and runs the J-Life guard against it. See [docs/fluentsmtp-mail-transport.md](../../../../docs/fluentsmtp-mail-transport.md) and [#200](https://github.com/i12know/jlife-platform/issues/200).

It is a PHPUnit harness, **not** a live site: it never installs FluentSMTP into a running site, saves no real connection, and sends nothing.

## Safety

- Synthetic data only: `.test` addresses and a fake key (`test-key-not-real`).
- Brevo's HTTP API is mocked in-process. Any other HTTP request is refused.
- PHPMailer is neutralised (`sendmail` at `/bin/false`) before it could use PHP mail or a socket. One test proves both blocks.
- The ZIP is never committed. `fetch-fluentsmtp.js` checks its SHA-256 and deletes a file that does not match.
- **Fail closed:** `pinned-release.json` pins both the ZIP hash and a hash of every extracted file. The fetcher deletes every extraction on any failure (a bad ZIP, a mismatch, or an unreadable or malformed pin file), and `bootstrap.php` re-hashes the extraction before it requires any plugin code, so a missing, stale, hand-edited, extended or linked copy stops the run with a clear message. Links are never followed. The fetcher refuses a linked cache folder (`vendor/`) and a linked, multiply linked or non-regular cached ZIP before any cache I/O, and it writes the ZIP only to a newly created temporary file that it renames into place, so no existing file (or alias of one) is overwritten. A linked extraction root or plugin folder is unlinked (the link, never its target) and rebuilt from the verified ZIP; `bootstrap.php` refuses any such link, and a linked file inside the tree, if one is found at test time. The pinned plugin is the only thing that can run.

## Prerequisites

- Docker running, and **Node 22.13 or later** (the repository's `engines` requirement in the root `package.json`; the fetcher also uses the built-in `fetch`).
- A Bash-compatible shell (Git Bash on Windows). The commands below use `&&` and subshells, which Windows PowerShell 5.1 does not support.
- A host extractor: `unzip`, or a `tar` that reads ZIP files (bsdtar: Windows 10+ and macOS; GNU tar cannot).
- Composer, or the `composer:2` Docker image, for the two Composer installs.

## Run

From the repository root. This is one chain: each step must succeed before the next starts, it stops at the first failure, and nothing runs against an unverified plugin.

```bash
npm ci \
  && (cd plugins/jlife-auth && composer install) \
  && (cd plugins/jlife-challenges && composer install) \
  && node plugins/jlife-auth/tests/real-fluentsmtp/fetch-fluentsmtp.js \
  && npx wp-env start \
  && node bin/ensure-wp-tests.js \
  && npx wp-env run tests-cli --env-cwd=wp-content/plugins/jlife-auth env WP_MULTISITE=1 vendor/bin/phpunit -c tests/real-fluentsmtp/phpunit.xml --testdox
```

(Without a local Composer, run the two installs with the `composer:2` image and `--ignore-platform-reqs` instead, then continue the chain from the fetch step.)

Offline: download `https://downloads.wordpress.org/plugin/fluent-smtp.2.5.0.zip` yourself and pass it with `--zip <file>`; it is still hash-checked.

Without `WP_MULTISITE=1` the nested-blog-switch test is skipped and the other eight still run.

## Expected result

`OK (9 tests, 28 assertions)` (multisite run). Each test runs in its own process because some set runtime constants, and each process re-verifies the ~900 extracted files before loading anything, so the run takes several minutes (about 5 on Docker Desktop for Windows).

| Test | What it guards |
|---|---|
| pinned release is loaded | the harness really runs FluentSMTP 2.5.0 |
| unmocked HTTP and PHP mail are blocked | nothing leaves the process |
| baseline sends once through the Brevo API | one send, one request, verdict `ready` |
| one wp_mail call runs the wp_mail filter once | the guard never re-enters `wp_mail()` |
| nested switched send is refused | a send from inside a blog switch cannot reach another site's route |
| connection without a provider | verdict `not_configured`; no PHP mail fallback |
| simulate constant | verdict `simulated`; recorded as `blocked`, never `accepted` |
| legacy selected while FluentSMTP is active | save result `saved_fluentsmtp_active` and honest status text |
| real results recorded at the call site | Brevo 201 is `accepted`; a 400 is `send_failed` |

If the run stops with "Refusing to run: the FluentSMTP extraction is missing, stale, modified or linked, or pinned-release.json is invalid", run the fetch step again; if that also fails, do not work around it.

## Fetcher tests (offline)

`node --test plugins/jlife-auth/tests/real-fluentsmtp/fetch-fluentsmtp.test.js` checks, with disposable folders and an outside sentinel file, that the fetcher exits non-zero without overwriting anything for a hard-linked or symlinked cached ZIP, a non-regular ZIP path, a linked `vendor/` and a bad ZIP, and that a malformed pin deletes the extraction. Needs no network or Docker. Set `FLUENTSMTP_TEST_ZIP` to the official ZIP to include the happy path. A case that needs a link type your account cannot create is skipped, not failed.

## Changing the pinned version

In one pull request: update `pinned-release.json` (`version`, `zip_sha256`, and `tree_sha256`, which `node fetch-fluentsmtp.js --print-tree-hash` prints for a fresh, ZIP-verified extraction; use 64 zeros as the placeholder until then), then `docs/fluentsmtp-mail-transport.md` and `THIRD_PARTY_NOTICES.md`, and re-run.

## Not covered

Activating FluentSMTP in a live site, saving a connection in its admin screens, a persistent `FLUENTMAIL_LOG_OFF` in `wp-config.php`, and any real Brevo send. Those need a disposable site and the owner's approval.

The downloaded plugin lives in `vendor/` here (git-ignored, skipped by PHPCS). To clean up, delete that folder.
