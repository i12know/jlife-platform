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
selected-day submit. New error codes (`save_uncertain`) and replay fields
reach only clients that send a request ID or handle unknown errors as
failures. A breaking change needs a new contract string agreed on
RPsportsApp#2.

Open on the client side, for RPers:
- confirming this pairing;
- hard-disabling group routes and the share UI whatever discovery says
  (RPsportsApp#2 §3);
- native test evidence against this server.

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

**Optional 0.3 capabilities (contract `0.3-draft.1`, proposed).** Each is off
unless its own constant is exactly `true` in the site's private
configuration; no filter or other code path switches one on. When on, its name appears in `capabilities` with version 1,
it leaves the `unavailable` list, and its routes are registered. The
contract string stays `0.2-proposed`, so the pinned client still pairs and
simply ignores capabilities it does not know.

| Constant | Capability | Routes |
|---|---|---|
| `JLIFE_MOBILE_HISTORY_ENABLED` | `history` | `GET history` |
| `JLIFE_MOBILE_REFRESH_ENABLED` | `session_refresh` | `POST session/refresh` (no access token), `GET session/devices`, `POST session/devices/revoke` |

- **History** returns the participant's own My Marathon grid for their
  current campaign, with the website's cell states and rules
  (`jlife_challenges_marathon_view()`), built from their own enrollment,
  ledger rows and entries only: `campaign_id`, `state`
  (`before`/`active`/`closed`), `points`, `day_count`, `today`, `practice`
  and 104 `cells` (`index`, `day_key`, `date`, `state`, `ahead`, `photo`).
  The cell states are the website's: `earned`, `late` (a late submission or a
  point removed by review), `draft`, `open`, `not_done`, `today`, `future`.
  No reflection text and no group read of any kind: it does not ask the
  read-ahead eligibility check, so `ahead` is always `false` (a client learns
  read-ahead per day from `day`). A day that has not opened is always
  `future`. **One known difference from the website grid:** a group starter
  who may read ahead and has saved a draft for an unopened day sees `draft`
  on the website but `future` here, because telling the two apart needs the
  group read this route avoids; `day` returns that draft. Setup and enrollment answer as
  `today` does (`{state: setup_required}`, `{state: not_enrolled}`).
- **Renewable sessions.** With `"want_refresh": true` (and an optional
  `device_name`), `verify-code` also returns `refresh_token`,
  `refresh_expires_in` and `device_session_id`. Access tokens stay one hour.
  - `session/refresh` with `{refresh_token}` returns a new access token
    **and** a new refresh token; each refresh token works once.
  - The token just rotated away, presented again within 30 seconds, returns
    the same new pair (two requests racing on one device). After that it
    revokes the whole device session: 401 `refresh_reused`. The replayed
    pair is kept only encrypted, under a key derived from the old token.
  - A wrong secret for a real device id is refused (401 `refresh_invalid`)
    and revokes nothing, so guessing cannot sign anyone out.
  - A device session lasts 180 days from sign-in, the same as a website
    sign-in (`JLIFE_AUTH_SESSION_DAYS`), with no shorter inactivity limit
    (owner decision, Dec 19, 2026). At most 5 per participant per site; a
    6th sign-in drops the least recently used.
  - Revoked or expired device sessions also end their access tokens.
    `sign-out` from a device session ends its refresh tokens.
    `session/devices/revoke` signs out one of the participant's own devices.
  - Every refresh re-checks the account: deleted, staff, or no longer a
    member of the site revokes the device session.
  - Rate limits: 60 refreshes per IP and 20 per device session per 5
    minutes (429 `slow_down`).
  - Only keyed hashes of refresh secrets are stored, one per-site option per
    device session (`jlife_mobile_device_<id>`), indexed in the per-site
    user option `jlife_mobile_devices`.
  - Operator kill switches: remove `JLIFE_MOBILE_REFRESH_ENABLED` (refresh is
    refused at once; 0.2 one-hour sessions keep working), or run
    `wp jlife-mobile revoke-devices` to end every device session on the site.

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

1. **Authorization** for the campaign the request names: enrolled, S5
   `own_entry`, and the author gate. A participant who can no longer write to
   that campaign gets `day_changed` and learns nothing more.
2. **Input checks.**
3. **Under the per-participant, per-day database lock**, which the website
   shares while the API is open:
   - **Replay.** A request ID is unique per participant, campaign and day,
     the same scope as the lock. A retry with the same body returns the first
     outcome and receipt (`replayed: true`) for one hour. That holds even
     after the day has moved on, the campaign has closed, or the participant's
     current campaign has changed, as long as they can still write to the
     request's campaign. The same ID with a different body gets 409
     `request_id_reused`. See "What a replay returns" below.
   - **Day rules and the version check.** The request's campaign must be the
     participant's current campaign; otherwise `day_changed`. Each day payload
     carries an opaque `version`: a keyed hash of the entry's revision, status
     and body. A stale version gets 409 `entry_changed` with the current
     saved day, so the client can show both texts, and nothing is written.
   - **One database transaction** (`jlife_challenges_atomic()`). It runs
     JLife's own save or scorer, then reads back the entry, its
     revision-history row, the official ledger row and the replay record. If
     anything is missing or different, the whole write is undone.

**The transaction fails closed.** Before any write, the four tables it
changes (`soap_entries`, `soap_revisions`, `score_ledger`, `usermeta`) must
be InnoDB, the connection must have no open transaction, and `START
TRANSACTION` must succeed. If any of these fails, nothing is written. Success,
and a receipt, come only after `COMMIT` succeeds. Possible answers:
- **503 `not_saved`:** nothing is stored, either because the write never
  started or because it was rolled back. Safe to retry.
- **503 `save_uncertain`:** a `COMMIT` or `ROLLBACK` failed, or the server
  ended the transaction early (as a deadlock does), so the write may or may
  not be stored. The client reloads the day, or retries with the same request
  ID, which returns the stored outcome if there is one.

The write stops at the first failed statement. Once any statement inside the
transaction reports an error (a write or a read), every later statement of
that write is replaced with a no-op, so nothing can autocommit after a
server-side abort. On that error path the wrapper checks again that the
transaction is still open before it rolls back. If it cannot establish that
the rollback happened, the answer is `save_uncertain`, never `not_saved`.

If the connection holding the transaction and the named locks is lost
("server has gone away"), wpdb reconnects and re-runs the statement on a new
connection. From before `START TRANSACTION` to after `COMMIT`, a reconnect
makes that new session read-only, so the re-run fails instead of being stored
on its own. The connection ID is also compared before the write and after
`COMMIT`. If the session has no `sql_mode` (wpdb then skips that hook) or no
connection ID can be read, nothing is written (`not_saved`). Either sign answers `save_uncertain`. A writer
that throws is rolled back and answered with that outcome; the exception is
not passed on.

**No reflection text in database error logs.** During an API write, wpdb's
default error path is off: failed SQL is neither logged nor printed, and its
in-memory copy is dropped. The PHP error log gets only a count, "SQL
withheld". Answers stay generic.

Score awards still rely on the ledger's unique key. Submitting never posts to
a group.

**The replay records.** Each request scope is its own database row: a
per-site user option named `jlife_mobile_replay_<slot>`. It is written in the
same transaction as the save, and read straight from the database under that
day's lock. Writers of different days therefore never read or rewrite each
other's records.

A record keeps no reflection text. It holds only a keyed fingerprint of the
request, the outcome (`passes`, `reasons`, `result`) and the signed receipt.

Retention:
- A record is honoured for one hour and is never deleted before then.
- Expired rows stay in the database until the participant's next confirmed
  write that carries a request ID, which deletes them. If that write never
  comes, they stay until someone deletes them, for example when the plugin is
  removed. They hold no text.
- A participant may have at most 200 live records on a site. Past that, a
  new request ID gets 429 `slow_down` and nothing is written. A live record is
  never dropped to make room. A write without a request ID still works.
- The limit is per participant, so a write with a request ID also holds that
  participant's replay lock, taken after the day's lock (always in that
  order), from the lookup and count through the commit. Two writes for
  different days cannot both take the last place; the second waits, then
  either gets 429 or 409 `busy`.
- A replay lookup or count that fails is not read as "no record": the write
  answers 503 `not_saved` and nothing is written.

**What a replay returns:**
- `passes`, `reasons`, `result` and `receipt` exactly as first confirmed.
  These are a historical record and are never recomputed.
- `current`: `writing_current`, `score_current` and `current`, with the same
  meaning as in `receipt-verify`, for that receipt now. A later edit makes
  `writing_current` false. A moderation or correction makes `score_current`
  false.
- `day`: the day as it is now. It is `null` when the request's campaign is no
  longer the participant's current campaign.
- `replayed: true`.

The pinned client (`ddc44d3`) sends no request ID, so it never receives a
replay.

## What changes on the website

These changes ship with jlife-challenges and jlife-auth, so they matter even
where this plugin is never installed.

- **Everywhere, whatever the guard:**
  - `soap.js` (asset version 15) sends `base` only when the form has a
    `jl_base` field, and adopts a returned `version` only when one comes back.
    With the guard off, neither exists, so it sends and does what it did
    before.
  - jlife-auth has the extra `app_signin` purpose, which nothing on the
    website issues.
  - The cleanup after a failed carried-photo copy deletes the carried draft
    only while it is still the untouched blank placeholder it made. Writing
    saved to that row in the meantime is kept, where before it was deleted.
- **Where the API is not open** (the default, and every LATOC site today), and
  always for personal writing (campaign 0): the entry guard is off
  (`jlife_challenges_entry_guard` filter, default false). The form has no
  `jl_base` field. The autosave reads nothing extra and returns no `version`.
  No lock is taken, and the #436 device-copy rule works as before.
- **Where the API is open:** jlife-mobile turns the guard on for that site's
  campaigns. The guard is decided once per request, and the lock and the
  checks use that one answer.
  - Every web draft and submit takes the day's lock. If the lock is not free
    within five seconds, or the database refuses it, nothing is written: the
    autosave returns 409 and the form shows a retry error with the typed text
    kept.
  - Making a carried practice draft on page view takes the same lock. If the
    lock is busy, the page shows without the carried draft, and the next view
    tries again.
  - The #436 rule is decided inside the lock.
  - A page that sends no version (markup or script from before the guard was
    on) may write only while the day has no record at all. Once any record
    exists, even a blank revision-0 or photo-only draft, it writes nothing. An
    old autosave gets 409 and keeps its device copy.
  - A form refused for a stale or missing version shows the posted text on a
    copy-only page, with a link back to the day. This is the same page the
    nonce and day recovery already use. It needs no JavaScript or device
    storage, and nothing is stored on the server.
  - These paths need browser and database evidence on a staging site before
    the API is opened anywhere. That covers cached markup and old scripts, an
    autosave whose response is lost, and `GET_LOCK` on that host's database.

**Pilot preconditions** (to check on the staging host before the API is
opened):
- The four write tables are InnoDB. If not, every API write answers
  `not_saved` and nothing is written.
- **Verified backends: MariaDB 12.3.4 and MySQL 5.7.44.** Transaction state
  is read with `SHOW SESSION VARIABLES LIKE 'in_transaction'`, which MariaDB
  answers. MySQL 5.7 returns no row, so the server then runs `SET TRANSACTION
  READ WRITE`, which MySQL refuses (error 1568) inside an open transaction. A
  savepoint inside the write confirms the transaction is live. None of these
  probes logs a database error on a normal write. Evidence: the full suites on
  a local MySQL 5.7.44 container, and a hosted QA recheck on MySQL 5.7.44 with
  zero database errors per write (Dec 19, 2026). Any other version: run the
  suites against it first.
- **No persistent object cache for sign-in codes,** or a confirmed policy for
  one. The supported pilot configuration has none, and local evidence covers
  only that configuration: app and website code requests sharing one send
  limit, a newer request replacing the other's code, and ten-minute expiry. App code requests and checks are serialized per address. But on a
  persistent object cache, the website's own issue and claim paths share the
  code record without that lock: a website claim can delete a replacement
  issued by the app, and the reverse. Mixed app and website issuing and
  claiming has not been exercised on such a cache. Website sign-in policy is
  not changed here.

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
| 401 | `signed_out`, `refresh_invalid`, `refresh_reused` (refresh only) |
| 403 | `https_required`, `setup_required` (writes), `not_enrolled`, `jlife_denied`, `entry_denied` |
| 409 | `entry_changed` (+`data.day`), `day_changed`, `day_unavailable` (+`data.reason`: `outside_campaign`, `no_reading`, `not_open`), `jlife_campaign_closed`, `request_id_reused`, `busy` (a write or an app code check for the same day or address is in progress) |
| 429 | `slow_down` (sign-in limits, or too many live request IDs) |
| 503 | `not_saved` (nothing stored; retry), `save_uncertain` (may or may not be stored; reload or retry with the same request ID), `session_unavailable`, `sign_out_failed` |

Every response, success or error, has `Cache-Control: private, no-store`.

## Install and rollback (inert by default)

Nothing in this section has been done on any hosted site. A hosted install
needs the owner's approval and the candidate author's written contribution permission first
(see Provenance).

1. **Deploy the code.** Deploy the plugin together with the jlife-auth,
   jlife-challenges and jlife-huddles changes from the same commit, and
   leave it **inactive**. On LATOC Production, `deploy-latoc.yml` bundles it
   and `bin/deploy/latoc-remote.sh` installs its files without activating it
   (`INSTALL_ONLY`); a redeploy never changes whether it is on, and refuses a
   network activation. The QA installer (`bin/latoc`) treats a new plugin as
   a plugin-set change, so QA needs its own reviewed generation or window. Even so, the website ships the changed form and
   script; "What changes on the website" lists exactly what differs. Do not
   deploy any of it to LATOC before the December 20, 2026 launch without
   the owner's approval.
2. **Activate on one site only, never network-wide.**
3. **Open the gate in that site's private `wp-config.php`.** Every condition
   below is required:
   - `define( 'JLIFE_MOBILE_ENABLED', true );`
   - `define( 'JLIFE_MOBILE_BLOG_ID', <that site's blog ID> );`
   - either `WP_ENVIRONMENT_TYPE` set to `staging` (or `development`/`local`),
     **or**, on a production site, `define( 'JLIFE_MOBILE_PRODUCTION_APPROVED', true );`
     as well. The default environment type, `production`, never opens the
     gate without that constant. Set it only with the owner's separate
     approval for that site; do not relabel a production site as `staging`,
     because other plugins change behaviour with the environment type.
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
- Remove `JLIFE_MOBILE_ENABLED` (or, on production, `JLIFE_MOBILE_PRODUCTION_APPROVED`). Routes answer 404 straight away, and live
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
- replay across closure, midnight and a campaign change, request-ID scope
  matching the lock, durable storage without text, expiry and pruning;
- what a replay returns after a later edit or a moderation;
- writers of different days keeping each other's replay records, even with a
  stale cached copy;
- more live records than the old cap all honoured, and the live-record limit
  refusing a new ID without dropping one;
- a failed revision-history insert, or a failed replay-record insert, undoing
  the whole write;
- an unconfirmed commit answered as `save_uncertain`, then resolved by a retry;
- the participant replay lock held by another connection (409 `busy`, nothing
  written), and a failed replay lookup or count (`not_saved`, nothing
  written);
- a cross-account write: another participant's version, entry ID or user ID
  in the body changes nothing of theirs, and an outsider's token writes
  nothing;
- failed SQL carrying reflection text kept out of the error log, the output
  and the answer;
- the app code email's HTML and plain-text parts, in English and Vietnamese;
- an app code past its ten minutes refused end to end;
- app and website code requests sharing one send limit;
- a receipt's score not current after a zero-point ledger row disappears;
- unversioned web pages refused once any record exists, blank ones included,
  and the refused form's text shown back;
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

Tests for jlife-challenges' own parts:
- the website-side guard: `tests/test-entry-lock.php` and
  `bin/test/soap-form.test.js`;
- the transaction helper: `tests/test-atomic.php`. It runs on its own
  autocommit connection and real tables, outside the test framework's
  transaction, and covers:
  - a durable commit, seen from another connection;
  - a known rollback;
  - a MyISAM, unknown or missing table refused before writing;
  - an already open transaction refused;
  - failed `START TRANSACTION`, `COMMIT` and `ROLLBACK`;
  - a transaction the server ended early;
  - statements after a server abort stopped, with the outcome unknown;
  - a killed connection: wpdb's re-run on the new connection not stored,
    outcome unknown;
  - a throwing writer after an abort reported as unknown;
  - a failed read inside the transaction rolling back;
  - a writer error after an abort reported as unknown, not as a rollback;
  - a throwing writer;
- carry-forward: `tests/test-carry-forward.php`. A failed photo copy keeps
  writing and a point saved in the meantime, and the carry waits for the
  day's lock.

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
- `GET_LOCK` and transactions on any database version other than MariaDB
  12.3.4 and MySQL 5.7.44;
- truly parallel writers in PHPUnit. The unit tests hold a real lock from a
  second connection, simulate a stale cached copy, and inject failures.
  Parallel requests were run separately on a local wp-env (see "Local
  overlap evidence");
- a real persistent object cache (Redis or Memcached), including mixed app
  and website code issuing and claiming;
- the native iPhone client itself against this server. Parity is checked as
  PHP fixtures of its decoder.

**Local overlap evidence.** `tests/overlap/` holds the scripts that produced
it; PHPUnit does not load them. They refuse to run unless the environment is
`local` and the API gate is open. Run 2026-12-18 on a loopback wp-env
(MariaDB 12.3.4), with synthetic `@example.test` participants:
- `setup.php`: a campaign, a group, participants, native sessions and website
  cookies.
- `run.py same-day`: a native submit and a website form submit for the same
  participant and day, released together. 10 of 10 rounds overlapped by about
  2.2 s, and each had exactly one accepted version (9 native, 1 web). The
  refused native writer got 409 `entry_changed` with the stored day. The
  refused web writer got the recovery page with its own text, read-only. Each
  participant had one revision and one award. Group shares, members,
  encouragements, replies and the audit log were unchanged.
- `run.py cap-pair`: one participant at 199 live replay records, with two
  submits for different days released together. In 6 of 6 rounds exactly one
  was admitted and the other got 429, leaving 200 records.
- `run.py` refuses any base URL that is not loopback, before it reads the
  fixture or sends a session or cookie.
- `abort.php reconnect`: the write's connection killed from another
  connection mid-write. The answer was 503 `save_uncertain`, and nothing was
  stored.
- `abort.php leak`: a failing write with a synthetic marker in the text. The
  marker was in neither the PHP error log, the output nor the answer; the
  log had only the generic line.
- `abort.php`: a native submit through the real REST route. When the
  transaction was rolled back mid-write with an error, the answer was 503
  `save_uncertain`. When the replay read-back failed, the answer was 503
  `not_saved`. In both cases a fresh connection found no entry, revision,
  award or replay record.
- `check.php`: reads the stored state from a fresh connection.

**Residual risks (owner decisions, not fixed here):**
- **Website sign-in on a persistent object cache** (a pilot precondition,
  above). This is jlife-auth behaviour shared with the website, from before
  this change. The cache branch of the code claim deletes by key, and the
  wrong-guess counter is read-modify-write. App paths are serialized per
  address, but a website code request or check can still interleave with
  them. A full fix belongs in jlife-auth's issue and claim functions. It
  changes LATOC sign-in, so it waits for the owner after launch.
- **One pending code per address.** An app request replaces a pending website
  code, and the reverse. Both share the send budget.
- **Website writes are not transactional.** Only API writes run in a
  transaction. The website's own submit can still leave a missing
  revision-history row if that insert fails; this is unchanged from before.

## Provenance and licence

GPL-2.0-or-later, like the rest of the first-party software here. This
covers code only, not content.

- **Original author:** the RPers review candidate is by DBL, as named in its
  commit author field. Credited as "DBL", the form the author asked for in
  a written declaration (2026-12-19 UTC). The candidate is RPers commit `063a287`, which contains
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
  - the agreed credit added here and in the plugin header (done: "DBL");
  - a DCO sign-off by a human contributor. No agent has certified the DCO.

## Public reading (proposed, additive)

GET `public-reading?plan=<plan-id>&day_key=d001&lang=en` (en or vi).
Discover via `public_reading` v1. Requires the site and HTTPS gates plus
strict boolean `JLIFE_MOBILE_PUBLIC_READING_ENABLED === true`. Otherwise
the route is absent (404) and neither capability list advertises it.
Returns day_key, date, language, title, references, reading_url, source,
devotional_html and devotional_credit. The last two are empty when the
public page has no released devotion. Scripture passages are references,
not Bible text. A published reading day can remain accessible after close.
Keep the credit "Bumble's gleaning" verbatim in both languages.

S5: this anonymous projection reads no participant identity, entry, ledger
or group data. Protected, missing and unpublished reading days return 404.
Reading is not submission, enrollment or consent to share. Only stored
editorial text is projected; dynamic blocks (including Avatar), bindings
and shortcodes never execute. A quotation typed by the devotional author
remains part of that prose. No Bible translation is fetched. Publication
on the website is not a license for mobile redistribution or offline storage:
keep the switch off until the owner clears those uses for included quotations.
