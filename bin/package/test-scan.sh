#!/usr/bin/env bash
# The distribution safety scan must refuse what it is there for (#331). GPL-2.0-or-later.
# Synthetic values only, assembled at run time so none sits in the repository.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }

fresh() { rm -rf "$W/stage" "$W/src"; mkdir -p "$W/stage/tools" "$W/stage/bundle" "$W/src/jlife-auth"; echo '<?php' > "$W/stage/tools/installer.php"; }
expect() { # LABEL MESSAGE
  if bash "$HERE/latoc-scan.sh" "$W/stage" >"$W/out.txt" 2>&1; then cat "$W/out.txt"; fail "$1: scan passed"; fi
  grep -qF -- "$2" "$W/out.txt" || { cat "$W/out.txt"; fail "$1: wrong reason"; }
  echo "PASS refused: $1"
}

fresh
bash "$HERE/latoc-scan.sh" "$W/stage" >/dev/null || fail "clean tree refused"
echo "PASS clean tree accepted"
fresh; echo x > "$W/stage/bundle/devotional.json"; expect "unlisted file" "not on the allowlist"
fresh; echo x > "$W/stage/bundle/fluent-smtp.2.5.0.zip"; expect "FluentSMTP ZIP" "not on the allowlist"
fresh; printf 'someone@example.%s\n' org >> "$W/stage/tools/installer.php"; expect "real-looking address" "non-.test email"
fresh; printf '$api_%s = "%s";\n' key abcdef0123456789abcdef >> "$W/stage/tools/installer.php"; expect "assigned secret" "secret-shaped"
fresh; printf 'AKIA%s\n' ABCDEFGHIJKLMNOP >> "$W/stage/tools/installer.php"; expect "access key shape" "secret-shaped"
fresh; echo x > "$W/src/jlife-auth/.env"; (cd "$W/src" && zip -qr "$W/stage/bundle/jlife-auth.zip" jlife-auth); expect "hidden file in a plugin ZIP" "unexpected file"
fresh; printf '<?php // someone@example.%s\n' org > "$W/src/jlife-auth/a.php"; (cd "$W/src" && zip -qr "$W/stage/bundle/jlife-auth.zip" jlife-auth); expect "address inside a plugin ZIP" "non-.test email"
