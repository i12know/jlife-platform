<?php
/**
 * Bible Brain settings on J-Life → Scripture (#289): who may change them, the
 * settings are stored encrypted, a copied database has no usable settings,
 * and audio stays off until it is turned on. The Bible Brain key itself has
 * its own form since #402 (test-credentials.php).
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
	 * Submit the audio access form as the signed-in person.
	 *
	 * @param array $fields Fields besides the nonce.
	 * @return string Result code.
	 */
	private function submit( $fields = array() ) {
		return jlife_scripture_audio_admin_apply(
			'POST',
			$fields + array(
				'nonce' => wp_create_nonce( JLIFE_SCRIPTURE_AUDIO_ACTION ),
				'do'    => 'save',
			)
		);
	}

	/**
	 * Save the Bible Brain key on its own form, or remove it with ''.
	 *
	 * @param string $key Key.
	 * @return string Result code.
	 */
	private function key( $key = self::KEY ) {
		return jlife_scripture_credential_apply(
			'POST',
			array(
				'provider' => 'biblebrain',
				'nonce'    => wp_create_nonce( JLIFE_SCRIPTURE_CREDENTIAL_ACTION . '_biblebrain' ),
				'do'       => '' === $key ? 'remove' : 'save',
				'key'      => $key,
			)
		);
	}

	/**
	 * Turn audio on with a key and the tester.
	 *
	 * @return string Result code.
	 */
	private function turn_on() {
		$this->key();
		return $this->submit(
			array(
				'on'    => true,
				'users' => array( $this->tester ),
			)
		);
	}

	/**
	 * A participant, an editor, a signed-out visitor, a bad nonce, a GET, any
	 * other action and, on multisite, a site admin change nothing.
	 */
	public function test_only_managers_may_change_anything() {
		$this->key();
		$good = array(
			'on'    => true,
			'users' => array( $this->tester ),
		);
		$this->assertSame( 'forbidden', $this->submit( array( 'nonce' => 'x' ) + $good ) );
		$this->assertSame( 'forbidden', jlife_scripture_audio_admin_apply( 'GET', $good + array( 'nonce' => wp_create_nonce( JLIFE_SCRIPTURE_AUDIO_ACTION ), 'do' => 'save' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		foreach ( array( 'remove', 'test', '' ) as $other ) {
			$this->assertSame( 'forbidden', $this->submit( array( 'do' => $other ) + $good ), "do={$other}" );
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
			$this->assertSame( 'forbidden', $this->submit( $good ), "as {$id}" );
			$this->assertSame( array(), jlife_scripture_audio_people() );
		}
		$this->assertSame( array(), jlife_scripture_audio_users() );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Off by default; on only with a key and a tester; the page has no key
	 * field and never the key; turning off keeps the testers.
	 */
	public function test_audio_access_needs_a_key_and_testers() {
		global $wpdb;
		$this->assertSame( array(), jlife_scripture_audio_users() );
		$this->assertSame( 'need_key', $this->submit( array( 'on' => true, 'users' => array( $this->tester ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->key();
		$this->assertSame( array(), jlife_scripture_audio_users(), 'A key alone turns nothing on.' );
		$this->assertSame( 'need_testers', $this->submit( array( 'on' => true, 'users' => array( 0, 999999 ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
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
		$this->assertStringContainsString( 'On for testers: 1, from this page', $page );
		$this->assertStringContainsString( 'Test &lt;b&gt;Person&lt;/b&gt;', $page );
		$this->assertStringNotContainsString( 'jls_key', $page, 'The key has its own form.' );

		$this->assertSame( 'saved', $this->submit( array( 'users' => array( $this->tester ) ) ) );
		$this->assertSame( array(), jlife_scripture_audio_users(), 'Off again.' );
		$this->assertSame( array( $this->tester ), jlife_scripture_audio_saved()['users'] );
		$this->assertSame( self::KEY, jlife_scripture_audio_key(), 'The audio form never changes the key.' );
		$this->assertSame( array(), $this->sent, 'Saving never calls the provider.' );
	}

	/**
	 * Removing the Bible Brain key turns audio access off and keeps the testers,
	 * so nobody sees buttons that cannot play.
	 */
	public function test_removing_the_key_turns_audio_off() {
		$this->turn_on();
		$this->assertSame( 'removed', $this->key( '' ) );
		$this->assertSame( '', jlife_scripture_audio_key() );
		$this->assertSame( array(), jlife_scripture_audio_users() );
		$this->assertSame( array( $this->tester ), jlife_scripture_audio_saved()['users'] );
	}

	/**
	 * The same database row at another address, with other host secrets, on
	 * another site of the network, or tampered with: audio off, nothing sent.
	 */
	public function test_copied_database_has_no_usable_settings() {
		$this->turn_on();
		$value   = get_option( JLIFE_SCRIPTURE_AUDIO_OPTION );
		$secrets = $this->secrets;
		$check   = function ( $why ) {
			$this->assertSame( 'unreadable', jlife_scripture_audio_saved()['state'], $why );
			$this->assertSame( array(), jlife_scripture_audio_users(), $why );
			$this->assertStringContainsString( 'cannot be read here', jlife_scripture_audio_admin_section( '' ), $why );
		};
		$address = static fn() => 'https://copy.example.test';
		add_filter( 'pre_option_home', $address );
		$check( 'address' );
		remove_filter( 'pre_option_home', $address );
		$this->assertSame( array( $this->tester ), jlife_scripture_audio_users() );
		$this->secrets = array( str_repeat( 'c3', 32 ), $secrets[1] );
		$check( 'secrets' );
		$this->secrets = $secrets;
		if ( is_multisite() ) {
			$home = get_option( 'home' );
			$same = static fn() => $home;
			switch_to_blog( self::factory()->blog->create() );
			add_filter( 'pre_option_home', $same );
			update_option( JLIFE_SCRIPTURE_AUDIO_OPTION, $value );
			$check( 'another site' );
			remove_filter( 'pre_option_home', $same );
			restore_current_blog();
		}
		update_option( JLIFE_SCRIPTURE_AUDIO_OPTION, substr_replace( $value, 'A' === $value[50] ? 'B' : 'A', 50, 1 ) );
		$check( 'tampered' );
		$this->assertSame( 'saved', $this->submit( array( 'on' => true, 'users' => array( $this->tester ) ) ), 'Saving again repairs it.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Without proper secrets in the host's configuration nothing is saved and
	 * the page offers no form.
	 */
	public function test_no_secure_storage_means_no_saving() {
		$this->key();
		$sample = 'put your unique phrase here';
		$same   = str_repeat( 'a', 64 );
		foreach ( array( array( '', '' ), array( $sample, $sample ), array( $same, $same ), array( $same ) ) as $secrets ) {
			$this->secrets = $secrets;
			$this->assertSame( 'need_key', $this->submit( array( 'on' => true, 'users' => array( $this->tester ) ) ), 'The saved key cannot be read either.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
			$this->assertStringNotContainsString( 'jls_mode', jlife_scripture_audio_admin_section( '' ) );
		}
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

		$this->assertSame( 'need_key', $this->submit( array( 'mode' => 'all' ) ) );
		$this->key();
		$this->assertSame( 'saved', $this->submit( array( 'mode' => 'all' ) ) );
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
		$this->assertSame( 'saved', $this->submit( array( 'mode' => 'testers', 'users' => array( $this->tester ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( array( false, false ), $this->access( $reader ), 'Testers only.' );
		$this->assertSame( array( true, true ), $this->access( $this->tester ) );
		$this->assertSame( 'saved', $this->submit( array( 'mode' => 'off', 'users' => array( $this->tester ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( array( false, false ), $this->access( $this->tester ) );
		$this->assertSame( array( $this->tester ), jlife_scripture_audio_saved()['users'] );
		$this->assertSame( 'saved', $this->submit( array( 'mode' => 'all', 'users' => array( $this->tester ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
		$this->assertSame( array( true, true ), $this->access( $this->tester ), 'A tester who is not enrolled keeps access.' );
		$this->assertSame( array( true, true ), $this->access( $this->tester, 4 ), 'On any reading.' );
		$this->assertSame( array( true, true ), $this->access( $reader ) );
		$this->assertStringContainsString( 'value="all" checked', jlife_scripture_audio_admin_section( '' ) );

		// Removing the key turns it off and keeps the list.
		$this->assertSame( 'removed', $this->key( '' ) );
		$this->assertSame( array( 'off', array( $this->tester ) ), array( jlife_scripture_audio_mode(), jlife_scripture_audio_saved()['users'] ) );
		$this->assertSame( array( false, false ), $this->access( $reader ) );
		$this->assertSame( 'forbidden', $this->submit( array( 'mode' => 'everyone' ) ) );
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
		$this->key();
		$this->submit( array( 'mode' => 'all' ) );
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
	 * Testers in the server configuration win over the page: the form goes
	 * away and a submission is refused. A key in the server configuration is
	 * used for audio.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_server_configuration_wins() {
		$this->turn_on();
		$this->submit( array( 'mode' => 'all' ) );
		define( 'JLIFE_BIBLEBRAIN_KEY', 'made-up-host-key' );
		$this->assertSame( 'made-up-host-key', jlife_scripture_audio_key() );
		add_filter( 'jlife_scripture_audio_eligible', '__return_true' );
		define( 'JLIFE_SCRIPTURE_AUDIO_USERS', array() );
		$this->assertSame( array(), jlife_scripture_audio_users(), 'An empty list is off.' );
		$this->assertSame( 'testers', jlife_scripture_audio_mode(), 'A host list means testers, even over a saved beta.' );
		$this->assertFalse( jlife_scripture_audio_allowed( $this->tester ) );
		$this->assertSame( 'forbidden', $this->submit( array( 'mode' => 'all' ) ) );
		$page = jlife_scripture_audio_admin_section( '' );
		$this->assertStringContainsString( 'The testers are set in the server configuration.', $page );
		foreach ( array( 'name="jls_mode"', 'made-up-host-key', self::KEY ) as $text ) {
			$this->assertStringNotContainsString( $text, $page );
		}
	}

	/**
	 * The two recordings chosen for the LATOC beta are the only ones
	 * on (NKJV stays listed, off), each with its approval and what it covers.
	 */
	public function test_selected_recordings() {
		$this->assertSame( 'ENGNLHN1DA', jlife_scripture_audio_edition( 'nlt' )['fileset'] );
		$this->assertSame( 'VIEVOVN2DA', jlife_scripture_audio_edition( 'kt1925' )['fileset'] );
		$this->assertNull( jlife_scripture_audio_edition( 'nkjv' ) );
		$on = array();
		foreach ( jlife_scripture_audio_config()['editions'] as $e ) {
			if ( $e['enabled'] ) {
				$on[] = $e['fileset'];
				$this->assertStringContainsString( 'proposed LATOC production beta', $e['approval_scope'] );
				$this->assertStringContainsString( 'Streaming only', $e['approval_scope'] );
				$this->assertSame( array( 'MAT', 'MRK', 'LUK', 'JHN', 'ACT' ), $e['books'] );
			}
		}
		$this->assertSame( array( 'ENGNLHN1DA', 'VIEVOVN2DA' ), $on );
	}
}
