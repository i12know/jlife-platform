<?php
/**
 * Bible Brain settings on J-Life → Scripture (#289): who may change them, the
 * key is stored encrypted and never shown, a copied database has no usable
 * settings, and audio stays off until it is turned on. Also the QA loader's
 * WP-Admin mode (#391).
 *
 * @package jlife-scripture
 */

/**
 * Settings tests. CI runs them with WP_MULTISITE=1 as well.
 */
class Test_Audio_Admin extends Jlife_Scripture_TestCase {

	const KEY = 'made-up-admin-key-0123456789';

	/**
	 * This host's two secrets.
	 *
	 * @var string[]
	 */
	private $secrets = array();

	/**
	 * Requests to Bible Brain.
	 *
	 * @var string[]
	 */
	private $sent = array();

	/**
	 * What Bible Brain answers.
	 *
	 * @var int
	 */
	private $status = 200;

	/**
	 * Someone who may be a tester.
	 *
	 * @var int
	 */
	private $tester = 0;

	/**
	 * Proper host secrets, one participant, a mocked provider and a manager signed in.
	 */
	public function set_up() {
		parent::set_up();
		$this->secrets = array( str_repeat( 'a1', 32 ), str_repeat( 'b2', 32 ) );
		$this->tester  = $this->participant( 'en' );
		add_filter( 'jlife_scripture_audio_host_secrets', fn() => $this->secrets );
		add_filter( 'jlife_scripture_audio_people', fn() => array( $this->tester => 'Test <b>Person</b>' ) );
		$this->provider();
		$this->manager();
	}

	/**
	 * Record and answer provider requests.
	 */
	private function provider() {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( false !== $pre ) {
					return $pre;
				}
				$this->sent[] = $url;
				return array(
					'response' => array(
						'code'    => $this->status,
						'message' => '',
					),
					'headers'  => array(),
					'cookies'  => array(),
					'body'     => '{"copyright":{"copyright":"Notice ' . self::KEY . '"}}',
				);
			},
			PHP_INT_MAX,
			3
		);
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
	 * Submit the form as the signed-in person.
	 *
	 * @param string $what   save|remove|test.
	 * @param array  $fields Other fields.
	 * @return string Result code.
	 */
	private function submit( $what, $fields = array() ) {
		return jlife_scripture_audio_admin_apply(
			'POST',
			$fields + array(
				'nonce' => wp_create_nonce( JLIFE_SCRIPTURE_AUDIO_ACTION ),
				'do'    => $what,
			)
		);
	}

	/**
	 * Turn audio on with a key and the tester.
	 *
	 * @return string Result code.
	 */
	private function turn_on() {
		return $this->submit(
			'save',
			array(
				'key'   => self::KEY,
				'on'    => true,
				'users' => array( $this->tester ),
			)
		);
	}

	/**
	 * A participant, an editor, a signed-out visitor, a bad nonce, a GET and,
	 * on multisite, a site admin change nothing and test nothing.
	 */
	public function test_only_managers_may_change_anything() {
		$good = array(
			'key'   => self::KEY,
			'on'    => true,
			'users' => array( $this->tester ),
		);
		foreach ( array( 'save', 'remove', 'test' ) as $what ) {
			$this->assertSame( 'forbidden', $this->submit( $what, array( 'nonce' => 'x' ) + $good ) );
			$valid = array(
				'nonce' => wp_create_nonce( JLIFE_SCRIPTURE_AUDIO_ACTION ),
				'do'    => $what,
			);
			$this->assertSame( 'forbidden', jlife_scripture_audio_admin_apply( 'GET', $good + $valid ) );
		}
		$people = array( 0, $this->tester, self::factory()->user->create( array( 'role' => 'editor' ) ) );
		if ( is_multisite() ) {
			$this->manager( false );
			$people[] = get_current_user_id();
			$page     = jlife_scripture_audio_admin_section( '' );
			$this->assertStringContainsString( 'Only a network administrator', $page );
			$this->assertStringNotContainsString( '<form', $page );
			$this->assertStringNotContainsString( 'Person', $page );
		}
		foreach ( $people as $id ) {
			wp_set_current_user( $id );
			foreach ( array( 'save', 'remove', 'test' ) as $what ) {
				$this->assertSame( 'forbidden', $this->submit( $what, $good ), "{$what} as {$id}" );
			}
			$this->assertSame( array(), jlife_scripture_audio_people() );
		}
		$this->assertFalse( get_option( JLIFE_SCRIPTURE_AUDIO_OPTION ) );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Off by default; on only with a key and a tester; the stored value, page
	 * and log never hold the key; replace, keep, turn off and remove work.
	 */
	public function test_key_is_stored_encrypted_and_never_shown() {
		global $wpdb;
		$this->assertSame( array(), jlife_scripture_audio_users() );
		$this->assertSame( 'need_key', $this->submit( 'save', array( 'on' => true ) ) );
		$this->assertSame( 'need_key', $this->submit( 'test' ) );
		$stranger = array(
			'key'   => self::KEY,
			'on'    => true,
			'users' => array( 0, 999999 ),
		);
		$this->assertSame( 'need_testers', $this->submit( 'save', $stranger ) );
		$this->assertFalse( get_option( JLIFE_SCRIPTURE_AUDIO_OPTION ) );

		$this->assertSame( 'saved', $this->submit( 'save', array( 'key' => " \t" . self::KEY . "\r\n" ) ) );
		$this->assertSame( self::KEY, jlife_scripture_audio_key() );
		$this->assertSame( array(), jlife_scripture_audio_users(), 'A key alone turns nothing on.' );
		$this->assertSame( 'saved', $this->turn_on() );
		$this->assertSame( array( $this->tester ), jlife_scripture_audio_users() );
		$this->assertTrue( jlife_scripture_audio_allowed( $this->tester ) );

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", JLIFE_SCRIPTURE_AUDIO_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- what is really stored.
		$this->assertContains( $row->autoload, array( 'off', 'no' ) );
		$page = jlife_scripture_audio_admin_section( '' );
		$raw  = (string) base64_decode( substr( $row->option_value, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- looking for plain text.
		foreach ( array( $row->option_value, $raw, $page, $this->logged() ) as $text ) {
			$this->assertStringNotContainsString( self::KEY, $text );
		}
		$this->assertStringNotContainsString( $row->option_value, $page );
		$this->assertStringContainsString( 'Set, from this page', $page );
		$this->assertStringContainsString( 'Test &lt;b&gt;Person&lt;/b&gt;', $page );
		$this->assertStringContainsString( 'name="jls_key" value=""', $page );

		$this->assertSame( 'saved', $this->submit( 'save', array( 'key' => 'made-up-second-key' ) ) );
		$this->assertSame( 'made-up-second-key', jlife_scripture_audio_key(), 'Replaced.' );
		$this->assertSame( 'saved', $this->submit( 'save', array( 'users' => array( $this->tester ) ) ) );
		$this->assertSame( 'made-up-second-key', jlife_scripture_audio_key(), 'An empty field keeps the key.' );
		$this->assertSame( array(), jlife_scripture_audio_users(), 'Off again.' );
		$this->turn_on();
		$this->assertSame( 'removed', $this->submit( 'remove' ) );
		$this->assertSame( '', jlife_scripture_audio_key() );
		$this->assertSame( array(), jlife_scripture_audio_users() );
		$this->assertSame( array(), $this->sent, 'Saving never calls the provider.' );
	}

	/**
	 * Blank, padded-marker and impossible keys are refused and keep what was saved.
	 */
	public function test_bad_keys_are_refused() {
		$this->turn_on();
		foreach ( array( ' ', "\t\r\n", "\u{00A0}", ' MARKER-x ', 'marker-x', 'two words', str_repeat( 'x', 201 ) ) as $bad ) {
			$this->assertSame( 'bad_key', $this->submit( 'save', array( 'key' => $bad ) ), rawurlencode( $bad ) );
		}
		$this->assertSame( self::KEY, jlife_scripture_audio_key() );
		$this->assertSame( array( $this->tester ), jlife_scripture_audio_users() );
	}

	/**
	 * Assert that the saved settings are not used here, and the page says so.
	 *
	 * @param string $why Case.
	 */
	private function assert_unusable( $why ) {
		$this->assertSame( 'unreadable', jlife_scripture_audio_saved()['state'], $why );
		$this->assertSame( '', jlife_scripture_audio_key(), $why );
		$this->assertSame( array(), jlife_scripture_audio_users(), $why );
		$this->assertSame( 'need_key', $this->submit( 'test' ), $why );
		$this->assertStringContainsString( 'cannot be read here', jlife_scripture_audio_admin_section( '' ), $why );
	}

	/**
	 * The same database row at another address, with other host secrets, on
	 * another site of the network, or tampered with: no key, audio off, nothing
	 * sent. It can still be removed.
	 */
	public function test_copied_database_has_no_usable_settings() {
		$this->turn_on();
		$value   = get_option( JLIFE_SCRIPTURE_AUDIO_OPTION );
		$secrets = $this->secrets;
		$address = static fn() => 'https://copy.example.test';
		add_filter( 'pre_option_home', $address );
		$this->assert_unusable( 'address' );
		remove_filter( 'pre_option_home', $address );
		$this->assertSame( self::KEY, jlife_scripture_audio_key() );
		$this->secrets = array( str_repeat( 'c3', 32 ), $secrets[1] );
		$this->assert_unusable( 'secrets' );
		$this->secrets = $secrets;
		if ( is_multisite() ) {
			$home = get_option( 'home' );
			$same = static fn() => $home;
			switch_to_blog( self::factory()->blog->create() );
			add_filter( 'pre_option_home', $same );
			update_option( JLIFE_SCRIPTURE_AUDIO_OPTION, $value );
			$this->assert_unusable( 'another site' );
			remove_filter( 'pre_option_home', $same );
			restore_current_blog();
		}
		update_option( JLIFE_SCRIPTURE_AUDIO_OPTION, substr_replace( $value, 'A' === $value[50] ? 'B' : 'A', 50, 1 ) );
		$this->assert_unusable( 'tampered' );
		$this->assertSame( 'removed', $this->submit( 'remove' ) );
		$this->assertSame( 'none', jlife_scripture_audio_saved()['state'] );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Without proper secrets in the host's configuration nothing is saved, in
	 * any form, and the page offers no field.
	 */
	public function test_no_secure_storage_means_no_saving() {
		$sample = 'put your unique phrase here';
		$same   = str_repeat( 'a', 64 );
		foreach ( array( array( '', '' ), array( $sample, $sample ), array( $same, $same ), array( $same ) ) as $secrets ) {
			$this->secrets = $secrets;
			$this->assertSame( 'not_saved', $this->turn_on() );
			$this->assertFalse( get_option( JLIFE_SCRIPTURE_AUDIO_OPTION ) );
			$page = jlife_scripture_audio_admin_section( '' );
			$this->assertStringContainsString( 'cannot store a key securely', $page );
			$this->assertStringNotContainsString( 'jls_key', $page );
		}
	}

	/**
	 * The connection test sends one request and reports only success or failure.
	 */
	public function test_connection_test() {
		$this->submit( 'save', array( 'key' => self::KEY ) );
		$this->assertSame( 'test_ok', $this->submit( 'test' ) );
		$this->assertCount( 1, $this->sent );
		$this->status = 401;
		$this->assertSame( 'test_failed', $this->submit( 'test' ) );
		$this->assertCount( 2, $this->sent );
		foreach ( array( 'test_ok', 'test_failed' ) as $code ) {
			$this->assertStringNotContainsString( self::KEY, jlife_scripture_audio_admin_notice( $code ) );
		}
		$this->assertSame( '', jlife_scripture_audio_admin_notice( 'anything' ) );
		$this->assertSame( '', $this->logged() );
	}

	/**
	 * Something on the host that throws during the connection test, its message
	 * holding the request URL, gives the plain failure and leaves no trace.
	 */
	public function test_connection_test_contains_exceptions() {
		$this->submit( 'save', array( 'key' => self::KEY ) );
		$thrown = '';
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$thrown ) {
				$thrown = $url;
				throw new RuntimeException( 'Tracing failed for ' . $url ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test.
			},
			1,
			3
		);
		ob_start();
		$code   = $this->submit( 'test' );
		$output = (string) ob_get_clean();
		$this->assertStringContainsString( self::KEY, $thrown, 'The exception did hold the key.' );
		$this->assertSame( 'test_failed', $code );
		$this->assertSame( '', $output . $this->logged() );
	}

	/**
	 * Settings saved before there were modes, as the earlier code stored them.
	 *
	 * @param bool $on Audio on.
	 */
	private function store_old( $on ) {
		$nonce = random_bytes( 24 );
		$json  = wp_json_encode(
			array(
				'key'   => self::KEY,
				'on'    => $on,
				'users' => array( $this->tester ),
			)
		);
		update_option( JLIFE_SCRIPTURE_AUDIO_OPTION, 'v1:' . base64_encode( $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $json, jlife_scripture_audio_seal_site(), $nonce, jlife_scripture_audio_seal_key() ) ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the storage format.
	}

	/**
	 * Who may listen, as the reader and the endpoint see it, for a reading of
	 * campaign 3 unless another is named. The endpoint gets a payload signed
	 * for that person and campaign, as the reader would give them.
	 *
	 * @param int $user_id  User.
	 * @param int $campaign The reading's campaign.
	 * @return array{ 0: bool, 1: bool } Buttons on their own reader; the endpoint's permission.
	 */
	private function access( $user_id, $campaign = 3 ) {
		$manager = get_current_user_id();
		wp_set_current_user( $user_id );
		$buttons = false !== strpos( jlife_scripture_render_day( $this->day( 'Mark 1:15' ), $user_id, array( 'campaign' => $campaign ) ), 'class="jls-listen"' );
		$request = new WP_REST_Request( 'POST', '/jlife/v1/scripture-audio' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'payload', jlife_scripture_audio_payload( $user_id, 'BSB', array( 'Mark 1:15' ), $campaign ) );
		$allowed = true === jlife_scripture_audio_permission( $request );
		wp_set_current_user( $manager );
		return array( $buttons, $allowed );
	}

	/**
	 * After the upgrade, settings saved earlier keep doing what they did.
	 */
	public function test_saved_settings_keep_their_access() {
		$other = $this->participant( 'en' );
		add_filter( 'jlife_scripture_audio_eligible', '__return_true' );
		$this->store_old( true );
		$this->assertSame( 'testers', jlife_scripture_audio_saved()['mode'] );
		$this->assertSame( array( true, true ), $this->access( $this->tester ) );
		$this->assertSame( array( false, false ), $this->access( $other ), 'Enrolled, but not a tester.' );
		$this->store_old( false );
		$this->assertSame( 'off', jlife_scripture_audio_mode() );
		$this->assertSame( array( false, false ), $this->access( $this->tester ) );
		delete_option( JLIFE_SCRIPTURE_AUDIO_OPTION );
		$this->assertSame( 'off', jlife_scripture_audio_mode(), 'Nothing saved: off.' );
	}

	/**
	 * The beta: every participant enrolled in the reading's campaign, now and
	 * later, in the reader and at the endpoint alike; nobody else, no other
	 * campaign, and nobody signed out. The testers stay listed through every
	 * change and keep access.
	 */
	public function test_all_enrolled_participants() {
		$enrolled = array(); // Enrolled in campaign 3.
		add_filter(
			'jlife_scripture_audio_eligible',
			function ( $ok, $id, $campaign ) use ( &$enrolled ) {
				return 3 === $campaign && in_array( $id, $enrolled, true );
			},
			10,
			3
		);
		$reader   = $this->participant( 'en' );
		$outsider = $this->participant( 'en' );

		$this->assertSame( 'need_key', $this->submit( 'save', array( 'mode' => 'all' ) ) );
		$this->assertSame( 'saved', $this->submit( 'save', array( 'key' => self::KEY, 'mode' => 'all' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( array( 'all', array() ), array( jlife_scripture_audio_mode(), jlife_scripture_audio_users() ) );
		$this->assertSame( array( false, false ), $this->access( $reader ), 'Not enrolled yet.' );
		$enrolled[] = $reader;
		$this->assertSame( array( true, true ), $this->access( $reader ), 'Joined later: no approval needed.' );
		$this->assertSame( array( false, false ), $this->access( $reader, 4 ), 'Not for a campaign they are not in.' );
		$this->assertSame( array( false, false ), $this->access( $reader, 0 ), 'Not for a reading outside a campaign.' );
		$this->assertSame( array( false, false ), $this->access( $outsider ) );
		$this->assertSame( array( false, false ), $this->access( 0 ) );
		$this->assertStringContainsString( 'On for all enrolled participants (beta), from this page', jlife_scripture_audio_admin_section( '' ) );

		// Testers mode, then off, then the beta again: the list stays.
		$this->assertSame( 'saved', $this->submit( 'save', array( 'mode' => 'testers', 'users' => array( $this->tester ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( array( false, false ), $this->access( $reader ), 'Testers only.' );
		$this->assertSame( array( true, true ), $this->access( $this->tester ) );
		$this->assertSame( 'saved', $this->submit( 'save', array( 'mode' => 'off', 'users' => array( $this->tester ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( array( false, false ), $this->access( $this->tester ) );
		$this->assertSame( array( $this->tester ), jlife_scripture_audio_saved()['users'] );
		$this->assertSame( 'saved', $this->submit( 'save', array( 'mode' => 'all', 'users' => array( $this->tester ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( array( true, true ), $this->access( $this->tester ), 'A tester who is not enrolled keeps access.' );
		$this->assertSame( array( true, true ), $this->access( $this->tester, 4 ), 'On any reading.' );
		$this->assertSame( array( true, true ), $this->access( $reader ) );
		$this->assertStringContainsString( 'value="all" checked', jlife_scripture_audio_admin_section( '' ) );

		// Removing the key turns it off and keeps the list.
		$this->assertSame( 'removed', $this->submit( 'remove' ) );
		$this->assertSame( array( 'off', array( $this->tester ) ), array( jlife_scripture_audio_mode(), jlife_scripture_audio_saved()['users'] ) );
		$this->assertSame( array( false, false ), $this->access( $reader ) );
		$this->assertSame( 'forbidden', $this->submit( 'save', array( 'mode' => 'everyone' ) ) );
	}

	/**
	 * The page is shown while the person is enrolled; by the time they press
	 * play they have left. The endpoint asks again and refuses.
	 */
	public function test_enrollment_ending_after_the_page() {
		$enrolled = true;
		add_filter(
			'jlife_scripture_audio_eligible',
			function () use ( &$enrolled ) {
				return $enrolled;
			}
		);
		$this->submit( 'save', array( 'key' => self::KEY, 'mode' => 'all' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$reader = $this->participant( 'en' );
		wp_set_current_user( $reader );
		$html = jlife_scripture_render_day( $this->day( 'Mark 1:15' ), $reader, array( 'campaign' => 3 ) );
		$this->assertSame( 1, preg_match( '/data-jls-audio="([^"]+)"/', $html, $m ) );
		$payload = json_decode( html_entity_decode( $m[1] ), true )['payload'];
		$this->assertSame( array( get_current_blog_id(), 3 ), array( jlife_scripture_audio_open_payload( $payload )['s'], jlife_scripture_audio_open_payload( $payload )['c'] ), 'Signed for this site and campaign.' );
		$request = new WP_REST_Request( 'POST', '/jlife/v1/scripture-audio' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'payload', $payload );
		$this->assertTrue( jlife_scripture_audio_permission( $request ) );
		$enrolled = false;
		$this->assertWPError( jlife_scripture_audio_permission( $request ), 'Left after the page was shown.' );
		$request->set_param( 'payload', '' );
		$enrolled = true;
		$this->assertWPError( jlife_scripture_audio_permission( $request ), 'No payload, no audio.' );
	}

	/**
	 * A payload signed on one site of the network is refused on another, even
	 * though the sites share salts and the person qualifies on both.
	 */
	public function test_payload_stays_on_its_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (CI runs this class with WP_MULTISITE=1).' );
		}
		add_filter( 'jlife_scripture_audio_eligible', '__return_true' );
		add_filter( 'jlife_scripture_audio_mode', static fn() => 'all' );
		$reader = $this->participant( 'en' );
		wp_set_current_user( $reader );
		$payload = jlife_scripture_audio_payload( $reader, 'BSB', array( 'Mark 1:15' ), 3 );
		$request = new WP_REST_Request( 'POST', '/jlife/v1/scripture-audio' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'payload', $payload );
		$this->assertTrue( jlife_scripture_audio_permission( $request ) );
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$this->assertNull( jlife_scripture_audio_open_payload( $payload ) );
		$this->assertWPError( jlife_scripture_audio_permission( $request ) );
		$this->assertWPError( jlife_scripture_audio_rest( $request ) );
		restore_current_blog();
		$this->assertTrue( jlife_scripture_audio_permission( $request ), 'Still good at home.' );
	}

	/**
	 * A temporary file's filter wins, and the page says so without its key.
	 */
	public function test_temporary_file_wins() {
		$this->turn_on();
		add_filter( 'jlife_scripture_audio_key', static fn() => 'MARKER-temporary' );
		add_filter( 'jlife_scripture_audio_users', static fn() => array( 7, 8 ) );
		$page = jlife_scripture_audio_admin_section( '' );
		$this->assertStringContainsString( 'Set, from a temporary file on this server', $page );
		$this->assertStringContainsString( 'On for testers: 2, from a temporary file on this server', $page );
		$this->assertStringNotContainsString( 'MARKER-', $page );
	}

	/**
	 * The server configuration wins, even over a saved key: the fields go away
	 * and a submitted key or list is ignored.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_server_configuration_wins() {
		$this->turn_on();
		define( 'JLIFE_BIBLEBRAIN_KEY', 'made-up-host-key' );
		$this->assertSame( 'made-up-host-key', jlife_scripture_audio_key() );
		$this->assertSame( 'saved', $this->submit( 'save', array( 'key' => 'another-key' ) ) );
		$this->assertSame( self::KEY, jlife_scripture_audio_saved()['key'] );
		$this->turn_on();
		$this->submit( 'save', array( 'mode' => 'all' ) );
		add_filter( 'jlife_scripture_audio_eligible', '__return_true' );
		define( 'JLIFE_SCRIPTURE_AUDIO_USERS', array() );
		$this->assertSame( array(), jlife_scripture_audio_users(), 'An empty list is off.' );
		$this->assertSame( 'testers', jlife_scripture_audio_mode(), 'A host list means testers, even over a saved beta.' );
		$this->assertFalse( jlife_scripture_audio_allowed( $this->tester ) );
		$page = jlife_scripture_audio_admin_section( '' );
		$this->assertStringContainsString( 'Set, from the server configuration', $page );
		foreach ( array( 'name="jls_key"', 'name="jls_mode"', 'value="save"', 'made-up-host-key', self::KEY ) as $text ) {
			$this->assertStringNotContainsString( $text, $page );
		}
	}

	/**
	 * Stand in for the QA host, with the loader and an audio.json. Once per process.
	 *
	 * @param string $audio The audio.json fields besides "until".
	 * @return string The private place.
	 */
	private function qa_host( $audio ) {
		$base = get_temp_dir() . 'jls-admin-' . wp_generate_password( 12, false );
		define( 'JLIFE_INSTALL_MAIL', $base . '/mail.json' );
		define( 'JLIFE_INSTALL_STATE', $base . '/state' );
		define( 'JLIFE_PHOTO_DIR', $base . '/photos' );
		array_map( 'wp_mkdir_p', array( $base . '/state', $base . '/photos', $base . '/qa-audio' ) );
		// phpcs:disable WordPress.WP.AlternativeFunctions -- private test files.
		file_put_contents( $base . '/qa-audio/audio.json', '{"until":"' . gmdate( 'c', time() + 600 ) . '",' . $audio . '}' );
		chmod( $base . '/qa-audio/audio.json', 0600 );
		chmod( $base . '/qa-audio', 0700 );
		copy( __DIR__ . '/qa-audio-settings.php', $base . '/qa-audio-settings.php' );
		// phpcs:enable
		add_filter( 'pre_option_home', static fn() => 'https://latoc-qa.vayhub.org' );
		return $base;
	}

	/**
	 * The shutdown steps (qa-audio/README.md, part 6): settings saved earlier
	 * hide behind a key in audio.json. With that file gone and the loader still
	 * installed, the tester list is already the one that would apply without
	 * the loader, from saved settings or from the server configuration.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_qa_shutdown_check_sees_what_the_loader_hides() {
		$base    = $this->qa_host( '"tester":7,"key":"made-up-file-key","live":true' );
		$request = static function ( $loader ) use ( $base ) {
			foreach ( array( 'pre_http_request', 'jlife_scripture_audio_users', 'jlife_scripture_audio_key', 'jlife_scripture_audio_config' ) as $hook ) {
				remove_all_filters( $hook );
			}
			if ( $loader ) {
				require $base . '/qa-audio-settings.php';
			}
			return jlife_scripture_audio_users();
		};
		$this->turn_on();
		$this->assertSame( array( 7 ), $request( true ), 'During the evaluation.' );
		wp_delete_file( $base . '/qa-audio/audio.json' );
		$this->assertSame( array( $this->tester ), $request( true ), 'The check finds the saved settings.' );
		$this->assertTrue( is_wp_error( wp_remote_get( Jlife_Scripture_BibleBrain_Audio_Source::BASE . '/x' ) ), 'The loader still blocks Bible Brain.' );
		delete_option( JLIFE_SCRIPTURE_AUDIO_OPTION );
		$this->assertSame( array(), $request( true ), 'Before removing the loader.' );
		$this->assertSame( array(), $request( false ), 'After removing it.' );
		define( 'JLIFE_SCRIPTURE_AUDIO_USERS', array( 9 ) );
		$this->assertSame( array( 9 ), $request( true ), 'The check finds a server override too.' );
	}

	/**
	 * The QA loader's own key and tester (file mode) keep audio to that tester,
	 * even when the page says all enrolled participants. In "admin" mode the
	 * page decides.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_qa_loader_and_the_beta() {
		$base = $this->qa_host( '"tester":7,"key":"made-up-file-key","live":true' );
		add_filter( 'jlife_scripture_audio_eligible', '__return_true' );
		$this->submit( 'save', array( 'key' => self::KEY, 'mode' => 'all' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		require $base . '/qa-audio-settings.php';
		$this->assertSame( 'testers', jlife_scripture_audio_mode() );
		$this->assertTrue( jlife_scripture_audio_allowed( 7 ) );
		$this->assertFalse( jlife_scripture_audio_allowed( $this->tester ) );
		$this->assertStringContainsString( 'On for testers: 1, from a temporary file on this server', jlife_scripture_audio_admin_section( '' ) );

		// The file in "admin" mode leaves the choice to the page.
		remove_all_filters( 'jlife_scripture_audio_mode' );
		remove_all_filters( 'jlife_scripture_audio_users' );
		file_put_contents( $base . '/qa-audio/audio.json', '{"until":"' . gmdate( 'c', time() + 600 ) . '","tester":0,"key":"","live":"admin"}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- private test file.
		require $base . '/qa-audio-settings.php';
		$this->assertSame( 'all', jlife_scripture_audio_mode() );
		$this->assertTrue( jlife_scripture_audio_allowed( $this->tester, 3 ) );
	}

	/**
	 * The QA loader's "live": "admin" (#391): Bible Brain opens only once a
	 * real key is saved on the page and the fixture file is gone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_qa_loader_admin_mode() {
		$base    = $this->qa_host( '"tester":0,"key":"","live":"admin"' );
		$blocked = static fn() => is_wp_error( wp_remote_get( Jlife_Scripture_BibleBrain_Audio_Source::BASE . '/x?key=x' ) );

		remove_all_filters( 'pre_http_request' );
		require $base . '/qa-audio-settings.php';
		$this->provider();
		$this->assertTrue( $blocked(), 'Blocked while no key is saved.' );
		$this->assertSame( 'saved', $this->turn_on() );
		$this->assertFalse( $blocked() );
		$this->assertSame( 'test_ok', $this->submit( 'test' ) );
		$this->assertSame( array( $this->tester ), jlife_scripture_audio_users() );
		$this->assertSame( 'VIEVOVN2DA', jlife_scripture_audio_edition( 'kt1925' )['fileset'] );
		$this->assertNull( jlife_scripture_audio_edition( 'nkjv' ) );
		$this->submit( 'remove' );
		$this->assertTrue( $blocked(), 'Blocked again once the key is removed.' );

		$this->turn_on();
		touch( $base . '/qa-audio-fixture.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- stands for the installed fixture.
		remove_all_filters( 'pre_http_request' );
		require $base . '/qa-audio-settings.php';
		$this->provider();
		$this->assertTrue( $blocked(), 'Blocked while the fixture is installed.' );
	}
}
