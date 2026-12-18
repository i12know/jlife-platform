# jlife-mobile: participant API for a native client (P1A, proposed)

**Status: proposed review candidate. Not a supported API, and not approved for
any hosted site.** Contract `0.2-proposed`. Inert by default: unless a site's
private configuration opens it, it registers no routes, and the website's
form and autosave behave as before (see "What changes on the website").

**Contract pairing.** The server advertises `0.2-proposed`, which is what the
pinned native client (RPers `ddc44d3`) checks at discovery. Everything this
server adds to 0.2 is additive, and that client can ignore it: `request_id`,
the signed `receipt` and `receipt-verify`, `capability_versions`, and
`writing_current` / `score_current`. `tests/test-client-parity.php` encodes
that client's decoding and validation steps, from discovery through a
selected-day submit. A breaking change needs a new contract string agreed on
RPsportsApp#2.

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
| `meta` | GET | no | `api`, `contract`, `capabilities` (names), `capability_versions`, `unavailable` list |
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
website. Verification is rate-limited per address and per IP. App code
requests and checks for one address run one at a time, under a database named
lock, whatever the transient storage. So an app check never claims a code
that an app request is replacing, and parallel wrong guesses are all counted.

**Session.** A random 256-bit bearer token. Only its keyed hash is stored, as a
site-scoped transient that lasts one hour. It never renews. A session ends on
sign-out, on expiry, when the account becomes staff or is deleted, and on
multisite when the account leaves the site. A token from one site is refused on
another.

**Gates.** HTTPS is required. Plain HTTP works only on a `local` environment
with `JLIFE_MOBILE_ALLOW_LOCAL_HTTP`. Consent and a pending join both return
`setup_required`: a state for reads and 403 for writes. A participant who is
not enrolled gets `not_enrolled`. The S5 gate,
`jlife_huddles_app_session_can()`, allows only `own_entry` and `own_score`. It
is checked at dispatch, before any participant data is read. Every read and
write then uses JLife's day view in its private form
(`jlife_challenges_day_view( …, array( 'group' => false ) )`). That form reads
no group content (leader thoughts, share choices) and never runs the
scheduled-share release, so an API call cannot change group state. The
challenges author and enrollment gates also apply, and receipt verification
uses the same gates. See the "Participant API session" row in
`docs/spikes/S5-privacy-model.md`.

**Writes: no stale overwrite, no duplicates, all or nothing.**

The order of each write:

1. **Authorization:** enrolled, S5 `own_entry`, and the author gate.
2. **Input checks.**
3. **Under the per-participant, per-day database lock**, which the website
   shares while the API is open:
   - **Replay.** A request ID is unique per participant, campaign and day,
     the same scope as the lock. A retry with the same body returns the first
     outcome and receipt (`replayed: true`) for one hour, even after the day
     has moved on or the campaign has closed. The `day` in a replay is the day
     as it is now. The same ID with a different body gets 409
     `request_id_reused`.
   - **Day rules and the version check.** Each day payload carries an opaque
     `version`: a keyed hash of the entry's revision, status and body. A stale
     version gets 409 `entry_changed` with the current saved day, so the
     client can show both texts, and nothing is written.
   - **One database transaction.** It runs JLife's own save or scorer, then
     reads back the entry, its revision-history row, the official ledger row
     and the replay record. If anything is missing or different, the whole
     write is undone and nothing is saved (503 `not_saved`, safe to retry).
     A success receipt therefore always means all of them are stored. The
     transaction needs InnoDB tables.

Score awards still rely on the ledger's unique key. Submitting never posts to
a group.

**The replay record** keeps no reflection text: only a keyed fingerprint of
the request, the outcome (`passes`, `reasons`, `result`) and the signed
receipt. It is stored in the database as a per-site user option
(`jlife_mobile_replay`), written in the same transaction as the save. It keeps
at most 50 records, and expired records are dropped on the next write. When
the plugin is removed, the option stays until it is deleted, and it holds no
text.

## What changes on the website

These changes ship with jlife-challenges and jlife-auth, so they matter even
where this plugin is never installed.

- **Where the API is not open** (the default, and every LATOC site today): the
  entry guard is off (`jlife_challenges_entry_guard` filter, default false).
  The SOAP form and autosave take no lock and check no version, and the #436
  device-copy rule works as before. What still differs:
  - the form carries a hidden `jl_base` field;
  - an autosave response includes `version`;
  - `soap.js` sends `base` and adopts the returned version (asset version 15);
  - jlife-auth has the extra `app_signin` purpose, which nothing on the
    website issues.
- **Where the API is open:** jlife-mobile turns the guard on.
  - Every web draft and submit takes the day's lock. If the lock is not free
    within five seconds, or the database refuses it, nothing is written: the
    autosave returns 409 and the form shows a retry error with the typed text
    kept.
  - The #436 rule is decided inside the lock.
  - A page that sends no version (markup or script from before this change)
    is treated as having seen no saved writing. Before the day has an entry
    it saves. Once it has one, it writes nothing. The form goes through the
    existing stale redirect, which shows what is saved and offers "Restore
    unsaved writing". An old autosave gets 409 and keeps its device copy.
  - These paths need browser and database evidence on a staging site before
    the API is opened anywhere. That covers cached markup and old scripts, an
    autosave whose response is lost, and `GET_LOCK` on that host's database.

**Receipt.** Every confirmed write returns a point-in-time receipt with these
fields:

- `v`, `site`, `subject` (a site-scoped hash, never the user ID), `action`;
- `campaign_id`, `day_key`, `revision`, `version`;
- `entry_status`, `day_status`, `day_points`, `first_submission`, `campaign_points`;
- `issued_at`, `request_id`.

It is signed with a keyed hash of the site's salts. It is returned only after
the read-back inside the write's transaction confirms what was saved.

`receipt-verify` returns `valid`, `writing_current`, `score_current` and
`current`:
- `writing_current`: the saved writing still has the receipt's version.
- `score_current`: the official day status, day points and campaign total
  still equal the receipt's. A later moderation or correction makes this
  false even when the writing is unchanged.
- `current`: both of the above are true.

`receipt-verify` uses the same gates as reading the entry: finished setup, S5,
an active enrollment in the receipt's campaign, and the author check. A
participant who has lost access gets `not_enrolled` and learns nothing.

## Errors

The JSON shape is `{code, message, data:{status}}`. Messages are
translation-ready, with a Vietnamese draft in `languages/`.

| HTTP | `code` |
|---|---|
| 400 | `invalid_email`, `invalid_code`, `invalid_day`, `invalid_text`, `invalid_version`, `invalid_request_id`, `invalid_receipt` |
| 401 | `signed_out` |
| 403 | `https_required`, `setup_required` (writes), `not_enrolled`, `jlife_denied`, `entry_denied` |
| 409 | `entry_changed` (+`data.day`), `day_changed`, `day_unavailable` (+`data.reason`: `outside_campaign`, `no_reading`, `not_open`), `jlife_campaign_closed`, `request_id_reused`, `busy` (a write or an app code check for the same day or address is in progress) |
| 429 | `slow_down` |
| 503 | `not_saved` (the write was undone; retry), `session_unavailable`, `sign_out_failed` |

Every response, success or error, has `Cache-Control: private, no-store`.

## Install and rollback (inert by default)

Nothing in this section has been done on any hosted site. A hosted install
needs the owner's approval and the candidate author's written contribution permission first
(see Provenance).

1. **Deploy the code.** Deploy the plugin together with the jlife-auth,
   jlife-challenges and jlife-huddles changes from the same commit, and
   leave it **inactive**. Even so, the website ships the changed form and
   script; "What changes on the website" lists exactly what differs. Do not
   deploy any of it to LATOC before the December 20, 2026 launch without
   the owner's approval.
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
sign-in:
- Removing the constant also turns the website's entry guard off.
- Leftover session transients expire within an hour.
- Replay records (no text) stay in user options until they are deleted.
- Reverting the jlife-challenges part removes the guard.
- Reverting the jlife-auth part removes the `app_signin` purpose, and any
  unused app codes stop working.

## Tests

The suite uses only synthetic data: `@example.test` users and the jlife-studies
fixture plan.

```
npx wp-env run tests-cli --env-cwd=wp-content/plugins/jlife-mobile vendor/bin/phpunit
npx wp-env run tests-cli --env-cwd=wp-content/plugins/jlife-mobile env WP_MULTISITE=1 vendor/bin/phpunit
```

They cover:
- contract parity with the pinned client (`ddc44d3`), from discovery through a
  selected-day submit;
- the gate matrix and HTTPS, and the entry guard following the gate;
- no group state change on any API call, with a control showing the website
  view does release;
- receipt verification after losing enrollment or setup, and score freshness;
- replay across closure and midnight, request-ID scope matching the lock,
  durable storage without text, and expiry;
- a failed revision-history insert undoing the whole write;
- unversioned web pages refreshed while the API is open;
- the #436 rule decided under the lock;
- app code checks serialized per address;
- an app code on an object-cache transient store;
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
- a real browser session of the website's `jl_base` flow and the refresh
  path;
- `GET_LOCK` and transactions on the production database version and engine;
- truly parallel writers. The tests hold a real lock from a second
  connection, but do not run two competing requests at once;
- a real persistent object cache (Redis or Memcached);
- the native iPhone client itself against this server. Parity is checked as
  PHP fixtures of its decoder.

**Residual risks (owner decisions, not fixed here):**
- **Website sign-in on a persistent object cache.** This is jlife-auth
  behaviour shared with the website, from before this change. The cache branch
  of the code claim deletes by key, and the wrong-guess counter is
  read-modify-write. App paths are serialized per address (above), but a
  website code request or check can still interleave with them. A full fix
  belongs in jlife-auth's issue and claim functions. It changes LATOC
  sign-in, so it waits for the owner after launch.
- **One pending code per address.** An app request replaces a pending website
  code, and the reverse. Both share the send budget.
- **Website writes are not transactional.** Only API writes run in a
  transaction. The website's own submit can still leave a missing
  revision-history row if that insert fails; this is unchanged from before.

## Provenance and licence

GPL-2.0-or-later, like the rest of the first-party software here. This
covers code only, not content.

- **Original author:** the RPers review candidate is by DBL, as named in its
  commit author field. The credit name and form are **[OWNER TO CONFIRM with
  the author]**. The candidate is RPers commit `063a287`, which contains
  `eb468b1`. Blob SHAs at `063a287`:
  - `jlife-mobile.php`: `cf1dcb8d705ec1d00d123567fcb0617eda16011c`
  - `jlife-auth-407e5f1.patch`: `5c20b75fd0747b7d1a78a0b1832a4439db51accb`
  - `README.md`: `303ccc86bca4e20496e7dab9a0c6f1f03e36a6fd`
  - `tests/*`
- **Derived parts:**
  - **The jlife-auth `app_signin` purpose**, applied closely from
    `jlife-auth-407e5f1.patch`: `includes/codes.php` (the app purpose,
    app-code mail, `jlife_auth_check_app_signin_code` and
    `jlife_auth_check_scoped_code`), two Vietnamese strings, and four
    `test_app_code_*` tests.
  - **This plugin's route set and selected-day design**, from the
    candidate's `jlife-mobile.php`. That file was split into modules here.
- **Added here:** the version, the entry lock and guard, the transactional
  write, replay, signed receipts, the private day view, the gates and every
  test in `tests/`.
- **Notices:** the candidate declared `GPL-2.0-or-later` in its plugin header
  and carried no copyright line.
- **Original archive:** EVA recorded Bumble's acceptance of the reported
  archive checksum (`c22f6f4d…b7bb`) on 2026-12-18 PT. This is an
  owner-accepted exception: JLife did not verify the archive itself.
- **AI assistance:** the adaptation and the additions were written with AI
  assistance (Claude, as the implementer) and reviewed by a separate AI
  reviewer (Codex). No human review has happened yet.
- **Not yet contributable.** Before any push or PR, this needs:
  - written permission from the rights holder (**[OWNER TO CONFIRM]**) to
    publish the adaptation under GPL-2.0-or-later;
  - the agreed credit added here and in the plugin header;
  - a DCO sign-off by a human contributor. No agent has certified the DCO.
