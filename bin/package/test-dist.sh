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
SERVER2_PID=""

cleanup() { [ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null || true; [ -n "$SERVER2_PID" ] && kill "$SERVER2_PID" 2>/dev/null || true; }
trap cleanup EXIT
fail() { echo "FAIL: $*" >&2; [ -f "$W/server.log" ] && { grep -vE " (Accepted|Closing)$" "$W/server.log" | tail -n 20; } >&2; exit 1; }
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
[ "$(release .fluent_smtp.sha256)" = "$(sha256sum "$PKG/bundle/fluent-smtp.$(release .fluent_smtp.version).zip" | awk '{print $1}')" ] || fail "RELEASE.json FluentSMTP hash"
[ "$(release .installer.code_sha256)" = "$("$PHP" -r 'require $argv[1]; echo installer_hash();' "$PKG/tools/installer.php")" ] || fail "RELEASE.json installer hash"
for f in OPERATOR-GUIDE EVALUATOR-ACCEPTANCE CONTENT-NOTICE README-FIRST; do [ -s "$PKG/$f.md" ] || fail "$f.md is missing"; done
if [[ "$ZIP" != *UNAPPROVED-TEST* ]]; then ! grep -q 'OWNER TO CONFIRM' "$PKG/CONTENT-NOTICE.md" || fail "a shareable package still has open rights placeholders"; fi
pass "RELEASE.json matches the shipped files; guide and notices included"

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
cp "$W/cli/wp-cli.phar" "$W/wp-cli.phar"
refuse "WP-CLI in a folder that contains the document root" "Keep wp-cli.phar in a folder of its own" '.wp_cli=$w+"/wp-cli.phar"'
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
page() { curl -fsS -H "Host: $HOST" "http://127.0.0.1:$PORT$1"; }
page "$day_url?lang=vi" > "$W/day-vi.html" || fail "public reading page (vi)"
grep -q 'jls-verse' "$W/day-vi.html" && ! grep -qi '<iframe' "$W/day-vi.html" || fail "Kinh Thánh 1925 text not shown, or framed"
# English: every plan day is an intentional KJV link, never a load error or another version's link.
wp_cli eval 'foreach ( get_posts( array( "post_type" => "jlife_reading_day", "numberposts" => -1, "lang" => "" ) ) as $p ) { echo wp_make_link_relative( get_permalink( $p ) ), "\n"; }' > "$W/days.txt"
[ "$(wc -l < "$W/days.txt")" = "$primary" ] || fail "reading pages"
while IFS= read -r url; do
  page "$url?lang=en" > "$W/day-en.html" || fail "public reading page $url (en)"
  passages="$(grep -o 'class="jls-passage"' "$W/day-en.html" | wc -l)"; links="$(grep -oE 'biblegateway\.com/passage/[^"]*version=KJV"' "$W/day-en.html" | wc -l)"
  [ "$passages" -ge 1 ] && [ "$links" = "$passages" ] || fail "$url: $passages passages but $links KJV links"
  ! grep -qE 'version=(ERV|NLT)|could not be loaded|jls-verse|<iframe' "$W/day-en.html" || fail "$url: English shows Bible text, a frame, a load error or another version"
done < "$W/days.txt"
pass "Bible display: Kinh Thánh 1925 on the page; all $primary English days are KJV links on Bible Gateway, with no load error and no frame"

# --- 6. Captured mail, .test only ----------------------------------------------
MAIL_LOG="$W/state/mail/messages.jsonl"
touch "$MAIL_LOG"
before="$(wc -l < "$MAIL_LOG")"
wp_cli eval 'exit( wp_mail( "participant@example.test", "LATOC capture test", "synthetic" ) ? 0 : 1 );' || fail "capture mail refused a .test address"
wp_cli eval 'exit( wp_mail( "participant@example.invalid", "LATOC capture test", "synthetic" ) ? 1 : 0 );' || fail "capture mail accepted a non-.test address"
[ "$(wc -l < "$MAIL_LOG")" = $((before + 1)) ] || fail "captured message count"
jq -es 'all(.[]; all(.to[]; endswith(".test")))' "$MAIL_LOG" >/dev/null || fail "non-.test recipient captured"
pass "mail captured to .test addresses only"

# Mail an operator sets up later. Fake credentials; the provider and the SMTP server are stand-ins inside the process.
policy() { jq "$1" "$W/private/mail.json" > "$W/private/mail.tmp"; chmod 600 "$W/private/mail.tmp"; mv "$W/private/mail.tmp" "$W/private/mail.json"; }
[ "$(jq -r .mode "$PKG/templates/mail.example.json")" = blocked ] || fail "the mail template does not start blocked"
[ "$(wp_cli plugin get fluent-smtp --field=status)" = inactive ] || fail "FluentSMTP is not installed inactive"
cat > "$W/mail-test.php" <<'PHP'
<?php
define( 'FLUENTMAIL_SENDINBLUE_API_KEY', 'synthetic-ci-not-a-key' );
$seen = array( 'http' => 0, 'smtp' => array() );
add_filter( 'pre_http_request', function () use ( &$seen ) { ++$seen['http']; return new WP_Error( 'ci', 'no network' ); }, PHP_INT_MAX );
require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
class Ci_Smtp extends PHPMailer\PHPMailer\SMTP { // A server that accepts everything and never connects.
	public $log = array(); private $open = false;
	public function connect( $host, $port = null, $timeout = 30, $options = array() ) { $this->log[] = "$host:$port"; return $this->open = true; }
	public function connected() { return $this->open; }
	public function hello( $host = '' ) { return true; }
	public function startTLS() { return true; }
	public function getServerExt( $name ) { return true; }
	public function authenticate( $username, $password, $authtype = null, $OAuth = null ) { $this->log[] = "login $username"; return true; }
	public function mail( $from ) { $this->log[] = "from $from"; return true; }
	public function recipient( $address, $dsn = '' ) { $this->log[] = "to $address"; return true; }
	public function data( $msg_data ) { return true; }
	public function reset() { return true; }
	public function quit( $close_on_error = true ) { $this->open = false; return true; }
	public function close() { $this->open = false; }
}
$trap = new Ci_Smtp();
add_action( 'phpmailer_init', function ( $mailer ) use ( $trap ) { $mailer->setSMTPInstance( $trap ); } );
$sent = array();
foreach ( array( 'tester@example.test', 'stranger@example.test' ) as $to ) { $sent[] = wp_mail( $to, 'CI', 'synthetic' ); }
echo wp_json_encode( array( 'sent' => $sent, 'http' => $seen['http'], 'smtp' => $trap->log, 'route' => function_exists( 'jlife_mail_transport' ) ) ), "\n";
PHP
mail_test() { wp_cli eval-file "$W/mail-test.php" | tail -n 1; }
none='.sent==[false,false] and .http==0 and .smtp==[]'
wp_cli plugin activate fluent-smtp --quiet
wp_cli option update fluentmail-settings --format=json --quiet '{"connections":{"ci-mock":{"title":"CI mock","provider_settings":{"provider":"sendinblue","sender_name":"Synthetic","sender_email":"sender@example.test","force_from_name":"no","force_from_email":"yes","return_path":"yes","key_store":"wp_config","api_key":""}}},"mappings":{"sender@example.test":"ci-mock"},"misc":{"default_connection":"ci-mock","fallback_connection":"","simulate_emails":"no","log_emails":"no"}}'
policy '.mode="blocked"'
out="$(mail_test)"; jq -e "$none" <<<"$out" >/dev/null || fail "blocked mode sent something: $out"
installer verify --config="$CFG" >/dev/null
pass "FluentSMTP ships inactive; mail stays blocked even with FluentSMTP active and configured"
policy '.mode="delegated"'
out="$(mail_test)"
# Delegated mode needs J-Life's own FluentSMTP route (#200). A build without it must send nothing.
if jq -e '.route' <<<"$out" >/dev/null; then echo "note: this build has J-Life's FluentSMTP route; test-upgrade.sh covers its handoff"
else jq -e "$none" <<<"$out" >/dev/null || fail "delegated mode sent without J-Life's FluentSMTP route: $out"; fi
pass "delegated mode without a selected, ready route sends nothing"
policy '.mode="smtp" | .host="smtp.operator.test" | .port=587 | .encryption="tls" | .username="operator-login" | .password="EXAMPLE-NOT-A-REAL-KEY" | .from_email="office@example.test" | .reply_to="office@example.test"'
if installer verify --config="$CFG" >"$W/out.txt" 2>&1; then fail "operator SMTP accepted while FluentSMTP is active"; fi
wp_cli plugin deactivate fluent-smtp --quiet
installer verify --config="$CFG" >/dev/null
out="$(mail_test)"
jq -e '.sent==[true,false] and .http==0 and .smtp==["smtp.operator.test:587","login operator-login","from office@example.test","to tester@example.test"]' <<<"$out" >/dev/null || fail "operator SMTP: $out"
pass "operator's own SMTP server and login are used, for approved recipients only (stand-in server)"

# --- 6b. The operator's own Scripture provider keys, through the real admin page ----
login() { # JAR LOGIN PASSWORD
  curl -fsS -o /dev/null -c "$1" -H "Host: $HOST" "http://127.0.0.1:$PORT/wp-login.php"
  curl -sS -o /dev/null -b "$1" -c "$1" -H "Host: $HOST" --data-urlencode "log=$2" --data-urlencode "pwd=$3" -d testcookie=1 "http://127.0.0.1:$PORT/wp-login.php"
}
keys_page() { curl -sS -b "$1" -H "Host: $HOST" "http://127.0.0.1:$PORT/wp-admin/admin.php?page=jlife-scripture"; }
# nonce PAGE PROVIDER: from that provider's own form
nonce() { tr -d '\n' < "$1" | grep -oE "name=\"jls_provider\" value=\"$2\">[^>]*name=\"_wpnonce\" value=\"[0-9a-f]+" | grep -oE '[0-9a-f]+$'; }
key_post() { # JAR PROVIDER NONCE DO KEY -> "status location"
  curl -sS -o "$W/post.html" -w '%{http_code} %{redirect_url}' -b "$1" -H "Host: $HOST" -d action=jlife_scripture_credential -d "jls_provider=$2" -d "_wpnonce=$3" -d "jls_do=$4" --data-urlencode "jls_key=$5" "http://127.0.0.1:$PORT/wp-admin/admin-post.php"
}
key_state() { wp_cli eval 'foreach ( array( "apibible", "biblebrain", "youversion" ) as $p ) { echo jlife_scripture_credential_source( $p ), ":", substr( hash( "sha256", jlife_scripture_credential( $p ) ), 0, 8 ), " "; }'; }
short() { printf %s "$1" | sha256sum | cut -c1-8; }
OWNER="$W/private/owner.jar"; OTHER="$W/private/other.jar"
login "$OWNER" ci-owner "$DB_PASS-administrator"
wp_cli user create siteadmin siteadmin@example.test --role=administrator --user_pass="$DB_PASS-site" --quiet
login "$OTHER" siteadmin "$DB_PASS-site"
wp_cli transient delete pll_activation_redirect --quiet # For 30 seconds Polylang sends admins to its setup page.
keys_page "$OWNER" > "$W/keys.html"; keys_page "$OTHER" > "$W/keys-other.html"
grep -q 'id="jls-providers"' "$W/keys.html" && grep -q 'id="jls-providers"' "$W/keys-other.html" || fail "provider key page not reachable"
! grep -q 'name="jls_key"' "$W/keys-other.html" || fail "a site administrator who is not a network administrator sees the key forms"
K1=EXAMPLE-NOT-A-REAL-KEY-1; K2=EXAMPLE-NOT-A-REAL-KEY-2; NONE="$(short '')"
for p in apibible biblebrain youversion; do
  n="$(nonce "$W/keys.html" "$p")"; [ -n "$n" ] || fail "no $p form"
  [ "$(key_post "$OTHER" "$p" "$n" save "$K1" | cut -d' ' -f1)" = 403 ] || fail "$p: saved by someone who may not"
  [ "$(key_post "$OWNER" "$p" 0123456789 save "$K1" | cut -d' ' -f1)" = 403 ] || fail "$p: saved without a valid nonce"
  [ "$(key_state)" = "$(printf "${done_keys:-}")$(for q in apibible biblebrain youversion; do [[ " ${done_list:-} " == *" $q "* ]] || printf 'none:%s ' "$NONE"; done)" ] || fail "$p: a refused save changed a key"
  [[ "$(key_post "$OWNER" "$p" "$n" save "$K1")" == "302 "*"jls_result=saved"* ]] || fail "$p: not saved"
  done_keys="${done_keys:-}page:$(short "$K1") "; done_list="${done_list:-} $p"
done
[ "$(key_state)" = "$done_keys" ] || fail "saved keys are not the ones in use"
keys_page "$OWNER" > "$W/keys.html"
! grep -qF "$K1" "$W/keys.html" && [ "$(grep -o 'name="jls_key" value=""' "$W/keys.html" | wc -l)" = 3 ] || fail "a key is shown on the page"
root_sql "$DB" -e "SELECT option_value FROM latoc_options; SELECT meta_value FROM latoc_sitemeta" > "$W/options.txt"
! grep -qF "$K1" "$W/options.txt" || fail "a key is stored in plain text"
pass "provider keys: saved by the network administrator only, never shown, stored encrypted"
wp_cli eval 'echo implode( " ", array_keys( jlife_scripture_selectable_versions()["en"] ) ), " default=", jlife_scripture_default_version( "en" )["key"];' > "$W/out.txt"
[ "$(cat "$W/out.txt")" = "nlt nkjv csb erv kjv default=kjv" ] || fail "English choices with an API.Bible key: $(cat "$W/out.txt")"
[ "$(wp_cli --exec="define('JLIFE_APIBIBLE_KEY','$K2');" eval 'echo jlife_scripture_credential_source( "apibible" ), ":", substr( hash( "sha256", jlife_scripture_credential( "apibible" ) ), 0, 8 );')" = "server:$(short "$K2")" ] || fail "a server key does not come first"
[[ "$(key_post "$OWNER" apibible "$(nonce "$W/keys.html" apibible)" save "$K2")" == *"jls_result=saved"* ]] || fail "key not replaced"
[[ "$(key_post "$OWNER" youversion "$(nonce "$W/keys.html" youversion)" remove '')" == *"jls_result=removed"* ]] || fail "key not removed"
KEYS="page:$(short "$K2") page:$(short "$K1") none:$NONE "
[ "$(key_state)" = "$KEYS" ] || fail "replacing or removing one key changed another"
pass "provider keys: a server key comes first; replace and remove act on one provider; KJV stays the English default"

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
MAIL1="$(sha256sum "$W/private/mail.json")"
D1="$(data)"; WPC1="$(wp_config)"
installer upgrade --config="$CFG" --candidate="$W/private/candidate.json" --expect-url="$URL" --expect-installation="$INSTALLATION_ID" \
  --expect-php=8.4 --backup-name=before-upgrade --deploy-ref=package --deploy-sha="$NEXT" | tee "$W/out.txt"
tail -n 1 "$W/out.txt" | jq -e --arg sha "$NEXT" '.result=="upgraded" and .application_commit==$sha' >/dev/null || fail "upgrade result"
[ -f "$W/root/wp-content/plugins/jlife-studies/ci-later.php" ] || fail "the later plugin file is missing"
[ "$D1" = "$(data)" ] && [ "$WPC1" = "$(wp_config)" ] || fail "the upgrade changed data or wp-config.php"
[ -s "$W/backups/before-upgrade/manifest.json" ] && [ ! -e "$W/state/maintenance" ] && [ "$(http_code /)" = 200 ] || fail "upgrade backup or reopening"
installer verify --config="$CFG"
[ "$KEY_ID" = "$(key_id)" ] || fail "the upgrade changed the invitation key"
[ "$KEYS" = "$(key_state)" ] || fail "the upgrade changed a provider key"
[ "$MAIL1" = "$(sha256sum "$W/private/mail.json")" ] && [ "$(wp_cli option get fluentmail-settings --format=json | jq -r '.misc.default_connection')" = ci-mock ] \
  && [ "$(wp_cli plugin get fluent-smtp --field=status)" = inactive ] || fail "the upgrade changed the mail settings"
! grep -rqF -e "$K1" -e "$K2" "$W/state/installation.json" "$W/server.log" "$W/backups/before-upgrade/database.sql" "$W/out.txt" || fail "a provider key leaked into a receipt, log or database dump"
! grep -qF -- "$(jq -r .key "$W/state/invite-key.json")" "$W/backups/before-upgrade/database.sql" "$W/state/installation.json" "$W/server.log" "$W/out.txt" || fail "the invitation key leaked into a database dump, receipt, log or output"
pass "upgraded from package files alone: verified backup first, data, wp-config.php, mail settings, invitation and provider keys unchanged"
# --- 10. Restore into a second, empty installation -------------------------------
R="$W/second"; RHOST=latoc-dist-second.test; mkdir -p "$R"/{root,state,photos,backups,private}; chmod 755 "$R/root"
root_sql -e "CREATE DATABASE ${DB}_second; GRANT ALL ON ${DB}_second.* TO '$DB'@'%'"
jq --arg url "http://$RHOST" '.site_url=$url | .mode="blocked"' "$W/private/mail.json" > "$R/private/mail.json"
jq --arg r "$R" --arg url "http://$RHOST" --arg db "${DB}_second" --arg probe "http://127.0.0.1:$((PORT + 5))" '.installation_id+="-second" | .url=$url | .probe_origin=$probe
  | .root=$r+"/root" | .state=$r+"/state" | .photos=$r+"/photos" | .backups=$r+"/backups" | .database.name=$db | .mail_file=$r+"/private/mail.json"' "$CFG" > "$R/private/installation.json"
chmod 600 "$R/private/"*.json
"$PHP" -S "127.0.0.1:$((PORT + 5))" -t "$R/root" "$W/router.php" >"$R/server.log" 2>&1 &
SERVER2_PID=$!
installer backup --config="$CFG" --name=for-restore | tee "$W/out.txt"
sha="$(sed -n 's/.*SHA256: //p' "$W/out.txt")"
D2="$(data)"
installer restore --config="$R/private/installation.json" --source="$W/backups/for-restore" --sha256="$sha"
rwp() { "$PHP" "$W/cli/wp-cli.phar" --path="$R/root" --url="http://$RHOST" "$@"; }
jq -e --arg old "${KEY_ID#ready }" '.status=="complete" and .restore.database_match and .invite_key.status=="ready" and .invite_key.key_id!=$old' "$R/state/installation.json" >/dev/null || fail "restore receipt"
[ "$(rwp user list --format=count)" = "$(wp_cli user list --format=count)" ] && [ "$(rwp post list --post_type=jlife_reading_day --format=count)" = "$primary" ] || fail "restored data"
[ "$(rwp eval 'echo jlife_scripture_credential_saved( "apibible" )["state"], jlife_scripture_credential( "apibible" );')" = unreadable ] || fail "a restored provider key must be reported as unreadable"
code="$(rwp eval 'echo jlife_challenges_hash_invite( "CI-SYNTHETIC-CODE" );')"
[ "$code" != "$(wp_cli eval 'echo jlife_challenges_hash_invite( "CI-SYNTHETIC-CODE" );')" ] || fail "invitations made before a restore were expected to stop working; update the operator guide"
[ "$D2" = "$(data)" ] && [ "$KEY_ID" = "$(key_id)" ] || fail "restore changed the first installation"
pass "restored into a second installation with its own keys; as the guide says, provider keys and invitations must be made again"
# --- 11. The first server is lost: recover the same installation on empty storage --
kill "$SERVER2_PID" 2>/dev/null || true; T="$W/third"; mkdir -p "$T"/{root,state,photos,backups,private}; chmod 755 "$T/root"
jq '.mode="blocked"' "$W/private/mail.json" > "$T/private/mail.json"
# As an operator would: the configuration saved in the backup, with only the new places changed.
jq --arg r "$T" --arg probe "http://127.0.0.1:$((PORT + 6))" '.probe_origin=$probe | .root=$r+"/root" | .state=$r+"/state"
  | .photos=$r+"/photos" | .backups=$r+"/backups" | .mail_file=$r+"/private/mail.json"' "$W/backups/for-restore/configuration.json" > "$T/private/installation.json"
chmod 600 "$T/private/"*.json
"$PHP" -S "127.0.0.1:$((PORT + 6))" -t "$T/root" "$W/router.php" >"$T/server.log" 2>&1 &
SERVER2_PID=$!
twp() { "$PHP" "$W/cli/wp-cli.phar" --path="$T/root" --url="$(jq -r .url "$CFG")" "$@"; }
ID="$(jq -r .installation_id "$CFG")"; URL="$(jq -r .url "$CFG")"
rec() { installer recover --config="$1" --source="$W/backups/for-restore" --sha256="$sha" "${@:2}"; }
no_rec() { local label="$1" want="$2"; shift 2; if rec "$@" >"$W/out.txt" 2>&1; then fail "accepted: $label"; fi; grep -qF "$want" "$W/out.txt" || { cat "$W/out.txt"; fail "$label: wrong reason"; }; [ -z "$(ls -A "$T/state")" ] || fail "$label: something was written"; }
SESSIONS='$t = WP_Session_Tokens::get_instance( 1 ); echo count( $t->get_all() );'
FACTS='echo jlife_challenges_hash_invite( "CI-SYNTHETIC-CODE" ), " ", jlife_scripture_credential_saved( "apibible" )["state"], " ", hash( "sha256", jlife_scripture_credential( "apibible" ) ), " ", count_users()["total_users"], " ", wp_count_posts( "jlife_reading_day" )->publish;'
[ "$(wp_cli eval "$SESSIONS")" -gt 0 ] || fail "the test needs an open sign-in"
facts="$(wp_cli eval "$FACTS")"; [[ "$facts" == *" ok "* ]] || fail "the test needs a saved provider key"
no_rec "recovery over a live installation" "must be fresh and empty" "$CFG" --expect-installation="$ID" --expect-url="$URL"
jq '.installation_id+="-other"' "$T/private/installation.json" > "$T/private/other.json"; chmod 600 "$T/private/other.json"
# Lost for real: the database is gone too. Same name, new and empty.
root_sql -e "DROP DATABASE $DB; CREATE DATABASE $DB"
no_rec "recovery that names no installation" "Name the installation to recover" "$T/private/installation.json"
no_rec "recovery under another installation ID" "belongs to another installation" "$T/private/other.json" --expect-installation="$ID-other" --expect-url="$URL"
if installer restore --config="$T/private/installation.json" --source="$W/backups/for-restore" --sha256="$sha" >"$W/out.txt" 2>&1; then fail "plain restore accepted the same installation ID"; fi
rec "$T/private/installation.json" --expect-installation="$ID" --expect-url="$URL" | tee "$W/out.txt"
! grep -qF "$(jq -r .key "$W/state/invite-key.json")" "$W/out.txt" "$T/state/installation.json" || fail "recovery showed the invitation key"
jq -e --arg id "${KEY_ID#ready }" '.status=="complete" and .restore.same_installation and .restore.independent_salts==false and .invite_key=={status:"ready",key_id:$id}' "$T/state/installation.json" >/dev/null || fail "recovery receipt"
cmp -s "$W/state/salts.json" "$T/state/salts.json" && cmp -s "$W/state/invite-key.json" "$T/state/invite-key.json" || fail "recovery did not keep the matched keys"
[ "$(twp eval "$FACTS")" = "$facts" ] || fail "invitations, provider key or data do not survive recovery"
[ "$(twp eval "$SESSIONS")" = 0 ] || fail "old sign-ins survive recovery"
installer verify --config="$T/private/installation.json"
pass "recovered the same installation on empty storage: invitations and provider keys work, old sign-ins ended; other targets refused"
[ "$DECOYS_BEFORE" = "$(decoys)" ] || fail "a protected or unrelated target changed"
pass "protected and unrelated targets untouched"
echo "$PASSES distribution checks passed."
