# Real-FluentSMTP test harness (opt-in, not part of CI)

The normal mail tests (`../test-mail-transport.php`) stand in for FluentSMTP's `wp_mail()`. That is fast, but on 2026-12-09 a run against the real plugin found four defects the stand-in had hidden (recursive `wp_mail()`, an empty connection reading "ready", the `FLUENTMAIL_SIMULATE_EMAILS` constant, and misleading legacy-rollback text). This harness keeps that check repeatable: it loads the **pinned, hash-verified FluentSMTP 2.5.0** and runs the J-Life guard against it. See [docs/fluentsmtp-mail-transport.md](../../../../docs/fluentsmtp-mail-transport.md) and [#200](https://github.com/i12know/jlife-platform/issues/200).

It is a PHPUnit harness, **not** a live site: it never installs FluentSMTP into a running site, saves no real connection, and sends nothing.

## Safety

- Synthetic data only: `.test` addresses and a fake key (`test-key-not-real`).
- Brevo's HTTP API is mocked in-process. Any other HTTP request is refused.
- PHPMailer is neutralised (`sendmail` at `/bin/false`) before it could use PHP mail or a socket. One test proves both blocks.
- The ZIP is never committed. `fetch-fluentsmtp.js` checks its SHA-256 and deletes a file that does not match.
- **Fail closed:** `pinned-release.json` pins both the ZIP hash and a hash of every extracted file. The fetcher deletes the extraction on any mismatch, and `bootstrap.php` re-hashes the extraction before it requires any plugin code, so a missing, stale, hand-edited or extended copy stops the run with a clear message. The pinned plugin is the only thing that can run.

## Prerequisites

- Docker running, Node 18+ (the fetcher uses the built-in `fetch`), and the repository's usual wp-env setup (`npm ci` at the root).
- A host extractor: `unzip`, or a `tar` that reads ZIP files (bsdtar: Windows 10+ and macOS; GNU tar cannot).
- Composer dependencies in both plugin directories (below).

## Run

From the repository root. Each step must succeed before the next; the `&&` chain stops at the first failure, and nothing runs against an unverified plugin.

```
npm ci
(cd plugins/jlife-auth && composer install) && (cd plugins/jlife-challenges && composer install)
node plugins/jlife-auth/tests/real-fluentsmtp/fetch-fluentsmtp.js && npx wp-env start && node bin/ensure-wp-tests.js && npx wp-env run tests-cli --env-cwd=wp-content/plugins/jlife-auth env WP_MULTISITE=1 vendor/bin/phpunit -c tests/real-fluentsmtp/phpunit.xml --testdox
```

(Without a local Composer, the two installs can use the `composer:2` image with `--ignore-platform-reqs`.)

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

If the run stops with "Refusing to run: the FluentSMTP extraction is missing, stale or modified", run the fetch step again; if that also fails, do not work around it.

## Changing the pinned version

In one pull request: update `pinned-release.json` (`version`, `zip_sha256`, and `tree_sha256`, which `node fetch-fluentsmtp.js --print-tree-hash` prints for a fresh, ZIP-verified extraction), then `docs/fluentsmtp-mail-transport.md` and `THIRD_PARTY_NOTICES.md`, and re-run.

## Not covered

Activating FluentSMTP in a live site, saving a connection in its admin screens, a persistent `FLUENTMAIL_LOG_OFF` in `wp-config.php`, and any real Brevo send. Those need a disposable site and the owner's approval.

The downloaded plugin lives in `vendor/` here (git-ignored, skipped by PHPCS). To clean up, delete that folder.
