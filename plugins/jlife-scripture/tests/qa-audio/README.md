# Synthetic audio for the hosted QA demonstration (#391)

Temporary, for latoc-qa.vayhub.org only. Nothing in `tests/` is in a deployment package. HP installs and removes it by hand, each stage with the owner's GO. **Nothing here contacts Bible Brain**, and no key belongs in this repository.

**The day:** Day 11, John 1:29-34, 1:35-42 and 1:43-51 (December 9 in the practice period). Only John 1 has audio. Other days show the buttons, but a tap says "Audio is not available right now."

**The audio:** a computer voice says "Test audio. John 1, verse 29." or "Âm thanh thử nghiệm. Giăng 1, câu 29." No Scripture is read. Made by `build.sh` with eSpeak NG 1.52.0 and LAME 3.100 (Debian 13).

## Private files on the host

In a new folder `qa-audio` (0700) beside QA's private mail policy file (`JLIFE_INSTALL_MAIL`). Each file is 0600; any wider and it is ignored.

- `bible.php`: a copy of production's private API.Bible key file. Stays after the evaluation.
- `audio.json`: temporary.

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

`tester` is the one account's user ID, as a number. `mode` is `normal`, `error`, `slow`, `hang` or `die`. A change takes effect on the next request. Both plugins also stop by themselves on December 13 at 08:00 UTC.

## Install, after the QA deployment

1. Copy `en-JHN-1.mp3`, `vi-JHN-1.mp3` and `timings.json` to `wp-content/uploads/qa-audio/`. Check their SHA-256.
2. Copy `qa-audio-fixture.php` to `wp-content/mu-plugins/`, **then** `qa-audio-settings.php`. Check their SHA-256.
3. Create the private files.
4. Set `mode` to `normal` before the demonstration.

For the 12-second check, use `slow` and a signed request for a long day:

    wp eval 'echo jlife_scripture_audio_payload( USER_ID, "nlt", array( "John 18:2-3", "Matthew 26:48-56", "Luke 22:48", "Mark 14:46", "John 19:1-3" ) );'

Evidence is in `evidence.jsonl` in the private folder. `die` ends the lookup with PHP's `exit`, not a killed process.

## Installer behavior

| State | `installer.php verify` | Deploy LATOC QA |
|---|---|---|
| Either plugin present | refuses: "Unexpected/modified installed code" | refuses: "Installed code differs from the verified receipt; nothing changed." |
| Both removed | passes | works |

The private folder and `uploads` are outside the code check, so `verify` does not prove that they were cleaned up.

## Remove

1. QA at `CLOSE`.
2. Delete `qa-audio-settings.php`: audio and NLT text are off.
3. Delete `audio.json` and `evidence.jsonl`, then `wp-content/uploads/qa-audio/`.
4. Delete `qa-audio-fixture.php` last.
5. Run `installer.php verify`; it must pass.

Emergency stop: QA at `CLOSE`, then delete `qa-audio-settings.php`.

**Real streaming is a separate stage:** written permission and the owner's separate GO. It needs the fixture gone **and** `"live": true`. While the fixture file is installed, `live` turns audio off.
