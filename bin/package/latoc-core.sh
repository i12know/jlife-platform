#!/usr/bin/env bash
# Trusted WordPress core for the LATOC distribution (#331). GPL-2.0-or-later.
#
#   latoc-core.sh pins                                print the pins as JSON
#   latoc-core.sh extract ARCHIVE NEW_DIR INSTALLER   verify ARCHIVE, unpack it, verify the tree
#   latoc-core.sh verify DIR INSTALLER                verify an unpacked tree
#
# INSTALLER is bin/latoc/installer.php, whose own fingerprint function is used.
#
# The pins are reviewed constants, never computed from the build's own download.
# Established 2026-12-08 for 7.1.5 en_US from the official archive:
#   - its SHA1 and MD5 equal the values wordpress.org publishes beside it;
#   - the .zip and .tar.gz hold the same 3,783 files;
#   - all of them match api.wordpress.org/core/checksums/1.0, with none missing or extra;
#   - every file that the WordPress/WordPress mirror also holds at tag 7.1.5
#     (commit 7be93a96) is identical; only the 47 bundled Akismet files are not there.
# For a new WordPress version, repeat those comparisons and change all the pins.
#
# Unpack with tar, not `wp core download`: WP-CLI 2.11 unpacks with PHP's PharData,
# which ignores this archive's PAX headers and cuts off long file names. That, not
# the official checksum list, is why `wp core verify-checksums` failed before.
set -euo pipefail

WP_VERSION=7.1.5
WP_LOCALE=en_US
WP_URL="https://wordpress.org/wordpress-$WP_VERSION.tar.gz"
WP_ARCHIVE_SHA256=053857d980eaee8702c617c685948becb9be2523ba0dcbc98e4dbb2300367c79
WP_TREE_SHA256=faa9128aa01d9af7b3f5891514a39670f4dded43e569d15d92f43e38ef8df79e

die() { echo "ERROR: $*" >&2; exit 1; }
verify() { # DIR INSTALLER
  local tree
  tree="$(php -r 'require $argv[1]; echo tree_hash(inventory($argv[2]));' "$2" "$1")" || die "Cannot fingerprint the WordPress core tree."
  [ "$tree" = "$WP_TREE_SHA256" ] || die "WordPress core tree differs from the pinned fingerprint (got $tree)."
}

case "${1:-}" in
  pins)
    printf '{"version":"%s","locale":"%s","url":"%s","archive_sha256":"%s","core_tree_sha256":"%s"}\n' \
      "$WP_VERSION" "$WP_LOCALE" "$WP_URL" "$WP_ARCHIVE_SHA256" "$WP_TREE_SHA256" ;;
  extract)
    [ $# = 4 ] || die "usage: latoc-core.sh extract ARCHIVE NEW_DIR INSTALLER"
    echo "$WP_ARCHIVE_SHA256  $2" | sha256sum -c --status - || die "WordPress archive differs from the pinned SHA256."
    mkdir "$3"
    tar -xzf "$2" -C "$3" --strip-components=1 --no-same-owner
    verify "$3" "$4" ;;
  verify)
    [ $# = 3 ] || die "usage: latoc-core.sh verify DIR INSTALLER"
    verify "$2" "$3" ;;
  *) die "usage: latoc-core.sh pins|extract|verify" ;;
esac
