#!/usr/bin/env bash
# Safety scan of a staged LATOC distribution tree (#331). GPL-2.0-or-later.
#   latoc-scan.sh STAGE_DIRECTORY
# Fails on any path outside the allowlist, any secret-shaped string and any
# email address outside the reserved .test domain. Software notices and the
# SHA256-pinned third-party Polylang and FluentSMTP ZIPs are not content-scanned.
# Needs bash, grep, find and unzip.
set -euo pipefail
export LC_ALL=C

STAGE="$(cd "${1:?usage: latoc-scan.sh STAGE_DIRECTORY}" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
BAD=0
violation() { echo "VIOLATION: $*" >&2; BAD=1; }

PLUGINS='jlife-(studies|huddles|challenges|auth|scripture)'
ALLOWED=(
  '(README-FIRST|OPERATOR-GUIDE|EVALUATOR-ACCEPTANCE|CONTENT-NOTICE)\.md|RELEASE\.json|SHA256SUMS|LICENSE|THIRD_PARTY_NOTICES\.md'
  'tools/(installer|assemble|wordpress|runtime)\.php'
  'templates/(config|mail)\.example\.json'
  "bundle/$PLUGINS\\.zip"
  'bundle/polylang\.3\.9\.2\.zip'
  'bundle/fluent-smtp\.2\.5\.0\.zip'
  'bundle/latoc-(landing|landing-content|eval-defaults)\.php'
  'bundle/2026-12-20_life-and-teachings-of-jesus_primary\.json'
  'bundle/2026-12-20_harmony-parallel_supplemental\.json'
  'bundle/(LICENSE|THIRD_PARTY_NOTICES\.md|profile\.json|manifest\.json)'
)
PATTERN="^($(IFS='|'; echo "${ALLOWED[*]}"))\$"

while IFS= read -r path; do
  [[ "$path" =~ $PATTERN ]] || violation "path not on the allowlist: $path"
done < <(cd "$STAGE" && find . -mindepth 1 ! -type d | sed 's|^\./||')

# First-party plugin ZIPs: only runtime file types, then scan their contents.
for zip in "$STAGE"/bundle/jlife-*.zip; do
  [ -f "$zip" ] || continue
  name="$(basename "$zip" .zip)"
  while IFS= read -r member; do
    case "$member" in */) continue ;; esac
    [[ "$member" =~ ^$name/([A-Za-z0-9_][A-Za-z0-9_.-]*/)*([A-Za-z0-9_][A-Za-z0-9_.-]*\.(php|json|css|js|md|txt|tsv|png|svg|po|mo|pot)|\.gitkeep)$ ]] \
      || violation "unexpected file in $name.zip: $member"
    case "$member" in */tests/*|*/vendor/*|*/composer.*) violation "development file in $name.zip: $member" ;; esac
  done < <(unzip -Z1 "$zip")
  unzip -q "$zip" -d "$TMP/zips"
done

SECRETS=(
  -e '-----BEGIN [A-Z ]*PRIVATE KEY-----'
  -e 'AKIA[0-9A-Z]{16}'
  -e 'gh[pousr]_[A-Za-z0-9]{30,}'
  -e 'github_pat_[A-Za-z0-9_]{40,}'
  -e 'x(keysib|smtpsib)-[A-Za-z0-9-]{20,}'
  -e 'sk-[A-Za-z0-9_-]{32,}'
  -e 'AIza[0-9A-Za-z_-]{35}'
)
# A literal value assigned to a secret-sounding key (any letter case).
ASSIGNED="(password|passwd|api[_-]?key|secret|token)[\"']?[[:space:]]*(=>|=|:)[[:space:]]*[\"'][A-Za-z0-9+/_.=-]{12,}[\"']"
EMAIL='[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}'
roots=("$STAGE")
[ -d "$TMP/zips" ] && roots+=("$TMP/zips")
# -I skips binary files; ZIPs are binary and are scanned from their extraction.
scan() { grep -rIohE --exclude=LICENSE --exclude=LICENSE.txt --exclude=THIRD_PARTY_NOTICES.md "$@" "${roots[@]}" || true; }
files_with() { grep -rIliF -- "$1" "${roots[@]}" | sed -e "s|^$STAGE/||" -e "s|^$TMP/zips/|plugin: |" | tr '\n' ' '; }

# Placeholders in the shipped example templates are not secrets.
while IFS= read -r hit; do
  [ -n "$hit" ] || continue
  violation "secret-shaped string in: $(files_with "$hit")" # never print the value
done < <({ scan "${SECRETS[@]}"; scan -i -e "$ASSIGNED"; } | grep -vE "[\"']REPLACE-WITH-[A-Z-]+[\"']\$" | sort -u)

while IFS= read -r address; do
  [ -n "$address" ] || continue
  violation "non-.test email address in: $(files_with "$address")"
done < <(scan -e "$EMAIL" | grep -viE '\.test$' | sort -u)

[ "$BAD" = 0 ] || { echo "Safety scan FAILED." >&2; exit 1; }
echo "Safety scan passed."
