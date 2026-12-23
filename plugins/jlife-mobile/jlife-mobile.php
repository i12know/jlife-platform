<?php
/**
 * Plugin Name:       J-Life Participant API (native app pilot)
 * Plugin URI:        https://github.com/i12know/jlife-platform
 * Description:       Opt-in participant API for a native reading-campaign client: app-only email-code sign-in, a one-hour site-scoped session, today or a selected opened day, private drafts, explicit submit and a signed receipt. Inert unless enabled in this site's private configuration.
 * Version:           0.3.0-proposed
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Requires Plugins:  jlife-auth, jlife-challenges, jlife-huddles
 * Author:            J-Life Platform contributors, from an original candidate by DBL
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       jlife-mobile
 * Domain Path:       /languages
 *
 * Provenance: adapted, with AI assistance, from the RPers integration review
 * candidate by DBL (RPers 063a287, which contains eb468b1; credited as "DBL"
 * at the author's request). The route set and selected-day design are
 * derived from it. See plugins/jlife-mobile/README.md ("Provenance and
 * licence"). Not a supported API.
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/gate.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/refresh.php';
require_once __DIR__ . '/includes/history.php';
require_once __DIR__ . '/includes/receipt.php';
require_once __DIR__ . '/includes/day.php';
require_once __DIR__ . '/includes/write.php';
require_once __DIR__ . '/includes/routes.php';

add_action( 'init', 'jlife_mobile_load_textdomain' );

/**
 * Load the plugin text domain for translation.
 */
function jlife_mobile_load_textdomain() {
	load_plugin_textdomain( 'jlife-mobile', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}
