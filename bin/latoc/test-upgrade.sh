#!/usr/bin/env bash
# Disposable-install upgrade tests for the guarded `upgrade` command (#337).
# GPL-2.0-or-later. CI only: needs PHP 8.4 (mysqli, zip, gd, exif, fileinfo,
# openssl), a local MySQL server reachable as root/root on 127.0.0.1:3306,
# curl, zip and network access to wordpress.org and GitHub releases.
#
# Everything lives in a fresh temporary directory and a fresh database. It
# installs a synthetic .test site with the real installer, adds synthetic data
# and an "owner edit", then checks: wrong-target refusals change nothing;
# backup failure stops before any change; a real upgrade preserves data and
# applies schema; a same-build rerun changes nothing; and interrupted upgrades
# are held in maintenance, refused by every other command, and resume safely.
set -euo pipefail
umask 077

REPO="$(cd "$(dirname "$0")/../.." && pwd)"
TOOLS="$REPO/bin/latoc"
W="$(mktemp -d "${RUNNER_TEMP:-/tmp}/latoc-upgrade-XXXXXX")"
PHP="$(command -v php)"
PORT=8099
HOST=latoc-ci.test
URL="http://$HOST"
DB=latoc_upgrade_ci
DB_USER=latoc_upgrade_ci
DB_PASS="ci-$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
WP_CLI_VERSION=2.11.0
CORE_VERSION="$(jq -r '.core' "$REPO/.wp-env.json" | sed 's/.*#//')"
BASE=1111111111111111111111111111111111111111
NEXT=2222222222222222222222222222222222222222
NEXT2=3333333333333333333333333333333333333333
NEXT3=4444444444444444444444444444444444444444
PASSES=0
SERVER_PID=""

SERVER2_PID=""
SERVER3_PID=""
FLUENTSMTP_SHA256=42ba4c0072420fcfe5e83fc2aa25ae866b387d69a623ce72bffaaa586c7f30b8
cleanup() { [ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null || true; [ -n "$SERVER2_PID" ] && kill "$SERVER2_PID" 2>/dev/null || true; [ -n "$SERVER3_PID" ] && kill "$SERVER3_PID" 2>/dev/null || true; }
trap cleanup EXIT
fail() { echo "FAIL: $*" >&2; [ -f "$W/server.log" ] && tail -n 20 "$W/server.log" >&2; exit 1; }
pass() { PASSES=$((PASSES + 1)); echo "PASS $*"; }
installer() { "$PHP" "$TOOLS/installer.php" "$@"; }
state() { "$PHP" "$TOOLS/test-upgrade-state.php" "$W/private/installation.json"; }
journal() { jq -r "$1" "$W/state/installation.json"; }
http_code() { curl -s -o /dev/null -w '%{http_code}' -H "Host: $HOST" "http://127.0.0.1:$PORT$1"; }
wp_cli() { "$PHP" "$W/cli/wp-cli.phar" --path="$W/root" --url="$URL" "$@"; }

# refuse LABEL EXPECTED_MESSAGE_FRAGMENT COMMAND...: must exit non-zero with "Refused:".
refuse() {
  local label="$1" fragment="$2"; shift 2
  if "$@" >"$W/out.txt" 2>&1; then cat "$W/out.txt"; fail "$label: expected a refusal"; fi
  grep -q '^Refused:' "$W/out.txt" || { cat "$W/out.txt"; fail "$label: no refusal message"; }
  grep -qF -- "$fragment" "$W/out.txt" || { cat "$W/out.txt"; fail "$label: refusal did not mention '$fragment'"; }
  pass "refused: $label"
}
unchanged() { [ "$1" = "$(state)" ] || { echo "before: $1"; echo "after:  $(state)"; fail "$2: installation changed"; }; pass "nothing changed: $2"; }

echo "Work directory: $W"
# Host-like CLI settings for every PHP process (installer, WP-CLI, web server):
# enough memory for WP-CLI, and diagnostics on stderr so JSON output stays clean.
mkdir -p "$W/php-ini"
printf 'memory_limit=512M\ndisplay_errors=stderr\nerror_reporting=E_ALL & ~E_DEPRECATED\n' > "$W/php-ini/latoc-ci.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$W/php-ini"
mkdir -p "$W"/{cli,root,state,photos,backups,private,releases,core,production-root,src-base,src-next,src-next2,src-next3}
chmod 755 "$W/root" "$W/core" "$W/releases"
echo "synthetic live site" > "$W/production-root/index.html"
PRODUCTION_BEFORE="$(find "$W/production-root" -type f -exec sha256sum {} + | sort)"

# --- Tools and pinned inputs -------------------------------------------------
base_url="https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar"
curl -fsSL -o "$W/cli/wp-cli.phar" "$base_url"
[ "$(curl -fsSL "$base_url.sha512" | awk '{print $1}')" = "$(sha512sum "$W/cli/wp-cli.phar" | awk '{print $1}')" ] || fail "WP-CLI checksum"
"$PHP" "$W/cli/wp-cli.phar" core download --version="$CORE_VERSION" --path="$W/core" --quiet
curl -fsSL -o "$W/polylang.3.9.2.zip" https://downloads.wordpress.org/plugin/polylang.3.9.2.zip
curl -fsSL -o "$W/fluent-smtp.2.5.0.zip" https://downloads.wordpress.org/plugin/fluent-smtp.2.5.0.zip
[ "$(sha256sum "$W/fluent-smtp.2.5.0.zip" | awk '{print $1}')" = "$FLUENTSMTP_SHA256" ] || fail "FluentSMTP 2.5.0 checksum"

mysql -uroot -proot -h127.0.0.1 -e "CREATE DATABASE $DB; CREATE DATABASE latoc_production;" 2>/dev/null
mysql -uroot -proot -h127.0.0.1 -e "CREATE USER '$DB_USER'@'%' IDENTIFIED WITH mysql_native_password BY '$DB_PASS'" 2>/dev/null \
  || mysql -uroot -proot -h127.0.0.1 -e "CREATE USER '$DB_USER'@'%' IDENTIFIED BY '$DB_PASS'" 2>/dev/null
mysql -uroot -proot -h127.0.0.1 -e "GRANT ALL ON $DB.* TO '$DB_USER'@'%'" 2>/dev/null

# Plugin sources: BASE has a file the next build retires; each later build adds a canary.
for d in src-base src-next src-next2 src-next3; do
  for p in jlife-studies jlife-huddles jlife-challenges jlife-auth jlife-scripture; do cp -R "$REPO/plugins/$p" "$W/$d/"; done
done
echo "retired by the next build" > "$W/src-base/jlife-huddles/ci-retired.txt"
printf '<?php // CI upgrade canary (next)\n' > "$W/src-next/jlife-challenges/includes/ci-canary-next.php"
cp "$W/src-next/jlife-challenges/includes/ci-canary-next.php" "$W/src-next2/jlife-challenges/includes/"
cp "$W/src-next/jlife-challenges/includes/ci-canary-next.php" "$W/src-next3/jlife-challenges/includes/"
printf '<?php // CI upgrade canary (next2)\n' > "$W/src-next2/jlife-auth/ci-canary-next2.php"
cp "$W/src-next2/jlife-auth/ci-canary-next2.php" "$W/src-next3/jlife-auth/"
printf '<?php // CI upgrade canary (next3)\n' > "$W/src-next3/jlife-studies/ci-canary-next3.php"

# make_inputs DIR SOURCE: the same file set the QA workflow uploads.
make_inputs() {
  local dir="$1" src="$2"; mkdir -p "$dir"
  for p in jlife-studies jlife-huddles jlife-challenges jlife-auth jlife-scripture; do
    (cd "$src" && zip -qrX "$dir/$p.zip" "$p" -x "$p/vendor/*" "$p/tests/*" "$p/composer.*" "$p/phpunit.xml*" "$p/.phpunit.result.cache")
  done
  cp "$REPO/bin/deploy/latoc-landing.php" "$REPO/bin/deploy/latoc-landing-content.php" \
     "$REPO/content/reading-plans/2026-12-20_life-and-teachings-of-jesus_primary.json" \
     "$REPO/LICENSE" "$REPO/THIRD_PARTY_NOTICES.md" "$dir/"
}
cat > "$W/private/profile.json" <<EOF
{"version":"ci-synthetic","title":"LATOC CI","core_version":"$CORE_VERSION","approved_for_this_deployment":true,
 "rights_review":"CI-only disposable synthetic test; not a distribution approval.",
 "seed_scripts":["latoc-landing.php"],"reading_plans":["2026-12-20_life-and-teachings-of-jesus_primary.json"],"support_files":["latoc-landing-content.php"]}
EOF
make_inputs "$W/inputs-base" "$W/src-base"
cp "$W/polylang.3.9.2.zip" "$W/inputs-base/"
"$PHP" -r 'require $argv[1]; atomic_json($argv[2]."/manifest.json",["commit"=>$argv[3],"files"=>inventory($argv[2],["manifest.json"])]);' "$TOOLS/installer.php" "$W/inputs-base" "$BASE"
"$PHP" "$TOOLS/assemble.php" "$W/inputs-base" "$W/core" "$W/private/profile.json" "$W/releases/$BASE" | tee "$W/assemble.txt"
MANIFEST_SHA="$(sed -n 's/.*SHA256: //p' "$W/assemble.txt")"

cat > "$W/private/mail.json" <<EOF
{"site_url":"$URL","mode":"blocked","recipient_policy":"allowlist","approved_recipients":["tester@example.test"]}
EOF
INSTALLATION_ID="ci-upgrade-$(head -c 6 /dev/urandom | od -An -tx1 | tr -d ' \n')"
cat > "$W/private/installation.json" <<EOF
{"format":1,"installation_id":"$INSTALLATION_ID","url":"$URL","local_http":true,"probe_origin":"http://127.0.0.1:$PORT",
 "root":"$W/root","state":"$W/state","photos":"$W/photos","backups":"$W/backups","core_source":"$W/core",
 "bundle":"$W/releases/$BASE","manifest_sha256":"$MANIFEST_SHA","php_branch":"8.4","php_bin":"$PHP","wp_cli":"$W/cli/wp-cli.phar",
 "database":{"host":"127.0.0.1","port":3306,"name":"$DB","user":"$DB_USER","password":"$DB_PASS","prefix":"latoc_"},
 "administrator":{"login":"ci-owner","email":"owner@example.test","password":"$DB_PASS-administrator"},
 "mail_file":"$W/private/mail.json","protected_roots":["$W/production-root"],"protected_databases":["latoc_production"]}
EOF
chmod 600 "$W/private/"*.json
CFG="$W/private/installation.json"

PHP_CLI_SERVER_WORKERS=4 "$PHP" -S "127.0.0.1:$PORT" -t "$W/root" "$REPO/bin/cloud-dev-router.php" >"$W/server.log" 2>&1 &
SERVER_PID=$!

# --- Fresh install (unchanged v1 path) ---------------------------------------
installer install --config="$CFG"
wp_cli eval-file "$TOOLS/test-upgrade-fixture.php"
installer verify --config="$CFG"
[ "$(http_code /)" = 200 ] || fail "front page after install"
pass "fresh synthetic install verified with fixture data"

# stage CANDIDATE_SHA SOURCE: build a candidate release the way the QA workflow does.
stage() {
  local sha="$1" src="$2"; rm -rf "$W/inputs-$sha"
  make_inputs "$W/inputs-$sha" "$src"
  installer stage --config="$CFG" --inputs="$W/inputs-$sha" --commit="$sha" --output="$W/releases/$sha" --candidate="$W/private/candidate-$sha.json"
}
# up CANDIDATE_FILE DEPLOY_SHA BACKUP_NAME [EXPECT_URL] [EXPECT_INSTALLATION] [EXPECT_PHP]
up() {
  installer upgrade --config="$CFG" --candidate="$1" --deploy-sha="$2" --backup-name="$3" --deploy-ref=latoc-ux \
    --expect-url="${4:-$URL}" --expect-installation="${5:-$INSTALLATION_ID}" --expect-php="${6:-8.4}"
}
upgrade() { up "$W/private/candidate-$1.json" "$1" "$2"; } # upgrade SHA BACKUP_NAME

stage "$NEXT" "$W/src-next"
[ -f "$W/private/candidate-$NEXT.json" ] && [ "$(stat -c %a "$W/private/candidate-$NEXT.json")" = 600 ] || fail "candidate config not private"
S0="$(state)"
pass "candidate staged without touching the installation"

# --- 1. Wrong target: refused before any mutation -----------------------------
refuse "wrong expected URL" "Wrong target" up "$W/private/candidate-$NEXT.json" "$NEXT" t1 https://latoc.example.org
unchanged "$S0" "wrong expected URL"
refuse "wrong installation ID" "installation ID" up "$W/private/candidate-$NEXT.json" "$NEXT" t2 "$URL" some-other-installation
refuse "wrong PHP branch" "PHP branch" up "$W/private/candidate-$NEXT.json" "$NEXT" t3 "$URL" "$INSTALLATION_ID" 8.2
refuse "SHA not the staged build" "requested commit" up "$W/private/candidate-$NEXT.json" "$NEXT2" t4
jq --arg n latoc_production '.database.name=$n' "$W/private/candidate-$NEXT.json" > "$W/private/bad-db.json"; chmod 600 "$W/private/bad-db.json"
refuse "candidate pointing at a protected database" "Protected database" up "$W/private/bad-db.json" "$NEXT" t5
jq '.database.prefix="other_"' "$W/private/candidate-$NEXT.json" > "$W/private/bad-prefix.json"; chmod 600 "$W/private/bad-prefix.json"
refuse "candidate changing more than the build" "more than the build" up "$W/private/bad-prefix.json" "$NEXT" t6
jq --arg r "$W/production-root" '.root=$r' "$W/private/candidate-$NEXT.json" > "$W/private/bad-root.json"; chmod 600 "$W/private/bad-root.json"
refuse "candidate pointing at the live document root" "protected existing installation" up "$W/private/bad-root.json" "$NEXT" t7
echo '<?php // unexpected' > "$W/root/wp-content/plugins/jlife-auth/unexpected.php"
refuse "installed code drift" "Installed code differs" upgrade "$NEXT" t8
rm "$W/root/wp-content/plugins/jlife-auth/unexpected.php"
unchanged "$S0" "all wrong-target refusals"

# FluentSMTP cannot be added to an installed generation without it: the plugin set must not change in place (#412).
make_inputs "$W/inputs-fluent-add" "$W/src-next"
cp "$W/fluent-smtp.2.5.0.zip" "$W/inputs-fluent-add/"
FLUENT_ADD=5555555555555555555555555555555555555555
refuse "adding FluentSMTP in an in-place upgrade" "Adding FluentSMTP changes the plugin set" \
  installer stage --config="$CFG" --inputs="$W/inputs-fluent-add" --commit="$FLUENT_ADD" --output="$W/releases/$FLUENT_ADD" --candidate="$W/private/candidate-$FLUENT_ADD.json"
[ ! -e "$W/releases/$FLUENT_ADD" ] && [ ! -e "$W/private/candidate-$FLUENT_ADD.json" ] || fail "refused FluentSMTP staging left a release or candidate"
unchanged "$S0" "refused FluentSMTP addition"

# --- 2. Backup failure: stop before any change --------------------------------
chmod 500 "$W/backups"
refuse "unwritable backup location" "Pre-upgrade backup failed" upgrade "$NEXT" t9
chmod 700 "$W/backups"
unchanged "$S0" "backup location failure"
LATOC_TEST_INTERRUPT=backup refuse "backup interrupted" "Pre-upgrade backup failed" upgrade "$NEXT" t10
unchanged "$S0" "backup interruption"
LATOC_TEST_FREE_BYTES=1048576 refuse "not enough free space for the backup" "Not enough free space" upgrade "$NEXT" t11
unchanged "$S0" "free-space preflight"

# --- 3. Data-preserving upgrade with a pending schema migration ---------------
# Start where production really is: DB version 14 when the build targets 15 or later (so v15/v16 are the
# pending steps); on a build whose target is 14 (main) there is nothing above 14, so start at 13.
TARGET="$(sed -n "s/^const JLIFE_CHALLENGES_DB_VERSION = '\([0-9]*\)';/\1/p" "$REPO/plugins/jlife-challenges/includes/schema.php")"
if [ "$TARGET" -ge 15 ]; then START=14; else START=13; fi
# Direct SQL on purpose: WP-CLI would load the plugins, and plugins_loaded runs the pending schema migration
# before the installer does (which would also make the installer's schema phase a no-op).
sql() { mysql -uroot -proot -h127.0.0.1 -N -B "$DB" -e "$1" 2>/dev/null; }
groups_probe() {
  local col secret=0
  col="$(sql "SHOW COLUMNS FROM latoc_jlife_groups LIKE 'invite_secret'")"
  [ -n "$col" ] && secret="IF(invite_secret IS NULL,0,1)"
  jq -cn --argjson column "$([ -n "$col" ] && echo true || echo false)" \
    --arg end "$(sql "SELECT end_date FROM latoc_jlife_campaigns WHERE campaign_key='ci-upgrade'")" \
    --argjson rows "$(sql "SELECT COALESCE(JSON_ARRAYAGG(JSON_OBJECT('name',name,'status',status,'invite_hash',invite_hash,'invite_expires',DATE_FORMAT(invite_expires,'%Y-%m-%d %H:%i:%s'),'has_secret',($secret))),JSON_ARRAY()) FROM latoc_jlife_groups WHERE name LIKE 'CI invite %'")" \
    '{column:$column,campaign_end:$end,rows:($rows|sort_by(.name))}'
}
stored_version() { sql "SELECT option_value FROM latoc_options WHERE option_name='jlife_challenges_db_version'"; }
# Make the "before" state physically the older schema, not just the stored number. CI checks out one tree, so
# a genuine older plugin build is not available here: install the current build, then remove exactly the column
# the pending migration adds (v16: groups.invite_secret; on a v14 target: v14's group_shares.starter) and set the
# stored version. WP-CLI/plugins are NOT loaded from here until the installer upgrade (that would migrate early).
column_present() { [ -n "$(sql "SHOW COLUMNS FROM latoc_jlife_$1 LIKE '$2'")" ]; }
if [ "$TARGET" -ge 16 ]; then PROBE_TABLE=groups; PROBE_COLUMN=invite_secret; else PROBE_TABLE=group_shares; PROBE_COLUMN=starter; fi
column_present "$PROBE_TABLE" "$PROBE_COLUMN" || fail "fixture install lacks $PROBE_TABLE.$PROBE_COLUMN"
sql "ALTER TABLE latoc_jlife_$PROBE_TABLE DROP COLUMN $PROBE_COLUMN"
sql "UPDATE latoc_options SET option_value='$START' WHERE option_name='jlife_challenges_db_version'"
echo "Schema: stored $START, build target $TARGET; $PROBE_TABLE.$PROBE_COLUMN dropped to match"
GROUPS_BEFORE="$(groups_probe)"
[ "$(jq '.rows | length' <<<"$GROUPS_BEFORE")" = 5 ] || fail "fixture invite-code groups missing"
[ "$(stored_version)" = "$START" ] || fail "schema moved to $(stored_version) before the installer upgrade (something loaded the plugins)"
! column_present "$PROBE_TABLE" "$PROBE_COLUMN" || fail "$PROBE_TABLE.$PROBE_COLUMN present before the installer upgrade"
pass "before the installer upgrade: stored version $START and $PROBE_TABLE.$PROBE_COLUMN physically absent; the installer does the migration"
BEFORE="$(state)"
upgrade "$NEXT" qa-next | tee "$W/out.txt"
grep -q '"result":"upgraded"' "$W/out.txt" || fail "upgrade result"
AFTER="$(state)"
for key in data uploads photos mail; do
  [ "$(jq -c ".$key" <<<"$BEFORE")" = "$(jq -c ".$key" <<<"$AFTER")" ] || fail "upgrade changed $key"
done
pass "accounts, campaign, group, reflection, pages (owner edit), uploads, photos and mail policy preserved"
[ "$(jq -r '.schema["jlife-challenges"]' <<<"$AFTER")" = "$(sed -n "s/^const JLIFE_CHALLENGES_DB_VERSION = '\([0-9]*\)';/\1/p" "$REPO/plugins/jlife-challenges/includes/schema.php")" ] || fail "schema not upgraded"
column_present "$PROBE_TABLE" "$PROBE_COLUMN" || fail "$PROBE_TABLE.$PROBE_COLUMN still absent after the installer upgrade"
pass "pending schema migration ($START -> $TARGET) applied by the installer; $PROBE_TABLE.$PROBE_COLUMN absent -> present"

# v15 (invite codes extended to the campaign end) and v16 (invite_secret column): only when the build has them.
GROUPS_AFTER="$(groups_probe)"
row() { jq -c --arg n "$2" '.rows[] | select(.name==$n)' <<<"$1"; }
if [ "$TARGET" -ge 15 ]; then
  CAMPAIGN_END="$(jq -r .campaign_end <<<"$GROUPS_AFTER") 23:59:59" # fixture campaign is UTC
  for n in "CI invite valid-earlier" "CI invite expired" "CI invite revoked" "CI invite disabled group" "CI invite later-expiry"; do
    b="$(row "$GROUPS_BEFORE" "$n")"; a="$(row "$GROUPS_AFTER" "$n")"
    [ "$(jq -r .invite_hash <<<"$b")" = "$(jq -r .invite_hash <<<"$a")" ] || fail "v15: invite hash changed for '$n' (a code rotated)"
    [ "$(jq -r .status <<<"$b")" = "$(jq -r .status <<<"$a")" ] || fail "v15: status changed for '$n'"
    if [ "$n" = "CI invite valid-earlier" ]; then
      [ "$(jq -r .invite_expires <<<"$a")" = "$CAMPAIGN_END" ] || fail "v15: valid earlier expiry not extended to $CAMPAIGN_END"
      [ "$(jq -r .invite_expires <<<"$b")" \< "$CAMPAIGN_END" ] || fail "v15: fixture expiry was not earlier than the campaign end"
    else
      [ "$(jq -r .invite_expires <<<"$b")" = "$(jq -r .invite_expires <<<"$a")" ] || fail "v15: expiry changed for '$n'"
    fi
  done
  pass "v15: only the still-valid earlier expiry was extended to the campaign end; expired, revoked, disabled and later-expiry rows unchanged; every invite hash unchanged"
  [ "$(jq -c '[.rows[] | select(.invite_hash != "") | .invite_hash] | sort' <<<"$GROUPS_BEFORE")" = "$(jq -c '[.rows[] | select(.invite_hash != "") | .invite_hash] | sort' <<<"$GROUPS_AFTER")" ] || fail "v15: invite hash set changed"
  pass "v15: existing invite codes still resolve to the same groups (hash and group unchanged)"
else
  echo "skipped: schema < 15 (build target $TARGET): v15 invite-expiry assertions"
fi
if [ "$TARGET" -ge 16 ]; then
  [ "$(jq -r .column <<<"$GROUPS_AFTER")" = true ] || fail "v16: groups.invite_secret column missing"
  [ "$(jq '[.rows[] | select(.has_secret != 0)] | length' <<<"$GROUPS_AFTER")" = 0 ] || fail "v16: invite_secret is not NULL on an existing row"
  [ "$(sql "SHOW COLUMNS FROM latoc_jlife_groups LIKE 'invite_secret'" | cut -f3)" = YES ] || fail "v16: invite_secret is not nullable"
pass "v16: groups.invite_secret absent before, present and nullable after; NULL on every existing row, nothing rotated"
else
  echo "skipped: schema < 16 (build target $TARGET): v16 invite_secret assertions"
fi
[ "$(journal .status)" = complete ] && [ "$(journal .application_commit)" = "$NEXT" ] && [ "$(journal .deployment.sha)" = "$NEXT" ] && [ "$(journal .deployment.ref)" = latoc-ux ] || fail "receipt"
[ "$(journal '.upgrades[0].backup.manifest_sha256')" = "$(sha256sum "$W/backups/qa-next/manifest.json" | awk '{print $1}')" ] || fail "backup reference"
[ "$(journal 'has("upgrade")')" = false ] || fail "upgrade marker left behind"
pass "receipt records commit, ref and the verified backup"
[ -f "$W/root/wp-content/plugins/jlife-challenges/includes/ci-canary-next.php" ] || fail "new file missing"
[ ! -e "$W/root/wp-content/plugins/jlife-huddles/ci-retired.txt" ] || fail "retired file still present"
[ "$(jq -r .bundle "$CFG")" = "$W/releases/$NEXT" ] && [ ! -e "$W/private/candidate-$NEXT.json" ] || fail "configuration not switched"
[ "$(jq -r '.maintenance' <<<"$AFTER")" = false ] && [ "$(http_code /)" = 200 ] || fail "site not reopened"
installer verify --config="$CFG" >/dev/null || fail "ordinary verify after upgrade"
pass "new code applied, retired file removed, site reopened, ordinary verify passes"

# --- 4. Same-build rerun is safe ---------------------------------------------
S1="$(state)"
stage "$NEXT" "$W/src-next"
upgrade "$NEXT" qa-next-again | tee "$W/out.txt"
grep -q '"result":"already-deployed"' "$W/out.txt" || fail "same-build result"
S2="$(state)"
for key in code data uploads photos mail backups config maintenance; do
  [ "$(jq -c ".$key" <<<"$S1")" = "$(jq -c ".$key" <<<"$S2")" ] || fail "same-build rerun changed $key"
done
[ "$(groups_probe)" = "$GROUPS_AFTER" ] || fail "same-build rerun changed invite-code rows"
pass "same-build rerun: verified, no backup, no code/data/config change, invite-code rows identical (v15/v16 idempotent)"

# --- 5. Interrupted upgrade (mid-code): held, refused elsewhere, resumable -----
stage "$NEXT2" "$W/src-next2"
LATOC_TEST_INTERRUPT=code-partial refuse "interrupted mid-code" "Upgrade NOT complete" upgrade "$NEXT2" qa-next2
[ "$(journal .status)" = upgrading ] && [ "$(journal .upgrade.status)" = failed ] && [ "$(journal .upgrade.failed_phase)" = code ] || fail "interrupted journal"
[ -f "$W/state/maintenance" ] && [ "$(http_code /)" = 503 ] || fail "interrupted site not held"
pass "interrupted upgrade recorded as failed; site held in maintenance (503)"
refuse "verify during interrupted upgrade" "Interrupted or failed upgrade" installer verify --config="$CFG"
refuse "backup during interrupted upgrade" "Interrupted or failed upgrade" installer backup --config="$CFG" --name=during
refuse "resume (install) during interrupted upgrade" "Interrupted or failed upgrade" installer resume --config="$CFG"
stage "$NEXT3" "$W/src-next3"
refuse "a different upgrade during an interrupted one" "different upgrade" upgrade "$NEXT3" qa-other
upgrade "$NEXT2" qa-next2-retry | tee "$W/out.txt"
grep -q 'Resuming interrupted upgrade' "$W/out.txt" && grep -q '"result":"upgraded"' "$W/out.txt" || fail "resume"
[ ! -e "$W/backups/qa-next2-retry" ] || fail "resume took a second backup"
[ "$(journal .application_commit)" = "$NEXT2" ] && [ "$(journal '.upgrades | length')" = 2 ] && [ ! -f "$W/state/maintenance" ] || fail "resumed receipt"
[ "$(jq -c .data <<<"$(state)")" = "$(jq -c .data <<<"$BEFORE")" ] || fail "data changed across interrupted upgrade"
pass "explicit rerun resumed from the journal and completed with data preserved"

# --- 6. Failure during verification is never reported as success -------------
rm -f "$W/private/candidate-$NEXT3.json"; stage "$NEXT3" "$W/src-next3"
LATOC_TEST_INTERRUPT=verify refuse "failure during verification" "Upgrade NOT complete" upgrade "$NEXT3" qa-next3
[ "$(journal .status)" = upgrading ] && [ "$(journal .application_commit)" = "$NEXT2" ] && [ -f "$W/state/maintenance" ] || fail "verify failure receipt"
pass "verification failure: receipt still names the previous build and status upgrading"
upgrade "$NEXT3" qa-next3-retry >/dev/null
[ "$(journal .status)" = complete ] && [ "$(journal .application_commit)" = "$NEXT3" ] || fail "resume after verify failure"
pass "rerun after verification failure completed"

# --- 7. Schema downgrade (older build) refused before change -------------------
mysql -uroot -proot -h127.0.0.1 "$DB" -e "UPDATE latoc_options SET option_value='999' WHERE option_name='jlife_challenges_db_version'" 2>/dev/null
stage "$NEXT" "$W/src-next" >/dev/null 2>&1 || true
S3="$(state)"
refuse "older build against a newer schema" "Schema downgrade refused" upgrade "$NEXT" qa-downgrade
unchanged "$S3" "schema downgrade refusal"

# --- 8. Fresh delegated-mail install with the pinned FluentSMTP (#412) --------
# A separate disposable installation (own database, directories, port and .test host). No mail connection is
# configured, so delegated mode must refuse every wp_mail(); nothing is ever delivered.
D="$W/delegated"; DPORT=8098; DHOST=latoc-ci-delegated.test; DURL="http://$DHOST"; DDB=latoc_upgrade_ci_dlg
mkdir -p "$D"/{root,state,photos,backups,private,releases}
chmod 755 "$D/root" "$D/releases"
mysql -uroot -proot -h127.0.0.1 -e "CREATE DATABASE $DDB; GRANT ALL ON $DDB.* TO '$DB_USER'@'%'" 2>/dev/null
dwp_cli() { "$PHP" "$W/cli/wp-cli.phar" --path="$D/root" --url="$DURL" "$@"; }
make_inputs "$D/inputs" "$W/src-base"
cp "$W/polylang.3.9.2.zip" "$W/fluent-smtp.2.5.0.zip" "$D/inputs/"
"$PHP" -r 'require $argv[1]; atomic_json($argv[2]."/manifest.json",["commit"=>$argv[3],"files"=>inventory($argv[2],["manifest.json"])]);' "$TOOLS/installer.php" "$D/inputs" "$BASE"
"$PHP" "$TOOLS/assemble.php" "$D/inputs" "$W/core" "$W/private/profile.json" "$D/releases/bundle" | tee "$D/assemble.txt"
[ "$(jq -r '.plugins["fluent-smtp"]' "$D/releases/bundle/manifest.json")" = fluent-smtp.2.5.0.zip ] || fail "bundle manifest lacks fluent-smtp"
pass "bundle assembled with the pinned FluentSMTP listed in its manifest plugins"
cat > "$D/private/mail.json" <<EOF
{"site_url":"$DURL","mode":"delegated","recipient_policy":"allowlist","approved_recipients":["tester@example.test"]}
EOF
# dcfg FILE BUNDLE MANIFEST_SHA: write a private configuration for the delegated installation.
dcfg() {
  cat > "$1" <<EOF
{"format":1,"installation_id":"$INSTALLATION_ID-dlg","url":"$DURL","local_http":true,"probe_origin":"http://127.0.0.1:$DPORT",
 "root":"$D/root","state":"$D/state","photos":"$D/photos","backups":"$D/backups","core_source":"$W/core",
 "bundle":"$2","manifest_sha256":"$3","php_branch":"8.4","php_bin":"$PHP","wp_cli":"$W/cli/wp-cli.phar",
 "database":{"host":"127.0.0.1","port":3306,"name":"$DDB","user":"$DB_USER","password":"$DB_PASS","prefix":"latoc_"},
 "administrator":{"login":"ci-owner","email":"owner@example.test","password":"$DB_PASS-administrator"},
 "mail_file":"$D/private/mail.json","protected_roots":["$W/production-root"],"protected_databases":["latoc_production"]}
EOF
}
dcfg "$D/private/bad.json" "$W/releases/$BASE" "$MANIFEST_SHA"
dcfg "$D/private/installation.json" "$D/releases/bundle" "$(sed -n 's/.*SHA256: //p' "$D/assemble.txt")"
chmod 600 "$D/private/"*.json
refuse "delegated mail with a bundle lacking FluentSMTP" "Delegated mail needs a bundle that includes the pinned FluentSMTP" installer preflight --config="$D/private/bad.json"
DCFG="$D/private/installation.json"
PHP_CLI_SERVER_WORKERS=4 "$PHP" -S "127.0.0.1:$DPORT" -t "$D/root" "$REPO/bin/cloud-dev-router.php" >"$D/server.log" 2>&1 &
SERVER2_PID=$!
installer install --config="$DCFG"
installer verify --config="$DCFG"
pass "delegated install succeeded and the installer's verify passed"
[ "$(dwp_cli plugin get fluent-smtp --field=status)" = active ] || fail "FluentSMTP not active in delegated mode"
[ "$(dwp_cli eval 'echo defined("FLUENTMAIL_LOG_OFF") && true === FLUENTMAIL_LOG_OFF ? "off" : "on";')" = off ] || fail "FluentSMTP logging not forced off"
pass "FluentSMTP active with its log forced off"
[ "$(dwp_cli eval 'var_export(wp_mail("tester@example.test","s","b"));' | tail -n 1)" = false ] || fail "delegated mode sent mail without a selected, ready route"
pass "delegated mode refuses wp_mail() while no route is selected and ready"
[ "$(jq -r '.open_recipients_eligible' "$D/state/installation.json")" = false ] || fail "local installation recorded as eligible for open recipients"
pass "journal records a local installation as ineligible for open recipients"
# A later policy edit to open recipients on this ineligible installation must not reach any transport.
dmail() { printf '%s\n' "$1" > "$D/private/mail.json"; chmod 600 "$D/private/mail.json"; }
dmail "{\"site_url\":\"$DURL\",\"mode\":\"delegated\",\"recipient_policy\":\"any\",\"approved_recipients\":[]}"
[ "$(dwp_cli eval 'var_export(wp_mail("someone@example.test","s","b"));' | tail -n 1)" = false ] || fail "open recipients accepted on an ineligible installation"
pass "open recipients refused at send time on an ineligible installation"
# Verification sees network-wide FluentSMTP activation as well as per-site activation.
dverify() { "$PHP" "$W/cli/wp-cli.phar" --path="$D/root" --url="$DURL" eval-file "$TOOLS/wordpress.php" "$DCFG" verify >"$W/out.txt" 2>&1; }
dwp_cli plugin deactivate fluent-smtp --quiet
dwp_cli plugin activate fluent-smtp --network --quiet
dmail "{\"site_url\":\"$DURL\",\"mode\":\"smtp\",\"recipient_policy\":\"allowlist\",\"approved_recipients\":[\"tester@example.test\"],\"host\":\"smtp.example.test\",\"port\":465,\"encryption\":\"ssl\",\"username\":\"synthetic\",\"password\":\"synthetic\",\"from_email\":\"sender@example.test\",\"from_name\":\"Synthetic\"}"
if dverify; then cat "$W/out.txt"; fail "verify passed with installer SMTP and network-active FluentSMTP"; fi
grep -qF "Mail mode and FluentSMTP state disagree" "$W/out.txt" || { cat "$W/out.txt"; fail "network-active FluentSMTP conflict not named"; }
pass "verify refuses installer SMTP while FluentSMTP is network-active"
dmail "{\"site_url\":\"$DURL\",\"mode\":\"delegated\",\"recipient_policy\":\"allowlist\",\"approved_recipients\":[\"tester@example.test\"]}"
dverify || { cat "$W/out.txt"; fail "verify refused delegated mode with network-active FluentSMTP"; }
pass "verify accepts delegated mode with network-active FluentSMTP"
dwp_cli plugin deactivate fluent-smtp --network --quiet
dwp_cli plugin activate fluent-smtp --quiet
installer verify --config="$DCFG"
pass "delegated installation verifies again after restoring per-site activation"

# Positive handoff (#413): with the FluentSMTP route selected and ready, delegated mode hands the installer's
# validated message to FluentSMTP exactly once. The provider is mocked in-process: the pinned plugin's own Brevo
# driver runs, but every HTTP request is answered by pre_http_request before any connection is opened, and the
# only key is a synthetic constant. Nothing reaches a network, a PHPMailer send or PHP mail().
dwp_cli option update jlife_mail_transport fluentsmtp --quiet
dwp_cli option update fluentmail-settings --format=json --quiet '{"connections":{"ci-mock":{"title":"CI mock","provider_settings":{"provider":"sendinblue","sender_name":"Synthetic","sender_email":"sender@example.test","force_from_name":"no","force_from_email":"yes","return_path":"yes","key_store":"wp_config","api_key":""}}},"mappings":{"sender@example.test":"ci-mock"},"misc":{"default_connection":"ci-mock","fallback_connection":"","simulate_emails":"no","log_emails":"no"}}'
cat > "$W/delegated-handoff.php" <<'PHP'
<?php
// Synthetic, test-only key: the request carrying it is answered below and never leaves this process.
define( 'FLUENTMAIL_SENDINBLUE_API_KEY', 'synthetic-ci-not-a-key' );
$seen = array( 'provider' => 0, 'other_http' => 0, 'mailer_sends' => 0, 'smtp_connects' => 0, 'counted_mailer' => 0, 'to' => '', 'key' => '' );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$seen ) {
	if ( 'https://api.brevo.com/v3/smtp/email' !== $url ) {
		++$seen['other_http'];
		return new WP_Error( 'ci_blocked', 'unexpected outbound request' );
	}
	++$seen['provider'];
	$body        = json_decode( (string) $args['body'], true );
	$seen['to']  = (string) ( $body['to'][0]['email'] ?? '' );
	$seen['key'] = (string) ( $args['headers']['Api-Key'] ?? '' );
	return array( 'headers' => array(), 'body' => '{"messageId":"<ci-mock@example.test>"}', 'response' => array( 'code' => 201, 'message' => 'Created' ), 'cookies' => array(), 'filename' => null );
}, PHP_INT_MAX, 3 );
// FluentSMTP composes every message in the global PHPMailer even when its driver sends over HTTP, and reuses that
// global when it is already a PHPMailer. Seed it with a subclass that counts and refuses at PHPMailer's delivery
// boundary (send() and postSend()), before any transport is chosen, so zero means no PHPMailer delivery began.
require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
$GLOBALS['phpmailer'] = new class( $seen ) extends PHPMailer\PHPMailer\PHPMailer {
	private $seen;
	public function __construct( array &$seen ) { parent::__construct( true ); $this->seen = &$seen; }
	public function send() { ++$this->seen['mailer_sends']; return false; }
	public function postSend() { ++$this->seen['mailer_sends']; return false; }
	public function countsSends() { return true; }
};
// Backstop: should a delivery still get past that boundary, route it to an SMTP trap that counts and never connects.
add_action( 'phpmailer_init', function ( $mailer ) use ( &$seen ) {
	$seen['counted_mailer'] = method_exists( $mailer, 'countsSends' ) ? 1 : 0;
	$mailer->isSMTP();
	$mailer->Host        = '127.0.0.1';
	$mailer->Port        = 9;
	$mailer->SMTPAutoTLS = false;
	$mailer->setSMTPInstance( new class( $seen ) extends PHPMailer\PHPMailer\SMTP {
		private $seen;
		public function __construct( array &$seen ) { $this->seen = &$seen; }
		public function connect( $host, $port = null, $timeout = 30, $options = array() ) { ++$this->seen['smtp_connects']; return false; }
	} );
} );
// 'absent' when this tree's jlife-auth predates J-Life's FluentSMTP route (#200), as on main before it lands.
$verdict = function_exists( 'jlife_mail_verdict' ) ? jlife_mail_verdict() : 'absent';
$sent   = wp_mail( 'tester@example.test', 'CI handoff', 'Synthetic body.' );
echo wp_json_encode( array( 'verdict' => $verdict, 'sent' => $sent ) + $seen ), "\n";
PHP
# The bin/latoc tree must be identical on main and latoc-ux (QA deploy gate), but J-Life's FluentSMTP route (#200)
# is on latoc-ux only. Which case runs follows the jlife-auth under test, decided from the repository rather than
# at runtime, so a route that is present but broken fails here instead of being skipped.
if [ -f "$REPO/plugins/jlife-auth/includes/mail-transport.php" ]; then
OUT="$(dwp_cli eval-file "$W/delegated-handoff.php" | tail -n 1)"
[ "$(jq -r '.verdict' <<<"$OUT")" = ready ] || fail "FluentSMTP route not ready for the positive handoff: $OUT"
[ "$(jq -r '.sent' <<<"$OUT")" = true ] || fail "delegated mode did not hand a ready message to FluentSMTP: $OUT"
[ "$(jq -r '.provider' <<<"$OUT")" = 1 ] || fail "FluentSMTP handoff count is not exactly one: $OUT"
[ "$(jq -r '.counted_mailer' <<<"$OUT")" = 1 ] || fail "FluentSMTP did not compose in the counting PHPMailer, so the send count proves nothing: $OUT"
[ "$(jq -r '.other_http' <<<"$OUT")" = 0 ] && [ "$(jq -r '.mailer_sends' <<<"$OUT")" = 0 ] && [ "$(jq -r '.smtp_connects' <<<"$OUT")" = 0 ] || fail "a send left the mocked provider: $OUT"
[ "$(jq -r '.to' <<<"$OUT")" = tester@example.test ] && [ "$(jq -r '.key' <<<"$OUT")" = synthetic-ci-not-a-key ] || fail "mocked provider saw the wrong recipient or key: $OUT"
pass "delegated mode hands one message to FluentSMTP's driver (mocked provider, synthetic key, no real send)"
dmail "{\"site_url\":\"$DURL\",\"mode\":\"delegated\",\"recipient_policy\":\"allowlist\",\"approved_recipients\":[\"approved@example.test\"]}"
OUT="$(dwp_cli eval-file "$W/delegated-handoff.php" | tail -n 1)"
[ "$(jq -r '.verdict' <<<"$OUT")" = ready ] || fail "FluentSMTP route not ready for the refusal check, so it proves nothing: $OUT"
[ "$(jq -r '.sent' <<<"$OUT")" = false ] && [ "$(jq -r '.provider' <<<"$OUT")" = 0 ] && [ "$(jq -r '.other_http' <<<"$OUT")" = 0 ] || fail "a recipient outside the allowlist reached FluentSMTP: $OUT"
[ "$(jq -r '.mailer_sends' <<<"$OUT")" = 0 ] && [ "$(jq -r '.smtp_connects' <<<"$OUT")" = 0 ] || fail "a recipient outside the allowlist reached a PHPMailer delivery: $OUT"
pass "with the route ready, a recipient outside the allowlist never reaches FluentSMTP or a PHPMailer delivery"
else
# No J-Life route in this tree: even with FluentSMTP active and fully configured, delegated mode must fail closed.
OUT="$(dwp_cli eval-file "$W/delegated-handoff.php" | tail -n 1)"
[ "$(jq -r '.verdict' <<<"$OUT")" = absent ] || fail "expected no J-Life FluentSMTP route in this tree: $OUT"
[ "$(jq -r '.sent' <<<"$OUT")" = false ] && [ "$(jq -r '.provider' <<<"$OUT")" = 0 ] && [ "$(jq -r '.other_http' <<<"$OUT")" = 0 ] || fail "delegated mode reached FluentSMTP without J-Life's route: $OUT"
[ "$(jq -r '.mailer_sends' <<<"$OUT")" = 0 ] && [ "$(jq -r '.smtp_connects' <<<"$OUT")" = 0 ] || fail "delegated mode reached a PHPMailer delivery without J-Life's route: $OUT"
pass "without J-Life's FluentSMTP route in this tree, delegated mode refuses even with FluentSMTP configured"
fi
installer verify --config="$DCFG"
pass "delegated installation verifies with FluentSMTP configured"

# --- 9. An installation made before the invitation key (#341) --------------------
# Genuine older tools and plugins from main, not the current ones with something removed.
OLD_SHA=7b14bcb9546b7a8201d652e8d1b0869963b4d45c
git -C "$REPO" cat-file -e "$OLD_SHA^{commit}" 2>/dev/null || git -C "$REPO" fetch -q --depth=1 origin "$OLD_SHA"
K="$W/keyless"; KPORT=8097; KHOST=latoc-ci-keyless.test; KURL="http://$KHOST"; KDB=latoc_upgrade_ci_key
mkdir -p "$K"/{old,root,state,photos,backups,private,releases}; chmod 755 "$K/root" "$K/releases"
git -C "$REPO" archive "$OLD_SHA" bin/latoc plugins LICENSE THIRD_PARTY_NOTICES.md | tar -x -C "$K/old"
mysql -uroot -proot -h127.0.0.1 -e "CREATE DATABASE $KDB; GRANT ALL ON $KDB.* TO '$DB_USER'@'%'" 2>/dev/null
make_inputs "$K/inputs" "$K/old/plugins"
cp "$W/polylang.3.9.2.zip" "$K/inputs/"
"$PHP" -r 'require $argv[1]; atomic_json($argv[2]."/manifest.json",["commit"=>$argv[3],"files"=>inventory($argv[2],["manifest.json"])]);' "$K/old/bin/latoc/installer.php" "$K/inputs" "$OLD_SHA"
"$PHP" "$K/old/bin/latoc/assemble.php" "$K/inputs" "$W/core" "$W/private/profile.json" "$K/releases/old" > "$K/assemble.txt"
KID="$INSTALLATION_ID-key"; KCFG="$K/private/installation.json"
jq --arg id "$KID" --arg url "$KURL" --arg probe "http://127.0.0.1:$KPORT" --arg k "$K" --arg db "$KDB" --arg sha "$(sed -n 's/.*SHA256: //p' "$K/assemble.txt")" '
  .installation_id=$id | .url=$url | .probe_origin=$probe | .root=$k+"/root" | .state=$k+"/state" | .photos=$k+"/photos" | .backups=$k+"/backups"
  | .bundle=$k+"/releases/old" | .manifest_sha256=$sha | .database.name=$db | .mail_file=$k+"/private/mail.json"' "$CFG" > "$KCFG"
jq --arg url "$KURL" '.site_url=$url' "$W/private/mail.json" > "$K/private/mail.json"
chmod 600 "$K/private/"*.json
PHP_CLI_SERVER_WORKERS=4 "$PHP" -S "127.0.0.1:$KPORT" -t "$K/root" "$REPO/bin/cloud-dev-router.php" >"$K/server.log" 2>&1 &
SERVER3_PID=$!
kwp() { "$PHP" "$W/cli/wp-cli.phar" --path="$K/root" --url="$KURL" "$@"; }
"$PHP" "$K/old/bin/latoc/installer.php" install --config="$KCFG" >/dev/null
kwp eval-file "$TOOLS/test-upgrade-fixture.php" >/dev/null
"$PHP" "$K/old/bin/latoc/installer.php" verify --config="$KCFG" >/dev/null
[ ! -e "$K/state/invite-key.json" ] && ! kwp jlife invite-key status > "$W/out.txt" 2>&1 || fail "the older installation unexpectedly has a key"
pass "installation made by the older installer has no invitation key"
kstage() {
  rm -rf "$K/inputs-$1"; make_inputs "$K/inputs-$1" "$2"
  installer stage --config="$KCFG" --inputs="$K/inputs-$1" --commit="$1" --output="$K/releases/$1" --candidate="$K/private/candidate-$1.json"
}
kup() {
  installer upgrade --config="$KCFG" --candidate="$K/private/candidate-$1.json" --deploy-sha="$1" --backup-name="$2" --deploy-ref=main \
    --expect-url="$KURL" --expect-installation="$KID" --expect-php=8.4
}
kkeep() { # everything a key must not touch
  sha256sum "$K/root/wp-config.php" "$K/state/salts.json"
  "$PHP" "$TOOLS/test-upgrade-state.php" "$KCFG" | jq -c '[.data,.uploads,.photos,.mail]'
  mysql -uroot -proot -h127.0.0.1 -N -B "$KDB" -e "SELECT id, invite_hash FROM latoc_jlife_groups ORDER BY id" 2>/dev/null
}
kid() { jq -r .invite_key.key_id "$K/state/installation.json"; }
KEEP="$(kkeep)"
kstage "$NEXT" "$W/src-next" >/dev/null
LATOC_TEST_INTERRUPT=invite-key refuse "interrupted before the key is made" "Upgrade NOT complete" kup "$NEXT" key-next
[ -f "$K/state/maintenance" ] && [ ! -e "$K/state/invite-key.json" ] || fail "interruption at invite-key"
kup "$NEXT" key-next-retry | tee "$K/upgrade.txt"
KEY_ID="$(kid)"
[ "$(tail -n 1 "$K/upgrade.txt" | jq -r '.result+" "+.invite_key.status+" "+.invite_key.key_id')" = "upgraded ready $KEY_ID" ] || fail "upgrade result lacks the key state"
[ "$(stat -c %a "$K/state/invite-key.json")" = 600 ] || fail "key file is not owner-only"
[ "$KEEP" = "$(kkeep)" ] || { diff <(echo "$KEEP") <(kkeep) || true; fail "making the key changed something else"; }
kwp jlife invite-key status | tee "$W/out.txt"
grep -qF "$KEY_ID" "$W/out.txt" || fail "WordPress reports another key id"
pass "upgrade gives the older installation its own key; wp-config.php, salts, data and invitation hashes unchanged"
KEY_FILE="$(sha256sum "$K/state/invite-key.json")"
kstage "$NEXT2" "$W/src-next2" >/dev/null
kup "$NEXT2" key-next2 >> "$K/upgrade.txt"
[ "$(kid)" = "$KEY_ID" ] && [ "$KEY_FILE" = "$(sha256sum "$K/state/invite-key.json")" ] || fail "a second upgrade changed the key"
pass "a second upgrade keeps the key"
# The earlier workaround kept the key in salts.json: it moves, with the same value.
jq --slurpfile k "$K/state/invite-key.json" '.JLIFE_INVITE_KEY=$k[0].key' "$K/state/salts.json" > "$K/salts.tmp"
chmod 600 "$K/salts.tmp"; mv "$K/salts.tmp" "$K/state/salts.json"; mv "$K/state/invite-key.json" "$K/private/key.keep"
kstage "$NEXT3" "$W/src-next3" >/dev/null
jq 'del(.invite_key)' "$K/state/installation.json" > "$K/j.tmp"; chmod 600 "$K/j.tmp"; mv "$K/j.tmp" "$K/state/installation.json"
kup "$NEXT3" key-next3 >> "$K/upgrade.txt"
[ "$(kid)" = "$KEY_ID" ] && [ "$KEEP" = "$(kkeep)" ] || fail "moving the key out of salts.json changed the key or something else"
pass "a key kept in salts.json moves to its own file with the same id"
# A lost or damaged key is reported, never replaced.
mv "$K/state/invite-key.json" "$K/private/key.keep"
refuse "verify with a missing key file" "It is never replaced automatically" installer verify --config="$KCFG"
kstage "$NEXT" "$W/src-next" >/dev/null
refuse "upgrade with a missing key file" "Nothing changed" kup "$NEXT" key-lost
printf '{"format":1,"key":"broken"}\n' > "$K/state/invite-key.json"
refuse "upgrade with a damaged key file" "malformed" kup "$NEXT" key-bad
[ "$(cat "$K/state/invite-key.json")" = '{"format":1,"key":"broken"}' ] && [ ! -e "$K/state/maintenance" ] || fail "a damaged key file was touched"
mv "$K/private/key.keep" "$K/state/invite-key.json"
installer verify --config="$KCFG" >> "$K/upgrade.txt"
pass "a missing or damaged key is refused, kept as it is, and works again once restored"
KEY_TEXT="$(jq -r .key "$K/state/invite-key.json")"
! grep -rqF -- "$KEY_TEXT" "$K/upgrade.txt" "$W/out.txt" "$K/server.log" "$K/state/installation.json" "$K/root" "$K"/backups/*/database.sql "$K"/backups/*/manifest.json || fail "the key appears in output, a log, a receipt, the site root or a database dump"
pass "the key appears in no output, log, receipt, web file or database dump"

[ "$PRODUCTION_BEFORE" = "$(find "$W/production-root" -type f -exec sha256sum {} + | sort)" ] || fail "decoy live root changed"
[ "$(mysql -uroot -proot -h127.0.0.1 -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='latoc_production'" 2>/dev/null)" = 0 ] || fail "decoy live database changed"
pass "decoy live document root and database untouched"
echo "$PASSES upgrade checks passed."
