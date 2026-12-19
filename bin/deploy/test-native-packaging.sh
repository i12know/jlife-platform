#!/usr/bin/env bash
# The Production bundle carries jlife-mobile and the installer only installs it
# (never activates it). Builds the same tarball the deploy workflow builds and
# checks the plugin files arrive without tests, vendor or composer files.
set -euo pipefail
cd "$(dirname "$0")/../.."
fail() { echo "FAIL: $*" >&2; exit 1; }

grep -Eq '^[[:space:]]+jlife-studies jlife-huddles jlife-challenges jlife-auth jlife-scripture jlife-mobile \\$' .github/workflows/deploy-latoc.yml \
  || fail "deploy-latoc.yml does not bundle jlife-mobile"
grep -q '^INSTALL_ONLY=(jlife-mobile)$' bin/deploy/latoc-remote.sh || fail "latoc-remote.sh does not install jlife-mobile"
grep -q '^PLUGINS=(.*jlife-mobile' bin/deploy/latoc-remote.sh && fail "jlife-mobile must not be in the auto-activated PLUGINS list"
grep -nE 'wp plugin activate .*(jlife-mobile|INSTALL_ONLY)' bin/deploy/latoc-remote.sh && fail "latoc-remote.sh activates jlife-mobile"
# The network refusal must stop the deploy (die) before the run changes anything on an existing site.
refuse="$(grep -n -A1 'is-active "${plugin}" --network' bin/deploy/latoc-remote.sh | grep -m1 -E '^[0-9]+-[[:space:]]+die ' | cut -d- -f1)"
[ -n "$refuse" ] || fail "the network-activation check does not stop the deploy with die"
# ...and before the first change an existing site sees (the per-run config writes).
first_write="$(grep -n 'wp config has JLIFE_PHOTO_DIR' bin/deploy/latoc-remote.sh | cut -d: -f1)"
[ -n "$first_write" ] && [ "$refuse" -lt "$first_write" ] || fail "the network-activation refusal runs after the deploy has started changing the site"

tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
tar -czf "$tmp/b.tgz" -C plugins --exclude=vendor --exclude=tests --exclude='composer.*' \
  --exclude='phpunit.xml*' --exclude='.phpunit.result.cache' jlife-mobile
mkdir "$tmp/x"; tar -xzf "$tmp/b.tgz" -C "$tmp/x"
[ -f "$tmp/x/jlife-mobile/jlife-mobile.php" ] || fail "bundle lacks jlife-mobile.php"
[ -d "$tmp/x/jlife-mobile/includes" ] || fail "bundle lacks includes/"
[ -e "$tmp/x/jlife-mobile/tests" ] && fail "bundle contains tests/"
[ -e "$tmp/x/jlife-mobile/vendor" ] && fail "bundle contains vendor/"
ls "$tmp/x/jlife-mobile" | grep -q '^composer\.' && fail "bundle contains composer files"
echo "OK: jlife-mobile is bundled and installed inactive."
