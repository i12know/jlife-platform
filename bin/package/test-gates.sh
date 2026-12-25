#!/usr/bin/env bash
# The core, rights and release gates must refuse what they are there for (#331).
# GPL-2.0-or-later. Needs php, jq, git, curl; downloads the pinned WordPress archive.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
TOOLING="$(cd "$HERE/../.." && pwd)"
INSTALLER="$TOOLING/bin/latoc/installer.php"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
refused() { # LABEL MESSAGE COMMAND...
  local label="$1" message="$2"; shift 2
  if "$@" >"$W/out.txt" 2>&1; then cat "$W/out.txt"; fail "$label: accepted"; fi
  grep -qF -- "$message" "$W/out.txt" || { cat "$W/out.txt"; fail "$label: wrong reason"; }
  echo "PASS refused: $label"
}

# --- WordPress core ------------------------------------------------------------
core() { bash "$HERE/latoc-core.sh" "$@"; }
curl -fsSL -o "$W/good.tar.gz" "$(core pins | jq -r .url)"
core extract "$W/good.tar.gz" "$W/core" "$INSTALLER" || fail "official core refused"
echo "PASS official core accepted"
# A working archive with one changed file, offered to the real builder.
cp -r "$W/core" "$W/wordpress"
echo '// tampered' >> "$W/wordpress/wp-includes/version.php"
tar -czf "$W/tampered.tar.gz" -C "$W" wordpress
refused "tampered core archive (builder)" "archive differs from the pinned SHA256" \
  bash "$HERE/latoc-dist.sh" --output="$W/dist" --unapproved-test --core-archive="$W/tampered.tar.gz"
[ -z "$(find "$W/dist" -type f)" ] || fail "a refused build left a file"
echo "PASS refused build left nothing"
refused "changed core file" "tree differs" core verify "$W/wordpress" "$INSTALLER"
cp "$W/core/wp-includes/version.php" "$W/wordpress/wp-includes/version.php"
core verify "$W/wordpress" "$INSTALLER" || fail "restored core refused"
echo '<?php' > "$W/wordpress/wp-includes/extra.php"
refused "added core file" "tree differs" core verify "$W/wordpress" "$INSTALLER"
rm "$W/wordpress/wp-includes/extra.php" "$W/wordpress/wp-includes/version.php"
refused "missing core file" "tree differs" core verify "$W/wordpress" "$INSTALLER"

# --- Content rights: a release build needs every approval ------------------------
cp -r "$TOOLING" "$W/repo"
rights() { # LABEL MESSAGE DEPLOYMENT PUBLIC REVIEW
  jq --argjson d "$3" --argjson p "$4" --arg r "$5" \
    '.approved_for_this_deployment=$d | .public_redistribution_approved=$p | .rights_review=$r' \
    "$TOOLING/profiles/latoc-evaluation.json" > "$W/repo/profiles/latoc-evaluation.json"
  refused "$1" "$2" bash "$W/repo/bin/package/latoc-dist.sh" --output="$W/dist"
}
rights "release without any approval" "not approved for public redistribution" false false "Synthetic review."
rights "release with evaluation-only approval" "not approved for public redistribution" true false "Synthetic review."
rights "release with a placeholder review" "still holds a placeholder" true true "PENDING"
rights "release with open placeholders in the content notice" "CONTENT-NOTICE.md still holds" true true "Synthetic review."
sed -i 's/OWNER TO CONFIRM/synthetic/g' "$W/repo/bin/package/CONTENT-NOTICE.md"
rights "release with an uncommitted approval" "uncommitted changes" true true "Synthetic review."
git -C "$W/repo" -c user.name=CI -c user.email=ci@example.test -c commit.gpgsign=false commit -qam "Synthetic approval"
refused "approval from another commit" "needs the same commit" \
  bash "$W/repo/bin/package/latoc-dist.sh" --app="$TOOLING" --output="$W/dist"
[ -z "$(find "$W/dist" -type f)" ] || fail "a refused release build left a file"

# --- Private evaluation build: its own approval, never a way to a public one ------
evaluation() { env -u GITHUB_ACTIONS bash "$W/repo/bin/package/latoc-dist.sh" --output="$W/dist" --evaluation "$@"; }
profile() { jq "$1" "$TOOLING/profiles/latoc-evaluation.json" > "$W/repo/profiles/latoc-evaluation.json"; }
commit() { git -C "$W/repo" -c user.name=CI -c user.email=ci@example.test -c commit.gpgsign=false commit -qam "Synthetic change"; }
approve='.approved_for_private_evaluation=true | .private_evaluation_terms="Synthetic terms." | .approved_for_this_deployment=false | .public_redistribution_approved=false'
profile "$approve | .approved_for_private_evaluation=false"; commit
refused "evaluation without its approval" "not approved for private evaluation" evaluation
profile "$approve | del(.private_evaluation_terms)"; commit
refused "evaluation approval without terms" "not approved for private evaluation" evaluation
profile "$approve"
refused "evaluation with an uncommitted approval" "uncommitted changes" evaluation
commit
refused "evaluation of another commit" "needs the same commit" evaluation --app="$TOOLING"
refused "evaluation combined with a test build" "cannot be combined" evaluation --unapproved-test
refused "evaluation build on GitHub" "never on GitHub" env GITHUB_ACTIONS=true bash "$W/repo/bin/package/latoc-dist.sh" --output="$W/dist" --evaluation
refused "public build with only the evaluation approval" "not approved for public redistribution" bash "$W/repo/bin/package/latoc-dist.sh" --output="$W/dist"
# With everything in order it gets past the rights gate, to the next check.
refused "approved evaluation with a tampered core" "archive differs from the pinned SHA256" evaluation --core-archive="$W/tampered.tar.gz"
[ -z "$(find "$W/dist" -type f)" ] || fail "a refused evaluation build left a file"
! grep -qE -- '--evaluation|-EVALUATION' "$TOOLING/.github/workflows/package-latoc.yml" || fail "the GitHub workflow must not know about evaluation builds"
echo "PASS the GitHub workflow has no evaluation build"

# --- Release source --------------------------------------------------------------
G="$W/git"
git init -q "$G"
g() { git -C "$G" -c user.name=CI -c user.email=ci@example.test -c commit.gpgsign=false "$@"; }
g commit -q --allow-empty -m base; old="$(g rev-parse HEAD)"; trunk="$(g symbolic-ref --short HEAD)"
g checkout -q -b topic; g commit -q --allow-empty -m topic; topic="$(g rev-parse HEAD)"
g checkout -q "$trunk"; g merge -q --no-ff -m merge topic; good="$(g rev-parse HEAD)"
g update-ref refs/remotes/origin/main "$good"
g tag latoc-portable-v0.0.1
gate() { bash "$HERE/release-gate.sh" "$G" "$@"; }
gate "$good" 0.0.2 owner owner >/dev/null || fail "state of main refused"
echo "PASS state of main accepted"
refused "someone other than the owner" "Only the repository owner" gate "$good" 0.0.2 other owner
refused "branch name as release source" "full 40-character commit" gate "$trunk" 0.0.2 owner owner
refused "commit that was never main" "not a reviewed state of main" gate "$topic" 0.0.2 owner owner
refused "older state of main" "same commit that holds the content approval" gate "$old" 0.0.2 owner owner
refused "version already released" "already released" gate "$good" 0.0.1 owner owner
