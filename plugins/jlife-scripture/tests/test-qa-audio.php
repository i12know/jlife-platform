<?php
/**
 * The temporary hosted QA audio files (#391): off and blocking Bible Brain
 * anywhere else; the fixture's login goes only to the QA address; real mode
 * offers the two chosen recordings with their own names and notices.
 *
 * @package jlife-scripture
 */

/**
 * QA evaluation files.
 */
class Test_Qa_Audio extends Jlife_Scripture_TestCase {

	const ORIGIN = 'https://latoc-qa.vayhub.org';
	const BRAIN  = Jlife_Scripture_BibleBrain_Audio_Source::BASE;
	const MADEUP = 'made-up-real-key-0123456789';

	/**
	 * Requests that would have left, as [ url, args ].
	 *
	 * @var array
	 */
	private $sent = array();

	/**
	 * Stand in for the QA host: its address, and its private folders in a temporary place.
	 *
	 * @param array $audio  Changes to audio.json.
	 * @param int   $mode   Its permissions.
	 * @param bool  $backup Put the private folder inside the installer's state folder.
	 * @return string The private place.
	 */
	private function qa_host( $audio = array(), $mode = 0600, $backup = false ) {
		if ( ! defined( 'JLIFE_INSTALL_MAIL' ) ) {
			$base = get_temp_dir() . 'jls-qa-' . wp_generate_password( 12, false );
			define( 'JLIFE_INSTALL_MAIL', $base . '/mail.json' );
			define( 'JLIFE_INSTALL_STATE', $base . '/state' );
			define( 'JLIFE_PHOTO_DIR', $base . '/photos' );
		}
		$base = dirname( (string) constant( 'JLIFE_INSTALL_MAIL' ) );
		wp_mkdir_p( $base . '/photos' );
		wp_mkdir_p( $base . '/state/qa-audio' );
		if ( is_link( $base . '/qa-audio' ) ) {
			unlink( $base . '/qa-audio' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test folder.
		}
		if ( $backup ) {
			$this->rmdir( $base . '/qa-audio' );
			$this->delete_folders( $base . '/qa-audio' );
			symlink( $base . '/state/qa-audio', $base . '/qa-audio' );
		} else {
			wp_mkdir_p( $base . '/qa-audio' );
		}
		$audio += array(
			'until'  => gmdate( 'c', time() + 600 ),
			'tester' => 0,
			'key'    => 'MARKER-test',
			'live'   => false,
			'token'  => str_repeat( 'a', 64 ),
			'login'  => 'operator:secret',
			'mode'   => 'normal',
		);
		// phpcs:disable WordPress.WP.AlternativeFunctions -- private test files.
		file_put_contents( $base . '/qa-audio/audio.json', wp_json_encode( $audio ) );
		chmod( $base . '/qa-audio/audio.json', $mode );
		chmod( $base . '/qa-audio', 0700 );
		copy( __DIR__ . '/qa-audio-settings.php', $base . '/qa-audio-settings.php' );
		// phpcs:enable
		clearstatcache();
		add_filter( 'pre_option_home', static fn() => self::ORIGIN );
		return $base;
	}

	/**
	 * Record what would leave and answer it as Bible Brain would.
	 */
	private function catch_requests() {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( false !== $pre ) {
					return $pre;
				}
				$this->sent[] = array( $url, $args );
				$body         = array( 'data' => array( array( 'path' => 'https://cdn.example.test/chapter.mp3?Signature=abc' ) ) );
				if ( false !== strpos( $url, 'copyright' ) ) {
					$body = array( 'copyright' => array( 'copyright' => 'Real notice (P) 2026.' ) );
				} elseif ( false !== strpos( $url, 'timestamps' ) ) {
					$body = array( 'data' => array() );
					for ( $v = 1; $v <= 51; $v++ ) {
						$body['data'][] = array(
							'verse_start' => (string) $v,
							'timestamp'   => 2 * $v,
						);
					}
				}
				return array(
					'response' => array(
						'code'    => 200,
						'message' => '',
					),
					'headers'  => array(),
					'cookies'  => array(),
					'body'     => wp_json_encode( $body ),
				);
			},
			PHP_INT_MAX,
			3
		);
	}

	/**
	 * Ask Bible Brain something, with a redirect and no certificate check.
	 *
	 * @param string $path  Path and query.
	 * @return string "sent", or the error code.
	 */
	private function call( $path ) {
		$r = wp_remote_get(
			self::BRAIN . $path,
			array(
				'redirection' => 5,
				'sslverify'   => false,
				'headers'     => array( 'X-Other' => 'x' ),
			)
		);
		return is_wp_error( $r ) ? $r->get_error_code() : 'sent';
	}

	/**
	 * Anywhere but the QA address, http and another port included: no tester,
	 * no key, no recording, nothing sent.
	 */
	public function test_both_files_fail_closed_on_another_site() {
		foreach ( array( 'http://example.org', 'http://latoc-qa.vayhub.org', 'https://latoc-qa.vayhub.org:8443', 'https://latoc-qa.vayhub.org.example.org' ) as $home ) {
			$this->qa_host();
			add_filter( 'pre_option_home', static fn() => $home, 20 );
			require __DIR__ . '/qa-audio-settings.php';
			require __DIR__ . '/qa-audio-fixture.php';
			$this->catch_requests();
			$this->assertSame( 'jls_qa_audio_blocked', $this->call( '/bibles/filesets/SYNTHETIC-EN/copyright?key=MARKER-test' ), $home );
			$this->assertSame( array(), jlife_scripture_audio_users() );
			$this->assertSame( '', jlife_scripture_audio_key() );
			$this->assertNull( jlife_scripture_audio_edition( 'nlt' ) );
		}
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * The login and token go to the exact QA address, certificate checked, no
	 * redirect, nothing else forwarded, whatever the caller or a plugin says.
	 */
	public function test_fixture_login_goes_only_to_the_qa_address() {
		$this->qa_host();
		require __DIR__ . '/qa-audio-fixture.php';
		$this->catch_requests();
		add_filter(
			'http_request_args',
			static function ( $args ) {
				$args['sslverify']       = false;
				$args['redirection']     = 5;
				$args['headers']['More'] = 'x';
				return $args;
			}
		);
		$this->assertSame( 'sent', $this->call( '/bibles/filesets/SYNTHETIC-EN/copyright?iso=eng&other=1&key=MARKER-test' ) );
		$this->assertCount( 1, $this->sent );
		list( $url, $args ) = $this->sent[0];
		$this->assertSame( self::ORIGIN . '/?jls_fixture=%2Fapi%2Fbibles%2Ffilesets%2FSYNTHETIC-EN%2Fcopyright&key=MARKER-test', $url );
		$this->assertTrue( $args['sslverify'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertSame( array( 'X-Jls-Fixture', 'Authorization' ), array_keys( $args['headers'] ) );

		foreach ( array( '/bibles/filesets/SYNTHETIC-EN/copyright?key=' . self::MADEUP, '/bibles/filesets/SYNTHETIC-EN/copyright?key[]=MARKER-x', '/bibles/filesets/SYNTHETIC-EN/copyright?key=MARKER-a%26b', '/bibles/filesets/ENGNLHN1DA/copyright?key=MARKER-test', '/other?key=MARKER-test' ) as $path ) {
			$this->assertSame( 'jls_qa_audio_blocked', $this->call( $path ), $path );
		}
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * Out of date, readable by others, or where an installer backup would copy
	 * it: the private folder is ignored.
	 */
	public function test_private_folder_rules() {
		$live  = array(
			'tester' => 5,
			'key'    => self::MADEUP,
			'live'   => true,
		);
		$cases = array(
			'good'      => array( $live, 0600, false, array( 5 ) ),
			'marker'    => array( array( 'key' => 'MARKER-x' ) + $live, 0600, false, array() ),
			'padded'    => array( array( 'key' => " \t" . self::MADEUP . "\r\n" ) + $live, 0600, false, array( 5 ) ),
			'not live'  => array( array( 'live' => false ) + $live, 0600, false, array() ),
			'past'      => array( array( 'until' => gmdate( 'c', time() - 5 ) ) + $live, 0600, false, array() ),
			'readable'  => array( $live, 0644, false, array() ),
			'in backup' => array( $live, 0600, true, array() ),
		);
		$this->catch_requests();
		foreach ( $cases as $name => list( $audio, $mode, $backup, $users ) ) {
			remove_all_filters( 'jlife_scripture_audio_users' );
			remove_all_filters( 'jlife_scripture_audio_key' );
			require $this->qa_host( $audio, $mode, $backup ) . '/qa-audio-settings.php';
			$this->assertSame( $users, jlife_scripture_audio_users(), $name );
			$this->assertSame( $users ? self::MADEUP : '', jlife_scripture_audio_key(), $name );
		}
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * "live" with a blank key or a padded marker leaves Bible Brain blocked,
	 * even for a caller that brings its own key.
	 */
	public function test_live_needs_a_real_key() {
		foreach ( array( '', ' ', "\t\r\n", "\u{00A0}", ' MARKER-x', "\nMARKER-x ", "\u{00A0}MARKER-x", 'marker-x', 'two words' ) as $key ) {
			remove_all_filters( 'jlife_scripture_audio_users' );
			remove_all_filters( 'jlife_scripture_audio_key' );
			remove_all_filters( 'pre_http_request' );
			require $this->qa_host(
				array(
					'tester' => 5,
					'key'    => $key,
					'live'   => true,
				)
			) . '/qa-audio-settings.php';
			$this->catch_requests(); // After the block, as a real request would be.
			$this->assertSame( array(), jlife_scripture_audio_users(), rawurlencode( $key ) );
			$this->assertSame( '', jlife_scripture_audio_key() );
			$this->assertSame( 'jls_qa_audio_blocked', $this->call( '/bibles/filesets/ENGNLHN1DA/copyright?key=x' ), rawurlencode( $key ) );
		}
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Real mode, fixture gone, provider mocked: each language's page names its
	 * own recording, the provider's links and notice pass through, and nothing
	 * says synthetic. NKJV is not offered. The shipped file keeps Vietnamese off.
	 */
	public function test_real_mode() {
		$this->assertNull( jlife_scripture_audio_edition( 'kt1925' ) );
		$day = $this->day( 'John 1:29-34; John 1:35-42; John 1:43-51', array( 'Giăng 1:29-34', 'Giăng 1:35-42', 'Giăng 1:43-51' ) );
		foreach ( array(
			'en' => array( 'nlt', 'ENGNLHN1DA', 'New Living Translation, her.BIBLE' ),
			'vi' => array( 'kt1925', 'VIEVOVN2DA', 'Vietnamese Old Version, dramatized (Hosanna)' ),
		) as $locale => list( $bible, $fileset, $name ) ) {
			$id = $this->participant( $locale );
			wp_set_current_user( $id );
			require $this->qa_host(
				array(
					'tester' => $id,
					'key'    => self::MADEUP,
					'live'   => true,
				)
			) . '/qa-audio-settings.php';
			$this->catch_requests();
			$html = jlife_scripture_render_day( $day, $id );
			$this->assertSame( 3, substr_count( $html, 'class="jls-listen"' ) );
			$this->assertStringContainsString( $name, $html );
			$this->assertStringContainsString( 'https://www.faithcomesbyhearing.com/bible-brain/terms-conditions', $html );
			$this->assertNull( jlife_scripture_audio_edition( 'nkjv' ) );
			$this->assertStringNotContainsString( 'jls-listen', jlife_scripture_render_day( $day, $this->participant( $locale ) ), 'Only the tester.' );

			$this->sent = array();
			$request    = new WP_REST_Request( 'POST', '/jlife/v1/scripture-audio' );
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
			$request->set_param( 'payload', jlife_scripture_audio_payload( $id, $bible, array( 'John 1:29-34', 'John 1:35-42', 'John 1:43-51' ) ) );
			$data = rest_get_server()->dispatch( $request )->get_data();
			$this->assertSame( 'Real notice (P) 2026.', $data['copyright'] );
			$this->assertSame( array( 0, 1, 2 ), array_column( $data['segments'], 'passage' ) );
			$this->assertSame( 'https://cdn.example.test/chapter.mp3?Signature=abc', $data['segments'][0]['url'] );
			$this->assertCount( 3, $this->sent );
			foreach ( $this->sent as list( $url, $args ) ) {
				$this->assertStringStartsWith( self::BRAIN, $url );
				$this->assertStringContainsString( $fileset, $url );
				$this->assertTrue( $args['sslverify'] );
			}
			$shown = $html . wp_json_encode( $data ) . $this->logged();
			$this->assertStringNotContainsString( self::MADEUP, $shown );
			$this->assertDoesNotMatchRegularExpression( '/synthetic|minh họa|jls_fixture/i', $shown );
		}
	}

	/**
	 * Every verse of John 1, in rising order, with its audio file, in both languages.
	 */
	public function test_timings_cover_the_chapter() {
		$times = json_decode( (string) file_get_contents( __DIR__ . '/qa-audio/timings.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local test file.
		$this->assertSame( array( 'en-JHN-1', 'vi-JHN-1' ), array_keys( $times ) );
		foreach ( $times as $name => $verses ) {
			$sorted = $verses;
			sort( $sorted );
			$this->assertSame( range( 1, jlife_scripture_chapter_length( 'JHN', 1 ) ), array_keys( $verses ) );
			$this->assertSame( $sorted, array_values( $verses ) );
			$this->assertFileExists( __DIR__ . "/qa-audio/{$name}.mp3" );
		}
	}
}
