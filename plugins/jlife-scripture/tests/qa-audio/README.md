# Hosted QA audio evaluation (#391): HP's steps

Temporary, for `https://latoc-qa.vayhub.org` only. First the safeguards are checked with synthetic audio; then, on the owner's separate GO, real Bible Brain streaming. Nothing in `tests/` is in a deployment package, and no key belongs in this repository. **Each part needs the owner's GO. QA stays at `CLOSE` except during the call.**

Both plugins stop by themselves on December 13 at 08:00 UTC, or earlier at `until`.

## 1. Install the check (after the QA deployment, 1925 import and reader setting)

1. Make the folder `qa-audio` (0700) beside the file `JLIFE_INSTALL_MAIL` names. Confirm its real path is outside the web root, `JLIFE_INSTALL_STATE`, the photo folder and the installer's backups folder. Find out whether the host's own backups copy it. (The plugins refuse the web root, state and photo folders themselves.)
2. Copy `en-JHN-1.mp3`, `vi-JHN-1.mp3` and `timings.json` to `wp-content/uploads/qa-audio/`.
3. Copy `qa-audio-fixture.php`, **then** `qa-audio-settings.php`, to `wp-content/mu-plugins/`. Check every SHA-256 against the PR report.
4. Create `audio.json` (0600) in the private folder:

```json
{
  "until": "2026-12-10T08:00:00Z",
  "tester": 0,
  "key": "MARKER-made-up-text",
  "live": false,
  "token": "64 random characters, 0-9 and a-f",
  "login": "QA operator name:password",
  "mode": "normal"
}
```

`tester` is the one account's user ID, a number without quotes. The marker may use letters, digits and hyphens.

## 2. Check the safeguards

Signed in as the tester, open Day 11 (John 1:29-51), the only day with synthetic audio. Change `mode` between checks.

| `mode` | Do | Pass |
|---|---|---|
| `normal` | tap a speaker button | plays; `evidence.jsonl` shows `curl` with `ssl_verify_result` 0, `proxy` false, one database `id` and `host` per `request` |
| `error` | tap | "Audio is not available right now." |
| `hang` | tap. One at a time; wait 15 s before the next check | ends at about 5 s |
| `slow` | the long request below | ends at about 12 s |
| `slow` | three lookups at once | the third gets 503 at once; other pages still answer |
| `die` | tap, then `normal` and tap | the second tap plays |

- **Workers:** two slow lookups hold about four PHP workers. Pick a quiet time, watch production's public page, and stop if it slows.
- **Marker search:** in QA's access log, only on lines with `jls_fixture`; 0 in PHP, WordPress and other logs. Search for the token and login too: 0 everywhere.
- **Another account:** no speaker buttons.
- **Long request** for the 12-second check, sent as `payload` to `POST /wp-json/jlife/v1/scripture-audio` with the tester's cookie and nonce:

      wp eval 'echo jlife_scripture_audio_payload( USER_ID, "nlt", array( "John 18:2-3", "Matthew 26:48-56", "Luke 22:48", "Mark 14:46", "John 19:1-3" ) );'

`die` ends the lookup with PHP's `exit`, not a killed process.

## 3. Remove the synthetic parts

1. Delete `audio.json` (marker, token, operator login) and `evidence.jsonl` once its results are noted.
2. Delete `wp-content/uploads/qa-audio/`.
3. Delete `qa-audio-fixture.php`. Leave `qa-audio-settings.php`: it keeps Bible Brain blocked.

## 4. Turn on real streaming (owner's separate GO)

1. HP: copy production's API.Bible key file to `bible.php` (0600) in the private folder, without displaying it.
2. HP: create `audio.json` (0600):

```json
{
  "until": "2026-12-10T08:00:00Z",
  "tester": 0,
  "key": "",
  "live": false
}
```

3. **Bumble, in Bluehost File Manager:** open `audio.json`, paste the Bible Brain key between the quotes after `"key"`, change `"live"` to `true`, and save. Never send the key through chat, email, GitHub or a command line.
4. HP: confirm that the file is still 0600.

The fixture must be gone: while its file is installed, `live` does nothing. Real mode offers `ENGNLHN1DA` (NLT, her.BIBLE) and, by the owner's decision of December 8, `VIEVOVN2DA` (Vietnamese Old Version, dramatized) for Kinh Thánh 1925. No application code changes.

### Or: enter the key in WP-Admin

Only once the Bible Brain settings are deployed to QA. This needs the same owner's GO and replaces steps 2 to 4 above; those steps stay the fallback. Use this version of `qa-audio-settings.php`.

1. HP: create `audio.json` (0600) with `"live": "admin"`, `"key": ""`, `"tester": 0` and `until`.
2. **Bumble, signed in as a super admin:** open J-Life → Scripture, enter the key, choose "Selected testers only" and the tester, or "All enrolled participants (beta)", and save. Then press Test connection. In this mode the page decides who may listen; with the key in `audio.json` instead, only that file's tester may, whatever the page says.

To turn it off, follow part 6 in order.

## 5. Check real playback, QA still closed

Use the tester account with nothing saved under My Bible. Do this in English, then with Language set to Tiếng Việt.

- [ ] The text shows, each passage has a button, and nothing says "Synthetic" or "minh họa".
- [ ] Tap the first passage: it starts at the right verse, continues through the day and stops by itself. Try pause, resume and starting from another passage.
- [ ] The recording's name shows above the first passage, and "Copyright and terms" opens the provider's copyright notice and the terms link.
- [ ] Vietnamese: a Vietnamese speaker follows the text while listening.
- [ ] Note the lookup time for the demonstration day and for the long request. If lookups fail at 12 s, that day is too slow: choose a shorter one.
- [ ] In the browser's network list, audio comes from the provider's address and nothing contains the key.
- [ ] Search every log you can read for the key, without printing it (from `audio.json`, or with `jlife_scripture_audio_key()` in a private WP-CLI script): 0 matches. **Any match: go to part 6 and replace the key.**

Then open QA for the call only, with the mail restriction and sign-in steps in the operational plan.

## 6. Turn off and clean up

**Emergency: do steps 1 and 2 at once.** Step 2 stops new Bible Brain lookups, NLT text and the fixture's address, because `qa-audio-settings.php` then blocks Bible Brain. **Keep that file until step 4 passes:** without it, settings saved in WP-Admin or in the server configuration could turn audio back on. Do every step, however audio was turned on.

1. Switch QA to `CLOSE`.
2. Delete `audio.json`.
3. Clear saved settings on every site. "Could not delete" is fine where none exist:

   ```sh
   for u in $(wp site list --field=url); do wp --url="$u" option delete jlife_scripture_audio_settings; done
   ```

4. Check who may still use audio. Each site must print one line ending in `off, testers: 0` or `no plugin`:

   ```sh
   for u in $(wp site list --field=url); do wp --url="$u" eval 'echo get_option( "home" ), " ", function_exists( "jlife_scripture_audio_users" ) ? jlife_scripture_audio_mode() . ", testers: " . count( jlife_scripture_audio_users() ) : "no plugin", "\n";'; done
   ```

   **Any other number, an error or a missing line: stop and keep the loader.** Something else, such as `JLIFE_SCRIPTURE_AUDIO_USERS` in the server configuration, still allows audio. Remove it, then check again.
5. Delete `qa-audio-settings.php` **and `bible.php` together**. If `qa-audio-fixture.php` is still there, delete it too.
6. Run the check in step 4 again. If it does not pass, put `qa-audio-settings.php` back and find the cause.
7. Delete the private `qa-audio` folder and `wp-content/uploads/qa-audio/`. Check File Manager's Trash for copies.
8. End the tester account's sessions.
9. Run `installer.php verify`; it must pass. It checks managed code only, so check step 7 separately.

While either plugin is installed, `verify` refuses ("Unexpected/modified installed code") and so does a QA deployment ("Installed code differs from the verified receipt; nothing changed.").

## The synthetic audio

A computer voice saying only verse references, made by `build.sh` with eSpeak NG 1.52.0 and LAME 3.100 (Debian 13). No Scripture is read.
