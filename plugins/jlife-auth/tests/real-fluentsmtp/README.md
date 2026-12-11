# Real-FluentSMTP test harness (opt-in, not part of CI)

The normal mail tests (`../test-mail-transport.php`) stand in for FluentSMTP's `wp_mail()`. That is fast, but on 2026-12-09 a run against the real plugin found four defects the stand-in had hidden (recursive `wp_mail()`, an empty connection reading "ready", the `FLUENTMAIL_SIMULATE_EMAILS` constant, and misleading legacy-rollback text). This harness keeps that check repeatable: it loads the **pinned, hash-verified FluentSMTP 2.5.0** and runs the J-Life guard against it. See [docs/fluentsmtp-mail-transport.md](../../../../docs/fluentsmtp-mail-transport.md) and [#200](https://github.com/i12know/jlife-platform/issues/200).

It is a PHPUnit harness, **not** a live site: it never installs FluentSMTP into a running site, saves no real connection, and sends nothing.

## Safety

- Synthetic data only: `.test` addresses and a fake key (`test-key-not-real`).
- Brevo's HTTP API is mocked in-process. Any other HTTP request is refused.
- PHPMailer is neutralised (`sendmail` at `/bin/false`) before it could use PHP mail or a socket. One test proves both blocks.
- The ZIP is never committed. `fetch-fluentsmtp.js` checks its SHA-256 and deletes a file that does not match.

## Run

From the repository root, with Docker running:

```
npm ci
node plugins/jlife-auth/tests/real-fluentsmtp/fetch-fluentsmtp.js
npx wp-env start
node bin/ensure-wp-tests.js
npx wp-env run tests-cli --env-cwd=wp-content/plugins/jlife-auth env WP_MULTISITE=1 vendor/bin/phpunit -c tests/real-fluentsmtp/phpunit.xml --testdox
```

Offline: download `https://downloads.wordpress.org/plugin/fluent-smtp.2.5.0.zip` yourself and pass it with `--zip <file>`; it is still hash-checked.

`composer install` in `plugins/jlife-auth` and `plugins/jlife-challenges` is needed once, as for the normal suite.

Without `WP_MULTISITE=1` the nested-blog-switch test is skipped and the other eight still run.

## Expected result

`OK (9 tests, 28 assertions)` at the commit that added this folder (multisite run). Each test runs in its own process because some set runtime constants.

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

## Changing the pinned version

Change `VERSION` and `SHA256` in `fetch-fluentsmtp.js` and the path in `bootstrap.php`, then update `docs/fluentsmtp-mail-transport.md` and `THIRD_PARTY_NOTICES.md` in the same pull request, and re-run.

## Not covered

Activating FluentSMTP in a live site, saving a connection in its admin screens, a persistent `FLUENTMAIL_LOG_OFF` in `wp-config.php`, and any real Brevo send. Those need a disposable site and the owner's approval.

The downloaded plugin lives in `vendor/` here (git-ignored, skipped by PHPCS). To clean up, delete that folder.
