#!/usr/bin/env bash
# Build the portable LATOC distribution ZIP (#331). GPL-2.0-or-later.
#
#   latoc-dist.sh --output=DIR [--app=REPO] [--version=0.1.0] [--run-id=ID]
#                 [--unapproved-test | --evaluation] [--core-archive=FILE]   (a local copy; it must still match the pin)
#
# Three kinds of build: public release (default; needs the public approval),
# --evaluation (one private copy for the invited evaluator; needs its own
# committed approval, never runs on GitHub) and --unapproved-test (never shared).
#
# The application (plugins, installer, seeds, plans, notices) comes from the
# committed HEAD of --app (default: this checkout). The packaging files and the
# content profile come from this checkout. Input files are produced by the
# payload step of .github/workflows/deploy-latoc-qa.yml, run as written, so the
# recipe is not copied here; bin/latoc/ is used unchanged.
#
# Needs: bash, git, php (zip, mysqli not required), jq, curl, zip, unzip.
set -euo pipefail
umask 022

WP_CLI_VERSION=2.11.0
WP_CLI_SHA512=adb12146bab8d829621efed41124dcd0012f9027f47e0228be7080296167566070e4a026a09c3989907840b21de94b7a35f3bfbd5f827c12f27c5803546d1bba
POLYLANG_VERSION=3.9.2
POLYLANG_SHA256=90d695711f642efd942d9b7ce25698827b7332a7b26222dfd21719c300e5f9cb

die() { echo "ERROR: $*" >&2; exit 1; }

HERE="$(cd "$(dirname "$0")" && pwd)"
TOOLING="$(cd "$HERE/../.." && pwd)"
APP="$TOOLING"; OUT=""; VERSION=0.1.0; RUN_ID=local; UNAPPROVED_TEST=0; EVALUATION=0; CORE_ARCHIVE=""
for arg in "$@"; do
  case "$arg" in
    --app=*) APP="${arg#*=}" ;;
    --output=*) OUT="${arg#*=}" ;;
    --version=*) VERSION="${arg#*=}" ;;
    --run-id=*) RUN_ID="${arg#*=}" ;;
    --unapproved-test) UNAPPROVED_TEST=1 ;;
    --evaluation) EVALUATION=1 ;;
    --core-archive=*) CORE_ARCHIVE="${arg#*=}" ;;
    *) die "Unknown argument: $arg" ;;
  esac
done
[ -n "$OUT" ] || die "Give --output=DIR."
[ "$UNAPPROVED_TEST$EVALUATION" != 11 ] || die "--evaluation cannot be combined with --unapproved-test."
# This repository is public: a build log or artifact there is public too.
[ "$EVALUATION" = 0 ] || [ -z "${GITHUB_ACTIONS:-}" ] || die "An evaluation build is made by hand, never on GitHub."
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || die "Version must look like 0.1.0."
for tool in git php jq curl zip unzip sha256sum sha512sum; do command -v "$tool" >/dev/null || die "Missing tool: $tool"; done

COMMIT="$(git -C "$APP" rev-parse --verify HEAD)"
TOOLING_COMMIT="$(git -C "$TOOLING" rev-parse --verify HEAD)"
mkdir -p "$OUT"; OUT="$(cd "$OUT" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT
mkdir -p "$W/src" "$W/stage" "$W/cli"
# Exactly the committed files: nothing untracked or edited in the checkout.
git -C "$APP" archive --format=tar HEAD | tar -xf - -C "$W/src"

# --- Content profile and its rights gate -------------------------------------
PROFILE="$TOOLING/profiles/latoc-evaluation.json"
CORE_VERSION="$(jq -r '.core' "$W/src/.wp-env.json" | sed 's/.*#//')"
[ "$(jq -r .core_version "$PROFILE")" = "$CORE_VERSION" ] || die "Profile core_version differs from the application's WordPress pin $CORE_VERSION."
cp "$PROFILE" "$W/profile.json"
# An approval covers the content of its own commit only, so both must be the same commit.
approval_commit() {
  [ -z "$(git -C "$TOOLING" status --porcelain)" ] || die "The packaging checkout has uncommitted changes; this build needs a committed approval."
  [ "$COMMIT" = "$TOOLING_COMMIT" ] || die "The content approval is in commit $TOOLING_COMMIT, but the application is $COMMIT. This build needs the same commit."
}
if [ "$UNAPPROVED_TEST" = 1 ]; then
  APPROVED=false; KIND=unapproved-test; SUFFIX=-UNAPPROVED-TEST
  # The assembler and installer require approval; flipped in this test copy only.
  jq '.approved_for_this_deployment=true' "$PROFILE" > "$W/profile.json"
elif [ "$EVALUATION" = 1 ]; then
  # Its own approval: it neither needs nor gives the public one.
  APPROVED=false; KIND=evaluation; SUFFIX=-EVALUATION
  jq -e '.approved_for_private_evaluation==true and ((.private_evaluation_terms // "") | length > 0)' "$PROFILE" >/dev/null \
    || die "The content profile is not approved for private evaluation (#331)."
  approval_commit
  jq '.approved_for_this_deployment=true' "$PROFILE" > "$W/profile.json"
else
  # A build that may be shared: public redistribution is its own approval.
  APPROVED=true; KIND=public; SUFFIX=""
  jq -e '.approved_for_this_deployment==true and .public_redistribution_approved==true' "$PROFILE" >/dev/null \
    || die "The content profile is not approved for public redistribution (#331). Without it only --evaluation (private) and --unapproved-test (never shared) builds are possible."
  ! jq -r .rights_review "$PROFILE" | grep -qE 'PENDING|OWNER TO CONFIRM' || die "Profile is marked approved but rights_review still holds a placeholder."
  ! grep -q 'OWNER TO CONFIRM' "$HERE/CONTENT-NOTICE.md" || die "CONTENT-NOTICE.md still holds an OWNER TO CONFIRM placeholder."
  approval_commit
fi

# --- Pinned downloads --------------------------------------------------------
WP_CLI_URL="https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar"
curl -fsSL -o "$W/cli/wp-cli.phar" "$WP_CLI_URL"
echo "$WP_CLI_SHA512  $W/cli/wp-cli.phar" | sha512sum -c --quiet - || die "WP-CLI differs from the pinned SHA512."
# WordPress: reviewed pins, checked before anything is assembled (see latoc-core.sh).
CORE_PINS="$(bash "$HERE/latoc-core.sh" pins)"
[ "$(jq -r .version <<<"$CORE_PINS")" = "$CORE_VERSION" ] || die "latoc-core.sh has no pins for WordPress $CORE_VERSION."
if [ -z "$CORE_ARCHIVE" ]; then
  CORE_ARCHIVE="$W/wordpress.tar.gz"
  curl -fsSL -o "$CORE_ARCHIVE" "$(jq -r .url <<<"$CORE_PINS")"
fi
bash "$HERE/latoc-core.sh" extract "$CORE_ARCHIVE" "$W/core" "$W/src/bin/latoc/installer.php"
php -d memory_limit=512M "$W/cli/wp-cli.phar" core verify-checksums --path="$W/core" || die "WordPress core does not match wordpress.org's checksum list."

# --- Inputs: the QA workflow's payload step, unchanged ------------------------
RECIPE="$(awk '
  /^      - name: Build the upgrade payload$/ { step = 1; next }
  step && /^        run: \|$/ { body = 1; next }
  body && /^          / { print substr($0, 11); next }
  body && /^$/ { print; next }
  body { exit }
' "$TOOLING/.github/workflows/deploy-latoc-qa.yml")"
grep -q 'zip -qrX' <<<"$RECIPE" && grep -qF 'P="$RUNNER_TEMP/payload"' <<<"$RECIPE" \
  || die "Cannot find the payload recipe in deploy-latoc-qa.yml (step renamed or changed?)."
(cd "$W/src" && RUNNER_TEMP="$W" GITHUB_ENV="$W/github-env" bash -c "$RECIPE" >/dev/null)
INPUTS="$W/payload/inputs"
curl -fsSL -o "$INPUTS/polylang.$POLYLANG_VERSION.zip" "https://downloads.wordpress.org/plugin/polylang.$POLYLANG_VERSION.zip"
echo "$POLYLANG_SHA256  $INPUTS/polylang.$POLYLANG_VERSION.zip" | sha256sum -c --quiet - || die "Polylang differs from the pinned SHA256."
cp "$HERE/latoc-eval-defaults.php" "$INPUTS/"
php -r 'require $argv[1]; atomic_json($argv[2]."/manifest.json",["commit"=>$argv[3],"files"=>inventory($argv[2],["manifest.json"])]);' \
  "$W/src/bin/latoc/installer.php" "$INPUTS" "$COMMIT"

# --- Stage -------------------------------------------------------------------
NAME="latoc-portable-$VERSION$SUFFIX"
STAGE="$W/stage/$NAME"
mkdir -p "$STAGE/tools" "$STAGE/templates"
php "$W/src/bin/latoc/assemble.php" "$INPUTS" "$W/core" "$W/profile.json" "$STAGE/bundle" >/dev/null
for f in installer assemble wordpress runtime; do cp "$W/src/bin/latoc/$f.php" "$STAGE/tools/"; done
cp "$W/src/bin/latoc/config.example.json" "$W/src/bin/latoc/mail.example.json" "$STAGE/templates/"
cp "$W/src/LICENSE" "$W/src/THIRD_PARTY_NOTICES.md" "$STAGE/"
cp "$HERE/README-FIRST.md" "$HERE/CONTENT-NOTICE.md" "$STAGE/"
cp "$TOOLING/docs/latoc-operator-guide.md" "$STAGE/OPERATOR-GUIDE.md"
cp "$TOOLING/docs/latoc-evaluator-acceptance.md" "$STAGE/EVALUATOR-ACCEPTANCE.md"

[ "$(jq -r .core_sha256 "$STAGE/bundle/manifest.json")" = "$(jq -r .core_tree_sha256 <<<"$CORE_PINS")" ] || die "The bundle manifest does not hold the pinned core fingerprint."
read -r INSTALLER_VERSION INSTALLER_SHA < <(php -r 'require $argv[1]; echo LATOC_INSTALLER_VERSION, " ", installer_hash(), "\n";' "$STAGE/tools/installer.php")
jq -n \
  --arg version "$VERSION" --arg kind "$KIND" --argjson approved "$APPROVED" --arg commit "$COMMIT" --arg tooling "$TOOLING_COMMIT" \
  --arg installer_version "$INSTALLER_VERSION" --arg installer_sha "$INSTALLER_SHA" \
  --arg manifest_sha "$(sha256sum "$STAGE/bundle/manifest.json" | awk '{print $1}')" \
  --argjson core "$CORE_PINS" \
  --arg cli_version "$WP_CLI_VERSION" --arg cli_url "$WP_CLI_URL" --arg cli_sha "$WP_CLI_SHA512" \
  --arg polylang_version "$POLYLANG_VERSION" --arg polylang_sha "$POLYLANG_SHA256" \
  --arg profile "$(jq -r .version "$PROFILE")" --arg run "$RUN_ID" \
  '{format:1, name:"latoc-portable", version:$version, build_kind:$kind,
    public_redistribution_approved:$approved,
    application_commit:$commit, tooling_commit:$tooling,
    installer:{version:$installer_version, code_sha256:$installer_sha},
    bundle_manifest_sha256:$manifest_sha,
    wordpress:$core,
    wp_cli:{version:$cli_version, url:$cli_url, sha512:$cli_sha},
    polylang:{version:$polylang_version, sha256:$polylang_sha},
    content_profile_version:$profile, build_run_id:$run}' > "$STAGE/RELEASE.json"

find "$STAGE" -type d -exec chmod 755 {} +
find "$STAGE" -type f -exec chmod 644 {} +
(cd "$STAGE" && find . -type f ! -name SHA256SUMS | sed 's|^\./||' | LC_ALL=C sort | xargs -d '\n' sha256sum > SHA256SUMS)

bash "$HERE/latoc-scan.sh" "$STAGE"

rm -f "$OUT/$NAME.zip"
(cd "$W/stage" && zip -qrX "$OUT/$NAME.zip" "$NAME")
(cd "$OUT" && sha256sum "$NAME.zip" > "$NAME.zip.sha256")
echo "Built $OUT/$NAME.zip"
echo "Application commit: $COMMIT"
cat "$OUT/$NAME.zip.sha256"
