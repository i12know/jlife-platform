# Invitation key (`JLIFE_INVITE_KEY`) runbook

Operator runbook for the key that encrypts group invite codes so a group's
starter and other active members can share the same code again (#330 PR 2,
members since #372; design:
[challenges-engine-design.md](challenges-engine-design.md) §4c "Recoverable
invitations"). Owner decision 2026-12-04 (Option A on #330).

**Never** put a real key in this repository, an issue or PR comment, a chat, a
log, a screenshot or QA evidence. Generating and installing keys on staging and
production is an owner step under the normal release gates; nothing in this
document authorizes it by itself. Checking the key in the production deploy
scripts is tracked in #341.

## What the key does, and what happens without it

- Each installation has its own key: 32 random bytes, base64, set as a
  constant in `wp-config.php`. It is **not** derived from the WordPress salts,
  and it is never stored in the database.
- With a ready key, every new invite code also gets an encrypted copy in
  `groups.invite_secret`. Codes are still checked by their hash only, so the
  key never decides whether a code works.
- Without a usable key (missing, malformed, wrong length, or a server without
  the cipher) the plugin keeps the earlier behaviour: a code is shown once.
  This is reported, not silent: administrators see a red notice in wp-admin,
  and `wp jlife invite-key status` exits with an error.

## Installations made with the portable installer

The installer (`bin/latoc/installer.php`, #341) does the Provision steps itself:

- A fresh install makes a random key in `<state>/invite-key.json` (mode 600,
  outside the web root). An installation made before this existed gets one from
  its next guarded `upgrade`. Don't edit the installer-owned `wp-config.php`;
  its bytes are pinned and stay the same.
- A rerun, resume or upgrade keeps the key. If the file is missing or damaged,
  `verify` and `upgrade` refuse and say so; the installer never makes a
  replacement by itself. A key an operator had put in `<state>/salts.json` moves
  to its own file with the same value on upgrade.
- `install`, `upgrade` and `verify` show only `ready` and the key id, and the
  receipt (`<state>/installation.json`) records the same two values.
- **The matched backup contains this key** (inside `state.tar.gz`, next to the
  salts and the private configuration). Treat the whole backup as a secret, and
  keep a separate copy of the key as in step 3 below.
- `restore` builds an independent installation with new salts **and its own new
  key**, so it does not preserve existing invitations: old codes stop working
  and groups need new ones.
- `recover` puts the **same** installation (same ID and address) on new empty
  storage after a loss, with the backup's own salts and key: the key id stays
  the same and invitations keep working. Never use it while the old copy runs,
  or after a break-in.
- To rotate: save the old key's text to a private file, replace the `key` value
  in `<state>/invite-key.json` with a newly generated one (mode 600, same owner),
  run `reencrypt` as under Rotation, then `verify`. It prints a notice that the
  key id changed; that is expected once.

The rest of this page applies to installations set up by hand.

## Provision (once per installation)

1. On the server, generate the key without echoing it into shell history or a
   shared log, for example:

   ```sh
   php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;' > ~/.latoc/invite-key.tmp
   chmod 600 ~/.latoc/invite-key.tmp
   ```

2. Add it to `wp-config.php` above "That's all, stop editing!" (or to the
   private settings include the deploy installs), keeping the file's
   permissions as they are:

   ```php
   define( 'JLIFE_INVITE_KEY', '<the 44-character base64 value>' );
   ```

3. Store a copy in the **separate** secret store used for #162 (off-site
   backups and restore drill): not next to the database dumps in
   `~/.latoc/backups/`, and not in the same archive. Then delete the `.tmp`
   file.
4. Check readiness: `wp jlife invite-key status`. It prints `status: ready`, a
   short **key id** (8 hex characters, safe to record; it identifies the key
   without revealing it) and counts of active groups with and without a
   shareable code. Record the key id with the backup record.
5. If the official rollover already ran before the key was set, back-fill those
   groups from the 0600 codes file, then delete the file as the rollover
   runbook says:

   ```sh
   wp jlife group backfill-invites --codes=/path/to/plan.csv.codes.csv --dry-run
   wp jlife group backfill-invites --codes=/path/to/plan.csv.codes.csv
   ```

   A code is stored only when it matches the group's current hash; nothing
   rotates and only counts are printed and audited (`invite_backfill`).

The portable installer provisions and validates this key (above). For an
installation set up by hand or by another deploy workflow, the readiness check
above is the gate (#341).

## Backup and restore

- A database backup holds only ciphertext. Restoring it **with the same key**
  restores every shareable code. Check the key id after a restore drill.
- Restoring a database **without** the key (or with a different one): every
  code still works (the hash is unchanged), but starters see "We can't show
  this group's current code again" until they make a new code or the right key
  is restored. Nothing breaks silently: the readiness check and the admin notice
  report a missing key; a wrong key shows up as starters getting the prompt.
  Other members meanwhile see only that the group starter or an organizer can
  help (#372); this holds wherever this runbook says starters get a prompt.

## Loss

If the key is lost and no copy exists: set a new key (Provision, steps 1–4).
Codes keep working. Starters of affected groups get the replacement prompt; a
replacement stops the old links, so let starters choose when. Do not run
`reencrypt` (it needs the old key).

## Rotation (planned, or after a suspected key exposure)

1. Write the **old** key to a private file (mode 600), e.g.
   `~/.latoc/invite-key.old`.
2. Generate a new key and set it in `wp-config.php` (Provision, steps 1–3).
3. Re-encrypt every stored copy under the new key; codes do not change:

   ```sh
   wp jlife invite-key reencrypt --old-key-file=$HOME/.latoc/invite-key.old
   ```

   It prints counts (`reencrypted`, `current`, `unreadable`, `failed`), audits
   counts only (`invite_reencrypted`), and is safe to run again. Values neither
   key opens are left alone; their starters get the replacement prompt.
4. `wp jlife invite-key status`, record the new key id, then delete the old key
   file and update the separate secret store.

A key exposure alone does not expose codes unless the database was exposed too;
if both were, consider asking starters to replace their codes (the key rotation
itself does not change any code).

## Salt rotation (separate technical debt)

Invite **lookup** still uses `HMAC-SHA256(code, wp_salt('auth'))`. Rotating the
WordPress auth keys/salts invalidates **every** invite code at once, whatever
this key does. After a salt rotation, encrypted copies decrypt to codes that no
longer match (state `mismatch`), so starters are told their code no longer
works and are offered a new one, instead of being shown a dead code.
Decoupling the lookup hash from the salts is tracked as separate technical debt
and is not part of #330.

The Bible Brain key saved on J-Life → Scripture (#289) does not use this key, so
rotating or losing `JLIFE_INVITE_KEY` does not affect it. A change of the WordPress
salts does: that key must then be entered again.
