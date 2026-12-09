<?php
/**
 * Scripture provider keys on J-Life → Scripture (#402): API.Bible, Bible Brain
 * and YouVersion each saved, replaced, tested and removed on its own, by
 * managers only; never shown or logged; the server configuration first; a
 * copied database, another site or other host secrets cannot use them; the
 * Bible Brain key saved before #402 moves over and still works after a
 * rollback; and a fresh installation starts with no keys and works without
 * them (#331).
 *
 * @package jlife-scripture
 */

/**
 * Provider key tests. CI runs them with WP_MULTISITE=1 as well.
 */
class Test_Credentials extends Jlife_Scripture_TestCase {

	const PROVIDERS = array( 'apibible', 'biblebrain', 'youversion' );

	/**
	 * This host's two secrets.
	 *
	 * @var string[]
	 */
	private $secrets = array();

	/**
	 * Requests sent: url and headers.
	 *
	 * @var array[]
	 */
	private $sent = array();

	/**
	 * What every provider answers.
	 *
	 * @var int
	 */
	private $status = 200;

	/**
	 * One made-up key per provider for this test.
	 *
	 * @var string[]
	 */
	private $keys = array();

	/**
	 * Host secrets, a mocked network, made-up keys and a manager signed in.
	 */
	public function set_up() {
		parent::set_up();
		$this->secrets = array( str_repeat( 'a1', 32 ), str_repeat( 'b2', 32 ) );
		foreach ( self::PROVIDERS as $p ) {
			$this->keys[ $p ] = 'k' . bin2hex( random_bytes( 12 ) );
		}
		add_filter( 'jlife_scripture_audio_host_secrets', fn() => $this->secrets );
		add_filter( 'jlife_scripture_credential_test_interval', '__return_zero' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( false !== $pre ) {
					return $pre;
				}
				$this->sent[] = array(
					'url'     => $url,
					'headers' => (array) ( $args['headers'] ?? array() ),
				);

				$body = false !== strpos( $url, 'rest.api.bible' )
					? '{"data":{"name":"Made-up Bible","abbreviation":"MUB","language":{"id":"eng"}}}'
					: '{"copyright":{"copyright":"Notice"},"data":[]}';
				return array(
					'response' => array(
						'code'    => $this->status,
						'message' => '',
					),
					'headers'  => array(),
					'cookies'  => array(),
					'body'     => $body,
				);
			},
			PHP_INT_MAX,
			3
		);
		$this->manager();
	}

	/**
	 * Sign in an administrator, a super admin too on multisite unless told otherwise.
	 *
	 * @param bool $network Super admin.
	 */
	private function manager( $network = true ) {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( $network && is_multisite() ) {
			grant_super_admin( $id );
		}
		wp_set_current_user( $id );
	}

	/**
	 * Submit one provider's form as the signed-in person.
	 *
	 * @param string $provider Provider.
	 * @param string $what     save|remove|test.
	 * @param string $key      Typed key.
	 * @param array  $more     Other fields.
	 * @return string Result code.
	 */
	private function submit( $provider, $what, $key = '', $more = array() ) {
		return jlife_scripture_credential_apply(
			'POST',
			$more + array(
				'provider' => $provider,
				'nonce'    => wp_create_nonce( JLIFE_SCRIPTURE_CREDENTIAL_ACTION . '_' . $provider ),
				'do'       => $what,
				'key'      => $key,
			)
		);
	}

	/**
	 * Save every provider's made-up key.
	 */
	private function save_all() {
		foreach ( self::PROVIDERS as $p ) {
			$this->assertSame( 'saved', $this->submit( $p, 'save', $this->keys[ $p ] ), $p );
		}
	}

	/**
	 * Assert that no 8-character piece of any made-up key is in the text.
	 *
	 * @param string $text Text.
	 * @param string $why  Case.
	 */
	private function assert_no_key( $text, $why ) {
		foreach ( $this->keys as $key ) {
			$last = strlen( $key ) - 8;
			for ( $i = 0; $i <= $last; $i++ ) {
				$this->assertStringNotContainsString( substr( $key, $i, 8 ), $text, $why );
			}
		}
	}

	/**
	 * The whole J-Life → Scripture section from this plugin.
	 *
	 * @return string
	 */
	private function page() {
		return (string) apply_filters( 'jlife_challenges_scripture_sections', '' );
	}

	/**
	 * A fresh site: no key anywhere, every provider unconfigured, nothing sent,
	 * and the reader still works: Kinh Thánh 1925 inline, NLT as a link, no audio.
	 */
	public function test_fresh_installation_has_no_keys_and_works_without_them() {
		foreach ( self::PROVIDERS as $p ) {
			$this->assertSame( '', jlife_scripture_credential( $p ), $p );
			$this->assertSame( 'none', jlife_scripture_credential_source( $p ), $p );
			$this->assertFalse( get_option( jlife_scripture_credential_option( $p ) ), $p );
		}
		$this->assertSame( '', jlife_challenges_apibible_key() );
		$this->assertSame( '', jlife_scripture_audio_key() );
		$reader = $this->participant( 'en' );
		wp_set_current_user( $reader );
		jlife_scripture_set_user_choice( $reader, array( 'primary' => 'nlt' ) );
		$html = jlife_scripture_render_day( $this->day( 'Mark 1:15' ), $reader );
		$this->assertStringNotContainsString( 'jls-listen', $html );
		jlife_scripture_set_user_choice( $reader, array( 'primary' => 'kt1925' ) );
		$this->assertStringContainsString( 'Đức Chúa Trời', jlife_scripture_render_day( $this->day( 'Mark 1:15' ), $reader ), 'Kinh Thánh 1925 needs no provider.' );
		$this->assertSame( array(), $this->sent, 'No provider is contacted without a key.' );
		$this->manager();
		$page = $this->page();
		$this->assertSame( 3, substr_count( $page, 'Not set' ) );
		$this->assertSame( 3, substr_count( $page, 'name="jls_key" value=""' ) );
		$this->assertStringNotContainsString( 'value="test"', $page, 'Nothing to test yet.' );
	}

	/**
	 * Nothing shipped in the plugins holds a provider key or a saved one:
	 * installations only get one when their operator enters it. (The installer
	 * and packaging are checked by bin/test/provider-keys.test.js.)
	 */
	public function test_nothing_shipped_holds_a_key() {
		$plugins = dirname( __DIR__, 2 );
		$files   = array_merge(
			glob( $plugins . '/jlife-scripture/*.php' ),
			glob( $plugins . '/jlife-scripture/includes/*.php' ),
			glob( $plugins . '/jlife-scripture/data/*.json' ),
			glob( $plugins . '/jlife-challenges/*.php' ),
			glob( $plugins . '/jlife-challenges/includes/*.php' )
		);
		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$text = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- repository file.
			$this->assertSame( 0, preg_match( '/define\s*\(\s*[\'"]JLIFE_(APIBIBLE|BIBLEBRAIN|YOUVERSION)_KEY[\'"]/', $text ), basename( $file ) );
			$this->assertStringNotContainsString( 'jlife_scripture_cred_', basename( $file ) === 'credentials.php' ? '' : $text, basename( $file ) );
		}
	}

	/**
	 * A participant, an editor, a signed-out visitor, a bad or other provider's
	 * nonce, an unknown provider, a GET and, on multisite, a site admin change
	 * nothing and test nothing.
	 */
	public function test_only_managers_may_change_anything() {
		foreach ( self::PROVIDERS as $p ) {
			foreach ( array( 'save', 'remove', 'test' ) as $what ) {
				$this->assertSame( 'forbidden', $this->submit( $p, $what, $this->keys[ $p ], array( 'nonce' => 'x' ) ) );
				$other = 'apibible' === $p ? 'youversion' : 'apibible';
				$this->assertSame( 'forbidden', $this->submit( $p, $what, $this->keys[ $p ], array( 'nonce' => wp_create_nonce( JLIFE_SCRIPTURE_CREDENTIAL_ACTION . '_' . $other ) ) ), 'another provider\'s nonce' );
				$fields = array(
					'provider' => $p,
					'nonce'    => wp_create_nonce( JLIFE_SCRIPTURE_CREDENTIAL_ACTION . '_' . $p ),
					'do'       => $what,
					'key'      => $this->keys[ $p ],
				);
				$this->assertSame( 'forbidden', jlife_scripture_credential_apply( 'GET', $fields ) );
			}
		}
		$this->assertSame( 'forbidden', $this->submit( 'mail', 'save', 'x-key' ) );
		$people = array( 0, $this->participant( 'en' ), self::factory()->user->create( array( 'role' => 'editor' ) ) );
		if ( is_multisite() ) {
			$this->manager( false );
			$people[] = get_current_user_id();
			$page     = jlife_scripture_credentials_admin_section( '' );
			$this->assertStringContainsString( 'Only a network administrator', $page );
			$this->assertStringNotContainsString( '<form', $page );
		}
		foreach ( $people as $id ) {
			wp_set_current_user( $id );
			foreach ( self::PROVIDERS as $p ) {
				foreach ( array( 'save', 'remove', 'test' ) as $what ) {
					$this->assertSame( 'forbidden', $this->submit( $p, $what, $this->keys[ $p ] ), "{$p} {$what} as {$id}" );
				}
			}
		}
		foreach ( self::PROVIDERS as $p ) {
			$this->assertFalse( get_option( jlife_scripture_credential_option( $p ) ) );
		}
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Each key is stored encrypted and never autoloaded; the page, the stored
	 * value, the log and the audit never hold it; replace and remove work.
	 */
	public function test_keys_are_stored_encrypted_and_never_shown() {
		global $wpdb;
		$this->save_all();
		$texts = array( $this->page(), $this->logged() );
		foreach ( self::PROVIDERS as $p ) {
			$this->assertSame( $this->keys[ $p ], jlife_scripture_credential( $p ), $p );
			$this->assertSame( 'page', jlife_scripture_credential_source( $p ), $p );
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", jlife_scripture_credential_option( $p ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- what is really stored.
			$this->assertContains( $row->autoload, array( 'off', 'no' ) );
			$texts[] = $row->option_value;
			$texts[] = (string) base64_decode( substr( $row->option_value, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- looking for plain text.
		}
		$texts[] = (string) wp_json_encode( get_option( JLIFE_SCRIPTURE_CREDENTIAL_META ) );
		foreach ( $texts as $i => $text ) {
			$this->assert_no_key( $text, "text {$i}" );
		}
		$page = $this->page();
		$this->assertSame( 3, substr_count( $page, 'Set, from this page' ) );
		$this->assertSame( 3, substr_count( $page, 'name="jls_key" value=""' ) );

		$this->assertSame( 'saved', $this->submit( 'youversion', 'save', 'made-up-second-key' ) );
		$this->assertSame( 'made-up-second-key', jlife_scripture_credential( 'youversion' ), 'Replaced.' );
		$this->assertSame( 'bad_key', $this->submit( 'youversion', 'save', '' ), 'An empty field changes nothing.' );
		$this->assertSame( 'made-up-second-key', jlife_scripture_credential( 'youversion' ) );
		$this->assertSame( 'removed', $this->submit( 'youversion', 'remove' ) );
		$this->assertSame( '', jlife_scripture_credential( 'youversion' ) );
		$this->assertSame( 'removed', $this->submit( 'youversion', 'remove' ), 'Removing nothing is fine.' );
		$this->assertSame( array(), $this->sent, 'Saving never calls a provider.' );
	}

	/**
	 * Blank, marker, placeholder and impossible keys are refused and keep what was saved.
	 */
	public function test_bad_keys_are_refused() {
		$this->save_all();
		foreach ( array( ' ', "\t\r\n", "\u{00A0}", ' MARKER-x ', 'two words', 'REPLACE_WITH_API_BIBLE_KEY', str_repeat( 'x', 201 ) ) as $bad ) {
			foreach ( self::PROVIDERS as $p ) {
				$this->assertSame( 'bad_key', $this->submit( $p, 'save', $bad ), rawurlencode( $bad ) );
			}
		}
		foreach ( self::PROVIDERS as $p ) {
			$this->assertSame( $this->keys[ $p ], jlife_scripture_credential( $p ) );
		}
		$this->assertSame( 'saved', $this->submit( 'apibible', 'save', " \t" . $this->keys['apibible'] . "\r\n" ), 'Spaces around a key are trimmed.' );
	}

	/**
	 * Saving, replacing, testing or removing one provider's key leaves the
	 * others as they were, and a value moved to another provider's option
	 * cannot be read there.
	 */
	public function test_providers_are_independent() {
		$this->save_all();
		$this->assertSame( 'removed', $this->submit( 'apibible', 'remove' ) );
		$this->assertSame( 'saved', $this->submit( 'youversion', 'save', 'made-up-new-youversion' ) );
		$this->assertSame( 'test_ok', $this->submit( 'youversion', 'test' ) );
		$this->assertSame( '', jlife_scripture_credential( 'apibible' ) );
		$this->assertSame( $this->keys['biblebrain'], jlife_scripture_credential( 'biblebrain' ) );
		$this->assertSame( 'made-up-new-youversion', jlife_scripture_credential( 'youversion' ) );
		$this->assertSame( '', jlife_scripture_credential_meta( 'biblebrain' )['test'], 'Another provider\'s test is not this one\'s.' );

		update_option( jlife_scripture_credential_option( 'apibible' ), get_option( jlife_scripture_credential_option( 'youversion' ) ), false );
		$this->assertSame( 'unreadable', jlife_scripture_credential_saved( 'apibible' )['state'], 'Sealed to its provider.' );
		$this->assertSame( '', jlife_scripture_credential( 'apibible' ) );
	}

	/**
	 * The same stored values at another address, with other host secrets, on
	 * another site of the network, or tampered with: no key, nothing sent, the
	 * page says so, and the key can still be removed.
	 */
	public function test_copied_database_cannot_use_the_keys() {
		$this->save_all();
		$values = array();
		foreach ( self::PROVIDERS as $p ) {
			$values[ $p ] = get_option( jlife_scripture_credential_option( $p ) );
		}
		$unusable = function ( $why ) {
			foreach ( self::PROVIDERS as $p ) {
				$this->assertSame( 'unreadable', jlife_scripture_credential_saved( $p )['state'], "{$why} {$p}" );
				$this->assertSame( '', jlife_scripture_credential_effective( $p ), "{$why} {$p}" );
				$this->assertSame( 'need_key', $this->submit( $p, 'test' ), "{$why} {$p}" );
			}
			$this->assertSame( 3, substr_count( jlife_scripture_credentials_admin_section( '' ), 'cannot be read here' ), $why );
		};

		$address = static fn() => 'https://copy.example.test';
		add_filter( 'pre_option_home', $address );
		$unusable( 'address' );
		remove_filter( 'pre_option_home', $address );
		$this->assertSame( $this->keys['apibible'], jlife_scripture_credential( 'apibible' ), 'Back home it works.' );

		$secrets       = $this->secrets;
		$this->secrets = array( str_repeat( 'c3', 32 ), $secrets[1] );
		$unusable( 'secrets (another installation)' );
		$this->secrets = $secrets;

		if ( is_multisite() ) {
			$home = get_option( 'home' );
			$same = static fn() => $home;
			switch_to_blog( self::factory()->blog->create() );
			add_filter( 'pre_option_home', $same );
			foreach ( self::PROVIDERS as $p ) {
				$this->assertSame( 'none', jlife_scripture_credential_saved( $p )['state'], 'Another site starts empty.' );
				update_option( jlife_scripture_credential_option( $p ), $values[ $p ] );
			}
			$unusable( 'another site' );
			remove_filter( 'pre_option_home', $same );
			restore_current_blog();
		}
		foreach ( self::PROVIDERS as $p ) {
			update_option( jlife_scripture_credential_option( $p ), substr_replace( $values[ $p ], 'A' === $values[ $p ][50] ? 'B' : 'A', 50, 1 ) );
		}
		$unusable( 'tampered' );
		foreach ( self::PROVIDERS as $p ) {
			$this->assertSame( 'removed', $this->submit( $p, 'remove' ) );
			$this->assertSame( 'none', jlife_scripture_credential_saved( $p )['state'] );
		}
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Multisite: two sites of one network keep their own keys.
	 */
	public function test_sites_keep_their_own_keys() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (CI runs this class with WP_MULTISITE=1).' );
		}
		$this->save_all();
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		foreach ( self::PROVIDERS as $p ) {
			$this->assertSame( '', jlife_scripture_credential( $p ), $p );
		}
		$this->assertSame( 'saved', $this->submit( 'apibible', 'save', 'made-up-other-site-key' ) );
		restore_current_blog();
		$this->assertSame( $this->keys['apibible'], jlife_scripture_credential( 'apibible' ) );
		switch_to_blog( $other );
		$this->assertSame( 'made-up-other-site-key', jlife_scripture_credential( 'apibible' ) );
		restore_current_blog();
	}

	/**
	 * Without proper host secrets nothing is saved and no field is offered.
	 */
	public function test_no_secure_storage_means_no_saving() {
		$sample = 'put your unique phrase here';
		$same   = str_repeat( 'a', 64 );
		foreach ( array( array( '', '' ), array( $sample, $sample ), array( $same, $same ), array( $same ) ) as $secrets ) {
			$this->secrets = $secrets;
			foreach ( self::PROVIDERS as $p ) {
				$this->assertSame( 'not_saved', $this->submit( $p, 'save', $this->keys[ $p ] ) );
				$this->assertFalse( get_option( jlife_scripture_credential_option( $p ) ) );
			}
			$page = $this->page();
			$this->assertStringContainsString( 'cannot store a key securely', $page );
			$this->assertStringNotContainsString( 'name="jls_key"', $page );
		}
	}

	/**
	 * API.Bible: the saved key reaches the client, only in its api-key header;
	 * saving a new key forgets the pause an old key caused.
	 */
	public function test_apibible_key_goes_in_the_header_only() {
		$this->assertSame( 'need_key', $this->submit( 'apibible', 'test' ) );
		$this->assertSame( 'saved', $this->submit( 'apibible', 'save', $this->keys['apibible'] ) );
		$this->assertSame( $this->keys['apibible'], jlife_challenges_apibible_key() );
		$this->assertSame( 'test_ok', $this->submit( 'apibible', 'test' ) );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( $this->keys['apibible'], $this->sent[0]['headers']['api-key'] ?? '' );
		$this->assertStringNotContainsString( $this->keys['apibible'], $this->sent[0]['url'] );

		$this->status = 401;
		$this->assertSame( 'test_failed', $this->submit( 'apibible', 'test' ) );
		$this->assertSame( 'failed', jlife_scripture_credential_meta( 'apibible' )['test'] );
		$this->assertSame( 'test_failed', $this->submit( 'apibible', 'test' ), 'Paused after a refusal: no request.' );
		$this->assertCount( 2, $this->sent );
		$this->status = 200;
		$this->assertSame( 'saved', $this->submit( 'apibible', 'save', 'made-up-fixed-key' ) );
		$this->assertSame( 'test_ok', $this->submit( 'apibible', 'test' ), 'A new key is tried at once.' );
		$this->assert_no_key( $this->logged(), 'log' );
	}

	/**
	 * YouVersion: the documented key check, the key only in X-YVP-App-Key;
	 * 200 is success, 401 failure. Saving a key does not turn on YouVersion text.
	 */
	public function test_youversion_check() {
		$this->assertSame( 'saved', $this->submit( 'youversion', 'save', $this->keys['youversion'] ) );
		$this->assertSame( 'test_ok', $this->submit( 'youversion', 'test' ) );
		$this->assertSame( 'https://api.youversion.com/v1/bibles?language_ranges[]=en&page_size=1', $this->sent[0]['url'] );
		$this->assertSame( $this->keys['youversion'], $this->sent[0]['headers']['X-YVP-App-Key'] ?? '' );
		$this->status = 401;
		$this->assertSame( 'test_failed', $this->submit( 'youversion', 'test' ) );
		$this->assert_no_key( jlife_scripture_credentials_notice( 'test_failed' ) . jlife_scripture_credentials_notice( 'test_ok' ), 'notices' );
		$source = new Jlife_Scripture_Youversion_Source();
		$this->assertWPError( $source->fetch( array(), array() ), 'Still no YouVersion text.' );
		$this->assertCount( 2, $this->sent );
		$this->assertStringContainsString( 'does not show YouVersion text yet', $this->page() );
	}

	/**
	 * A test is allowed once per interval and provider.
	 */
	public function test_tests_are_spaced_out() {
		remove_all_filters( 'jlife_scripture_credential_test_interval' );
		$this->save_all();
		$this->assertSame( 'test_ok', $this->submit( 'youversion', 'test' ) );
		$this->assertSame( 'test_wait', $this->submit( 'youversion', 'test' ) );
		$this->assertSame( 'test_ok', $this->submit( 'biblebrain', 'test' ), 'Another provider is not held up.' );
		$this->assertCount( 2, $this->sent );
	}

	/**
	 * Something that throws during a test, its message holding the request,
	 * gives the plain failure and leaves no trace.
	 */
	public function test_connection_test_contains_exceptions() {
		$this->save_all();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) {
				throw new RuntimeException( 'Tracing failed for ' . $url . wp_json_encode( $args['headers'] ?? array() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test.
			},
			1,
			3
		);
		ob_start();
		foreach ( self::PROVIDERS as $p ) {
			$this->assertSame( 'test_failed', $this->submit( $p, 'test' ), $p );
		}
		$output = (string) ob_get_clean();
		$this->assertSame( '', $output );
		$this->assert_no_key( $this->logged(), 'log' );
	}

	/**
	 * Settings saved before #402, with the Bible Brain key inside, as that code stored them.
	 *
	 * @param array $data { key, mode, users }.
	 */
	private function store_old( array $data ) {
		$nonce = random_bytes( 24 );
		update_option( JLIFE_SCRIPTURE_AUDIO_OPTION, 'v1:' . base64_encode( $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( (string) wp_json_encode( $data ), jlife_scripture_audio_seal_site(), $nonce, jlife_scripture_audio_seal_key() ) ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the storage format.
	}

	/**
	 * The earlier version's Remove, as that code did it (290934f,
	 * includes/audio-admin.php): with testers it keeps the row with no key and
	 * audio off; with no testers it deletes the row outright.
	 */
	private function old_remove() {
		$saved = jlife_scripture_audio_saved();
		if ( $saved['users'] ) {
			$this->store_old( array( 'key' => '', 'on' => false, 'mode' => 'off', 'users' => $saved['users'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- the old record.
			return;
		}
		$this->assertTrue( 'none' === $saved['state'] || delete_option( JLIFE_SCRIPTURE_AUDIO_OPTION ) );
	}

	/**
	 * Rollback, the earlier version removes the key with no testers (the row is
	 * deleted), upgrade again: the key stays removed. A site that never had
	 * audio settings is not mistaken for one.
	 */
	public function test_rollback_removal_with_no_testers_stays_removed() {
		$this->assertSame( 'saved', $this->submit( 'biblebrain', 'save', $this->keys['biblebrain'] ) );
		$this->assertSame( array(), jlife_scripture_audio_saved()['users'], 'No testers.' );
		$this->assertNotFalse( get_option( JLIFE_SCRIPTURE_AUDIO_OPTION ), 'The rollback copy exists.' );

		$this->old_remove();
		$this->assertFalse( get_option( JLIFE_SCRIPTURE_AUDIO_OPTION ), 'The earlier version deleted the row.' );

		$this->assertSame( '', jlife_scripture_audio_key(), 'Not brought back by the upgrade.' );
		$this->assertFalse( get_option( jlife_scripture_credential_option( 'biblebrain' ) ) );
		$this->assertSame( 'none', jlife_scripture_credential_source( 'biblebrain' ) );

		$writes = 0;
		$count  = static function ( $query ) use ( &$writes ) {
			$writes += (int) preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query );
			return $query;
		};
		add_filter( 'query', $count );
		jlife_scripture_audio_key();
		jlife_scripture_credential_source( 'biblebrain' );
		remove_filter( 'query', $count );
		$this->assertSame( 0, $writes, 'Once reconciled, reads write nothing.' );

		$this->assertSame( 'saved', $this->submit( 'biblebrain', 'save', 'made-up-new-key' ), 'A key can be saved again.' );
		$this->assertSame( 'made-up-new-key', jlife_scripture_audio_key() );
		$this->assertSame( 'made-up-new-key', jlife_scripture_audio_saved()['key'] );

		// With testers the earlier version keeps the row; that is covered too.
		$tester = $this->participant( 'en' );
		add_filter( 'jlife_scripture_audio_people', static fn() => array( $tester => 'Tester' ) );
		jlife_scripture_audio_admin_apply( 'POST', array( 'nonce' => wp_create_nonce( JLIFE_SCRIPTURE_AUDIO_ACTION ), 'do' => 'save', 'on' => true, 'users' => array( $tester ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one form.
		$this->old_remove();
		$this->assertNotFalse( get_option( JLIFE_SCRIPTURE_AUDIO_OPTION ) );
		$this->assertSame( '', jlife_scripture_audio_key() );
		$this->assertFalse( get_option( jlife_scripture_credential_option( 'biblebrain' ) ) );
		$this->assertSame( array( $tester ), jlife_scripture_audio_saved()['users'] );
	}

	/**
	 * A site that never had audio settings, with a key from elsewhere: no
	 * fingerprint, nothing written, nothing removed.
	 */
	public function test_site_without_audio_settings_is_left_alone() {
		$this->assertSame( 'saved', $this->submit( 'apibible', 'save', $this->keys['apibible'] ) );
		update_option( jlife_scripture_credential_option( 'biblebrain' ), jlife_scripture_credential_seal( $this->keys['biblebrain'], 'biblebrain' ), false );
		$this->assertFalse( get_option( JLIFE_SCRIPTURE_AUDIO_OPTION ) );
		$this->assertFalse( get_option( JLIFE_SCRIPTURE_CREDENTIAL_SYNCED ) );
		$this->assertSame( $this->keys['biblebrain'], jlife_scripture_audio_key() );
		$this->assertFalse( get_option( JLIFE_SCRIPTURE_CREDENTIAL_SYNCED ) );
	}

	/**
	 * The upgrade: the Bible Brain key saved inside the audio settings moves to
	 * its own option once, audio access is unchanged, and the old copy stays in
	 * step for a rollback (replace and remove included).
	 */
	public function test_upgrade_moves_the_bible_brain_key_and_keeps_rollback() {
		$tester = $this->participant( 'en' );
		$this->store_old(
			array(
				'key'   => $this->keys['biblebrain'],
				'mode'  => 'testers',
				'users' => array( $tester ),
			)
		);
		$this->assertFalse( get_option( JLIFE_SCRIPTURE_CREDENTIAL_SYNCED ) );
		$this->assertSame( $this->keys['biblebrain'], jlife_scripture_audio_key(), 'Works right after the upgrade.' );
		$this->assertSame( 'page', jlife_scripture_credential_source( 'biblebrain' ) );
		$this->assertNotFalse( get_option( jlife_scripture_credential_option( 'biblebrain' ) ) );
		$this->assertSame( md5( get_option( JLIFE_SCRIPTURE_AUDIO_OPTION ) ), get_option( JLIFE_SCRIPTURE_CREDENTIAL_SYNCED ) );
		$this->assertSame( array( 'testers', array( $tester ) ), array( jlife_scripture_audio_mode(), jlife_scripture_audio_users() ), 'Audio access unchanged.' );
		$this->assertSame( $this->keys['biblebrain'], jlife_scripture_audio_saved()['key'], 'The rollback copy stays.' );

		$moved = get_option( jlife_scripture_credential_option( 'biblebrain' ) );
		jlife_scripture_credential_migrate();
		$this->assertSame( $moved, get_option( jlife_scripture_credential_option( 'biblebrain' ) ), 'Only once.' );

		$this->assertSame( 'saved', $this->submit( 'biblebrain', 'save', 'made-up-replaced-key' ) );
		$this->assertSame( 'made-up-replaced-key', jlife_scripture_audio_saved()['key'], 'Rollback copy follows a replacement.' );
		$this->assertSame( array( 'testers', array( $tester ) ), array( jlife_scripture_audio_mode(), jlife_scripture_audio_users() ) );
		$this->assertSame( 'removed', $this->submit( 'biblebrain', 'remove' ) );
		$this->assertSame( '', jlife_scripture_audio_key() );
		$this->assertSame( '', jlife_scripture_audio_saved()['key'], 'A removed key does not come back after a rollback.' );
		$this->assertSame( array( 'off', array( $tester ) ), array( jlife_scripture_audio_mode(), jlife_scripture_audio_saved()['users'] ), 'Audio goes off; the testers stay listed.' );
		jlife_scripture_credential_migrate();
		$this->assertSame( '', jlife_scripture_audio_key(), 'Not brought back by the move.' );
	}

	/**
	 * A rollback, a key change in the earlier version, then the upgrade again:
	 * what the earlier version saved is what is used. Removal there stays
	 * removed; a replacement there is picked up; a change of testers only
	 * leaves the key as it is. A normal read writes nothing.
	 */
	public function test_rollback_then_upgrade_again() {
		$tester = $this->participant( 'en' );
		add_filter( 'jlife_scripture_audio_people', static fn() => array( $tester => 'Tester' ) );
		$this->assertSame( 'saved', $this->submit( 'biblebrain', 'save', $this->keys['biblebrain'] ) );
		$this->assertSame( 'saved', jlife_scripture_audio_admin_apply( 'POST', array( 'nonce' => wp_create_nonce( JLIFE_SCRIPTURE_AUDIO_ACTION ), 'do' => 'save', 'on' => true, 'users' => array( $tester ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one form.

		// The earlier version, after a rollback, replaces the key.
		$this->store_old( array( 'key' => 'made-up-rollback-key', 'mode' => 'testers', 'users' => array( $tester ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( 'made-up-rollback-key', jlife_scripture_audio_key(), 'A replacement there is used.' );
		$this->assertSame( 'page', jlife_scripture_credential_source( 'biblebrain' ) );

		// It changes only the testers: the key stays, nothing is rewritten.
		$this->store_old( array( 'key' => 'made-up-rollback-key', 'mode' => 'testers', 'users' => array( $tester, 7 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$kept = get_option( jlife_scripture_credential_option( 'biblebrain' ) );
		$this->assertSame( 'made-up-rollback-key', jlife_scripture_audio_key() );
		$this->assertSame( $kept, get_option( jlife_scripture_credential_option( 'biblebrain' ) ) );

		// It removes the key (that version also turns audio off).
		$this->store_old( array( 'key' => '', 'mode' => 'off', 'users' => array( $tester ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( '', jlife_scripture_audio_key(), 'A removal there stays removed.' );
		$this->assertFalse( get_option( jlife_scripture_credential_option( 'biblebrain' ) ) );
		$this->assertSame( 'none', jlife_scripture_credential_source( 'biblebrain' ) );
		$this->assertSame( array(), jlife_scripture_audio_users() );

		$writes = 0;
		$count  = static function ( $query ) use ( &$writes ) {
			$writes += (int) preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query );
			return $query;
		};
		add_filter( 'query', $count );
		jlife_scripture_audio_key();
		jlife_scripture_credential_source( 'biblebrain' );
		remove_filter( 'query', $count );
		$this->assertSame( 0, $writes, 'Once in step, reads write nothing.' );
	}

	/**
	 * Saving or removing the Bible Brain key never reports success with the two
	 * copies different: if the rollback copy cannot be written nothing changes;
	 * if the key's own option cannot be written the copy is put back.
	 */
	public function test_bible_brain_copies_never_diverge() {
		$tester = $this->participant( 'en' );
		add_filter( 'jlife_scripture_audio_people', static fn() => array( $tester => 'Tester' ) );
		$this->assertSame( 'saved', $this->submit( 'biblebrain', 'save', $this->keys['biblebrain'] ) );
		jlife_scripture_audio_admin_apply( 'POST', array( 'nonce' => wp_create_nonce( JLIFE_SCRIPTURE_AUDIO_ACTION ), 'do' => 'save', 'on' => true, 'users' => array( $tester ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one form.
		$copy = get_option( JLIFE_SCRIPTURE_AUDIO_OPTION );
		$own  = get_option( jlife_scripture_credential_option( 'biblebrain' ) );
		$same = function ( $why ) use ( $copy, $own, $tester ) {
			$this->assertSame( $copy, get_option( JLIFE_SCRIPTURE_AUDIO_OPTION ), $why );
			$this->assertSame( $own, get_option( jlife_scripture_credential_option( 'biblebrain' ) ), $why );
			$this->assertSame( $this->keys['biblebrain'], jlife_scripture_audio_key(), $why );
			$this->assertSame( $this->keys['biblebrain'], jlife_scripture_audio_saved()['key'], $why );
			$this->assertSame( array( $tester ), jlife_scripture_audio_users(), $why );
		};

		$refuse = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_' . JLIFE_SCRIPTURE_AUDIO_OPTION, $refuse, 10, 2 );
		$this->assertSame( 'not_saved', $this->submit( 'biblebrain', 'save', 'made-up-replacement' ) );
		$same( 'copy cannot be written: replace' );
		$this->assertSame( 'not_saved', $this->submit( 'biblebrain', 'remove' ) );
		$same( 'copy cannot be written: remove' );
		remove_filter( 'pre_update_option_' . JLIFE_SCRIPTURE_AUDIO_OPTION, $refuse, 10 );

		$option = jlife_scripture_credential_option( 'biblebrain' );
		add_filter( 'pre_update_option_' . $option, $refuse, 10, 2 );
		$this->assertSame( 'not_saved', $this->submit( 'biblebrain', 'save', 'made-up-replacement' ) );
		$this->assertSame( $this->keys['biblebrain'], jlife_scripture_audio_saved()['key'], 'The copy is put back.' );
		$this->assertSame( $this->keys['biblebrain'], jlife_scripture_audio_key() );
		$this->assertSame( $own, get_option( $option ) );
		remove_filter( 'pre_update_option_' . $option, $refuse, 10 );

		$this->assertSame( 'removed', $this->submit( 'biblebrain', 'remove' ) );
		$this->assertSame( '', jlife_scripture_audio_saved()['key'] );
		$this->assertSame( '', jlife_scripture_audio_key() );
	}

	/**
	 * API.Bible pauses and the monthly count: a site's own saved key has its
	 * own, so a refusal or a new key on one site never stops or clears
	 * another's. A key every site shares (from the server or code) keeps one
	 * set for the network.
	 */
	public function test_apibible_pauses_and_usage_follow_the_key() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (CI runs this class with WP_MULTISITE=1).' );
		}
		$a = get_current_blog_id();
		$b = self::factory()->blog->create();
		$this->assertSame( 'saved', $this->submit( 'apibible', 'save', $this->keys['apibible'] ) );
		switch_to_blog( $b );
		$this->assertSame( 'saved', $this->submit( 'apibible', 'save', 'made-up-site-b-key' ) );
		restore_current_blog();

		$this->status = 403;
		$this->assertSame( 'test_failed', $this->submit( 'apibible', 'test' ) );
		$this->assertSame( 'test_failed', $this->submit( 'apibible', 'test' ), 'Site A paused.' );
		$this->assertCount( 1, $this->sent );
		$this->status = 200;
		switch_to_blog( $b );
		$this->assertSame( 'test_ok', $this->submit( 'apibible', 'test' ), 'Site B is not paused by site A.' );
		$this->assertCount( 2, $this->sent );
		$this->assertSame( 'made-up-site-b-key', $this->sent[1]['headers']['api-key'] ?? '' );
		$this->assertSame( 1, jlife_challenges_apibible_usage()['calls'], 'Site B counts its own calls.' );
		$this->assertSame( 'saved', $this->submit( 'apibible', 'save', 'made-up-site-b-key-2' ) );
		restore_current_blog();
		$this->assertSame( 'test_failed', $this->submit( 'apibible', 'test' ), 'Site B saving a key does not clear site A.' );
		$this->assertCount( 2, $this->sent );
		$this->assertSame( 1, jlife_challenges_apibible_usage()['calls'] );
		$this->assertSame( 'saved', $this->submit( 'apibible', 'save', 'made-up-site-a-key-2' ) );
		$this->assertSame( 'test_ok', $this->submit( 'apibible', 'test' ), 'Site A\'s own new key is tried at once.' );
		$this->assertSame( $a, get_current_blog_id() );

		// One key shared by every site: one set of pauses and one count.
		add_filter( 'jlife_challenges_apibible_key', static fn() => 'made-up-shared-key', 20 );
		$this->assertSame( '', jlife_challenges_apibible_scope() );
		$this->status = 403;
		$this->assertSame( 'test_failed', $this->submit( 'apibible', 'test' ) );
		$sent = count( $this->sent );
		switch_to_blog( $b );
		$this->assertSame( 'test_failed', $this->submit( 'apibible', 'test' ), 'Shared key: paused for every site.' );
		$this->assertSame( 'saved', $this->submit( 'apibible', 'save', 'made-up-site-b-key-3' ) );
		$this->assertSame( 'test_failed', $this->submit( 'apibible', 'test' ), 'A site saving its own key does not clear the shared pause.' );
		restore_current_blog();
		$this->assertCount( $sent, $this->sent );
		$this->assertSame( 1, jlife_challenges_apibible_usage()['calls'], 'Shared count.' );
	}

	/**
	 * An unreadable old value is not moved, not deleted, and tried again later.
	 */
	public function test_unreadable_old_settings_are_left_alone() {
		$this->store_old( array( 'key' => $this->keys['biblebrain'], 'mode' => 'testers', 'users' => array( 5 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$old           = get_option( JLIFE_SCRIPTURE_AUDIO_OPTION );
		$secrets       = $this->secrets;
		$this->secrets = array( str_repeat( 'c3', 32 ), $secrets[1] );
		$this->assertSame( '', jlife_scripture_audio_key() );
		$this->assertFalse( get_option( JLIFE_SCRIPTURE_CREDENTIAL_SYNCED ) );
		$this->assertSame( $old, get_option( JLIFE_SCRIPTURE_AUDIO_OPTION ) );
		$this->secrets = $secrets;
		$this->assertSame( $this->keys['biblebrain'], jlife_scripture_audio_key(), 'Moved once it can be read.' );
	}

	/**
	 * The server configuration wins for all three; a key saved on the page
	 * waits as a standby and is named as not in use; a placeholder in the
	 * configuration does not count.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_server_configuration_comes_first() {
		$this->save_all();
		define( 'JLIFE_APIBIBLE_KEY', 'REPLACE_WITH_API_BIBLE_KEY' );
		define( 'JLIFE_BIBLEBRAIN_KEY', 'made-up-host-biblebrain' );
		define( 'JLIFE_YOUVERSION_KEY', 'made-up-host-youversion' );
		$this->assertSame( $this->keys['apibible'], jlife_challenges_apibible_key(), 'A placeholder is not a key: the page\'s key is used.' );
		$this->assertSame( 'page', jlife_scripture_credential_source( 'apibible' ) );
		$this->assertSame( 'made-up-host-biblebrain', jlife_scripture_audio_key() );
		$this->assertSame( 'made-up-host-youversion', jlife_scripture_credential( 'youversion' ) );
		foreach ( array( 'biblebrain', 'youversion' ) as $p ) {
			$this->assertSame( 'server', jlife_scripture_credential_source( $p ) );
			$this->assertSame( 'saved', $this->submit( $p, 'save', 'made-up-standby-' . $p ), 'A standby key can be saved.' );
			$this->assertSame( 'made-up-standby-' . $p, jlife_scripture_credential_saved( $p )['key'] );
			$this->assertSame( 'made-up-host-' . $p, jlife_scripture_credential( $p ), 'but is not used' );
		}
		$page = $this->page();
		$this->assertSame( 2, substr_count( $page, 'Set, from the server configuration (a key saved on this page is not in use)' ) );
		$this->assertStringContainsString( 'waits until that one is removed', $page );
		foreach ( array( 'made-up-host', 'made-up-standby' ) as $text ) {
			$this->assertStringNotContainsString( $text, $page );
		}
	}

	/**
	 * Code on the server that replaces a key (a test filter) is named as such,
	 * without its key.
	 */
	public function test_code_override_is_named() {
		add_filter( 'jlife_scripture_audio_key', static fn() => 'made-up-code-key' );
		$this->assertSame( 'other', jlife_scripture_credential_source( 'biblebrain' ) );
		$page = $this->page();
		$this->assertStringContainsString( 'Set by code on this server', $page );
		$this->assertStringNotContainsString( 'made-up-code-key', $page );
	}
}
