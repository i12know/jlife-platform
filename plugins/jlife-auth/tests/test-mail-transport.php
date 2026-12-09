<?php
/**
 * Provider-neutral transport selection and fail-closed FluentSMTP readiness (#200).
 *
 * No network and no real credentials. FluentSMTP is not installed here: its
 * presence is simulated with the same constants and stored-settings shape the
 * integration reads, and WordPress's mock mailer stands in for "something was
 * sent" (a blocked message returns false and leaves the mock empty).
 *
 * @package jlife-auth
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- assertions against PHPMailer's upstream API.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- the pure and process-isolated classes are colocated deliberately.

/**
 * Pure readiness decisions: no process isolation needed.
 */
class Test_Mail_Transport_Assess extends WP_UnitTestCase {
	/**
	 * A complete, acceptable FluentSMTP settings blob (credentials are placeholders).
	 *
	 * @param array $connection Replacements for the connection's provider settings.
	 * @param array $extra      Replacements for the top-level settings.
	 * @return array
	 */
	private function settings( array $connection = array(), array $extra = array() ) {
		return array_merge(
			array(
				'use_encrypt' => 'yes',
				'connections' => array(
					'k1' => array(
						'provider_settings' => array_merge(
							array(
								'provider'         => 'sendinblue',
								'sender_email'     => 'latoc@example.test',
								'force_from_email' => 'yes',
								'api_key'          => 'ciphertext-placeholder',
								'key_store'        => 'db',
							),
							$connection
						),
					),
				),
				'mappings'    => array( 'latoc@example.test' => 'k1' ),
				'misc'        => array(),
			),
			$extra
		);
	}

	/**
	 * Facts for a ready installation, with overrides.
	 *
	 * @param array $over Replacements.
	 * @return array
	 */
	private function facts( array $over = array() ) {
		return array_merge(
			array(
				'active'       => true,
				'version'      => JLIFE_MAIL_FLUENTSMTP_VERSION,
				'owns_wp_mail' => true,
				'network'      => false,
				'competing'    => array(),
				'log_off'      => true,
				'own_keys'     => true,
				'approved'     => true,
				'settings'     => $this->settings(),
			),
			$over
		);
	}

	/**
	 * The documented happy paths are ready; every single failure blocks, with its own reason.
	 */
	public function test_assess_matrix() {
		$this->assertSame( 'ready', jlife_mail_fluentsmtp_assess( $this->facts() ) );
		$smtp = $this->settings(
			array(
				'provider'   => 'smtp',
				'host'       => 'smtp.example.test',
				'port'       => 587,
				'username'   => 'user',
				'password'   => 'ciphertext-placeholder',
				'auth'       => 'yes',
				'encryption' => 'tls',
			)
		);
		$this->assertSame( 'ready', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $smtp ) ) ), 'authenticated SMTP over TLS is supported' );
		$cases = array(
			'plugin_inactive'         => array( 'active' => false ),
			'version_mismatch'        => array( 'version' => '2.5.1' ),
			'wp_mail_not_owned'       => array( 'owns_wp_mail' => false ),
			'network_active'          => array( 'network' => true ),
			'conflicting_transport'   => array( 'competing' => array( 'legacy_brevo' ) ),
			'log_not_off'             => array( 'log_off' => false ),
			'keys_missing'            => array( 'own_keys' => false ),
			'not_approved'            => array( 'approved' => false ),
			'not_configured'          => array( 'settings' => false ),
			'credentials_missing'     => array( 'settings' => $this->settings( array( 'api_key' => '' ) ) ),
			'provider_unsupported'    => array( 'settings' => $this->settings( array( 'provider' => 'default' ) ) ),
			'sender_invalid'          => array( 'settings' => $this->settings( array( 'sender_email' => 'not-an-address' ) ) ),
			'credentials_unprotected' => array( 'settings' => $this->settings( array( 'key_store' => 'wp_config' ) ) ),
		);
		foreach ( $cases as $reason => $over ) {
			$this->assertSame( $reason, jlife_mail_fluentsmtp_assess( $this->facts( $over ) ), $reason );
		}
		$this->assertSame( 'sender_invalid', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $this->settings( array( 'force_from_email' => 'no' ) ) ) ) ) );
		$this->assertSame( 'credentials_unprotected', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $this->settings( array( 'disable_encryption' => 'yes' ) ) ) ) ) );
		$this->assertSame( 'credentials_unprotected', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $this->settings( array(), array( 'use_encrypt' => '' ) ) ) ) ) );
	}

	/**
	 * Fallback, extra connections, routing and simulation could deliver elsewhere or nowhere.
	 */
	public function test_alternate_delivery_is_refused() {
		$two                      = $this->settings();
		$two['connections']['k2'] = $two['connections']['k1'];
		$this->assertSame( 'multiple_connections', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $two ) ) ) );
		$this->assertSame( 'multiple_connections', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $this->settings( array(), array( 'misc' => array( 'fallback_connection' => 'k1' ) ) ) ) ) ) );
		$this->assertSame( 'multiple_connections', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $this->settings( array(), array( 'mappings' => array( 'other@example.test' => 'k2' ) ) ) ) ) ) );
		$this->assertSame( 'simulated', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $this->settings( array(), array( 'misc' => array( 'simulate_emails' => 'yes' ) ) ) ) ) ) );
	}

	/**
	 * SMTP must authenticate and encrypt; PHP mail is never an accepted connection type.
	 */
	public function test_smtp_must_be_authenticated_and_encrypted() {
		$base = array(
			'provider'   => 'smtp',
			'host'       => 'smtp.example.test',
			'port'       => 587,
			'username'   => 'user',
			'password'   => 'ciphertext-placeholder',
			'auth'       => 'yes',
			'encryption' => 'tls',
		);
		$this->assertSame( 'insecure_smtp', jlife_mail_fluentsmtp_connection_problem( $this->settings( array_merge( $base, array( 'encryption' => 'none' ) ) ) ) );
		$this->assertSame( 'credentials_missing', jlife_mail_fluentsmtp_connection_problem( $this->settings( array_merge( $base, array( 'auth' => 'no' ) ) ) ) );
		$this->assertSame( 'credentials_missing', jlife_mail_fluentsmtp_connection_problem( $this->settings( array_merge( $base, array( 'password' => '' ) ) ) ) );
		$this->assertSame( 'provider_unsupported', jlife_mail_fluentsmtp_connection_problem( $this->settings( array( 'provider' => 'default' ) ) ) );
	}

	/**
	 * Every reason the assessment can return has a stored-safe label (and nothing else is storable).
	 */
	public function test_reasons_cover_every_blocking_code() {
		$reasons = jlife_mail_reasons();
		foreach ( array( 'transport_invalid', 'switched_context', 'plugin_inactive', 'version_mismatch', 'wp_mail_not_owned', 'network_active', 'conflicting_transport', 'log_not_off', 'keys_missing', 'not_approved', 'not_configured', 'multiple_connections', 'simulated', 'provider_unsupported', 'sender_invalid', 'credentials_unprotected', 'credentials_missing', 'insecure_smtp' ) as $code ) {
			$this->assertArrayHasKey( $code, $reasons, $code );
		}
		jlife_mail_record_result( 'blocked', 'recipient@example.test' );
		$this->assertFalse( get_option( 'jlife_mail_health' ), 'an unlisted reason is never stored' );
	}
}

/**
 * Constants are runtime config: isolate each test in its own process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Test_Mail_Transport_Guard extends WP_UnitTestCase {
	/**
	 * Mock mailer standing in for "something was handed to a transport".
	 *
	 * @var MockPHPMailer
	 */
	private $mailer;

	/**
	 * Temporary operational log.
	 *
	 * @var string
	 */
	private $log_file = '';

	/**
	 * Fresh mock mailer; core validates the initial From before any filter.
	 */
	public function set_up() {
		parent::set_up();
		$this->log_file = wp_tempnam( 'jlife-mail-transport-test' );
		ini_set( 'error_log', $this->log_file ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- keep expected operational logs out of the test output.
		$this->mailer         = new MockPHPMailer( true );
		$GLOBALS['phpmailer'] = $this->mailer;
		add_filter( 'wp_mail_from', static fn() => 'wordpress@example.test' );
	}

	/**
	 * Remove the temporary log.
	 */
	public function tear_down() {
		wp_delete_file( $this->log_file );
		parent::tear_down();
	}

	/**
	 * Simulate FluentSMTP being installed, owning wp_mail(), and configured. Selects it.
	 *
	 * @param array $connection Replacements for the connection's provider settings.
	 * @param array $skip       Constants to leave undefined.
	 * @return void
	 */
	private function install_fluentsmtp( array $connection = array(), array $skip = array() ) {
		$constants = array(
			'FLUENTMAIL_PLUGIN_VERSION' => JLIFE_MAIL_FLUENTSMTP_VERSION,
			'FLUENTMAIL_PLUGIN_FILE'    => ( new ReflectionFunction( 'wp_mail' ) )->getFileName(),
			'FLUENTMAIL_LOG_OFF'        => true,
			'FLUENTMAIL_ENCRYPT_KEY'    => 'test-key-not-real',
			'FLUENTMAIL_ENCRYPT_SALT'   => 'test-salt-not-real',
		);
		foreach ( $constants as $name => $value ) {
			if ( ! in_array( $name, $skip, true ) ) {
				define( $name, $value );
			}
		}
		if ( ! function_exists( 'fluentMailSend' ) && ! in_array( 'fluentMailSend', $skip, true ) ) {
			eval( 'function fluentMailSend() { return true; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stands in for the plugin's function in this isolated process.
		}
		update_option(
			'fluentmail-settings',
			array(
				'use_encrypt' => 'yes',
				'connections' => array(
					'k1' => array(
						'provider_settings' => array_merge(
							array(
								'provider'         => 'sendinblue',
								'sender_email'     => 'latoc@example.test',
								'force_from_email' => 'yes',
								'api_key'          => 'ciphertext-placeholder',
								'key_store'        => 'db',
							),
							$connection
						),
					),
				),
				'mappings'    => array( 'latoc@example.test' => 'k1' ),
				'misc'        => array(),
			)
		);
		$this->assertSame( 'saved', jlife_mail_save_selection( 'fluentsmtp', false ) );
	}

	/**
	 * One synthetic message.
	 *
	 * @return bool
	 */
	private function send() {
		return wp_mail( 'recipient@example.test', 'Test', 'Synthetic body 482913' );
	}

	/**
	 * Unselected means exactly today's behaviour: nothing changes and nothing is recorded.
	 */
	public function test_legacy_is_the_default_and_is_untouched() {
		$this->assertSame( 'legacy', jlife_mail_transport() );
		$this->assertTrue( $this->send() );
		$this->assertFalse( get_option( 'jlife_mail_health' ) );
	}

	/**
	 * A ready route sends, and only a status and time are recorded.
	 */
	public function test_ready_route_sends_and_records_status_only() {
		$this->install_fluentsmtp();
		$this->assertSame( 'ready', jlife_mail_verdict() );
		$this->assertTrue( $this->send() );
		$health = get_option( 'jlife_mail_health' );
		$this->assertSame( 'accepted', $health['result'] );
		$this->assertSame( array( 'result', 'at' ), array_keys( $health ) );
		$this->assertCount( 1, $this->mailer->mock_sent );
	}

	/**
	 * Provider errors can hold recipients or fragments of the message: none is stored.
	 */
	public function test_failure_records_no_error_text() {
		$this->install_fluentsmtp();
		$log = wp_tempnam( 'jlife-mail-test' );
		$old = ini_get( 'error_log' );
		ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restored below; inspect operational redaction.
		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'rejected recipient@example.test body 482913 key fake-secret-key' ) );
		$logged = (string) file_get_contents( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test-owned temporary log.
		ini_set( 'error_log', $old ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restore the original test-process setting.
		wp_delete_file( $log );
		$this->assertSame( 'send_failed', get_option( 'jlife_mail_health' )['result'] );
		foreach ( array( 'recipient@example.test', '482913', 'fake-secret-key', 'placeholder' ) as $private ) {
			$this->assertStringNotContainsString( $private, wp_json_encode( get_option( 'jlife_mail_health' ) ) . $logged );
		}
	}

	/**
	 * Selected but not ready: refused, recorded with its reason, and nothing reaches PHP mail.
	 *
	 * @dataProvider unready_provider
	 *
	 * @param string $reason Expected reason code.
	 * @param array  $skip   Constants to leave undefined.
	 * @param array  $conn   Connection replacements.
	 */
	public function test_unready_selection_fails_closed( $reason, array $skip, array $conn ) {
		$this->install_fluentsmtp( $conn, $skip );
		$this->assertFalse( $this->send() );
		$health = get_option( 'jlife_mail_health' );
		$this->assertSame( 'blocked', $health['result'] );
		$this->assertSame( $reason, $health['reason'] );
		$this->assertSame( array(), $this->mailer->mock_sent, 'no transport, including PHP mail, was used' );
	}

	/**
	 * Cases for test_unready_selection_fails_closed.
	 *
	 * @return array
	 */
	public static function unready_provider() {
		return array(
			'plugin inactive'    => array( 'plugin_inactive', array( 'FLUENTMAIL_PLUGIN_VERSION', 'fluentMailSend' ), array() ),
			'wp_mail not owned'  => array( 'wp_mail_not_owned', array( 'FLUENTMAIL_PLUGIN_FILE' ), array() ),
			'log not off'        => array( 'log_not_off', array( 'FLUENTMAIL_LOG_OFF' ), array() ),
			'keys missing'       => array( 'keys_missing', array( 'FLUENTMAIL_ENCRYPT_KEY' ), array() ),
			'missing credential' => array( 'credentials_missing', array(), array( 'api_key' => '' ) ),
			'unsupported type'   => array( 'provider_unsupported', array(), array( 'provider' => 'default' ) ),
		);
	}

	/**
	 * A copied database holds the selection but not this installation's approval.
	 */
	public function test_cloned_database_must_be_reapproved() {
		$this->install_fluentsmtp();
		update_option( 'jlife_mail_transport_binding', hash( 'sha256', 'another installation' ) );
		$this->assertFalse( $this->send() );
		$this->assertSame( 'not_approved', get_option( 'jlife_mail_health' )['reason'] );
		$this->assertSame( array(), $this->mailer->mock_sent );
	}

	/**
	 * Another enabled transport must never share the message path.
	 */
	public function test_competing_transports_are_refused() {
		define( 'JLIFE_MAIL_ENABLED', true );
		$this->install_fluentsmtp();
		$this->assertFalse( $this->send() );
		$this->assertSame( 'conflicting_transport', get_option( 'jlife_mail_health' )['reason'] );
		$this->assertSame( array(), $this->mailer->mock_sent );
	}

	/**
	 * WP Mail SMTP present beside FluentSMTP is a conflict.
	 */
	public function test_wp_mail_smtp_presence_is_a_conflict() {
		eval( 'namespace WPMailSMTP; class Core {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- simulates the other plugin's class in this isolated process.
		$this->install_fluentsmtp();
		$this->assertFalse( $this->send() );
		$this->assertSame( 'conflicting_transport', get_option( 'jlife_mail_health' )['reason'] );
	}

	/**
	 * A later pre_wp_mail callback that resets the result to null cannot revive a refused send.
	 */
	public function test_later_callback_cannot_clear_the_refusal() {
		$this->install_fluentsmtp( array( 'api_key' => '' ) );
		add_filter( 'pre_wp_mail', '__return_null', 20 );
		add_filter( 'pre_wp_mail', '__return_null', PHP_INT_MAX - 1 );
		$this->assertFalse( $this->send() );
		$this->assertSame( array(), $this->mailer->mock_sent );
	}

	/**
	 * The route is only usable from the original context; a switched-in site is refused, then it recovers.
	 */
	public function test_switched_context_is_blocked_then_restored() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Also run this class with WP_MULTISITE=1.' );
		}
		$this->install_fluentsmtp();
		$sibling = self::factory()->blog->create();
		$this->assertTrue( $this->send(), 'normal context' );
		$this->mailer->mock_sent = array();
		switch_to_blog( $sibling );
		try {
			$this->assertTrue( ms_is_switched() );
			$this->assertSame( 'fluentsmtp', jlife_mail_transport(), 'the selection is read from the original site' );
			$this->assertFalse( $this->send(), 'switched' );
			add_filter( 'pre_wp_mail', '__return_null', 20 );
			$this->assertFalse( $this->send(), 'a later callback cannot clear it' );
			remove_filter( 'pre_wp_mail', '__return_null', 20 );
			switch_to_blog( get_main_site_id() );
			$this->assertFalse( $this->send(), 'a nested switch, even to the same site, is still switched' );
			restore_current_blog();
			$this->assertFalse( $this->send(), 'partially restored is still switched' );
			$this->assertSame( array(), $this->mailer->mock_sent );
		} finally {
			restore_current_blog();
		}
		$this->assertFalse( get_blog_option( $sibling, 'jlife_mail_health' ), 'the sibling receives no status' );
		$this->assertTrue( $this->send(), 'restored' );
		$this->assertCount( 1, $this->mailer->mock_sent );
	}

	/**
	 * A locked or mistyped constant is honoured, never guessed.
	 */
	public function test_constant_locks_selection_and_invalid_value_fails_closed() {
		define( 'JLIFE_MAIL_TRANSPORT', 'fluentsmtp ' );
		$this->assertSame( 'invalid', jlife_mail_transport() );
		$this->assertFalse( $this->send() );
		$this->assertSame( 'transport_invalid', get_option( 'jlife_mail_health' )['reason'] );
		$this->assertSame( 'locked', jlife_mail_save_selection( 'legacy', false ) );
	}

	/**
	 * Installer blocked and capture modes still decide; an installer SMTP mode conflicts.
	 */
	public function test_installer_modes_are_preserved() {
		$GLOBALS['jlife_test_installer_mode'] = 'blocked';
		eval( 'function latoc_operator_mail_policy() { return array( "mode" => $GLOBALS["jlife_test_installer_mode"] ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stands in for the installer runtime in this isolated process.
		$this->install_fluentsmtp();
		$this->assertSame( 'installer_managed', jlife_mail_verdict() );

		$this->assertFalse( $this->send(), 'blocked, and nobody answered: refused, not sent' );
		$this->assertSame( array(), $this->mailer->mock_sent );

		$installer                            = static fn() => $GLOBALS['jlife_test_result'];
		add_filter( 'pre_wp_mail', $installer, 1 );
		$GLOBALS['jlife_test_installer_mode'] = 'capture';
		$GLOBALS['jlife_test_result']         = true;
		$this->assertTrue( $this->send(), 'capture mode answers first and is kept' );
		$GLOBALS['jlife_test_result'] = false;
		$this->assertFalse( $this->send(), 'blocked mode answers false' );
		$this->assertSame( array(), $this->mailer->mock_sent, 'the installer decided; no transport ran' );
		remove_filter( 'pre_wp_mail', $installer, 1 );

		$GLOBALS['jlife_test_installer_mode'] = 'smtp';
		$this->assertSame( 'conflicting_transport', jlife_mail_verdict() );
		$this->assertFalse( $this->send() );
	}

	/**
	 * Sign-in mail needs only readiness; reminders also need a confirmed real test, tied to the connection.
	 */
	public function test_live_requires_confirmation_tied_to_the_connection() {
		$this->install_fluentsmtp();
		$this->assertSame( 'ready', jlife_mail_verdict(), 'sign-in mail is ready without any reminder step' );
		$this->assertFalse( jlife_mail_live_ready() );
		$this->assertSame( 'saved', jlife_mail_save_selection( 'fluentsmtp', true ) );
		$this->assertTrue( jlife_mail_live_ready() );
		$settings = get_option( 'fluentmail-settings' );
		$settings['connections']['k1']['provider_settings']['sender_email'] = 'other@example.test';
		update_option( 'fluentmail-settings', $settings );
		$this->assertFalse( jlife_mail_live_ready(), 'a different sender needs a new confirmation' );
		$this->assertSame( 'saved', jlife_mail_save_selection( 'legacy', false ) );
		$this->assertSame( 'legacy', jlife_mail_transport() );
		$this->assertFalse( get_option( 'jlife_mail_live_verified' ) );
	}

	/**
	 * Reminder mail state reports an unready selected route but not the legacy default.
	 */
	public function test_unready_helper_matches_selection() {
		$this->assertFalse( jlife_mail_transport_unready() );
		$this->install_fluentsmtp( array( 'api_key' => '' ) );
		$this->assertTrue( jlife_mail_transport_unready() );
	}
}
