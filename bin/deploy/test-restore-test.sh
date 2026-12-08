#!/bin/bash
# Tests latoc-restore-test.sh with stand-ins for PHP, mysql and uapi. No database, no hosting.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
W=$(mktemp -d); trap 'rm -rf "$W"' EXIT
mkdir -p "$W/bin" "$W/home/.latoc/backups"
echo 'SELECT 1;' | gzip > "$W/home/.latoc/backups/a.sql.gz"

cat > "$W/bin/fakephp" <<'S'
#!/bin/bash
case "$*" in
  *DB_USER*) echo acct_wp ;; *DB_NAME*) echo acct_live ;; *DB_HOST*) echo localhost ;;
  *DB_PASSWORD*) echo not-a-real-password ;; *'db prefix'*) echo wp_ ;;
esac
S
cat > "$W/bin/uapi" <<'S'
#!/bin/bash
echo "$*" >> "$LOG"
case "$*" in *create_database*) echo "  status: ${CREATE:-1}" ;; *) echo '  status: 1' ;; esac
S
# BREAK_<side>: fail queries that contain it. DIFF: the restored answer differs.
cat > "$W/bin/mysql" <<'S'
#!/bin/bash
if [ "$#" -eq 2 ]; then cat > /dev/null; exit "${IMPORT:-0}"; fi
db=${!#}; sql=$4
echo "$sql" >> "$LOG"
if [ "$db" = acct_live ]; then b=${BREAK_LIVE:-}; else b=${BREAK_RESTORED:-}; fi
if [ -n "$b" ] && [[ "$sql" == *"$b"* ]]; then exit 1; fi
if [[ "$sql" == *siteurl* ]]; then echo "${URL:-https://latoc.vayhub.org}"; exit; fi
if [ "$db" != acct_live ] && [ -n "${DIFF:-}" ] && [[ "$sql" == *"$DIFF"* ]]; then echo 6; exit; fi
echo 7
S
chmod +x "$W"/bin/*

N=0
# check NAME EXPECTED_EXIT EXPECTED_TEXT [VAR=value ...]
check() {
  local name=$1 want=$2 text=$3 out rc; shift 3
  : > "$W/log"
  out=$(env HOME="$W/home" PATH="$W/bin:$PATH" PHP_BIN="$W/bin/fakephp" LOG="$W/log" "$@" bash "$HERE/latoc-restore-test.sh" 2>&1); rc=$?
  if [ "$rc" -ne "$want" ] || [[ "$out" != *"$text"* ]] || [[ "$out" == *not-a-real-password* ]]; then
    echo "FAIL: $name (exit $rc)"; echo "$out"; exit 1
  fi
  N=$((N + 1))
}
logged() { grep -q -- "$1" "$W/log" || { echo "FAIL: not run: $1"; exit 1; }; }
not_logged() { ! grep -q -- "$1" "$W/log" || { echo "FAIL: was run: $1"; exit 1; }; }

check 'everything matches' 0 'RESTORE TEST PASSED'
for t in groups group_members enrollments reminder_prefs reminder_sends soap_entries group_shares score_ledger; do logged "FROM wp_jlife_$t\$"; done
logged 'jlife\\_rollover\\_%'
logged delete_database
for t in jlife_groups jlife_reminder_prefs rollover; do
  check "$t differs" 1 'RESTORE TEST FAILED: 1 comparison' DIFF="$t"
  check "$t fails on both sides" 1 'RESTORE TEST FAILED: 1 comparison' BREAK_LIVE="$t" BREAK_RESTORED="$t"
  check "$t fails on one side" 1 'RESTORE TEST FAILED: 1 comparison' BREAK_RESTORED="$t"
done
logged delete_database
check 'import fails' 1 'RESTORE TEST FAILED: import' IMPORT=1
check 'another site' 1 'is not https://latoc.vayhub.org' URL=https://qa.example.test
not_logged create_database
check 'scratch database already there' 1 'could not create acct_rtest' CREATE=0
not_logged delete_database
echo 'not gzip' > "$W/home/.latoc/backups/a.sql.gz"
check 'damaged backup' 1 'the backup file is damaged'
not_logged create_database
echo "Restore-test script: $N checks passed."
