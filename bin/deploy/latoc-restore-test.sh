#!/bin/bash
# #56 restore test: load a backup into a scratch database, compare, then delete it.
# Usage: latoc-restore-test.sh [backup.sql.gz]   (default: the newest backup)
# Production (latoc.vayhub.org) only. Prints no passwords; the live database is only read.
# Passes only if every comparison below ran and matched (#183).
set -uo pipefail
SITE=https://latoc.vayhub.org
PHP=${PHP_BIN:-/opt/cpanel/ea-php82/root/usr/bin/php}
wp() { "$PHP" ~/.latoc/wp-cli-2.11.0.phar --path="$HOME/latoc.vayhub.org" --url="$SITE" "$@"; }
fail() { echo "== RESTORE TEST FAILED: $*"; exit 1; }

DBU=$(wp config get DB_USER) && DBN=$(wp config get DB_NAME) && DBH=$(wp config get DB_HOST) && DBP=$(wp config get DB_PASSWORD) && P=$(wp db prefix) || fail "could not read the site's configuration"
[ -n "$DBU" ] && [ -n "$DBN" ] && [ -n "$P" ] || fail "the site's configuration is incomplete"
SCR="${DBU%%_*}_rtest"
[ "$SCR" != "$DBN" ] || fail "the scratch database would be the live one"
CNF=$(mktemp); chmod 600 "$CNF"
MADE=
cleanup() { rm -f "$CNF"; [ -z "$MADE" ] || { uapi Mysql delete_database name="$SCR" >/dev/null 2>&1 && echo "== scratch database deleted"; }; }
trap cleanup EXIT
printf '[client]\nuser=%s\npassword=%s\nhost=%s\n' "$DBU" "$DBP" "$DBH" > "$CNF"
q() { mysql --defaults-extra-file="$CNF" -N -e "$2" "$1"; }

LIVE=$(q "$DBN" "SELECT option_value FROM ${P}options WHERE option_name='siteurl'") || fail "the live database cannot be read"
[ "$LIVE" = "$SITE" ] || fail "the live database is not $SITE"

B=${1:-$(ls -1t ~/.latoc/backups/*.sql.gz | head -1)}
[ -s "$B" ] || fail "no backup file"
gzip -t "$B" || fail "the backup file is damaged"
echo "== backup: $(basename "$B") ($(du -h "$B" | cut -f1)); gzip check: ok"

# Only a scratch database made by this run is ever loaded or deleted.
OUT=$(uapi Mysql create_database name="$SCR")
grep -Eq 'status: *1' <<< "$OUT" || fail "could not create $SCR (if an earlier run was killed, delete it in cPanel first)"
MADE=1
OUT=$(uapi Mysql set_privileges_on_database user="$DBU" database="$SCR" privileges=ALL%20PRIVILEGES)
grep -Eq 'status: *1' <<< "$OUT" || fail "could not get access to $SCR"
START=$(date +%s)
gunzip -c "$B" | mysql --defaults-extra-file="$CNF" "$SCR" || fail "import"
echo "== import ok in $(( $(date +%s) - START ))s"

BAD=0
# compare LABEL LIVE_SQL [RESTORED_SQL]: a failed or empty query is a failure, also when both sides fail.
compare() {
  local live restored note=ok
  live=$(q "$DBN" "$2" 2>/dev/null) && [ -n "$live" ] || live='query failed'
  restored=$(q "$SCR" "${3:-$2}" 2>/dev/null) && [ -n "$restored" ] || restored='query failed'
  if [ "$live" = 'query failed' ] || [ "$live" != "$restored" ]; then note=FAILED; BAD=$((BAD + 1)); fi
  printf '   %-24s live=%-14s restored=%-14s %s\n' "$1" "${live//$'\t'/\/}" "${restored//$'\t'/\/}" "$note"
}
compare tables "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DBN'" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$SCR'"
for t in options users posts blogs jlife_campaigns jlife_enrollments jlife_groups jlife_group_members \
  jlife_reminder_prefs jlife_reminder_sends jlife_soap_entries jlife_soap_revisions jlife_group_shares \
  jlife_score_ledger jlife_photos jlife_audit_log; do
  compare "$t" "SELECT COUNT(*) FROM ${P}$t"
done
# The rollover's own options: how many, and a checksum of their names and values (0/0 before the rollover).
compare 'rollover options' "SELECT COUNT(*), COALESCE(SUM(CRC32(CONCAT(option_name, '=', option_value))), 0) FROM ${P}options WHERE option_name LIKE 'jlife\\_rollover\\_%'"
compare siteurl "SELECT option_value FROM ${P}options WHERE option_name='siteurl'"
[ "$BAD" -eq 0 ] || fail "$BAD comparison(s) above"
echo "== RESTORE TEST PASSED"
