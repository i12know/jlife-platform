# FluentSMTP mail transport (#200)

**Basis:** follows accepted [ADR 0001](adr/0001-multi-deployment-tenant-domain-architecture.md); depends on no pending ADR (#168). Owner/EVA direction on #200: email infrastructure is delegated to FluentSMTP; Brevo is a recommended provider, not a required one.

J-Life keeps calling the standard `wp_mail()`. FluentSMTP does the mail work: connections, credential validation and encryption, provider communication, Reply-To, unsubscribe and plain-text handling, and its own Email Test. J-Life adds only a small guard that (1) respects the route an administrator selected, (2) refuses to send when that route would silently go somewhere else, and (3) records the real result of each send.

## Supported model

- One dedicated WordPress multisite installation with **one** LATOC application site. Separate ministries use separate installations. No cross-site mail routing.
- Existing installations keep the **legacy route** (the jlife-auth Brevo transport, or the installer's modes) until an administrator selects FluentSMTP at Settings → **J-Life email**. No automatic migration.
- Reminder mode and participant consent are independent of sign-in. **Reminders Off never stops sign-in email.**

## Reference version

FluentSMTP **2.5.0** is the version this was reviewed and tested against (a different version is not blocked; re-check the safeguards below before moving).

| | |
|---|---|
| Download | `https://downloads.wordpress.org/plugin/fluent-smtp.2.5.0.zip` |
| ZIP SHA-256 | `42ba4c0072420fcfe5e83fc2aa25ae866b387d69a623ce72bffaaa586c7f30b8` |
| File manifest | `https://downloads.wordpress.org/plugin-checksums/fluent-smtp/2.5.0.json` |
| Licence | GPL-2.0-or-later (free edition). Not bundled in this change; bundling is #331 and needs a `THIRD_PARTY_NOTICES.md` row. |

## Configuration

1. In `wp-config.php`: `define( 'FLUENTMAIL_LOG_OFF', true );` (FluentSMTP then stores no email log rows or message content; it does not purge old logs, so start clean). Optionally set your own `FLUENTMAIL_ENCRYPT_KEY` / `FLUENTMAIL_ENCRYPT_SALT` before saving credentials; FluentSMTP encrypts stored credentials with them (or the site's keys).
2. Activate FluentSMTP and add **one connection** in FluentSMTP: Brevo (API) or Other SMTP. No fallback connection, no per-address routing, no simulate mode. Use FluentSMTP's **Email Test** to verify it.
3. Settings → **J-Life email**: choose **FluentSMTP** and Save.

## What J-Life refuses

When FluentSMTP is selected, `pre_wp_mail` priority 0 and again at the last priority refuse the message (`wp_mail()` returns `false`; nothing reaches any transport, including host PHP mail) unless all hold:

| Check | Reason code |
|---|---|
| Not inside `switch_to_blog()` (`ms_is_switched()`); the selection is read from the original site, so switching cannot dodge it | `switched_context` |
| FluentSMTP is active and is the code that defines `wp_mail()` | `plugin_inactive`, `wp_mail_not_owned` |
| No other transport enabled: legacy Brevo constants, installer SMTP mode, WP Mail SMTP | `conflicting_transport` |
| `FLUENTMAIL_LOG_OFF === true` | `log_not_off` |
| One connection that names a provider (a connection with none has no FluentSMTP driver, so WordPress would use host PHP mail), no fallback, no per-address routing, not the host PHP mail option; not simulated, by either the stored setting or the `FLUENTMAIL_SIMULATE_EMAILS` constant | `not_configured`, `multiple_connections`, `php_mail`, `simulated` |

J-Life does **not** inspect credentials, sender, encryption or provider type; FluentSMTP and its Email Test own that.

When the **legacy** route is selected but FluentSMTP defines `wp_mail()` and a legacy J-Life transport (Brevo constants or installer smtp) is enabled, the message is refused (`conflicting_transport`): the legacy route re-enters `wp_mail()`, so FluentSMTP would otherwise carry it instead of the route that was chosen. Installations without FluentSMTP are unaffected.

When legacy is selected and no J-Life legacy transport is enabled, but FluentSMTP still defines `wp_mail()`, J-Life does not interfere (an installation may rely on an independently configured mail plugin). It reports the state instead: saving legacy says FluentSMTP is still active and still sending, the settings page and `wp jlife mail status` (`fluentsmtp_still_sending`) say the same, and the way back is to deactivate FluentSMTP. Owning `wp_mail()` is not the same as being able to send: if a legacy transport is also enabled, the conflict guard refuses every message, so the page says sending is blocked (`delivery_blocked` in the CLI status) rather than "still sending", and the instruction is the same: deactivate FluentSMTP.

The installer's **blocked** and **capture** modes still decide first (the guard defers and refuses if nobody answers). The installer's **smtp** mode is a conflicting transport. Its **delegated** mode (#412) is not: it applies the installer's recipient and Cc/Bcc checks, then lets the message continue only when FluentSMTP is the explicitly selected route and ready.

## What is reported

- `jlife_mail_health` holds a result (`accepted`, `send_failed`, `blocked`), an allowlisted reason code, and a time. It never holds a credential, recipient, body or provider error.
- The guards only refuse; they never send. WordPress runs the one original `wp_mail()` with the guards still registered, so a send started from a callback inside a switched site is refused too. The result is recorded where J-Life calls `wp_mail()` (sign-in codes, the staff notice, reminders), from its **real return value**. FluentSMTP's `wp_mail_succeeded` action is deliberately not used: it fires even when the provider call did not succeed. `accepted` means the email service accepted the message, not that an inbox received it.
- Settings → J-Life email shows the state and the last attempt in those words. `wp jlife mail status` prints the selected route and its state (`ready`, `state`), not Brevo facts, when FluentSMTP is selected; `wp jlife mail probe` (a Brevo TLS check) says it is not applicable then.

## Reminders

- Reminder mail state is `configuration_missing` only when the selected route is not ready. Going **Live** needs a ready route (legacy Brevo keeps its existing behaviour); there is no extra confirmation step.
- The 300-a-day cap is the Brevo free-plan default and applies only to the legacy route; with FluentSMTP no limit is assumed (the `jlife_challenges_reminder_daily_limit` filter can set one).
- Recipients are normal participants: no allowlist, expiry or approval step. Unsubscribe and Reply-To are standard headers passed to `wp_mail()` and are not altered; the HTML code email keeps its plain-text alternative on SMTP connections. **Limit:** FluentSMTP's Brevo API driver sends `textContent` only for a `multipart/alternative` or `text/plain` message, so J-Life's HTML emails (which carry the plain-text part as PHPMailer's `AltBody`) reach Brevo as HTML only. This is FluentSMTP's native behaviour and is accepted; there is no J-Life adapter. Use an SMTP connection if a plain-text part is required.

## Installer delegated mode (#412)

- Done in #412: optional bundling verified against the SHA-256 above (fresh installations only), the notices row, `FLUENTMAIL_LOG_OFF` from the installer's MU runtime, and the delegated mode. See [portable-latoc-installer.md](portable-latoc-installer.md).
- Still separate: adding FluentSMTP to an existing installation (hosted QA) and any `bin/package` distribution change (#331, #362). `bin/latoc` changes stay subject to the QA-integrity gate.

## Known limits

- Real delivery, inbox receipt and one-click unsubscribe through a provider were **not** tested (no real outbound mail); use FluentSMTP's Email Test and a real reminder to an inbox you control.
- Legacy Brevo set Reply-To from `JLIFE_MAIL_REPLY_TO`; with FluentSMTP, replies go to the sender address unless FluentSMTP or a header sets one.
- Mail sent while another site is switched in is refused by design. No J-Life workflow does this (the only `switch_to_blog()` calls are `jlife-bridge` HUB reads and updates); Disciple.Tools code is outside this repository.
- A cloned database keeps the selection; FluentSMTP's stored credentials are encrypted with the installation's keys, so a clone with different keys cannot use them.
