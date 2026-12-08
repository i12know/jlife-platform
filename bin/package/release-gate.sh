#!/usr/bin/env bash
# May this commit become a LATOC release draft? (#331) GPL-2.0-or-later.
#   release-gate.sh REPO COMMIT VERSION ACTOR OWNER
# REPO is the checkout holding the packaging files and the content approval; it
# needs the full history of origin/main and its tags. Content rights are
# checked by latoc-dist.sh; CI success is checked by the workflow.
set -euo pipefail
die() { echo "ERROR: $*" >&2; exit 1; }
[ $# = 5 ] || die "usage: release-gate.sh REPO COMMIT VERSION ACTOR OWNER"
[ "$4" = "$5" ] || die "Only the repository owner may start a release run."
[[ "$2" =~ ^[0-9a-f]{40}$ ]] || die "A release needs the full 40-character commit, not a branch or tag."
# First parents only: states main really had, not commits inside a merged branch.
history="$(git -C "$1" rev-list --first-parent refs/remotes/origin/main)"
grep -qx "$2" <<<"$history" || die "The commit is not a reviewed state of main."
# An approval covers the content of its own commit, never older content.
[ "$2" = "$(git -C "$1" rev-parse HEAD)" ] || die "A release must package the same commit that holds the content approval."
! git -C "$1" show-ref --verify --quiet "refs/tags/latoc-portable-v$3" || die "Version $3 is already released."
echo "Release gate passed."
