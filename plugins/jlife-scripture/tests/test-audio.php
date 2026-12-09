<?php
/**
 * Listening to the day's passages (#289): off by default and for everyone not
 * listed, only the signed day can be asked for, the right verse slices, the
 * key never shows, and playing writes nothing.
 *
 * @package jlife-scripture
 */

/**
 * Audio tests.
 */
class Test_Audio extends Jlife_Scripture_TestCase {

	const ROUTE = '/jlife/v1/scripture-audio';
	const KEY   = 'fake-biblebrain-key-0123456789';

	/**
	 * Listed testers.
	 *
	 * @var int[]
	 */
	private $testers = array();

	/**
	 * Requests made to the provider's host.
	 *
	 * @var int
	 */
	private $provider_requests = 0;

	/**
	 * The synthetic source.
	 *
	 * @var Jlife_Scripture_Tone_Audio_Source
	 */
	private $tones;

	/**
	 * A second database connection, standing in for another request.
	 *
	 * @var wpdb|null
	 */
	private $other = null;

	/**
	 * Count provider requests, and start with a fresh REST server and no assets.
	 */
	public function set_up() {
		parent::set_up();
		$this->testers           = array();
		$this->provider_requests = 0;
		$this->tones             = new Jlife_Scripture_Tone_Audio_Source();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( false !== strpos( $url, '4.dbt.io' ) ) {
					++$this->provider_requests;
				}
				return $pre;
			},
			1,
			3
		);
		add_filter( 'jlife_scripture_audio_users', fn() => $this->testers );
		global $wp_rest_server, $wp_scripts, $wp_styles;
		$wp_rest_server = null;
		$wp_scripts     = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test: no assets from earlier tests.
		$wp_styles      = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- as above.
	}

	/**
	 * Use the synthetic source.
	 */
	private function use_tones() {
		add_filter( 'jlife_scripture_audio_source', fn() => $this->tones );
	}

	/**
	 * A signed-in participant, listed as a tester unless told otherwise.
	 *
	 * @param string $locale Locale.
	 * @param bool   $listed On the tester list.
	 * @return int
	 */
	private function signed_in( $locale = 'en', $listed = true ) {
		$id = $this->participant( $locale );
		if ( $listed ) {
			$this->testers[] = $id;
		}
		wp_set_current_user( $id );
		return $id;
	}

	/**
	 * Day 16 of the primary plan.
	 *
	 * @return array
	 */
	private function day16() {
		return $this->day(
			'Matthew 4:13b-17a; Mark 1:15; Luke 4:14b-15; Luke 4:16-30',
			array( 'Ma-thi-ơ 4:13b-17a', 'Mác 1:15', 'Lu-ca 4:14b-15', 'Lu-ca 4:16-30' )
		);
	}

	/**
	 * Call the endpoint directly, without the page.
	 *
	 * @param string      $payload Signed payload.
	 * @param string|null $nonce   REST nonce (null = a valid one for the current user).
	 * @return WP_REST_Response
	 */
	private function ask( $payload, $nonce = null ) {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'X-WP-Nonce', $nonce ?? wp_create_nonce( 'wp_rest' ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'payload' => $payload ) ) );
		$server   = rest_get_server();
		$response = $server->dispatch( $request );
		return apply_filters( 'rest_post_dispatch', $response, $server, $request );
	}

	/**
	 * The slices for a day, as "passage start-end".
	 *
	 * @param string $cell References.
	 * @return string[]|int The slices, or the error status.
	 */
	private function slices( $cell ) {
		$user     = get_current_user_id();
		$response = $this->ask( jlife_scripture_audio_payload( $user, 'nlt', array_map( 'trim', explode( ';', $cell ) ) ) );
		if ( 200 !== $response->get_status() ) {
			return $response->get_status();
		}
		return array_map(
			static fn( $s ) => $s['passage'] . ' ' . $s['start'] . '-' . ( $s['end'] ?? 'end' ),
			$response->get_data()['segments']
		);
	}

	/**
	 * With the feature off, or the person not listed, the reader is
	 * byte-identical to the one before this change (fixture written by the
	 * renderer at cc6ea93), nothing is added and the provider is never called.
	 */
	public function test_off_changes_nothing() {
		$expected = file_get_contents( __DIR__ . '/fixtures/reader-without-audio.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		foreach ( array( array(), array( 999999 ) ) as $list ) {
			$this->testers = $list;
			$out           = '';
			foreach ( array( 'vi', 'en' ) as $locale ) {
				$id   = $this->signed_in( $locale, false );
				$out .= jlife_scripture_render_day( $this->day16(), $id ) . "\n";
			}
			$this->assertSame( $expected, $out );
		}
		$this->assertFalse( wp_script_is( 'jlife-scripture-audio', 'enqueued' ) );
		$this->assertEmpty( wp_styles()->get_data( 'jlife-scripture', 'after' ) );
		$this->assertSame( 0, $this->provider_requests );
	}

	/**
	 * A constant that is not a list leaves the feature off.
	 */
	public function test_only_a_list_turns_it_on() {
		add_filter( 'jlife_scripture_audio_users', static fn() => '1,2', 20 );
		$this->assertSame( array(), jlife_scripture_audio_users() );
	}

	/**
	 * The public pages and anyone else's reader get no buttons, even for a tester.
	 */
	public function test_public_pages_have_no_audio() {
		$id = $this->signed_in();
		$this->assertStringNotContainsString( 'jls-listen', jlife_scripture_render_day( $this->day16(), 0, array( 'language' => 'en' ) ) );
		$this->assertStringNotContainsString( 'jls-listen', jlife_scripture_render_day( $this->day16(), $id, array( 'language' => 'en' ) ) );
		$other = $this->participant( 'en' );
		$this->assertStringNotContainsString( 'jls-listen', jlife_scripture_render_day( $this->day16(), $other ) );
		wp_set_current_user( 0 );
		$this->assertStringNotContainsString( 'jls-listen', jlife_scripture_render_day( $this->day16(), $id ) );
		$this->assertSame( 401, $this->ask( jlife_scripture_audio_payload( $id, 'nlt', array( 'Mark 1:15' ) ) )->get_status() );
	}

	/**
	 * A tester's page: a button beside each heading, the script, and still no
	 * provider call until a tap.
	 */
	public function test_tester_page_has_buttons_and_calls_nothing() {
		$this->use_tones();
		$id   = $this->signed_in();
		$html = jlife_scripture_render_day( $this->day16(), $id );
		$this->assertSame( 4, substr_count( $html, '<button type="button" class="jls-listen" hidden' ) );
		$this->assertStringContainsString( '<div class="jls-head"><h3 class="jls-ref">Matthew 4:13b-17a</h3><button', $html );
		$this->assertStringContainsString( 'aria-label="Listen to Luke 4:14b-15"', $html );
		$this->assertSame( 2, substr_count( $html, 'Audio reads the whole verse.' ), 'only the half-verse passages' );
		// One credit line for the day, before the first passage; the rest opens from it.
		$this->assertSame( 1, substr_count( $html, 'jls-audio-info' ) );
		$this->assertLessThan( strpos( $html, 'jls-passage' ), strpos( $html, '<details class="jls-audio-info" hidden' ) );
		$this->assertStringContainsString( '<summary>Recording: NLT, her.BIBLE · <span>Copyright and terms</span></summary><p>New Living Translation, her.BIBLE (women&#039;s voices)</p><p class="jls-audio-copyright" lang="en"></p>', $html );
		$this->assertStringContainsString( 'faithcomesbyhearing.com/bible-brain/terms-conditions', $html );
		$this->assertStringContainsString( 'data-jls-audio=', $html );
		$this->assertTrue( wp_script_is( 'jlife-scripture-audio', 'enqueued' ) );
		$this->assertStringContainsString( '.jls-listen', implode( '', (array) wp_styles()->get_data( 'jlife-scripture', 'after' ) ) );
		$this->assertSame( array(), $this->tones->calls );
		$this->assertSame( 0, $this->provider_requests );

		// A passage in a book the recording does not cover: no icon at all, so none is skipped.
		$this->assertStringNotContainsString( 'jls-listen', jlife_scripture_render_day( $this->day( 'Mark 1:15; Romans 8:1' ), $id ) );
	}

	/**
	 * No icon for CSB, ERV or BPT; with two Bibles, audio follows the first
	 * and never switches.
	 */
	public function test_which_bible_gets_audio() {
		$id = $this->signed_in();
		foreach ( array( 'csb', 'erv', 'bpt' ) as $bible ) {
			$this->assertTrue( jlife_scripture_set_user_choice( $id, array( 'primary' => $bible ) ) );
			$this->assertStringNotContainsString( 'jls-listen', jlife_scripture_render_day( $this->day16(), $id ), $bible );
		}
		jlife_scripture_set_user_choice(
			$id,
			array(
				'primary'   => 'csb',
				'secondary' => 'nlt',
			)
		);
		$this->assertStringNotContainsString( 'jls-listen', jlife_scripture_render_day( $this->day16(), $id ), 'the first Bible has none' );
		// NKJV is listed but off (#402); turned on here as a site could.
		add_filter(
			'jlife_scripture_audio_config',
			static function ( $config ) {
				foreach ( $config['editions'] as $i => $e ) {
					if ( 'nkjv' === $e['bible'] ) {
						$config['editions'][ $i ]['enabled'] = true;
					}
				}
				return $config;
			}
		);
		jlife_scripture_set_user_choice(
			$id,
			array(
				'primary'   => 'nkjv',
				'secondary' => 'kt1925',
			)
		);
		$html = jlife_scripture_render_day( $this->day16(), $id );
		$this->assertStringContainsString( 'Recording: NKJV, Hosanna', $html );
		$this->assertSame( 4, substr_count( $html, 'class="jls-listen"' ) );
	}

	/**
	 * Kinh Thánh 1925 turns on by editing the data file; labels and the
	 * recording are then its own.
	 */
	public function test_vietnamese_once_enabled() {
		$this->use_tones();
		add_filter(
			'jlife_scripture_audio_config',
			static function ( $config ) {
				foreach ( $config['editions'] as $i => $e ) {
					if ( 'kt1925' === $e['bible'] ) {
						$config['editions'][ $i ]['enabled']           = true;
						$config['editions'][ $i ]['approval_evidence'] = 'Test only.';
					}
				}
				return $config;
			}
		);
		$force = static fn() => 'vi';
		add_filter( 'determine_locale', $force, 99 );
		add_filter( 'lang_dir_for_domain', static fn( $path, $domain ) => 'jlife-scripture' === $domain ? dirname( __DIR__ ) . '/languages/' : $path, 10, 2 );
		unload_textdomain( 'jlife-scripture', true );

		$id   = $this->signed_in( 'vi' );
		$html = jlife_scripture_render_day( $this->day16(), $id );
		$this->assertStringContainsString( 'aria-label="Nghe Mác 1:15"', $html );
		$this->assertStringContainsString( 'data-pause="Tạm dừng Mác 1:15"', $html );
		$this->assertStringContainsString( 'data-loading="Đang tải Mác 1:15"', $html );
		$this->assertStringContainsString( 'Phần đọc nghe trọn cả câu.', $html );
		$this->assertStringContainsString( '<summary>Bản ghi âm: Vietnamese Old Version · <span>Bản quyền</span></summary><p>Vietnamese Old Version, bản đọc kịch hóa (Hosanna)</p>', $html );
		$this->assertSame( 200, $this->ask( jlife_scripture_audio_payload( $id, 'kt1925', array( 'Mark 1:15' ) ) )->get_status() );
		$this->assertSame( array( 'VIEVOVN2DA' ), $this->tones->filesets );

		remove_filter( 'determine_locale', $force, 99 );
		unload_textdomain( 'jlife-scripture', true );
	}

	/**
	 * The page's own payload works, and only for the person it was made for,
	 * only unaltered, with a nonce, while they are listed.
	 */
	public function test_endpoint_refuses_everything_else() {
		$this->use_tones();
		$first = $this->signed_in();
		$html  = jlife_scripture_render_day( $this->day16(), $first );
		$this->assertSame( 1, preg_match( '/data-jls-audio="([^"]+)"/', $html, $m ) );
		$payload  = json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true )['payload'];
		$response = $this->ask( $payload );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertMatchesRegularExpression( '/^lookup;dur=[0-9]+$/', $response->get_headers()['Server-Timing'] );
		$this->assertCount( 4, $response->get_data()['segments'] );
		$this->assertSame( $this->tones->notice, $response->get_data()['copyright'] );
		$this->tones->calls = array();

		$altered = base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- forging a payload.
			wp_json_encode(
				array(
					'u' => $first,
					'v' => 'nlt',
					'p' => array( 'John 1' ),
				)
			)
		) . substr( $payload, strpos( $payload, '.' ) );
		foreach ( array( $altered, 'nonsense', '', $payload . 'x' ) as $bad ) {
			$this->assertSame( 403, $this->ask( $bad )->get_status() );
		}
		$this->assertSame( 403, $this->ask( $payload, 'bad-nonce' )->get_status(), 'no nonce' );

		$second = $this->signed_in();
		$this->assertSame( 403, $this->ask( $payload )->get_status(), 'another tester cannot use it' );

		// Signed in, valid nonce, a validly signed payload of their own, not listed.
		$outsider = $this->signed_in( 'en', false );
		$response = $this->ask( jlife_scripture_audio_payload( $outsider, 'nlt', array( 'Mark 1:15' ) ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );

		$this->testers = array();
		wp_set_current_user( $second );
		$this->assertSame( 403, $this->ask( jlife_scripture_audio_payload( $second, 'nlt', array( 'Mark 1:15' ) ) )->get_status(), 'switched off' );

		$this->testers = array( $second );
		$this->assertSame( 403, $this->ask( jlife_scripture_audio_payload( $second, 'csb', array( 'Mark 1:15' ) ) )->get_status(), 'no recording for that Bible' );
		$this->assertSame( array(), $this->tones->calls, 'the source was never asked' );
	}

	/**
	 * Whole verses for half-verses, a chapter crossing, a split verse played
	 * once, and one chapter fetched once for several passages.
	 */
	public function test_slices() {
		$this->use_tones();
		$this->signed_in();
		$at = fn( $verse ) => $this->tones->start_of( $verse );

		$this->assertSame(
			array(
				'0 ' . $at( 13 ) . '-' . $at( 18 ),
				'1 ' . $at( 15 ) . '-' . $at( 16 ),
				'2 ' . $at( 14 ) . '-' . $at( 16 ),
				'3 ' . $at( 16 ) . '-' . $at( 31 ),
			),
			$this->slices( 'Matthew 4:13b-17a; Mark 1:15; Luke 4:14b-15; Luke 4:16-30' )
		);
		$this->assertSame( array( 'copyright', 'MAT.4', 'MRK.1', 'LUK.4' ), $this->tones->calls );

		$this->assertSame(
			array(
				'0 ' . $at( 22 ) . '-end',
				'0 ' . $at( 1 ) . '-' . $at( 4 ),
			),
			$this->slices( 'John 3:22-4:3' )
		);
		$this->assertSame( array( '0 ' . $at( 10 ) . '-' . $at( 11 ) ), $this->slices( 'Luke 24:10b, d' ) );
		$this->assertSame(
			array( '0 ' . $at( 55 ) . '-end', '0 ' . $at( 1 ) . '-' . $at( 2 ), '0 ' . $at( 9 ) . '-' . $at( 12 ) ),
			$this->slices( 'John 11:55-12:1, 9-11' )
		);
		$this->assertSame( array( '0 ' . $at( 1 ) . '-end' ), $this->slices( 'John 3' ) );
	}

	/**
	 * A missing timing or notice means no playback, never a skipped passage. A
	 * verse the Bible leaves out only moves the stop to the next timed one.
	 */
	public function test_nothing_partial() {
		$this->use_tones();
		$this->signed_in();
		$this->tones->missing = array( 'LUK.4' => array( 16 ) );
		$this->assertSame( 502, $this->slices( 'Mark 1:15; Luke 4:16-30' ), 'start missing' );
		$this->assertSame( 502, $this->slices( 'Luke 4:14-16' ), 'end missing' );

		$this->tones->missing = array( 'LUK.4' => range( 20, 44 ) );
		$this->assertSame( 502, $this->slices( 'Luke 4:14-19' ), 'timings stop short of the chapter' );

		$this->tones->missing = array( 'MAT.17' => array( 21 ) );
		$this->assertSame(
			array( '0 ' . $this->tones->start_of( 19 ) . '-' . $this->tones->start_of( 22 ) ),
			$this->slices( 'Matthew 17:19-20' )
		);

		$this->tones->missing = array();
		$this->tones->notice  = ' ';
		$this->assertSame( 502, $this->slices( 'Mark 1:15' ), 'no copyright notice' );
	}

	/**
	 * Playing writes nothing at all.
	 */
	public function test_playing_writes_nothing() {
		$this->use_tones();
		$id      = $this->signed_in();
		$payload = jlife_scripture_audio_payload( $id, 'nlt', array( 'Mark 1:15' ) );
		$nonce   = wp_create_nonce( 'wp_rest' );
		rest_get_server();
		$writes = array();
		add_filter(
			'query',
			static function ( $query ) use ( &$writes ) {
				if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP)\b/i', $query ) ) {
					$writes[] = $query;
				}
				return $query;
			}
		);
		$this->assertSame( 200, $this->ask( $payload, $nonce )->get_status() );
		$this->assertSame( array(), $writes );
	}

	/**
	 * Answer the real source's requests.
	 *
	 * @param callable $answer Given the URL, returns the pre_http_request value.
	 */
	private function provider( $answer ) {
		add_filter( 'jlife_scripture_audio_key', static fn() => self::KEY );
		add_filter( 'pre_http_request', static fn( $pre, $args, $url ) => $answer( $url ), 10, 3 );
	}

	/**
	 * An HTTP answer.
	 *
	 * @param int   $code Status.
	 * @param mixed $body Body, encoded as JSON.
	 * @return array
	 */
	private static function http( $code, $body ) {
		return array(
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'headers'  => array(),
			'cookies'  => array(),
			'body'     => wp_json_encode( $body ),
		);
	}

	/**
	 * The Bible Brain client reads links, timings and the notice.
	 */
	public function test_bible_brain_client() {
		$urls = array();
		$this->provider(
			static function ( $url ) use ( &$urls ) {
				$urls[] = $url;
				if ( false !== strpos( $url, '/copyright' ) ) {
					return self::http( 200, array( 'copyright' => array( 'copyright' => 'Notice.' ) ) );
				}
				if ( false !== strpos( $url, '/timestamps/' ) ) {
					$rows = array();
					foreach ( range( 0, 45 ) as $v ) {
						$rows[] = array(
							'verse_start' => (string) $v,
							'timestamp'   => $v * 2.5,
						);
					}
					return self::http( 200, array( 'data' => $rows ) );
				}
				return self::http( 200, array( 'data' => array( array( 'path' => 'https://cdn.example.test/mrk1.mp3?Signature=abc' ) ) ) );
			}
		);
		$this->signed_in();
		$this->assertSame( array( '0 37.5-40' ), $this->slices( 'Mark 1:15' ) );
		$this->assertCount( 3, $urls );
		$this->assertStringStartsWith( 'https://4.dbt.io/api/bibles/filesets/ENGNLHN1DA/copyright?', $urls[0] );
		$this->assertStringContainsString( '/timestamps/ENGNLHN1DA/MRK/1?', $urls[2] );
	}

	/**
	 * However the provider fails, the key and request URLs stay out of the
	 * answer and the log; a link carrying the key is refused.
	 */
	public function test_key_never_shows() {
		$mode = '';
		$this->provider(
			static function ( $url ) use ( &$mode ) {
				if ( 'transport' === $mode ) {
					return new WP_Error( 'http_request_failed', 'Failed for ' . $url );
				}
				if ( 'refused' === $mode ) {
					return self::http( 401, array( 'error' => 'Bad key ' . self::KEY ) );
				}
				if ( false !== strpos( $url, '/copyright' ) ) {
					return self::http( 200, array( 'copyright' => array( 'copyright' => 'Notice.' ) ) );
				}
				if ( false !== strpos( $url, '/timestamps/' ) ) {
					return self::http(
						200,
						array(
							'data' => array(
								array(
									'verse_start' => '15',
									'timestamp'   => 1,
								),
								array(
									'verse_start' => '16',
									'timestamp'   => 2,
								),
							),
						)
					);
				}
				return self::http( 200, array( 'data' => array( array( 'path' => 'https://cdn.example.test/a.mp3?key=' . self::KEY ) ) ) );
			}
		);
		$id = $this->signed_in();
		foreach ( array( 'transport', 'refused', 'leaky link' ) as $mode ) {
			$response = $this->ask( jlife_scripture_audio_payload( $id, 'nlt', array( 'Mark 1:15' ) ) );
			$this->assertSame( 502, $response->get_status(), $mode );
			$seen = wp_json_encode( $response->get_data() ) . wp_json_encode( $response->get_headers() ) . $this->logged();
			$this->assertStringNotContainsString( self::KEY, $seen, $mode );
			$this->assertStringNotContainsString( '4.dbt.io', $seen, $mode );
		}
		$html = jlife_scripture_render_day( $this->day16(), $id );
		$this->assertStringNotContainsString( self::KEY, $html );
	}

	/**
	 * The guard covers the copyright notice as well as links, in any encoding,
	 * and refuses authenticated addresses; an ordinary notice passes.
	 */
	public function test_notice_and_links_are_guarded() {
		$this->use_tones();
		add_filter( 'jlife_scripture_audio_key', static fn() => 'fake/key+0123&456' );
		$this->signed_in();
		$key = 'fake/key+0123&456';
		$bad = array(
			'(c) ' . $key,
			'(c) ' . strtoupper( $key ),
			'(c) ' . rawurlencode( $key ),
			'(c) ' . rawurlencode( rawurlencode( $key ) ),
			'(c) ' . esc_html( $key ),
			'(c) https://4.dbt.io/api/bibles?v=4',
			'(c) https%3A%2F%2F4.dbt.io%2Fapi',
			'(c) https://cdn.example.test/a.mp3?Signature=abc',
			'(c) https://user:pass@example.test/',
		);
		foreach ( $bad as $notice ) {
			$this->tones->notice = $notice;
			$this->assertSame( 502, $this->slices( 'Mark 1:15' ), $notice );
		}
		$this->tones->notice = '© 2015 Tyndale & Co. 100% free? See https://www.example.test/rights, info@example.test.';
		$this->assertIsArray( $this->slices( 'Mark 1:15' ) );

		$this->assertTrue( jlife_scripture_audio_is_unsafe( 'https://cdn.example.test/a.mp3?k=' . rawurlencode( rawurlencode( $key ) ) ) );
		$this->assertTrue( jlife_scripture_audio_is_unsafe( 'https://4.dbt.io/api/a.mp3' ) );
		$this->assertFalse( jlife_scripture_audio_is_unsafe( 'https://cdn.example.test/a.mp3?Signature=abc' ) );
	}

	/**
	 * Something on the host that throws during the request (its message holding
	 * the URL) gives the ordinary failure, logs nothing and frees the slot.
	 */
	public function test_an_exception_stays_inside() {
		$this->provider(
			static function ( $url ) {
				throw new RuntimeException( 'Tracing failed for ' . $url ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test.
			}
		);
		$id = $this->signed_in();
		for ( $i = 0; $i < 3; $i++ ) {
			$response = $this->ask( jlife_scripture_audio_payload( $id, 'nlt', array( 'Mark 1:15' ) ) );
			$this->assertSame( 502, $response->get_status() );
			$this->assertStringNotContainsString( self::KEY, wp_json_encode( $response->get_data() ) . $this->logged() );
		}
		$this->assertSame( array( true, true ), $this->free_slots() );
	}

	/**
	 * A database layer that throws while a slot is taken or given back never
	 * escapes: taking fails as usual, and a finished lookup is still answered.
	 */
	public function test_a_throwing_lock_stays_inside() {
		$this->use_tones();
		$id      = $this->signed_in();
		$payload = jlife_scripture_audio_payload( $id, 'nlt', array( 'Mark 1:15' ) );
		foreach ( array(
			'GET_LOCK'     => 502,
			'RELEASE_LOCK' => 200,
		) as $statement => $status ) {
			$this->tones->calls = array();
			$throw              = static function ( $query ) use ( $statement ) {
				if ( false !== strpos( $query, "SELECT $statement(" ) ) {
					throw new RuntimeException( 'Database layer: ' . self::KEY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test.
				}
				return $query;
			};
			add_filter( 'query', $throw );
			$response = $this->ask( $payload );
			remove_filter( 'query', $throw );
			$this->assertSame( $status, $response->get_status(), $statement );
			$this->assertStringNotContainsString( self::KEY, wp_json_encode( $response->get_data() ) . $this->logged() );
			$this->assertSame( 200 === $status, array() !== $this->tones->calls, $statement );
		}
		global $wpdb;
		$wpdb->get_var( 'SELECT RELEASE_ALL_LOCKS()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- what the end of a request does.
		$this->assertSame( array( true, true ), $this->free_slots() );
	}

	/**
	 * Every call gets at most 5 seconds and never more than what is left of the
	 * total; once that is used up no further call starts.
	 */
	public function test_total_time_is_bounded() {
		$timeouts = array();
		add_filter( 'jlife_scripture_audio_key', static fn() => self::KEY );
		add_filter(
			'pre_http_request',
			static function ( $pre, $args ) use ( &$timeouts ) {
				$timeouts[] = $args['timeout'];
				usleep( 300000 );
				return self::http( 200, array( 'copyright' => array( 'copyright' => 'Notice.' ) ) );
			},
			10,
			2
		);
		$edition = jlife_scripture_audio_edition( 'nlt' );
		$source  = new Jlife_Scripture_BibleBrain_Audio_Source( 1.5 );
		$this->assertSame( 'Notice.', $source->copyright( $edition ) );
		$this->assertSame( 'Notice.', $source->copyright( $edition ) );
		$this->assertWPError( $source->copyright( $edition ), 'under a second left' );
		$this->assertCount( 2, $timeouts );
		$this->assertLessThanOrEqual( 1.5, $timeouts[0] );
		$this->assertLessThanOrEqual( 1.2, $timeouts[1] );

		( new Jlife_Scripture_BibleBrain_Audio_Source() )->copyright( $edition );
		$this->assertSame( 5.0, $timeouts[2] );
	}

	/**
	 * Which lookup slots another database connection could take now.
	 *
	 * @param bool $keep Keep them.
	 * @return bool[]
	 */
	private function free_slots( $keep = false ) {
		global $wpdb;
		$this->other = $this->other ?? new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$free        = array();
		foreach ( array( 1, 2 ) as $i ) {
			$name   = 'jls_audio_' . md5( DB_NAME . '|' . $wpdb->base_prefix ) . '_' . $i;
			$free[] = '1' === (string) $this->other->get_var( $this->other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
			if ( ! $keep ) {
				$this->other->get_var( $this->other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		}
		return $free;
	}

	/**
	 * With both slots busy elsewhere a lookup is refused at once and the
	 * provider is not asked; the page itself still renders.
	 */
	public function test_overlapping_lookups_are_bounded() {
		$this->use_tones();
		$id = $this->signed_in();
		$this->assertSame( array( true, true ), $this->free_slots( true ) );
		$start = microtime( true );
		$this->assertSame( 503, $this->slices( 'Mark 1:15' ) );
		$this->assertLessThan( 1, microtime( true ) - $start );
		$this->assertSame( array(), $this->tones->calls );
		$this->assertStringContainsString( 'jls-listen', jlife_scripture_render_day( $this->day16(), $id ) );
		$this->other->close();
		$this->other = null;
		usleep( 200000 );
		$this->assertIsArray( $this->slices( 'Mark 1:15' ) );
		$this->assertSame( array( true, true ), $this->free_slots(), 'given back' );
	}

	/**
	 * Without a key the real source asks nothing.
	 */
	public function test_no_key_no_request() {
		$this->signed_in();
		$this->assertSame( 502, $this->slices( 'Mark 1:15' ) );
		$this->assertSame( 0, $this->provider_requests );
	}
}
