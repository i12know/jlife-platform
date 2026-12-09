# Scripture provider credentials in WP-Admin: design

Status: **Accepted by EVA (2026-12-09); implemented in the #402 PR on `latoc-ux`.** Revision 3, 2026-12-09.
Author: HP Claude C. Target branch: **`latoc-ux`** (based on 290934f). Tracking issue: #402 (linked from #331 and #289).

**Revision 3 (implementation) records:**
- The effective sources on QA were verified read-only before planning migration (§7).
- Only the two selected QA recordings are on; NKJV stays listed and off for later configuration (§7).
- Each enabled recording carries `approval_scope`: a restricted QA beta, not production audio approval and not permission to redistribute (§7).
- Migration copies rather than moves, and keeps the old copy in step, so a code rollback keeps Bible Brain working (§5).
- Removing the Bible Brain key still turns audio access off, as before: the reader shows buttons by access alone, so this stops buttons that cannot play. No new restriction is added.
- A constant counts only when it holds a usable key (an empty or placeholder constant falls through to the page).
- The loader and the synthetic fixture are removed from the repository; the hosted retirement is a separate, owner-authorized step (`plugins/jlife-scripture/tests/qa-audio/README.md`).

**Architecture basis:** follows accepted ADR 0001 (each installation has its own credentials; "sharing code does not mean sharing data", framework-direction.md) and D9 (shared hosting, portable LATOC). It does not depend on any pending #168 decision. No conflict with higher-tier documents.

**Owner decisions this revision records (2026-12-09)**
- Encryption is not an owner requirement in itself. Reuse the existing Bible Brain encryption only if it is the simplest reasonable choice (§2). No new secrets framework and no recovery machinery. Existing working credentials are preserved.
- J-Life already has Bible Brain authorization, and Bumble has selected the English and Vietnamese recordings. This work adds no new licensing approval gate. Open questions to the provider are not testing prohibitions. Recordings must be identified accurately, with the required attribution kept.
- One cohesive PR on `latoc-ux` if practical. No new Scripture provider functionality.

---

## 1. Current credential inventory (`latoc-ux` @ 290934f)

| Provider | Code that uses the key | Key source today | WP-Admin today |
|---|---|---|---|
| **API.Bible** (NLT/NKJV/CSB text) | `jlife-challenges/includes/bible-apibible.php` → `jlife_challenges_apibible_key()`. Sent only in the `api-key` header. | Constant `JLIFE_APIBIBLE_KEY` from the private `${STATE_DIR}/bible.php`, wired into wp-config by the hosted deploy (`bin/deploy/latoc-remote.sh`). Then filter `jlife_challenges_apibible_key`. | J-Life → Scripture: usage counts and a "no key" notice. Read-only. |
| **Bible Brain** (audio) | `jlife-scripture/includes/audio.php` → `jlife_scripture_audio_key()`. Sent as DBP v4's `key` query parameter; exceptions are discarded unread. | Constant `JLIFE_BIBLEBRAIN_KEY` first. Otherwise the encrypted option `jlife_scripture_audio_settings`, which also holds audio mode and testers. Filter `jlife_scripture_audio_key` runs last. | Save, replace, remove and test the key, together with audio mode (Off / Selected testers / All enrolled participants (beta)) and testers. |
| **YouVersion** | `class-jlife-scripture-youversion-source.php` is a stub with no network calls and no key. | Only the GitHub environment secret `YVP_APP_KEY`, used by the CI check `bin/youversion-check.js`. | None |
| **QA temporary loader** | `tests/qa-audio-settings.php`, copied by hand as an mu-plugin to latoc-qa only | Private `qa-audio/audio.json` and a `bible.php` copy. Hard stop at 2026-12-13 08:00 UTC. | Shown as "from a temporary file on this server". |

**Why the loader exists:** latoc-qa is built by the installer. The installer's wp-config is generated and hash-pinned (`configuration_php()` in `bin/latoc/installer.php`) and has no `bible.php` include. So the only way to give QA an API.Bible key, and at first a Bible Brain key, was a hand-copied mu-plugin. **Every installer-built site, including the #331 evaluation package, has the same API.Bible gap.**

**What the loader does today** (each item must be covered before it is retired; see §7):
1. Supplies the Bible Brain key, or defers to WP-Admin in `"live": "admin"` mode, which is what QA uses now.
2. Loads a copy of `bible.php`, giving the API.Bible key for NLT text.
3. Turns on the Vietnamese Old Version recording (`VIEVOVN2DA`), which is `enabled: false` in `data/audio-editions.json`, with the owner's Dec 8 choice as evidence.
4. Offers only the two selected recordings, NLT her.BIBLE (`ENGNLHN1DA`) and `VIEVOVN2DA`, which hides NKJV Hosanna on QA.
5. Blocks Bible Brain requests until a real key is present, and expires on Dec 13.

## 2. Storage: practical benefits and costs

| | Private server config (constant in `bible.php`/wp-config) | Plain WordPress option | Existing encrypted option (Bible Brain today) |
|---|---|---|---|
| Admin can change it after installation | No: needs shell or file access; impossible on installer sites without changing pinned config | Yes | Yes |
| DB dump, DB-only backup, staging DB copy, SQL-injection read | Key not in the DB | **Key readable in plaintext** | Ciphertext only; useless without the server's salts |
| Copy of the DB to another site or URL | n/a | Key travels and keeps working there | Fails closed: the key must be entered again on the copy, which is the isolation we want |
| Code running as WordPress, or someone with files + DB (a full backup) | Can read it | Can read it | Can read it. **No option protects against this.** |
| Recovery cost | None | None | If the salts or domain change, after a LATOC installer restore (new salts, even at the same URL), or after a restore to another URL or DB, the page says "cannot be read" and the admin pastes the key again from the provider's dashboard. No other recovery path is needed or built. |
| Requirements | File access | — | Real `SECURE_AUTH_KEY`/`SECURE_AUTH_SALT` (the installer always generates them; hosted wp-config has them) and PHP sodium. Otherwise saving is refused and a notice says why. |
| Code to write | — | Small | **Already written, reviewed and tested.** The working QA Bible Brain key is already stored this way. |

**Decision:** reuse the existing encrypted option. It is not a new mechanism: the working key is already stored this way, the tests exist, and changing to plain options would itself need a migration while making database leaks worse. Its one cost is re-entering a key after a domain or salt change or a cross-site restore, which is acceptable and requires no recovery code. **No new framework:** the existing seal and store functions are parameterized by a fixed provider list, and nothing else is added.

## 3. Design

### 3.1 Storage (minimal change)
- Move the five existing functions (`real_key`, `seal_key`, `seal_site`, `saved`, `store`) from `audio-admin.php` into `jlife-scripture/includes/credentials.php`, with a `$provider` argument restricted to `apibible`, `biblebrain` and `youversion`.
- One option per provider: `jlife_scripture_cred_{provider}`, not autoloaded, same `v1:` XChaCha20-Poly1305 format and same site binding. The bound data adds the provider ID, so a value cannot be copied from one provider's option to another's.
- A small plain option per provider holds non-secret metadata: `changed_at`, `changed_by`, `last_test` (`ok`/`failed`, time). The page uses it to show which key is in place without any part of the key.
- **Bible Brain migration** (preserves the working key and allows rollback): the first read **copies** `key` from `jlife_scripture_audio_settings` into `jlife_scripture_cred_biblebrain`. Mode and testers are untouched. The old copy stays, and replacing or removing the key on the new form updates it too, so the version before #402 still works after a code rollback. That copy is written first, and if either write fails the change is undone and reported as not saved, so the copies never differ after a success. `jlife_scripture_cred_synced` holds a fingerprint (MD5 of the ciphertext) of the audio settings as this version last wrote them. When the settings differ from it, because the earlier version changed them after a rollback, the next read copies the key from there again (a removal there stays removed, including the earlier Remove with no testers, which deletes the settings: a recorded fingerprint with the settings gone means removed, while no fingerprint means a site that never had them); otherwise reads write nothing. An unreadable old value is not moved, not deleted, and tried again later. (Revision 4, after CODEX 3's review.)

### 3.2 Precedence, the same for all three
1. **Server configuration constant**: `JLIFE_APIBIBLE_KEY`, `JLIFE_BIBLEBRAIN_KEY`, `JLIFE_YOUVERSION_KEY`. It wins, so production's `bible.php` behaves exactly as before.
2. **The key saved on J-Life → Scripture.**
3. **None:** the provider is unconfigured. Text versions show their link, audio buttons are hidden, and no request is made.

- The page names the effective source for each provider. Saving while a constant is set is allowed and shown as "saved, not in use while the server configuration sets a key". That gives hosted sites a gap-free move to WP-Admin: save, remove the constant, test.
- The existing filters stay, for tests only, and are documented as not an operator mechanism.
- API.Bible gets its saved-key fallback through its existing filter. jlife-scripture hooks `jlife_challenges_apibible_key` and returns the saved key only when the constant is empty. The jlife-challenges HTTP client is not changed.

### 3.3 Three independent concerns
- **Credentials:** this store only.
- **Edition selection:** `data/bible-versions.json` and `data/audio-editions.json`, unchanged except for the data correction in §7.
- **Audio eligibility:** the existing Off / Selected testers / All enrolled participants (beta) controls, kept as they are, with no new restriction. They become their own form, separate from the key.

## 4. WP-Admin layout: J-Life → Scripture ("Scripture sources")

```
Scripture sources
 ┌ Provider status ──────────────────────────────────────────────────┐
 │ API.Bible    Key set, from this page (changed Dec 9)  Test OK Dec 9 │
 │ Bible Brain  Key set, from the server configuration   —             │
 │ YouVersion   Not set                                  —             │
 └───────────────────────────────────────────────────────────────────┘
 Server configuration is used first, then a key saved on this page.

 API.Bible    [key: empty password field] [Save] [Test connection] [Remove saved key]
              setup help · existing monthly usage table (calls of 5,000, FUMS)
 Bible Brain  [key] [Save] [Test connection] [Remove saved key]
              setup help · attribution comes from each recording's copyright notice
   Scripture audio access (own form, existing): Off / Selected testers / All enrolled participants (beta) + testers
 YouVersion   [key] [Save] [Test connection] [Remove saved key]
              "Saved for future use. This version of LATOC does not show YouVersion text yet."
```

- **One form and one nonce action per provider** (`jlife_scripture_cred_{provider}`), so a submission can only affect that provider.
- **Who:** status is visible to `manage_options`. Changes need super admin on multisite and `manage_options` on a single site, the existing `jlife_scripture_audio_can_manage()` rule.
- **Key field:** `type=password`, `value=""`, `autocomplete=new-password`. A typed key is never echoed back, even on error. There is no reveal and no partial characters.
- **Connection tests** (the active key, one read-only request, result stored as `ok`/`failed` + time, at most one per provider every 30 s):
  - **API.Bible:** fetch the metadata of the first enabled API.Bible version (`jlife_challenges_apibible_fetch_bible`, already used by `wp jlife-scripture try`). Counts as one call.
  - **Bible Brain:** the existing copyright request.
  - **YouVersion:** `GET https://api.youversion.com/v1/bibles?language_ranges[]=en&page_size=1` with the key in the `X-YVP-App-Key` header. This is the documented authentication check, the same request as the CI `check: auth` (docs/youversion-platform.md). 200 means the key works; 401 means the key is wrong. It adds no YouVersion source behaviour.
- **Strings:** all new strings are in the `jlife-scripture` text domain, Vietnamese included. The whole section is rendered by jlife-scripture through the existing `jlife_challenges_scripture_sections` filter. This keeps the PR out of `jlife-challenges` translation files, which #394 is changing.

## 5. Never exposed
- Not in page HTML or field values, REST or JS payloads, redirects or URLs (POST to `admin-post.php`; the redirect carries a result code only), `error_log`, audit rows (`kept`/`replaced`/`removed` only), installer receipts, Site Health, support exports or the distribution ZIP.
- The installer's `config.json`, pinned wp-config and receipts get **no** provider fields.

## 6. Multisite, installer, backup and restore
- **Multisite:** options are per site (`get_option`), and the ciphertext is bound to home URL, site ID, DB name and prefix, so another site or installation cannot read it. Constants apply to the whole installation. API.Bible pauses and the monthly count follow the key: network-wide for a key from the server configuration (shared by every site, as before), per site for a site's own saved key (filter `jlife_challenges_apibible_scope` in the client, revision 4).
- **Upgrades and reruns:** the installer writes `state/salts.json` once and keeps it on resume, rerun and upgrade, and the database is kept. Saved keys therefore survive with no installer change. Hosted deploys don't touch options or `bible.php`.
- **Backup:** a full installer backup holds the DB and `salts.json` together, so it holds the keys. Treat backups as secrets (already true for DB passwords and invite secrets).
- **Restore:** an in-place snapshot restore that keeps the original salts and database identity (URL, site ID, DB name, prefix) keeps the keys working. The LATOC installer's portable restore makes a fresh target with new salts, even at the same URL, so the keys must be entered again; so must any restore elsewhere. In both cases the page shows "cannot be read" and the admin pastes the keys again. The installer is not changed.
- **Independent installation (#331):** every provider starts unconfigured. Each operator gets their own keys and enters them after installation. The site works fully without them (Kinh Thánh 1925 inline, KJV and others as links, no audio). The guide adds a short "Scripture providers (optional)" section and says a key is not a license for any version.

## 7. Retiring the temporary QA audio loader

The single PR covers each loader job (§1):

| Loader job | Replaced by |
|---|---|
| 1. Bible Brain key | WP-Admin (already in use on QA; migrated automatically) |
| 2. API.Bible key via `bible.php` copy | WP-Admin API.Bible key, **entered by the owner on QA** |
| 3. Vietnamese Old Version enabled | **Data correction** in `audio-editions.json`: `VIEVOVN2DA` `enabled: true`, with `approval_evidence` recording J-Life's Bible Brain authorization and Bumble's selection (Dec 8). No new gate. |
| 4. Only the two selected recordings | Data: NLT her.BIBLE and VIEVOVN2DA on; **NKJV Hosanna set to `enabled: false`**, kept listed with its evidence for later configuration (EVA direction 6). |
| 5. Block requests without a key; Dec 13 expiry | Not needed: without a key the app makes no request. The expiry goes away with the loader. |

Other parts of the PR:
- The NLT and NKJV `approval_evidence` text currently says "tester preview only … still unanswered". It is rewritten to state the authorization accurately. The file's `description` still names `JLIFE_SCRIPTURE_AUDIO_USERS` only and is updated to the WP-Admin modes.
- Attribution is unchanged: each recording's copyright notice from Bible Brain and the name in the file ("Vietnamese Old Version, dramatized (Hosanna)", "New Living Translation, her.BIBLE (women's voices)").
- `tests/qa-audio-settings.php` and its tests are removed from the repo. The synthetic fixture stays only if it still works standalone.
- `tests/qa-audio/README.md` becomes a short retirement runbook.

**Effective sources on QA, verified read-only 2026-12-09** (a WP-CLI check that printed only sources and true/false): Bible Brain key = saved on the page (no constant; the loader in `admin` mode adds no key filter); API.Bible key = the loader's `bible.php` copy, the only source; recordings offered = `ENGNLHN1DA`, `VIEVOVN2DA`; audio access = Selected testers, 1 tester.

**Hosted sequence (each step on the owner's GO; HP does not handle keys)**, detailed in `plugins/jlife-scripture/tests/qa-audio/README.md`:
1. Deploy the PR to QA, moving the loader aside as usual and **putting it back**. Nothing changes for testers.
2. The owner pastes the API.Bible key on the page. It waits as a standby while the loader's constant is in use, and takes over by itself when the loader stops on Dec 13.
3. **Separate GO:** move the loader aside, then check NLT text, both recordings and the unchanged audio access. Rollback = put the loader back.
4. Later, with GO, delete the private `qa-audio/` folder.

**Authorization evidence and its scope.** NLT her.BIBLE: J-Life's Bible Brain access and Bible Brain Support's 2026-12-07 reply (streaming only), selected by the owner 2026-12-08. Vietnamese Old Version: J-Life's Bible Brain access, selected by the owner 2026-12-08. Both carry `approval_scope`: a restricted beta on J-Life's hosted QA site for the people audio access allows, not production audio approval, and not permission to redistribute recordings (streamed only, never stored or shipped). Another installation needs its own Bible Brain access; the open questions on #289 do not stop this beta.

**Timing:** the loader stops by itself on **Dec 13 08:00 UTC**. If the PR is not on QA by then, QA loses NLT text and Vietnamese audio until it is.

## 8. Acceptance criteria
1. Each provider's key can be saved, replaced, tested and removed independently. Acting on one never changes another.
2. Writes need the manager capability, a nonce and POST, otherwise 403. Other admins see status only.
3. Precedence is constant > saved > none for all three, and the page names the effective source. A standby key is not used while a constant is set.
4. The key never appears in HTML, payloads, URLs, logs, audit rows, receipts or the ZIP.
5. A copied DB, another URL or site, or changed salts: the provider is unconfigured, a warning shows, and Remove works.
6. Keys survive an installer rerun, an upgrade, a redeploy and an in-place restore that keeps the original salts and database identity. After a LATOC installer restore (new salts) the page asks for the keys again.
7. No keys means today's behaviour exactly, with no outbound requests.
8. The existing QA Bible Brain key, audio mode and testers keep working after the upgrade. Production `bible.php` is unchanged.
9. On QA without the loader: NLT text, NLT her.BIBLE audio and Vietnamese Old Version audio work under the existing audio modes, with attribution shown.

## 9. Regression tests (PHPUnit; extend `test-audio-admin.php`, add `test-credentials.php`)
- The existing audio-admin tests keep passing, made per provider: managers only, encrypted and never shown (HTML has no 4+ character substring of the key), bad keys refused, copied DB unusable, no secure storage means no saving, constant wins.
- `test_providers_are_independent`, including a ciphertext swapped between provider options not decrypting.
- `test_precedence_and_standby` for all three.
- `test_apibible_saved_key_goes_in_header_only`: capture `pre_http_request`; no key means no request.
- `test_youversion_check_uses_header_and_reads_status`: 200 → ok, 401 → failed, key not in the URL. Storing a key leaves the YouVersion source a stub.
- `test_upgrade_moves_the_bible_brain_key_and_keeps_rollback`, `test_rollback_then_upgrade_again`, `test_rollback_removal_with_no_testers_stays_removed`, `test_site_without_audio_settings_is_left_alone`, `test_bible_brain_copies_never_diverge`, `test_unreadable_old_settings_are_left_alone`.
- `test_apibible_pauses_and_usage_follow_the_key` (multisite): separate pauses and counts for two sites' own keys; one set for a shared key.
- Fresh-install portability (#331): `test_fresh_installation_has_no_keys_and_works_without_them`, `test_nothing_shipped_holds_a_key`, `test_sites_keep_their_own_keys`, `test_copied_database_cannot_use_the_keys` (another address, other host secrets = another installation, another site, tampering), and `bin/test/provider-keys.test.js` (installer, examples, deploy tools and plugins carry no key).
- `test_connection_test_rate_limited`, `test_no_key_in_logs_or_audit` (marker key).
- `test_site_isolation_multisite`.
- `bin/validate-scripture.js` passes with the corrected `audio-editions.json`.

## 10. Coordination
- **#394 / PR 395 (roster, base `latoc-ux`):** it edits `jlife-challenges` screens, rest, gate and `languages/jlife-challenges-vi.l10n.php`. This PR touches none of those. Its only `jlife-challenges` edit is at most a line in `includes/bible-admin.php`, which PR 395 does not touch. Either merge order works.
- **#200 (mail transport):** separate credentials (the private mail file and `WPMS_*` constants), separate plugins (`jlife-auth`, `bin/latoc`). #200 explicitly drops a mail credential UI, and this PR does not cover mail. No shared files. The precedence wording here (server config first, then the page) is compatible with #200's "absent selector = today's behaviour".
- **#331 / PR 362 (packaging, base `main`):** no change to the builder or installer. The operator-guide paragraph is added in #331 PR 2 once `latoc-ux` reaches `main`.

## 11. Minimum implementation scope (one PR on `latoc-ux`)
1. `jlife-scripture/includes/credentials.php`: the existing seal and store, moved and parameterized by provider, plus metadata.
2. `audio-admin.php`: split into the provider section (three forms + status table) and the existing audio access form, plus the lazy Bible Brain migration.
3. The API.Bible fallback through the existing filter; three connection tests.
4. `data/audio-editions.json` corrections (§7) and the validator kept green.
5. Remove the QA loader and its tests; retirement runbook.
6. `jlife-scripture` strings with Vietnamese translations; plugin README "Provider keys" section (precedence, backup and restore, "a key is not a license").
7. Tests as in §9.

**Not in scope:** YouVersion text or any new provider behaviour, mail credentials, installer changes, edition approval workflows, production changes.

Suggested worker: Sonnet, high effort, with an access-control review by Opus before merge. Expected size: about 600–900 lines including tests.

## 12. Decisions (resolved)
1. **NKJV Hosanna:** off, kept for later configuration (EVA, 2026-12-09).
2. **Dec 13:** aim for QA readiness before the loader stops, without skipping testing or review (EVA, 2026-12-09). Once the owner has saved the API.Bible key (step 2), the Dec 13 stop no longer changes anything.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
