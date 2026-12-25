<?php
/**
 * LATOC evaluation profile defaults (#331). GPL-2.0-or-later.
 *
 * A profile seed script, run once by the installer's content phase through
 * `wp eval-file`. Imports the shipped public-domain Kinh Thánh 1925 text and
 * turns the on-page Scripture reader on, so Bible Gateway pages are linked,
 * never framed. English opens as King James Version links on Bible Gateway, on
 * this kind of installation only. No API keys are set: versions that need one are
 * offered once the operator saves a key of their own.
 *
 * @package jlife-platform
 */

// phpcs:disable WordPress -- install-time script, not plugin code.

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}
if ( ! function_exists( 'jlife_scripture_import_dataset' ) ) {
	WP_CLI::error( 'jlife-scripture is not active on this site.' );
}

jlife_scripture_install_tables();
$result = jlife_scripture_import_dataset( 'vie1934' );
if ( is_wp_error( $result ) ) {
	WP_CLI::error( $result->get_error_message() );
}
update_option( 'jlife_scripture_native_reader', '1' );
update_option( 'jlife_scripture_english_default', 'kjv' );
if ( 'kjv' !== ( jlife_scripture_default_version( 'en' )['key'] ?? '' ) ) {
	WP_CLI::error( 'The English default did not become King James Version links.' );
}
WP_CLI::log( 'Kinh Thánh 1925 ' . $result['status'] . '; on-page reader on; English opens KJV links.' );
