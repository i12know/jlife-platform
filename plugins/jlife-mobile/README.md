# jlife-mobile: participant API for a native client (P1A, proposed)

**Status: proposed review candidate. Not a supported API, and not approved for
any hosted site.** Contract `0.3-proposed`. Inert by default: unless a site's
private configuration opens it, it registers no routes and the website behaves
as before.

Architecture basis: it follows Accepted ADR 0001. Framework core holds no
organisation identifiers, and the app name in email comes from the
`jlife_auth_app_display_name` filter. It creates no accounts and no
Disciple.Tools contacts, so it does not depend on pending ADR 0002 (#168).
Known conflict, flagged and not resolved: authorized read-ahead scoring (#209)
is still proposed. The API passes through whatever the website's engine does
and adds no rule of its own.

## What it does

| Route (`/wp-json/jlife-mobile/v1/…`) | Method | Session | Purpose |
|---|---|---|---|
| `meta` | GET | no | contract, versioned capabilities, `unavailable` list |
| `request-code` | POST | no | email an **app-only** sign-in code (`app_signin` purpose) |
| `verify-code` | POST | no | exchange the code for a one-hour bearer session |
| `sign-out` | POST | yes | revoke the session now |
| `today` | GET | yes | the server's today for the participant's campaign |
| `draft`, `submit` | POST | yes | write to today, only if the client names today |
| `day?day_key=dNNN` | GET | yes | a selected opened day (past within the campaign, or authorized read-ahead) |
| `day/draft`, `day/submit` | POST | yes | write to the day the client selected |
| `receipt-verify` | POST | yes | check that a receipt is genuine and whether it is still current |

Capabilities in `meta` (each version 1): `session`, `today`, `draft`, `submit`,
`selected_day`, `request_id`, `receipt`. Not offered (`unavailable`): groups,
group feed, sharing, session renewal, enrollment, progress history.

**Sign-in.** An app code is a separate purpose. The website's sign-in and
join verifiers never accept it, and the app verifier never accepts or spends a
website code. Unknown, staff and ineligible addresses all get the same answer,
and no code is sent. A newer code request replaces older ones, as on the
website. Verification is rate-limited per address and per IP.

**Session.** A random 256-bit bearer token. Only its keyed hash is stored, as a
site-scoped transient that lasts one hour. It never renews. A session ends on
sign-out, on expiry, when the account becomes staff or is deleted, and on
multisite when the account leaves the site. A token from one site is refused on
another.

**Gates.** HTTPS is required. Plain HTTP works only on a `local` environment
with `JLIFE_MOBILE_ALLOW_LOCAL_HTTP`. Consent and a pending join both return
`setup_required`: a state for reads and 403 for writes. A participant who is
not enrolled gets `not_enrolled`. Every read and write goes through the S5 gate,
`jlife_huddles_app_session_can()`, which allows only `own_entry` and
`own_score`. They also go through the challenges entry gate. See the
"Participant API session" row in `docs/spikes/S5-privacy-model.md`.

**Writes: no stale overwrite, no duplicates.** Each day payload carries an
opaque `version`: a keyed hash of the entry's revision, status and body. A
write must send the version it last saw. It runs under a per-participant,
per-day database lock that the website form and autosave share. A stale
version gets 409 `entry_changed` with the current saved day, so the client can
show both texts, and nothing is written. Score awards still rely on the
ledger's unique key. An optional `request_id` makes a retry return the first
confirmed response (`replayed: true`) for one hour. The same ID with
different writing gets 409 `request_id_reused`. Submitting never posts to a
group.

The website side is in jlife-challenges (`includes/entry-lock.php`). The SOAP
form and autosave now carry `jl_base` / `base`. A stale page writes nothing and
shows the existing "changed elsewhere" notice. A page with no field (rendered
before this change) behaves as before.

**Receipt.** Every confirmed write returns a receipt with these fields:

- `v`, `site`, `subject` (a site-scoped hash, never the user ID), `action`;
- `campaign_id`, `day_key`, `revision`, `version`;
- `entry_status`, `day_status`, `day_points`, `first_submission`, `campaign_points`;
- `issued_at`, `request_id`.

It is signed with a keyed hash of the site's salts and returned only after a
read-back confirms what was saved.

## Errors

The JSON shape is `{code, message, data:{status}}`. Messages are
translation-ready, with a Vietnamese draft in `languages/`.

| HTTP | `code` |
|---|---|
| 400 | `invalid_email`, `invalid_code`, `invalid_day`, `invalid_text`, `invalid_version`, `invalid_request_id`, `invalid_receipt` |
| 401 | `signed_out` |
| 403 | `https_required`, `setup_required` (writes), `not_enrolled`, `jlife_denied`, `entry_denied` |
| 409 | `entry_changed` (+`data.day`), `day_changed`, `day_unavailable` (+`data.reason`: `outside_campaign`, `no_reading`, `not_open`), `jlife_campaign_closed`, `request_id_reused`, `busy`, `save_unconfirmed` |
| 429 | `slow_down` |
| 503 | `session_unavailable`, `sign_out_failed` |

Every response, success or error, has `Cache-Control: private, no-store`.

## Install and rollback (inert by default)

Nothing in this section has been done on any hosted site. A hosted install
needs the owner's approval and the candidate author's written contribution permission first
(see Provenance).

1. **Deploy the code.** Deploy the plugin together with the jlife-auth,
   jlife-challenges and jlife-huddles changes from the same commit. Leave it
   **inactive**. The website changes are harmless without it: an extra code
   purpose, and the stale guard, which only applies when a page sends
   `jl_base`.
2. **Activate on one site only, never network-wide.**
3. **Open the gate in that site's private `wp-config.php`.** Every condition
   below is required:
   - `define( 'JLIFE_MOBILE_ENABLED', true );`
   - `define( 'JLIFE_MOBILE_BLOG_ID', <that site's blog ID> );`
   - `WP_ENVIRONMENT_TYPE` set to `staging`. The default, `production`, never
     opens the gate.
4. **Check:**
   - `GET /wp-json/jlife-mobile/v1/meta` returns the contract over HTTPS;
   - the same request over HTTP returns 403;
   - another site on the network returns 404.

   Optional constants, all off by default:
   - `JLIFE_MOBILE_PROMPTS_APPROVED`: devotional prompts in the payload;
   - `JLIFE_MOBILE_SCRIPTURE_VERSIONS`: native Scripture text, only for
     versions whose rights allow it;
   - `JLIFE_MOBILE_ALLOW_LOCAL_HTTP`: local only.

**Rollback, from least to most:**
- Remove `JLIFE_MOBILE_ENABLED`. Routes answer 404 straight away, and live
  sessions can no longer be used.
- Deactivate the plugin.
- Revert the commit.

None of these touches participants' entries, scores or the website's own
sign-in. Leftover session and replay transients expire within an hour.
Reverting the jlife-challenges part removes the web stale guard, so pages go
back to last-write-wins. Reverting the jlife-auth part removes the
`app_signin` purpose, and any unused app codes stop working.

## Tests

The suite uses only synthetic data: `@example.test` users and the jlife-studies
fixture plan.

```
npx wp-env run tests-cli --env-cwd=wp-content/plugins/jlife-mobile vendor/bin/phpunit
npx wp-env run tests-cli --env-cwd=wp-content/plugins/jlife-mobile env WP_MULTISITE=1 vendor/bin/phpunit
```

They cover:
- the gate matrix and HTTPS;
- app-only codes in both directions;
- token lifetime, revocation and expiry;
- staff, deletion and site membership;
- consent and enrollment;
- rate limits;
- draft privacy;
- first award, edits and revisions;
- stale retry and replay;
- receipts, including forged and borrowed ones;
- grace boundaries to the second;
- the selected day across midnight;
- read-ahead allowed and refused;
- unavailable reasons;
- before and closed campaigns;
- an ineligible submit;
- no group posts;
- stale web and native writes in both directions;
- a lock held by a second database connection;
- multisite isolation;
- Vietnamese coverage.

The website-side guard has its own tests in jlife-challenges
(`tests/test-entry-lock.php`) and `bin/test/soap-form.test.js`.

**Test-only time control:** the engine's `jlife_challenges_now` filter, set
by `Jlife_Challenges_TestCase::set_now()`. Nothing in this plugin moves the
clock.

**Not tested here:**
- hosted TLS;
- whether the host forwards the `Authorization` header;
- the interaction with a QA site's HTTP Basic Auth gate;
- a real campaign's grace settings;
- a real browser session of the website's `jl_base` flow;
- `GET_LOCK` on the production database version;
- the native iPhone client.

## Provenance and licence

GPL-2.0-or-later, like the rest of the first-party software here. This
covers code only, not content.

- **Adapted from** a review candidate supplied for the RPers integration:
  RPers commit `063a287`, which contains `eb468b1`. Files and blobs at
  `063a287`:
  - `jlife-mobile.php`: `cf1dcb8d705ec1d00d123567fcb0617eda16011c`
  - `jlife-auth-407e5f1.patch`: `5c20b75fd0747b7d1a78a0b1832a4439db51accb`
  - `README.md`: `303ccc86bca4e20496e7dab9a0c6f1f03e36a6fd`
  - `tests/*`
- The supplied ZIP has not been verified by JLife.
- The candidate was restructured, and its version, receipt, lock, gate and
  test code were rewritten, with AI assistance (Claude).
- **Not yet contributable:** before any push or PR, this needs the candidate author's
  written contribution permission and a DCO sign-off by a human contributor.
  No agent has certified the DCO.
