# FluentSMTP mail transport (#200)

**Basis:** follows accepted [ADR 0001](adr/0001-multi-deployment-tenant-domain-architecture.md); depends on no pending ADR (#168). Owner direction on #200: FluentSMTP is the preferred external mail transport for portable LATOC installations; Brevo is a recommended provider, not a required one.

J-Life keeps calling the standard `wp_mail()`. This integration decides **which route carries a message** and **refuses to send** when the selected route is not ready. It reads no credential, stores no message, and adds no provider-specific code. Connections, credentials, encryption and test emails are FluentSMTP's own.

## Supported model

- One dedicated WordPress multisite installation with **one** LATOC application site. Separate ministries use separate installations. No cross-site mail routing.
- Existing installations keep their **legacy route** (the jlife-auth Brevo transport, or the installer's modes) until an administrator selects FluentSMTP. There is no automatic migration.
- Reminder mode is independent of sign-in. Sign-in codes, invitations and the unsubscribe headers go through `wp_mail()` exactly as before; **Reminders Off never stops sign-in email**.

## Pinned dependency

| | |
|---|---|
| Plugin | FluentSMTP (`fluent-smtp`), **2.5.0** exactly |
| Download | `https://downloads.wordpress.org/plugin/fluent-smtp.2.5.0.zip` |
| ZIP SHA-256 | `42ba4c0072420fcfe5e83fc2aa25ae866b387d69a623ce72bffaaa586c7f30b8` |
| File manifest | `https://downloads.wordpress.org/plugin-checksums/fluent-smtp/2.5.0.json` |
| Licence | GPL-2.0-or-later (free edition). Not bundled in this change; bundling it in the installer is #331 and needs a `THIRD_PARTY_NOTICES.md` row. |

Any other version is refused (`version_mismatch`). To move to a new release: review its changes against the safeguards below, update `JLIFE_MAIL_FLUENTSMTP_VERSION` and this table in one PR, and re-run the tests.

## Required configuration (for #331 and for ministries)

In `wp-config.php`, **before** saving credentials in FluentSMTP:

```php
define( 'FLUENTMAIL_LOG_OFF', true );              // no email log rows or message content
define( 'FLUENTMAIL_ENCRYPT_KEY',  '<unique random value for this installation>' );
define( 'FLUENTMAIL_ENCRYPT_SALT', '<unique random value for this installation>' );
```

In WordPress:

1. Activate FluentSMTP **on the application site only** (not network-activated).
2. In FluentSMTP add **exactly one connection**: **Brevo (API)** or **Other SMTP over SSL/TLS with authentication**. Use a valid sender address. Leave "force sender" on. No fallback connection, no per-address routing, no simulate mode. Credentials stay stored in the database (encrypted); this is FluentSMTP's own encryption.
3. Settings → **J-Life email**: choose **FluentSMTP** and Save. Saving is the approval for this installation. (`JLIFE_MAIL_TRANSPORT` in `wp-config.php` fixes the choice instead; values are `legacy` or `fluentsmtp`, anything else blocks mail.)
4. Send a test with FluentSMTP's own **Email Test** tab. Before reminders go **Live**, send a real reminder to an inbox you control, confirm it arrived and the one-click unsubscribe works, then tick the confirmation on the J-Life email page. Changing the provider or sender clears it.

FluentSMTP's log suppression only stops **new** rows. Start from a clean install, or purge existing logs, and keep resend of historical records, content-bearing alerts and verbose diagnostics off.

## What is checked before every send

When FluentSMTP is selected, `pre_wp_mail` priority 0 and again at the last priority refuse the message (`wp_mail()` returns `false`, nothing reaches any transport, including the host's PHP mail) unless **all** hold:

| Check | Reason code |
|---|---|
| The selection is `fluentsmtp` (a typo in the constant is `transport_invalid`, never guessed) | `transport_invalid` |
| Not inside `switch_to_blog()` (`ms_is_switched()`); the selection is read from the original site | `switched_context` |
| FluentSMTP active, version exactly 2.5.0, and it is the code that defines `wp_mail()` | `plugin_inactive`, `version_mismatch`, `wp_mail_not_owned` |
| Not network-activated | `network_active` |
| No other transport enabled: legacy Brevo constants, installer SMTP mode, WP Mail SMTP | `conflicting_transport` |
| `FLUENTMAIL_LOG_OFF === true`; own `FLUENTMAIL_ENCRYPT_KEY` / `_SALT` | `log_not_off`, `keys_missing` |
| This installation approved the choice (HMAC of home URL, site and network IDs under this installation's auth salt). A cloned database fails here until it is saved again | `not_approved` |
| One connection; Brevo API or SMTP; valid sender; encryption on and credentials in the database; credentials present; SMTP authenticated over SSL/TLS; no fallback, routing or simulation | `not_configured`, `multiple_connections`, `provider_unsupported`, `sender_invalid`, `credentials_unprotected`, `credentials_missing`, `insecure_smtp`, `simulated` |

The installer's **blocked** and **capture** modes still decide first (the guard defers to them and refuses if nobody answers). The installer's **smtp** mode is a conflicting transport until #331 adds a delegated mode.

Status is `jlife_mail_health` (`result`, optional allowlisted `reason`, time). Success is recorded from FluentSMTP's `wp_mail_succeeded` and failures from `wp_mail_failed`; the error object is ignored, because provider errors can hold recipients or message fragments. `wp jlife mail status` prints the selection and the verdict, never a secret.

## Reminders

- Reminder mail state is `configuration_missing` only when the selected route is not ready. Sign-in does not depend on any reminder setting.
- Going Live needs a ready route and the confirmation above (legacy Brevo keeps its existing behaviour).
- The 300-a-day cap is the Brevo free-plan default and applies only to the legacy route. With FluentSMTP no limit is assumed; set `JLIFE_REMINDER_DAILY_LIMIT` (a number, `0` = none) to warn about a provider quota.
- Recipients are normal participants: no allowlist, no expiry, no extra approval step.

## For #331 (installer packaging, separate change)

- Bundle FluentSMTP 2.5.0 verified against the SHA-256 above; add the notices row.
- Write the three `wp-config.php` constants per installation, with fresh random values.
- Add a delegated installer mode that keeps the Cc/Bcc refusal and recipient policy and then hands off to `wp_mail()`; until then do not select FluentSMTP on installer-managed installs except under blocked/capture.
- Restore and clone steps must not carry FluentSMTP settings between installations; a clone is blocked until the selection is saved again.
- `bin/latoc` and deployment tooling changes belong to #331 and its QA-integrity gate, not to this change.

## Known limits

- Real delivery, inbox receipt and one-click unsubscribe through a provider were **not** tested (no real outbound mail). The administrator's confirmation exists for that reason.
- Reply-To: legacy Brevo set it from `JLIFE_MAIL_REPLY_TO`; with FluentSMTP replies go to the sender address unless FluentSMTP or a filter sets one.
- Credentials kept in `wp-config.php` through FluentSMTP's `wp_config` key store are not accepted yet; use the database store with encryption.
- Mail sent while another site is switched in is refused by design. No J-Life workflow does this (the only `switch_to_blog()` calls are `jlife-bridge` HUB reads and updates); Disciple.Tools code is outside this repository.
