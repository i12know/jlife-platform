<?php
/**
 * TEMPORARY must-use plugin for the hosted QA audio evaluation (#391). Never
 * deployed: copied by hand to latoc-qa.vayhub.org and deleted afterwards. Use
 * and removal: qa-audio/README.md. No setting or key is in this file.
 *
 * Reads the folder qa-audio/ beside QA's private mail policy, both files 0600:
 * - bible.php   a copy of the API.Bible key file; missing = NLT text is off
 * - audio.json  { "until", "tester", "key", "live" }; missing, unreadable or
 *   out of date = audio is off
 *
 * Audio is on for the one tester only while the synthetic fixture is active.
 * Without the fixture, Bible Brain stays blocked unless "live" is true, which
 * needs the provider's written permission and the owner's separate GO.
 *
 * @package jlife-scripture
 */

defined( 'ABSPATH' ) || exit;

( static function () {
	$live = false;
	// Runs after the fixture's own filter; `false` means nothing has answered yet.
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) use ( &$live ) {
			return false === $pre && ! $live && false !== stripos( $url, 'dbt.io' ) ? new WP_Error( 'jls_qa_audio_blocked', 'Blocked.' ) : $pre;
		},
		PHP_INT_MAX,
		3
	);

	$last_day = strtotime( '2026-12-13 08:00:00 UTC' ); // Midnight Pacific, before the changeover.
	if ( 'latoc-qa.vayhub.org' !== wp_parse_url( home_url(), PHP_URL_HOST ) || time() >= $last_day || ! defined( 'JLIFE_INSTALL_MAIL' ) ) {
		return;
	}
	$private = static fn( $file ) => is_file( $file ) && 0 === ( fileperms( $file ) & 0077 );
	$folder  = dirname( (string) constant( 'JLIFE_INSTALL_MAIL' ) ) . '/qa-audio';

	if ( ! defined( 'JLIFE_APIBIBLE_KEY' ) && $private( $folder . '/bible.php' ) ) {
		require_once $folder . '/bible.php';
	}

	$audio = $private( $folder . '/audio.json' ) ? json_decode( (string) file_get_contents( $folder . '/audio.json' ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local private file.
	if ( ! is_array( $audio ) || ! is_int( $audio['tester'] ?? null ) || ! is_string( $audio['key'] ?? null ) || time() >= (int) strtotime( (string) ( $audio['until'] ?? '' ) ) ) {
		return;
	}
	$fixture = file_exists( __DIR__ . '/qa-audio-fixture.php' );
	$live    = ! $fixture && true === ( $audio['live'] ?? false );
	if ( $live || ( $fixture && defined( 'JLS_QA_AUDIO_FIXTURE' ) ) ) {
		add_filter( 'jlife_scripture_audio_users', static fn() => array( $audio['tester'] ), PHP_INT_MAX );
		add_filter( 'jlife_scripture_audio_key', static fn() => $audio['key'], PHP_INT_MAX );
	}
} )();
