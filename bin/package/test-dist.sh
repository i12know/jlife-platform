#!/usr/bin/env bash
# Install the built LATOC distribution from the ZIP alone (#331). GPL-2.0-or-later.
#
#   test-dist.sh /path/latoc-portable-VERSION.zip     (with ZIP.sha256 beside it)
#
# Uses nothing from a repository checkout: this file, the ZIP and the pinned
# downloads it names. CI only: PHP 8.4 (mysqli, zip, gd, exif, fileinfo,
# openssl), MySQL reachable as root/root on 127.0.0.1:3306, curl, jq, zip, unzip.
# Everything is synthetic (.test addresses, captured mail) in a new directory.
set -euo pipefail
umask 077

ZIP="$(realpath "${1:?usage: test-dist.sh ZIP}")"
W="$(realpath "$(mktemp -d "${RUNNER_TEMP:-/tmp}/latoc-dist-test-XXXXXX")")"
cd "$W"
PHP="$(command -v php)"
PORT=8098
HOST=latoc-dist.test
URL="http://$HOST"
DB=latoc_dist_ci
DB_PASS="ci-$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
PASSES=0
SERVER_PID=""

cleanup() { [ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null || true; }
trap cleanup EXIT
fail() { echo "FAIL: $*" >&2; [ -f "$W/server.log" ] && tail -n 20 "$W/server.log" >&2; exit 1; }
pass() { PASSES=$((PASSES + 1)); echo "PASS $*"; }
root_sql() { mysql -uroot -proot -h127.0.0.1 -N -B "$@" 2>/dev/null; }
http_code() { curl -s -o /dev/null -w '%{http_code}' -H "Host: $HOST" "http://127.0.0.1:$PORT$1"; }

echo "Work directory: $W"
mkdir -p "$W/php-ini"
printf 'memory_limit=512M\ndisplay_errors=stderr\nerror_reporting=E_ALL & ~E_DEPRECATED\n' > "$W/php-ini/latoc-ci.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$W/php-ini"
mkdir -p "$W"/{cli,root,state,photos,backups,private,releases,core,production-root,other-root,other-state}
chmod 755 "$W/root" "$W/core" "$W/releases"

# --- 1. Verify what was received ---------------------------------------------
(cd "$(dirname "$ZIP")" && sha256sum -c --quiet "$(basename "$ZIP").sha256") || fail "ZIP checksum"
unzip -q "$ZIP" -d "$W/releases"
chmod -R u+rwX,go+rX "$W/releases"
PKG="$(find "$W/releases" -mindepth 1 -maxdepth 1 -type d)"
(cd "$PKG" && sha256sum -c --quiet SHA256SUMS) || fail "SHA256SUMS"
[ "$(cd "$PKG" && find . -type f ! -name SHA256SUMS | wc -l)" = "$(wc -l < "$PKG/SHA256SUMS")" ] || fail "a file is not covered by SHA256SUMS"
pass "ZIP and SHA256SUMS verified; every file is covered"
release() { jq -r "$1" "$PKG/RELEASE.json"; }
jq . "$PKG/RELEASE.json"
[ "$(release .bundle_manifest_sha256)" = "$(sha256sum "$PKG/bundle/manifest.json" | awk '{print $1}')" ] || fail "RELEASE.json manifest hash"
[ "$(release .application_commit)" = "$(jq -r .application_commit "$PKG/bundle/manifest.json")" ] || fail "RELEASE.json commit"
[ "$(release .polylang.sha256)" = "$(sha256sum "$PKG/bundle/polylang.$(release .polylang.version).zip" | awk '{print $1}')" ] || fail "RELEASE.json Polylang hash"
[ "$(release .installer.code_sha256)" = "$("$PHP" -r 'require $argv[1]; echo installer_hash();' "$PKG/tools/installer.php")" ] || fail "RELEASE.json installer hash"
pass "RELEASE.json matches the shipped files"

# --- 2. Fetch the pinned WordPress and WP-CLI --------------------------------
curl -fsSL -o "$W/cli/wp-cli.phar" "$(release .wp_cli.url)"
echo "$(release .wp_cli.sha512)  $W/cli/wp-cli.phar" | sha512sum -c --quiet - || fail "WP-CLI checksum"
CORE_VERSION="$(release .wordpress.version)"
curl -fsSL -o "$W/wordpress.tar.gz" "$(release .wordpress.url)"
echo "$(release .wordpress.archive_sha256)  $W/wordpress.tar.gz" | sha256sum -c --quiet - || fail "WordPress checksum"
tar -xzf "$W/wordpress.tar.gz" -C "$W/core" --strip-components=1 --no-same-owner
"$PHP" "$W/cli/wp-cli.phar" core verify-checksums --path="$W/core" || fail "WordPress does not match wordpress.org's checksum list"
[ "$(release .wordpress.core_tree_sha256)" = "$(jq -r .core_sha256 "$PKG/bundle/manifest.json")" ] || fail "RELEASE.json core fingerprint"
cp -r "$W/core" "$W/core-tampered"
echo '// tampered' >> "$W/core-tampered/wp-includes/functions.php"
pass "pinned WP-CLI and WordPress $CORE_VERSION verified, also against wordpress.org's checksum list"

installer() { "$PHP" "$PKG/tools/installer.php" "$@"; }
wp_cli() { "$PHP" "$W/cli/wp-cli.phar" --path="$W/root" --url="$URL" "$@"; }

# --- 3. Private configuration from the shipped templates ---------------------
root_sql -e "CREATE DATABASE $DB; CREATE DATABASE latoc_production; CREATE DATABASE latoc_other; CREATE TABLE latoc_other.keep (id int);"
root_sql -e "CREATE USER '$DB'@'%' IDENTIFIED WITH mysql_native_password BY '$DB_PASS'" \
  || root_sql -e "CREATE USER '$DB'@'%' IDENTIFIED BY '$DB_PASS'"
root_sql -e "GRANT ALL ON $DB.* TO '$DB'@'%'; GRANT ALL ON latoc_other.* TO '$DB'@'%'"
echo "synthetic live site" > "$W/production-root/index.html"
echo "someone else's file" > "$W/other-root/index.html"
decoys() {
  find "$W/production-root" "$W/other-root" -type f -exec sha256sum {} + | sort
  root_sql -e "SELECT table_schema, table_name FROM information_schema.tables WHERE table_schema IN ('latoc_production','latoc_other') ORDER BY 1,2"
}
DECOYS_BEFORE="$(decoys)"

jq --arg url "$URL" '.site_url=$url | .mode="capture" | .approved_recipients=["tester@example.test"]' \
  "$PKG/templates/mail.example.json" > "$W/private/mail.json"
INSTALLATION_ID="ci-dist-$(head -c 6 /dev/urandom | od -An -tx1 | tr -d ' \n')"
jq --arg id "$INSTALLATION_ID" --arg url "$URL" --arg probe "http://127.0.0.1:$PORT" --arg w "$W" \
   --arg bundle "$PKG/bundle" --arg sha "$(release .bundle_manifest_sha256)" --arg php "$PHP" \
   --arg db "$DB" --arg pass "$DB_PASS" '
  .installation_id=$id | .url=$url | .local_http=true | .probe_origin=$probe
  | .root=$w+"/root" | .state=$w+"/state" | .photos=$w+"/photos" | .backups=$w+"/backups"
  | .core_source=$w+"/core" | .bundle=$bundle | .manifest_sha256=$sha
  | .php_branch="8.4" | .php_bin=$php | .wp_cli=$w+"/cli/wp-cli.phar"
  | .database={host:"127.0.0.1",port:3306,name:$db,user:$db,password:$pass,prefix:"latoc_"}
  | .administrator={login:"ci-owner",email:"owner@example.test",password:($pass+"-administrator")}
  | .mail_file=$w+"/private/mail.json" | del(.http_basic)
  | .protected_roots=[$w+"/production-root"] | .protected_databases=["latoc_production"]
' "$PKG/templates/config.example.json" > "$W/private/installation.json"
chmod 600 "$W/private/"*.json
CFG="$W/private/installation.json"

# refuse LABEL EXPECTED_MESSAGE JQ_CHANGE: preflight with a changed copy must be refused.
refuse() {
  jq --arg w "$W" "$3" "$CFG" > "$W/private/bad.json"; chmod 600 "$W/private/bad.json"
  if installer preflight --config="$W/private/bad.json" >"$W/out.txt" 2>&1; then cat "$W/out.txt"; fail "$1: expected a refusal"; fi
  grep -q '^Refused:' "$W/out.txt" && grep -qF -- "$2" "$W/out.txt" || { cat "$W/out.txt"; fail "$1: wrong refusal"; }
  pass "refused: $1"
}
refusals() {
  refuse "protected document root" "protected existing installation" '.root=$w+"/production-root"'
  refuse "protected database" "Protected database" '.database.name="latoc_production"'
  refuse "unpinned bundle manifest" "Pinned manifest hash mismatch" '.manifest_sha256=("0"*64)'
}

PHP_CLI_SERVER_WORKERS=4
export PHP_CLI_SERVER_WORKERS
# Stand-in for Apache's rewrites (single main site): real files, else index.php.
cat > "$W/router.php" <<'PHP'
<?php
$root = rtrim( $_SERVER['DOCUMENT_ROOT'], '/' );
$path = urldecode( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
if ( is_dir( $root . $path ) ) { $path = rtrim( $path, '/' ) . '/index.php'; }
if ( is_file( $root . $path ) && ! str_ends_with( $path, '.php' ) ) { return false; }
if ( ! is_file( $root . $path ) ) { $path = '/index.php'; }
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $path;
$_SERVER['SCRIPT_FILENAME'] = $root . $path;
chdir( dirname( $root . $path ) );
require $root . $path;
PHP
"$PHP" -S "127.0.0.1:$PORT" -t "$W/root" "$W/router.php" >"$W/server.log" 2>&1 &
SERVER_PID=$!

# --- 4. Preflight, refusals, install, verify ----------------------------------
installer preflight --config="$CFG" | tee "$W/out.txt"
grep -q '"target":"fresh"' "$W/out.txt" || fail "preflight did not report a fresh target"
pass "preflight: fresh target"
refusals
refuse "unknown nonempty document root" "Unknown nonempty document root" '.root=$w+"/other-root" | .state=$w+"/other-state"'
refuse "tampered WordPress core" "Core source fingerprint mismatch" '.core_source=$w+"/core-tampered"'
refuse "nonempty database" "Database is nonempty" '.database.name="latoc_other"'
[ -z "$(ls -A "$W/root")" ] && [ -z "$(ls -A "$W/state")" ] || fail "a refused preflight wrote something"

installer install --config="$CFG"
installer verify --config="$CFG"
[ "$(jq -r .status "$W/state/installation.json")" = complete ] || fail "receipt status"
[ "$(jq -r .application_commit "$W/state/installation.json")" = "$(release .application_commit)" ] || fail "receipt commit"
[ "$(jq -r .content_version "$W/state/installation.json")" = "$(release .content_profile_version)" ] || fail "receipt content profile"
[ "$(http_code /)" = 200 ] && [ "$(http_code /signin/)" = 200 ] || fail "site pages"
pass "installed and verified from the ZIP"
key_id() { jq -r '.invite_key | .status+" "+.key_id' "$W/state/installation.json"; }
KEY_ID="$(key_id)"
[[ "$KEY_ID" =~ ^ready\ [0-9a-f]{8}$ ]] && [ "$(stat -c %a "$W/state/invite-key.json")" = 600 ] || fail "invitation key not ready or not private"
wp_cli jlife invite-key status | grep -qF "${KEY_ID#ready }" || fail "WordPress reports another invitation key"
pass "the installation made its own invitation key; only its id is shown"

# --- 5. The evaluation content profile ----------------------------------------
primary="$(jq '.days | length' "$PKG"/bundle/*_primary.json)"
parallel="$(jq '.days | length' "$PKG"/bundle/*_supplemental.json)"
count() { wp_cli eval "global \$wpdb; echo (int) \$wpdb->get_var(\"$1\");"; }
[ "$(count "SELECT COUNT(*) FROM {\$wpdb->postmeta} WHERE meta_key='_jlife_reading_day'")" = "$primary" ] || fail "primary plan days"
[ "$(count "SELECT COUNT(*) FROM {\$wpdb->postmeta} WHERE meta_key='_jlife_supplemental'")" = "$parallel" ] || fail "parallel plan days"
[ "$primary" = 104 ] || fail "primary plan is not 104 days"
[ "$(count "SELECT COUNT(*) FROM {\$wpdb->postmeta} WHERE meta_key='_jlife_landing_seed'")" = 2 ] || fail "EN/VI landing pages"
[ "$(count "SELECT COUNT(*) FROM {\$wpdb->postmeta} WHERE meta_key='_jlife_help_seed'")" -ge 2 ] || fail "help pages"
pass "104-day primary plan, parallel plan ($parallel days), EN/VI landing and help pages"
[ "$(wp_cli option get jlife_scripture_native_reader)" = 1 ] || fail "on-page reader off"
wp_cli jlife scripture status | tee "$W/out.txt"
grep -q 'vi: default kt1925 (shows text)' "$W/out.txt" || fail "Vietnamese default is not Kinh Thánh 1925"
day_url="$(wp_cli eval 'echo wp_make_link_relative( get_permalink( get_posts( array( "post_type" => "jlife_reading_day", "numberposts" => 1, "lang" => "" ) )[0] ) );')"
for lang in vi en; do
  curl -fsS -H "Host: $HOST" "http://127.0.0.1:$PORT$day_url?lang=$lang" > "$W/day-$lang.html" || fail "public reading page ($lang)"
  ! grep -qi '<iframe' "$W/day-$lang.html" || fail "a Bible page is framed ($lang)"
done
grep -q 'jls-verse' "$W/day-vi.html" || fail "Kinh Thánh 1925 text not shown"
grep -q 'biblegateway.com' "$W/day-en.html" && ! grep -q 'jls-verse' "$W/day-en.html" || fail "English shows Bible text or has no Bible Gateway link"
# Not the release behavior yet: without an API.Bible key, English (NLT) shows a load error above
# the ERV link. Before a release it must be an intentional KJV link with no error (#331).
pass "Bible display: Kinh Thánh 1925 on the page; English has no Bible text, only a Bible Gateway link; no frames"

# --- 6. Captured mail, .test only ----------------------------------------------
MAIL_LOG="$W/state/mail/messages.jsonl"
touch "$MAIL_LOG"
before="$(wc -l < "$MAIL_LOG")"
wp_cli eval 'exit( wp_mail( "participant@example.test", "LATOC capture test", "synthetic" ) ? 0 : 1 );' || fail "capture mail refused a .test address"
wp_cli eval 'exit( wp_mail( "participant@example.invalid", "LATOC capture test", "synthetic" ) ? 1 : 0 );' || fail "capture mail accepted a non-.test address"
[ "$(wc -l < "$MAIL_LOG")" = $((before + 1)) ] || fail "captured message count"
jq -es 'all(.[]; all(.to[]; endswith(".test")))' "$MAIL_LOG" >/dev/null || fail "non-.test recipient captured"
pass "mail captured to .test addresses only"

# --- 7. An exact rerun changes nothing ------------------------------------------
snapshot() {
  "$PHP" -r 'require $argv[1]; $c=load_configuration($argv[2]); echo json_encode([
    "code"=>tree_hash(inventory($c["root"],["wp-content/uploads"])),
    "uploads"=>is_dir($c["root"]."/wp-content/uploads")?tree_hash(inventory($c["root"]."/wp-content/uploads")):null,
    "photos"=>tree_hash(inventory($c["photos"])), "config"=>hash_file("sha256",$c["_file"]),
    "mail"=>hash_file("sha256",$c["mail_file"]), "data"=>data_fingerprint($c)]), "\n";' "$PKG/tools/installer.php" "$CFG"
  root_sql "$DB" -e "SHOW TABLES"
  root_sql "$DB" -e "CHECKSUM TABLE latoc_posts, latoc_postmeta, latoc_users, latoc_usermeta"
}
S1="$(snapshot)"
installer install --config="$CFG" | tee "$W/out.txt"
grep -q 'Matching completed installation' "$W/out.txt" || fail "rerun did not recognise the completed installation"
S2="$(snapshot)"
[ "$S1" = "$S2" ] || { diff <(echo "$S1") <(echo "$S2") || true; fail "exact rerun changed the installation"; }
[ "$KEY_ID" = "$(key_id)" ] || fail "exact rerun changed the invitation key"
pass "exact rerun changed no code, content, accounts, photos, config or mail policy"

# --- 8. Backup, and refusals against a live installation ----------------------
installer backup --config="$CFG" --name=after-install | tee "$W/out.txt"
sha="$(sed -n 's/.*SHA256: //p' "$W/out.txt")"
[ "$sha" = "$(sha256sum "$W/backups/after-install/manifest.json" | awk '{print $1}')" ] || fail "backup manifest pin"
for f in database.sql wordpress.tar.gz photos.tar.gz state.tar.gz configuration.json mail.json; do
  [ -s "$W/backups/after-install/$f" ] || fail "backup is missing $f"
done
[ ! -e "$W/state/maintenance" ] && [ "$(http_code /)" = 200 ] || fail "site not reopened after backup"
pass "backup complete and site reopened"
refusals
refuse "another installation's ID" "mismatch" '.installation_id="another-installation"'
[ "$S1" = "$(snapshot)" ] || fail "a refusal changed the installation"

# --- 9. Maintenance: upgrade with a later package's files -----------------------
# A later ZIP's bundle/ holds everything `stage` needs. Stand-in for that ZIP: this
# bundle with one more file in one plugin, under a synthetic commit.
NEXT=2222222222222222222222222222222222222222
mkdir -p "$W/next/inputs" "$W/next/jlife-studies"
cp "$PKG"/bundle/* "$W/next/inputs/"
printf '<?php // synthetic later version\n' > "$W/next/jlife-studies/ci-later.php"
(cd "$W/next" && zip -qX "$W/next/inputs/jlife-studies.zip" jlife-studies/ci-later.php)
installer stage --config="$CFG" --inputs="$W/next/inputs" --commit="$NEXT" --output="$W/next/bundle" --candidate="$W/private/candidate.json"
data() { "$PHP" -r 'require $argv[1]; echo json_encode(data_fingerprint(load_configuration($argv[2])));' "$PKG/tools/installer.php" "$CFG"; }
wp_config() { sha256sum "$W/root/wp-config.php" | awk '{print $1}'; }
D1="$(data)"; WPC1="$(wp_config)"
installer upgrade --config="$CFG" --candidate="$W/private/candidate.json" --expect-url="$URL" --expect-installation="$INSTALLATION_ID" \
  --expect-php=8.4 --backup-name=before-upgrade --deploy-ref=package --deploy-sha="$NEXT" | tee "$W/out.txt"
tail -n 1 "$W/out.txt" | jq -e --arg sha "$NEXT" '.result=="upgraded" and .application_commit==$sha' >/dev/null || fail "upgrade result"
[ -f "$W/root/wp-content/plugins/jlife-studies/ci-later.php" ] || fail "the later plugin file is missing"
[ "$D1" = "$(data)" ] && [ "$WPC1" = "$(wp_config)" ] || fail "the upgrade changed data or wp-config.php"
[ -s "$W/backups/before-upgrade/manifest.json" ] && [ ! -e "$W/state/maintenance" ] && [ "$(http_code /)" = 200 ] || fail "upgrade backup or reopening"
installer verify --config="$CFG"
[ "$KEY_ID" = "$(key_id)" ] || fail "the upgrade changed the invitation key"
! grep -qF -- "$(jq -r .key "$W/state/invite-key.json")" "$W/backups/before-upgrade/database.sql" "$W/state/installation.json" "$W/server.log" "$W/out.txt" || fail "the invitation key leaked into a database dump, receipt, log or output"
pass "upgraded from package files alone: verified backup first, data, wp-config.php and invitation key unchanged"
[ "$DECOYS_BEFORE" = "$(decoys)" ] || fail "a protected or unrelated target changed"
pass "protected and unrelated targets untouched"
echo "$PASSES distribution checks passed."
