# Retiring the temporary QA audio loader (#402)

From #402 on, latoc-qa needs no hand-copied plugin for Scripture audio or NLT text. Its keys live on **J-Life → Scripture → Scripture provider keys**, and the two recordings selected for the QA evaluation (NLT her.BIBLE `ENGNLHN1DA`, Vietnamese Old Version `VIEVOVN2DA`) are switched on in `data/audio-editions.json`. The loader (`qa-audio-settings.php`) and the synthetic fixture (`qa-audio-fixture.php`, with its MP3s and timings) were removed from this repository in that PR and remain in git history.

**Each hosted step needs the owner's GO. HP never reads, copies or types a key: the owner enters keys on the page. QA stays at `CLOSE` except while testing.**

## State before #402 (read-only check, 2026-12-09)

| What | Effective source |
|---|---|
| Bible Brain key | Saved on J-Life → Scripture (no server constant; loader in `"live": "admin"` mode adds no key) |
| API.Bible key | The loader's copy of `bible.php` in the private `qa-audio/` folder (no other source on this installer-built site) |
| Recordings offered | `ENGNLHN1DA`, `VIEVOVN2DA` (the loader filters the list) |
| Audio access | Selected testers only, 1 tester |

Run the same check again before step 1: it prints sources and true/false only, never a key.

## 1. Deploy #402 to QA (owner GO)

1. As for every QA deploy: move `wp-content/mu-plugins/qa-audio-settings.php` and any web-root `error_log` aside into the private folder, deploy, then **put the loader back**. With the loader back, everything works as before; the loader now only supplies the API.Bible key.
2. Check on J-Life → Scripture:
   - Bible Brain: "Set, from this page". Its key moved to its own option on first use; audio access unchanged (Selected testers only, the same tester).
   - API.Bible: "Set, from the server configuration" (the loader defines the constant from its `bible.php` copy).
   - YouVersion: "Not set".

## 2. Owner enters the API.Bible key (owner)

On J-Life → Scripture → API.Bible, the owner pastes the key and saves. While the loader runs, the page shows "Set, from the server configuration (a key saved on this page is not in use)". Test Bible Brain and API.Bible. From this point the loader's December 13 stop no longer matters: when it stops, the saved key takes over.

## 3. Retire the loader (separate owner GO, after step 2 is verified)

1. Move `qa-audio-settings.php` from `mu-plugins` into the private `qa-audio/` folder (do not delete it yet).
2. **The network administrator**, on J-Life → Scripture, after the loader is moved aside **and at least 30 seconds after the last API.Bible test** (the test in section 2 used the loader's key and started the cooldown):
   - API.Bible shows "Set, from this page".
   - Click **Test connection** on API.Bible and get a fresh "Connection test: success". Only this proves the saved key works: an earlier success in the Last test column, or NLT text already cached on Today, can survive the switch.
   - If the test fails, put the loader back (step 4) before anything else.
3. Then, as the tester and as another participant:
   - NLT text shows on Today.
   - NLT her.BIBLE plays for an NLT reader, the Vietnamese Old Version for a Kinh Thánh 1925 reader, each with its credit line and copyright notice.
   - NKJV readers get no audio button.
   - Audio access is still Selected testers only; another participant sees no buttons.
4. **Rollback:** put the loader back in `mu-plugins`. Code rollback: redeploy the earlier commit. The Bible Brain key's copy inside the audio settings keeps audio working; API.Bible needs the loader back.
5. After a quiet period, with the owner's GO, delete the private `qa-audio/` folder (`audio.json`, the `bible.php` copy, the moved loader and any `evidence.jsonl`).
