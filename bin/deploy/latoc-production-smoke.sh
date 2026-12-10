#!/usr/bin/env bash
set -eu

SITE_URL="${1:?Production HTTPS URL is required}"
temp="$(mktemp -d)"
trap 'rm -rf "$temp"' EXIT

if [ "${2:-}" = '--closed' ]; then
  # A redirect, connection error, or generic server 503 is not the Apache hold.
  code="$(curl -sS --max-time 20 -o "$temp/hold.html" -w '%{http_code}' "$SITE_URL/")"
  echo "Closed-window homepage: HTTP $code (expect 503 with the maintenance message)"
  if [ "$code" != '503' ] || ! grep -Fq 'LATOC maintenance in progress' "$temp/hold.html"; then
    echo 'Expected the LATOC Apache maintenance response. Stop and verify the hold.' >&2
    exit 1
  fi
  echo 'Apache maintenance response verified. Public smoke is pending until reopening.'
  exit 0
fi

: "${2:?Path to the production landing-state file is required}"
code="$(curl -sS -o /dev/null -w '%{http_code}' -L "$SITE_URL/")"
echo "Front page: HTTP $code"
[ "$code" = "200" ]
# Magic links (jlife-bridge) must stay off until #37/#38 (#57).
if curl -sS -L "$SITE_URL/?jlife_token=deploy-probe" | grep -q "Please ask your huddle leader for a new one"; then
  echo "::error::The magic-link route answered; jlife-bridge must be inactive."
  exit 1
fi
echo "Magic-link route: off"

# Public landing pages (#110). They are seeded as DRAFTS and the owner
# publishes them in wp-admin, so what to expect depends on their state.
# The server script writes that state (statuses and slugs, no secrets).
state="$(cat "$2" 2>/dev/null || true)"
val() { printf '%s\n' "$state" | sed -n "s/^$1=//p" | head -n 1; }
en_status="$(val en_status)"; vi_status="$(val vi_status)"
en_slug="$(val en_slug)"; vi_slug="$(val vi_slug)"; front="$(val front)"
echo "Landing pages: EN ${en_status:-unknown}, VI ${vi_status:-unknown}, front page ${front:-unknown}"

# /vi/ must never fail or loop (curl stops after 5 redirects and errors).
vi_code="$(curl -sS -o "$temp/vi.html" -w '%{http_code}' --max-redirs 5 -L "$SITE_URL/vi/")"
echo "/vi/: HTTP $vi_code"
case "$vi_code" in 200|404) ;; *) echo "::error::/vi/ answered HTTP $vi_code"; exit 1 ;; esac

# A draft must not be public, by its slug or through the language URL.
if [ "$en_status" = "draft" ] && [ -n "$en_slug" ]; then
  c="$(curl -sS -o /dev/null -w '%{http_code}' -L "$SITE_URL/$en_slug/")"
  echo "Draft EN page /$en_slug/: HTTP $c (expect 404)"
  [ "$c" = "404" ]
fi
if [ "$vi_status" = "draft" ] && [ -n "$vi_slug" ]; then
  c="$(curl -sS -o /dev/null -w '%{http_code}' -L "$SITE_URL/vi/$vi_slug/")"
  echo "Draft VI page /vi/$vi_slug/: HTTP $c (expect 404)"
  [ "$c" = "404" ]
fi

# Both published and the EN page is the front page: check the pair.
if [ "$en_status" = "publish" ] && [ "$vi_status" = "publish" ] && [ "$front" = "en-landing" ]; then
  curl -sS -L -o "$temp/en.html" "$SITE_URL/"
  [ "$vi_code" = "200" ] || { echo "::error::/vi/ should serve the Vietnamese page"; exit 1; }
  grep -Eq '<html[^>]* lang="vi' "$temp/vi.html" || { echo "::error::/vi/ is not lang=vi"; exit 1; }
  grep -Eq '<html[^>]* lang="en' "$temp/en.html" || { echo "::error::/ is not lang=en"; exit 1; }
  grep -Eq 'hreflang="vi"' "$temp/en.html" || { echo "::error::/ has no hreflang=vi alternate"; exit 1; }
  echo "Landing pair: / is English, /vi/ is Vietnamese, hreflang present"
fi
