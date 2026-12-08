<?php
/**
 * TEMPORARY must-use plugin: synthetic audio for the hosted QA demonstration
 * and its transport checks (#391). Never deployed: copied by hand to
 * latoc-qa.vayhub.org and deleted afterwards. Use and removal: qa-audio/README.md.
 *
 * While this file is installed nothing reaches Bible Brain. The plugin's real
 * client runs, but each of its requests is sent to this site instead, where
 * this file answers as Bible Brain would, for audio files that only speak
 * verse references. A request it cannot redirect fails. It accepts only a
 * made-up key starting "MARKER-", because that key lands in QA's access log.
 *
 * Settings come from qa-audio/audio.json (see qa-audio-settings.php), plus:
 * - "token"  64 hex characters; the answering address ignores requests without it
 * - "login"  QA's operator login as "name:password", so this works while QA is closed
 * - "mode"   normal | error | slow (1.5 s a call) | hang (15 s) | die (end the lookup's PHP request midway)
 * Evidence goes to qa-audio/evidence.jsonl, never a URL, key, token or login.
 *
 * @package jlife-scripture
 */

defined( 'ABSPATH' ) || exit;

( static function () {
	$on  = null; // Settings, once everything checks out.
	$net = null; // What cURL reported for the call in flight.

	// First, and whatever the settings say: no request leaves for Bible Brain.
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) use ( &$on, &$net ) {
			global $wpdb;
			if ( false === stripos( $url, 'dbt.io' ) ) {
				return $pre;
			}
			$blocked = new WP_Error( 'jls_qa_audio_blocked', 'Blocked.' );
			$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			if ( null === $on || 0 !== strpos( (string) ( $query['key'] ?? '' ), 'MARKER-' ) ) {
				return $blocked;
			}
			if ( 'die' === $on['mode'] && false !== strpos( $path, '/timestamps/' ) ) {
				exit; // The lookup never gives its slot back itself.
			}
			$args['headers']                  = (array) $args['headers'];
			$args['headers']['X-Jls-Fixture'] = $on['token'];
			if ( '' !== $on['login'] ) {
				$args['headers']['Authorization'] = 'Basic ' . base64_encode( $on['login'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic login.
			}
			$net      = null;
			$started  = microtime( true );
			$response = wp_remote_request( add_query_arg( array_map( 'rawurlencode', array( 'jls_fixture' => $path ) + $query ), home_url( '/' ) ), $args );
			$hooks    = array();
			foreach ( array( 'pre_http_request', 'http_request_args', 'http_api_curl', 'http_response', 'http_api_debug' ) as $hook ) {
				foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $callbacks ) {
					foreach ( $callbacks as $callback ) {
						$f = $callback['function'];
						if ( is_array( $f ) ) {
							$f = ( is_object( $f[0] ) ? get_class( $f[0] ) : $f[0] ) . '::' . $f[1];
						}
						$hooks[ $hook ][] = $f instanceof Closure ? 'closure in ' . basename( (string) ( new ReflectionFunction( $f ) )->getFileName() ) : ( is_string( $f ) ? $f : 'object' );
					}
				}
			}
			$line = array(
				'at'         => gmdate( 'c' ),
				'request'    => getmypid() . '-' . (string) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- set by PHP.
				'sapi'       => PHP_SAPI,
				'mode'       => $on['mode'],
				'call'       => preg_match( '#/(copyright|timestamps)#', $path, $m ) ? $m[1] : 'chapter',
				'ms'         => (int) round( 1000 * ( microtime( true ) - $started ) ),
				'timeout'    => $args['timeout'],
				'result'     => is_wp_error( $response ) ? $response->get_error_code() : wp_remote_retrieve_response_code( $response ),
				'curl'       => $net,
				'sslverify'  => $args['sslverify'],
				'proxy'      => defined( 'WP_PROXY_HOST' ) || getenv( 'http_proxy' ) || getenv( 'https_proxy' ) || getenv( 'HTTPS_PROXY' ) || getenv( 'ALL_PROXY' ) || getenv( 'all_proxy' ),
				'database'   => $wpdb->get_row( 'SELECT CONNECTION_ID() AS id, @@hostname AS host', ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- which session this is.
				'http_hooks' => $hooks,
				'extensions' => implode( ' ', get_loaded_extensions() ),
			);
			$old  = umask( 0077 );
			file_put_contents( $on['folder'] . '/evidence.jsonl', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a private evidence file.
			umask( $old );
			return is_wp_error( $response ) ? $blocked : $response;
		},
		PHP_INT_MAX - 1,
		3
	);

	// And no real recording is offered or named: two synthetic ones, or none.
	$label = array(
		'en' => 'Synthetic test audio. Not a Bible recording.',
		'vi' => 'Âm thanh thử nghiệm. Không phải bản đọc Kinh Thánh.', // DRAFT, for the owner to check.
	);
	add_filter(
		'jlife_scripture_audio_config',
		static function () use ( &$on, $label ) {
			$editions = array();
			foreach ( null === $on ? array() : array( 'nlt' => 'en', 'kt1925' => 'vi' ) as $bible => $lang ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short map.
				$editions[] = array(
					'bible'             => $bible,
					'fileset'           => 'SYNTHETIC-' . strtoupper( $lang ),
					'name'              => $label[ $lang ],
					'books'             => array( 'MAT', 'MRK', 'LUK', 'JHN', 'ACT' ),
					'enabled'           => true,
					'approval_evidence' => 'Synthetic speech made for #391; no recording.',
				);
			}
			return array(
				'terms_url' => home_url( '/?jls_fixture_notice=1' ),
				'editions'  => $editions,
			);
		},
		PHP_INT_MAX
	);

	if ( 'latoc-qa.vayhub.org' !== wp_parse_url( home_url(), PHP_URL_HOST ) || time() >= strtotime( '2026-12-13 08:00:00 UTC' ) || ! defined( 'JLIFE_INSTALL_MAIL' ) ) {
		return;
	}
	$folder = dirname( (string) constant( 'JLIFE_INSTALL_MAIL' ) ) . '/qa-audio';
	$file   = $folder . '/audio.json';
	$audio  = is_file( $file ) && 0 === ( fileperms( $file ) & 0077 ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local private file.
	if ( ! is_array( $audio ) || time() >= (int) strtotime( (string) ( $audio['until'] ?? '' ) ) || true === ( $audio['live'] ?? false )
		|| ! preg_match( '/^[0-9a-f]{64}$/', (string) ( $audio['token'] ?? '' ) ) || ! in_array( $audio['mode'] ?? '', array( 'normal', 'error', 'slow', 'hang', 'die' ), true ) ) {
		return;
	}
	$on = array(
		'folder' => $folder,
		'token'  => $audio['token'],
		'login'  => (string) ( $audio['login'] ?? '' ),
		'mode'   => $audio['mode'],
	);
	define( 'JLS_QA_AUDIO_FIXTURE', true );
	add_action(
		'requests-curl.after_request',
		static function ( $headers, $info = array() ) use ( &$net ) {
			$net = array_intersect_key( (array) $info, array_flip( array( 'scheme', 'ssl_verify_result', 'primary_ip', 'http_version' ) ) );
		},
		10,
		2
	);

	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- a token-protected answer, compared and matched only.
	if ( isset( $_GET['jls_fixture_notice'] ) ) {
		header( 'Content-Type: text/plain; charset=utf-8' );
		exit( implode( "\n", $label ) . "\n" );
	}
	if ( ! isset( $_GET['jls_fixture'] ) ) {
		return;
	}
	$answer = static function ( $status, $body ) {
		http_response_code( $status );
		header( 'Content-Type: application/json' );
		header( 'Cache-Control: no-store' );
		exit( wp_json_encode( $body ) );
	};
	if ( ! hash_equals( $on['token'], (string) ( $_SERVER['HTTP_X_JLS_FIXTURE'] ?? '' ) ) ) {
		$answer( 404, array() );
	}
	if ( 'error' === $on['mode'] ) {
		$answer( 500, array() );
	}
	usleep( array( 'slow' => 1500000, 'hang' => 15000000 )[ $on['mode'] ] ?? 0 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short map.
	if ( ! preg_match( '#/(filesets|timestamps)/SYNTHETIC-(EN|VI)/(?:(copyright)|([A-Z]{3})/(\d+))$#', (string) $_GET['jls_fixture'], $m ) ) {
		$answer( 404, array() );
	}
	// phpcs:enable
	$lang = strtolower( $m[2] );
	if ( '' !== $m[3] ) {
		$answer( 200, array( 'copyright' => array( 'copyright' => $label[ $lang ] ) ) );
	}
	$times = json_decode( (string) file_get_contents( WP_CONTENT_DIR . '/uploads/qa-audio/timings.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
	$name  = "{$lang}-{$m[4]}-{$m[5]}";
	if ( 'slow' === $on['mode'] ) {
		// The deadline check needs any day, the longest too; its audio is not meant to be played.
		$name           = "{$lang}-JHN-1";
		$times[ $name ] = range( 0, 80 );
	}
	if ( ! isset( $times[ $name ] ) ) {
		$answer( 404, array() ); // Only the demonstration's chapter has audio.
	}
	$rows = array();
	foreach ( $times[ $name ] as $verse => $seconds ) {
		$rows[] = array(
			'verse_start' => (string) $verse,
			'timestamp'   => $seconds,
		);
	}
	$answer( 200, array( 'data' => 'timestamps' === $m[1] ? $rows : array( array( 'path' => content_url( "uploads/qa-audio/{$name}.mp3" ) ) ) ) );
} )();
