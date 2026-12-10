# jlife-scripture

The day's Scripture **on the page** (#139, part 1): a Bible version allowlist, the public-domain **Kinh Thánh 1925** text, a reference parser, a shared server-side passage cache for licensed sources, and a reader with an "Open in Bible Gateway" fallback. **Off by default** (see Settings).

## Why a separate plugin

- Bible text and its licenses are a different concern from participant data: this plugin stores no personal data and needs no privacy gate (it reads the participant's language and, since #140, their own two-key Bible choice; see `docs/challenges-engine-design.md` §4d and §4f).
- Both `jlife-challenges` (Today, `/soap?day=dNNN`) and `jlife-studies` (public `/reading/` pages, #106) use the same reader; neither owns the other.
- It ships its own data (registry and the 1925 text), so a deploy needs no network and the tests read the real files.

## Owns

- **Version registry** `data/bible-versions.json`: the single source of truth for which versions J-Life offers (key, language, name, short code, `source` `local|youversion|apibible|link`, source ID, `display` `native|link`, copyright text and link, cache rule `max_age_seconds` / `max_consecutive_verses`, `license_evidence`, `enabled`, `default_for`) plus each language's **fallback** Bible Gateway link version and `embed` flag. The reading-plan builder takes `links_config` from it (it replaced `content/reading-plans/bible-links.json`). Only **enabled + native + license evidence + a registered source** renders text (`jlife_scripture_can_render()`); `bin/validate-scripture.js` checks the rules in CI.
- **Kinh Thánh 1925** `data/vie1934/`: eBible.org `vie1934` USFM converted by `bin/build-scripture-vie1934.js` (one TSV per USFM book + `manifest.json` with source URL, edition, source zip SHA-256, per-file SHA-256s). Imported into `{base_prefix}jlife_scripture_verses` by `wp jlife scripture import`.
- **Reference parser** (`includes/references.php`): the PHP twin of `bin/content-lib/scripture.js`; partial verses, ranges, chapter-crossing ranges, comma continuations, multi-passage days; English names, abbreviations and the Vietnamese names → USFM codes.
- **Sources** behind `Jlife_Scripture_Source`: `local` (the table), `youversion` (stub: no network, always unavailable until the owner gates clear) and `apibible` (#141: NLT, NKJV, CSB through the client in `jlife-challenges`, guarded by `function_exists`; `Jlife_Scripture_Display_Tracking` reports every display to FUMS, `Jlife_Scripture_Source_Attribution` prints the API's own notice and the required links). Register another source in `includes/sources.php`. NLT, NKJV and CSB are **enabled** (#141) with their recorded bibleIds, the owner's license evidence and each rights holder's site as the copyright link; NLT is the English default (owner decision), NKJV and CSB appear when a participant chooses them (`docs/bible-provider-entitlements.md`).
- **Passage cache** (`includes/cache.php`, `{base_prefix}jlife_scripture_cache`): one shared row per source + version + passage, a lock against concurrent first fetches, the version's cache rule on every read (a source's per-response rule can only shorten it), a verse-limit check before and after a fetch, generic errors, logs with identifiers only. Local text bypasses it. A daily cron and `wp jlife scripture cache-purge` delete expired rows.
- **Reader** (`includes/render.php`, `assets/scripture.css`).

## Using the reader

```php
// Returns null while the flag is off: keep the current reader.
$native = function_exists( 'jlife_scripture_maybe_render_day' )
	? jlife_scripture_maybe_render_day( $day, $user_id ) // $day = reading-plan day array; $user_id 0 = visitor.
	: null;
```

Which Bible a participant reads comes from `jlife_scripture_versions_for_user( $user_id )` → `[ first, second|null ]` (registry entries; #140). Order: the participant's **own choice** (when the registry still lists it as `enabled`), then the registry's `default_for` Bible for **My language**, then the site default. My language is the account's `locale` user meta (`vi*` → Vietnamese, else English) unless the `jlife_scripture_user_language` filter answers otherwise (`jlife-challenges` answers with the reminder-email language chosen on My Marathon); a visitor gets the page's locale and the language's default. A version that cannot show text (disabled, or its source cannot answer, such as API.Bible being unreachable) shows the language's fallback link (English → ERV link; Vietnamese → Kinh Thánh 1925 text). A second Bible, when chosen, renders under the first for every passage; the chosen version's own language decides its labels and `lang`. `render_day( …, array( 'language' => 'vi' ) )` (the public `/reading/` pages) shows that language's default and ignores any stored choice.

### A participant's Bible choice (#140)

| Item | Where |
|---|---|
| Storage | Two user-meta values on the person's own account: `jlife_bible_version` (a registry key; absent = follow My language) and `jlife_bible_version_2` (optional second Bible). Registry keys only. Matrix: `docs/challenges-engine-design.md` §4d |
| Save | `jlife_scripture_set_user_choice( $user_id, array( 'primary' => …, 'secondary' => … ) )` → `true` or `jlife_bible_unknown` (a key the registry does not list as `enabled`). A slot left out keeps its value; `''`/`null` clears. A second Bible equal to the first is dropped |
| Read | `jlife_scripture_versions_for_user()`, `jlife_scripture_user_choice()`; callers pass the viewer's own ID only |
| Picker data | `jlife_scripture_selectable_versions()` → language => key => entry, enabled versions only, registry order; `jlife_scripture_can_render()` tells which open Bible Gateway instead of showing text |
| UI | My Marathon (`jlife-challenges`, `includes/bible-choice.php`) |

Wired in: **Today and `/soap`** (`jlife_challenges_render_reader()` in `jlife-challenges` calls `jlife_scripture_maybe_render_day( $day, get_current_user_id() )` when the option below is on; the framed Bible Gateway reader is the flag-off path, and the standalone page prints this plugin's stylesheet), and the **public `/reading/` day pages** (`jlife_challenges_render_reader()` in `jlife-challenges`, for a public view, calls `jlife_scripture_maybe_render_day( $day, 0, array( 'language' => <page language> ) )`: user 0 and a forced language, so it never reads a stored choice and the output is the same for every visitor; the link blocks are the flag-off path). The option is per site: turn it on on each site that serves these pages.

## Listening (#289, tester preview)

A speaker button beside each passage of the signed-in reader plays the day from that passage to the end, then stops. Each button belongs to its passage: tap to play, pause or resume it, or to switch to it while another is being read. **Off by default.** It follows the reader's first Bible, never another edition, and shows no button when that Bible has no enabled recording or any passage of the day cannot be played. Not on the public `/reading/` pages. Listening writes nothing: no entries, points or analytics.

Turn it on at **J-Life → Scripture** (super admins on multisite, administrators on a single site): save a Bible Brain key under **Scripture provider keys**, then choose who may listen under **Scripture audio access** and save. **Off** (the default), **Selected testers only** (chosen from the active participants), or **All enrolled participants (beta)**: on a campaign's reading, everyone signed in with an active enrollment in that campaign while it is not a draft or closed, including people who join later, plus the listed testers (on any reading). The audio request carries a payload signed for its site and campaign; the endpoint refuses it on another site and checks the enrollment and campaign again when it arrives. The tester list is kept whichever is chosen. The reader and the endpoint use the same check (`jlife_scripture_audio_allowed()`); enrollment comes from `jlife-challenges` (filter `jlife_scripture_audio_eligible`, nobody without it). Settings saved before the modes existed keep their meaning: on is testers, off is off. Removing the Bible Brain key also turns audio access off (the testers stay listed), so nobody sees buttons that cannot play.

- **Storage:** one option (`jlife_scripture_audio_settings`, not autoloaded) holds the switch and the testers, encrypted, and a copy of the Bible Brain key kept in step for a rollback to the version before #402. The key itself is stored as described under Provider keys. The encryption key is derived from the host's `SECURE_AUTH_KEY` and `SECURE_AUTH_SALT` constants, not from `JLIFE_INVITE_KEY`: LATOC installer sites (hosted QA) have no invitation key, and rotating it must not stop audio. Without proper salts in the configuration, or without sodium, nothing can be saved.
- **Bound to one installation:** site address, site ID, database name and table prefix. A database copied elsewhere, a LATOC installer restore (it makes new salts), a changed address or a salt rotation leaves the saved value unreadable: audio is off and the page asks for the key again. There is no re-encryption command. Rotating `JLIFE_INVITE_KEY` has no effect.
- **What encryption does not cover:** someone who has both the database and the host's configuration can decrypt the key. LATOC installer backups hold both. Removing the key here does not cancel it at Bible Brain or erase older backups.

The host's private config (never the repository) can set either part instead. The tester list wins when defined, even when empty; the key wins when it holds a usable key:

```php
define( 'JLIFE_SCRIPTURE_AUDIO_USERS', array( 12, 34 ) ); // WordPress user IDs of the testers; means testers only, never the beta.
define( 'JLIFE_BIBLEBRAIN_KEY', '…' );                    // This site's own Bible Brain key.
```

- **Recordings** live in `data/audio-editions.json` with their Bible key, fileset, recording names, book coverage, enabled state and approval evidence. The two enabled recordings are NLT her.BIBLE (`ENGNLHN1DA`) and the Vietnamese Old Version (`VIEVOVN2DA`, UBS 1998), dramatized and recorded by Hosanna in 2007. The Vietnamese recording plays alongside Kinh Thánh 1925 text (`kt1925`), a pairing validated by a native Vietnamese participant on LATOC. NKJV Hosanna stays off. The approval scope covers hosted QA and the proposed LATOC production beta. Each installation needs its own Bible Brain access. The release retains streaming with copyright and terms. Bible Brain Support confirmed selected verse-range playback, optional caching of verse timing metadata and no usage reporting on 2026-12-09 (ticket #102844). The provider limit is 1,500 requests per five minutes and signed audio URLs refresh every 24 hours. This release does not add a timing cache. [Provider and participant evidence](https://github.com/i12know/jlife-platform/issues/289#issuecomment-7588087089).
- **Credits:** one line above the day's passages names the recording; "Copyright and terms" opens the full name, the provider's whole notice and the terms link. Opening it before listening asks Bible Brain for the notice, in the same lookup a tap would make. Bible Brain's license (section 4) asks for copyright information that is "readily accessible" and gives a button that opens it as its example.
- **Button states:** a turning ring from the tap until there is sound, pause, play (paused) and speaker. Until there is sound, more taps on that button are ignored for 5 seconds; then a tap cancels. A reading that stands still for 15 seconds gets fresh links once, then shows the failure and keeps the place.
- **Endpoint** `POST jlife/v1/scripture-audio`: signed in, REST nonce, eligible under the current audio mode, and a valid signed payload for that person, site, campaign and day. It answers `{ segments: [{ passage, url, start, end }], copyright }` with `Cache-Control: no-store`, and `Server-Timing: lookup;dur=<ms>` to tell provider time from network time.
- **Limits:** one lookup's provider calls get 12 seconds together and 5 each; at most 2 lookups run at once on the site (a database lock, nothing stored) and a third is refused at once with 503. That cap holds only while each request keeps one healthy session on one database server; the time limits hold regardless. The page shares one lookup between taps, and asks once more 2 seconds after a 503. Any failure shows "Audio is not available right now." and leaves the reading as it was.
- **The key is in the provider's request URL.** Our code never returns or logs that URL, and refuses a provider link or notice that carries the key. WordPress HTTP hooks, PHP tracing and an outbound proxy can still see it: check them on each host before setting a real key.
- **Provider** (`Jlife_Scripture_Audio_Source`, filter `jlife_scripture_audio_source`): the browser streams from Bible Brain's signed links. Nothing is proxied, downloaded, cached or stored. Half-verses play the whole verse.
- **Local checks without a key:** `tests/class-jlife-scripture-tone-audio-source.php` generates tones with made-up verse timings; return it from the source filter in a local mu-plugin.
- Whether each deployment registers its own key is part of the pending multi-deployment decisions (#168, ADR 0001).

## Provider keys (#402)

**J-Life → Scripture → Scripture provider keys** has one form each for **API.Bible** (text of NLT, NKJV, CSB), **Bible Brain** (audio) and **YouVersion** (app key only: this version shows no YouVersion text). Each key is saved, replaced, tested and removed on its own; super admins on multisite, administrators on a single site; POST with a nonce per provider. Every provider is optional: with none, Kinh Thánh 1925 shows inline, the others open as links and there is no audio.

- **Which key is used:** a usable key in the server configuration first (`JLIFE_APIBIBLE_KEY`, `JLIFE_BIBLEBRAIN_KEY`, `JLIFE_YOUVERSION_KEY` in a private include such as `bible.php`), then the key saved on the page, then none. A placeholder or empty constant does not count. The page names the source (server configuration, this page, or code on this server). A key saved while the server configuration sets one waits, marked as not in use: save it, remove the constant, test.
- **Storage:** one option per provider (`jlife_scripture_cred_<provider>`, not autoloaded), encrypted as the audio settings are (XChaCha20-Poly1305 with a key derived from `SECURE_AUTH_KEY` and `SECURE_AUTH_SALT`, which are not in the database). The value is bound to its provider, the site address, site ID, database name and table prefix. `jlife_scripture_cred_meta` holds only when each key changed, who changed it and the last test result.
- **What this protects:** a database dump, a database-only backup or a staging copy of the database holds no usable key, and a key cannot be used on another site, installation or provider. **What it does not:** code running as WordPress, or anyone with both the database and the configuration, can read the keys. A full LATOC installer backup holds both, so treat backups as secret.
- **Restore, upgrade, copy:** installer reruns and upgrades keep the salts and the database, so keys keep working. A snapshot restored in place, with the original salts (`SECURE_AUTH_KEY`, `SECURE_AUTH_SALT`), address, database name and table prefix, keeps them too. **A LATOC installer restore makes a fresh installation with new salts, even at the same address, so the keys must be entered again.** So must a copy to another address or database, or a salt change: the page says the saved key cannot be read, and the operator pastes it again from the provider's dashboard. There is no other recovery and none is needed.
- **Tests:** one read-only request with the key in use, at most once every 30 seconds per provider. API.Bible: one Bible's details (one counted call). Bible Brain: one recording's copyright notice. YouVersion: `GET /v1/bibles?language_ranges[]=en&page_size=1` with `X-YVP-App-Key`. Saving or removing the API.Bible key forgets any pause an earlier key caused.
- **Never shown:** no key or part of one in the page, a field value, a URL we build, a log line, an audit row (`scripture_credential`: provider and saved, replaced or removed) or a browser response. Removing a key here does not cancel it with the provider.
- **A key is not a license.** Versions come from `data/bible-versions.json`, recordings from `data/audio-editions.json`, and who may listen from Scripture audio access. Each operator gets their own keys and permissions; nothing in the plugins, the installer or a package carries one (`bin/test/provider-keys.test.js`).
- **API.Bible pauses and monthly count** (the client in `jlife-challenges`, filter `jlife_challenges_apibible_scope`): a key in the server configuration is shared by every site, so its pauses after a refusal and its monthly count are network-wide, as before. A site using its own saved key has its own, so one site's refusal, usage or new key never stops or clears another site's. Switching a site from the server key to its own saved key starts that site's count for the month at zero; the provider's dashboard stays the authority on usage.
- **Upgrade from before #402:** the Bible Brain key saved inside the audio settings is copied to its own option on the first read; audio access is unchanged. The copy in the audio settings stays in step (replace and remove too) so the earlier version still works after a rollback. Each write goes to that copy first: if either write fails, nothing changes and the page says nothing was saved. This version records a fingerprint of the audio settings whenever it writes them; if the earlier version changed them after a rollback (replaced or removed the key), the next read after the upgrade takes the key from there again, so a key removed in the earlier version stays removed. The temporary QA audio loader and synthetic fixture are retired (`tests/qa-audio/README.md`).

## Settings

- `jlife_scripture_copyright_page_id` (per-site option, default empty): the ID of the site's own copyright page for API.Bible text (terms §7.1/7.2), a page with `[jlife_bible_copyrights]`. Each API.Bible passage links to `<that page in the reader's language>#<version key>`: with Polylang the translation of the page in the reader's language (`pll_get_post`), else the page itself; only published pages. `wp option update jlife_scripture_copyright_page_id <ID>`. The older `jlife_scripture_copyright_page_url` (a URL) is still read as a fallback for one release. No link is shown while neither is set.
- `jlife_scripture_native_reader` (per-site option, `'0'` default / `'1'`): turns the reader on for the screens that call `jlife_scripture_maybe_render_day()` (Today and `/soap`). Turn it on per site with `wp option update jlife_scripture_native_reader 1`; back to `0` restores the framed reader at once. It is never switched on by code or by a deploy.
- Defaults and fallbacks: edit `data/bible-versions.json` (`default_for`, `languages.<lang>.fallback`), then `npm run plans:build`. No code change.

## WP-CLI

| Command | What it does |
|---|---|
| `wp jlife scripture import [vie1934] [--force]` | Verify the dataset's checksums and import it; records source URL, edition and checksums; no-op when unchanged |
| `wp jlife scripture status` | Flag, each language's version, dataset provenance (no text) |
| `wp jlife scripture cache-purge [--all]` | Delete expired cached passages |
| `wp jlife scripture try <version> "<reference>" [--metadata]` | Fetch one passage of a version (even a disabled one) and print its text, copyright notice, cache status and HTTP status; never the key; one API call when not cached (`--metadata` adds one) |

## Tests

PHPUnit (`tests/`): registry allowlist and defaults, the parser against every reference in both plans, the 1925 text and its provenance, the cache with a fake source (one fetch per passage, max age, lock, verse limit, failures, display tracking), the reader, logs and errors without Bible text or keys, Vietnamese drafts, and listening (off by default, the tester list, signed payloads, verse slices, the key never shown, nothing written).
