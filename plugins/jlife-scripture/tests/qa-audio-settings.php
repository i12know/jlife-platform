<?php
/**
 * TEMPORARY must-use plugin for the hosted QA audio evaluation (#391). Never
 * deployed: copied by hand to latoc-qa.vayhub.org and deleted afterwards, with
 * the private files it reads. Steps: qa-audio/README.md. No key is in this file.
 *
 * Reads the folder qa-audio/ (0700) beside QA's private mail policy, files 0600:
 * - audio.json  { "until", "tester", "key", "live" }; missing, wrong or out of
 *   date = everything here is off
 * - bible.php   a temporary copy of the API.Bible key file, for the NLT text
 *
 * Audio is on for the one tester in two cases only: the synthetic fixture is
 * active, or the fixture is gone, "live" is true and the key is a real one (not
 * blank, not a marker). "live" needs the owner's separate GO. It offers two
 * recordings: NLT her.BIBLE, and for Kinh Thánh 1925 the Vietnamese Old Version,
 * which the owner chose for this evaluation on 2026-12-08 and which stays off in
 * data/audio-editions.json. Otherwise Bible Brain is blocked.
 *
 * "live": "admin" is the same, but the key and who may listen (testers or all
 * enrolled participants) come from J-Life → Scripture instead of this file, and
 * Bible Brain stays blocked until a real key is saved there.
 *
 * @package jlife-scripture
 */

defined( 'ABSPATH' ) || exit;

( static function () {
	$live  = false;
	$admin = false;
	// Runs after the fixture's own filter; `false` means nothing has answered yet.
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) use ( &$live, &$admin ) {
			$open = $live || ( $admin && function_exists( 'jlife_scripture_audio_real_key' ) && '' !== jlife_scripture_audio_real_key( jlife_scripture_audio_key() ) );
			return false === $pre && ! $open && false !== stripos( $url, 'dbt.io' ) ? new WP_Error( 'jls_qa_audio_blocked', 'Blocked.' ) : $pre;
		},
		PHP_INT_MAX,
		3
	);

	// Only this site, before the changeover (midnight Pacific, December 13).
	if ( 'https://latoc-qa.vayhub.org' !== untrailingslashit( home_url() ) || time() >= strtotime( '2026-12-13 08:00:00 UTC' )
		|| ! defined( 'JLIFE_INSTALL_MAIL' ) || ! defined( 'JLIFE_INSTALL_STATE' ) || ! defined( 'JLIFE_PHOTO_DIR' ) ) {
		return;
	}
	// Owner-only, and outside the web root and what the installer's backups copy.
	$folder = (string) realpath( dirname( (string) constant( 'JLIFE_INSTALL_MAIL' ) ) . '/qa-audio' );
	if ( '' === $folder || 0 !== ( fileperms( $folder ) & 0077 ) ) {
		return;
	}
	foreach ( array( ABSPATH, constant( 'JLIFE_INSTALL_STATE' ), constant( 'JLIFE_PHOTO_DIR' ) ) as $root ) {
		$root = realpath( (string) $root );
		if ( false === $root || 0 === strpos( $folder . '/', rtrim( $root, '/' ) . '/' ) ) {
			return;
		}
	}
	$private = static fn( $file ) => is_file( $file ) && 0 === ( fileperms( $file ) & 0077 );
	$audio   = $private( $folder . '/audio.json' ) ? json_decode( (string) file_get_contents( $folder . '/audio.json' ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local private file.
	if ( ! is_array( $audio ) || ! is_int( $audio['tester'] ?? null ) || ! is_string( $audio['key'] ?? null ) || time() >= (int) strtotime( (string) ( $audio['until'] ?? '' ) ) ) {
		return;
	}
	if ( ! defined( 'JLIFE_APIBIBLE_KEY' ) && $private( $folder . '/bible.php' ) ) {
		require_once $folder . '/bible.php';
	}

	// Cleaned once, as the app's client would, so what is checked is what is sent.
	$key   = trim( $audio['key'] );
	$gone  = ! file_exists( __DIR__ . '/qa-audio-fixture.php' );
	$live  = true === ( $audio['live'] ?? false ) && preg_match( '/^(?!MARKER-)[!-~]+$/iD', $key ) && $gone;
	$admin = 'admin' === ( $audio['live'] ?? false ) && $gone;
	if ( $live || $admin ) {
		add_filter(
			'jlife_scripture_audio_config',
			static function ( $config ) {
				$offered = array();
				foreach ( (array) ( $config['editions'] ?? array() ) as $e ) {
					if ( 'VIEVOVN2DA' === ( $e['fileset'] ?? '' ) ) {
						$e['enabled']           = true;
						$e['approval_evidence'] = 'Owner decision of 2026-12-08, hosted QA evaluation only (#391).';
					}
					if ( in_array( $e['fileset'] ?? '', array( 'ENGNLHN1DA', 'VIEVOVN2DA' ), true ) ) {
						$offered[] = $e;
					}
				}
				$config['editions'] = $offered;
				return $config;
			},
			PHP_INT_MAX
		);
	}
	if ( $live || apply_filters( 'jls_qa_audio_fixture', false ) ) {
		add_filter( 'jlife_scripture_audio_mode', static fn() => 'testers', PHP_INT_MAX ); // This file's tester only, whatever the page says.
		add_filter( 'jlife_scripture_audio_users', static fn() => array( $audio['tester'] ), PHP_INT_MAX );
		add_filter( 'jlife_scripture_audio_key', static fn() => $key, PHP_INT_MAX );
	}
} )();
