<?php
/**
 * Optional FluentSMTP route: selection is respected, nothing silently goes elsewhere (#200).
 *
 * No network and no real credentials. FluentSMTP is not installed here: its
 * presence is simulated with the constants and the stored-settings shape the
 * integration reads, and WordPress's mock mailer stands in for "something was
 * handed to a transport" (a refused message returns false and leaves it empty).
 *
 * @package jlife-auth
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- assertions against PHPMailer's upstream API.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- fixtures and the pure and process-isolated classes are colocated deliberately.

/**
 * A provider that answers "not sent" without throwing.
 */
class Jlife_Transport_Failing_Mailer extends MockPHPMailer {
	/**
	 * Report failure.
	 *
	 * @return bool
	 */
	public function postSend() {
		return false;
	}
}

/**
 * Pure routing decisions: no process isolation needed.
 */
class Test_Mail_Transport_Assess extends WP_UnitTestCase {
	/**
	 * A FluentSMTP settings blob with one connection.
	 *
	 * @param array $connection Replacements for the connection's provider settings.
	 * @param array $extra      Replacements for the top-level settings.
	 * @return array
	 */
	private function settings( array $connection = array(), array $extra = array() ) {
		return array_merge(
			array(
				'connections' => array( 'k1' => array( 'provider_settings' => array_merge( array( 'provider' => 'sendinblue' ), $connection ) ) ),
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
				'owns_wp_mail' => true,
				'competing'    => array(),
				'log_off'      => true,
				'settings'     => $this->settings(),
			),
			$over
		);
	}

	/**
	 * Each routing failure blocks with its own reason; both supported connection types pass.
	 */
	public function test_assess_matrix() {
		$this->assertSame( 'ready', jlife_mail_fluentsmtp_assess( $this->facts() ) );
		$this->assertSame( 'ready', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $this->settings( array( 'provider' => 'smtp' ) ) ) ) ), 'authenticated SMTP' );
		$this->assertSame( 'ready', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $this->settings( array( 'api_key' => '' ) ) ) ) ), 'credential validity is the concern of FluentSMTP' );
		$cases = array(
			'plugin_inactive'       => array( 'active' => false ),
			'wp_mail_not_owned'     => array( 'owns_wp_mail' => false ),
			'conflicting_transport' => array( 'competing' => array( 'legacy_brevo' ) ),
			'log_not_off'           => array( 'log_off' => false ),
			'not_configured'        => array( 'settings' => false ),
			'php_mail'              => array( 'settings' => $this->settings( array( 'provider' => 'default' ) ) ),
		);
		foreach ( $cases as $reason => $over ) {
			$this->assertSame( $reason, jlife_mail_fluentsmtp_assess( $this->facts( $over ) ), $reason );
		}
	}

	/**
	 * A connection with no provider has no FluentSMTP driver, so WordPress would use host PHP mail.
	 */
	public function test_connection_without_a_provider_is_not_a_route() {
		$empty = array(
			'connections' => array( 'k1' => array( 'provider_settings' => array() ) ),
			'mappings'    => array(),
			'misc'        => array(),
		);
		$this->assertSame( 'not_configured', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $empty ) ) ) );
		$this->assertSame( 'not_configured', jlife_mail_fluentsmtp_assess( $this->facts( array( 'settings' => $this->settings( array( 'provider' => '' ) ) ) ) ) );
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
	 * Every blocking code has a label, and only a labelled reason is ever stored.
	 */
	public function test_reasons_cover_every_blocking_code() {
		foreach ( array( 'switched_context', 'plugin_inactive', 'wp_mail_not_owned', 'conflicting_transport', 'log_not_off', 'not_configured', 'multiple_connections', 'simulated', 'php_mail' ) as $code ) {
			$this->assertArrayHasKey( $code, jlife_mail_reasons(), $code );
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
		$this->use_mailer( new MockPHPMailer( true ) );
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
	 * Install a mailer as WordPress's global.
	 *
	 * @param MockPHPMailer $mailer Mailer.
	 * @return void
	 */
	private function use_mailer( $mailer ) {
		$this->mailer         = $mailer;
		$GLOBALS['phpmailer'] = $mailer;
	}

	/**
	 * Simulate FluentSMTP being installed, owning wp_mail(), and configured; select it.
	 *
	 * @param array $connection Replacements for the connection's provider settings.
	 * @param array $skip       Constants/functions to leave undefined.
	 * @return void
	 */
	private function install_fluentsmtp( array $connection = array(), array $skip = array() ) {
		$constants = array(
			'FLUENTMAIL_PLUGIN_VERSION' => '2.5.0',
			'FLUENTMAIL_PLUGIN_FILE'    => ( new ReflectionFunction( 'wp_mail' ) )->getFileName(),
			'FLUENTMAIL_LOG_OFF'        => true,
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
				'connections' => array( 'k1' => array( 'provider_settings' => array_merge( array( 'provider' => 'sendinblue' ), $connection ) ) ),
				'mappings'    => array( 'latoc@example.test' => 'k1' ),
				'misc'        => array(),
			)
		);
		$this->assertSame( 'saved', jlife_mail_save_selection( 'fluentsmtp' ) );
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
	 * A ready route sends once, and only a status and time are recorded.
	 */
	public function test_ready_route_sends_once_and_records_status_only() {
		$this->install_fluentsmtp();
		$this->assertSame( 'ready', jlife_mail_verdict() );
		$runs = 0;
		add_filter(
			'wp_mail',
			static function ( $atts ) use ( &$runs ) {
				++$runs;
				return $atts;
			}
		);
		$this->assertTrue( jlife_auth_send_code_mail( 'recipient@example.test', $this->code_message() ) );
		$health = get_option( 'jlife_mail_health' );
		$this->assertSame( 'accepted', $health['result'] );
		$this->assertSame( array( 'result', 'at' ), array_keys( $health ) );
		$this->assertCount( 1, $this->mailer->mock_sent );
		$this->assertSame( 1, $runs, 'WordPress ran the send once; the guards do not send' );
		$this->assertTrue( jlife_mail_delivery_ready() );
	}

	/**
	 * A synthetic code email.
	 *
	 * @return array
	 */
	private function code_message() {
		return array(
			'subject' => 'Your code',
			'html'    => '<p>Code 482913</p>',
			'text'    => 'Code 482913 (plain text)',
		);
	}

	/**
	 * The recorded result is wp_mail()'s real result, not a success hook that can fire anyway.
	 */
	public function test_failure_is_recorded_from_the_real_result() {
		$this->install_fluentsmtp();
		$this->use_mailer( new Jlife_Transport_Failing_Mailer( true ) );
		$this->assertFalse( jlife_auth_send_code_mail( 'recipient@example.test', $this->code_message() ) );
		do_action( 'wp_mail_succeeded', array() ); // FluentSMTP can fire this even though the provider did not accept the message.
		$health = get_option( 'jlife_mail_health' );
		$this->assertSame( 'send_failed', $health['result'] );
		$this->assertStringNotContainsString( 'recipient@example.test', wp_json_encode( $health ) );
		$this->assertStringNotContainsString( '482913', wp_json_encode( $health ) );
		$this->assertTrue( jlife_mail_delivery_ready(), 'a failed send is not a configuration problem' );
	}

	/**
	 * FluentSMTP simulates when its constant says so, even if the stored setting does not.
	 */
	public function test_simulate_constant_is_refused() {
		define( 'FLUENTMAIL_SIMULATE_EMAILS', true );
		$this->install_fluentsmtp();
		$this->assertSame( 'simulated', jlife_mail_verdict() );
		$this->assertFalse( jlife_auth_send_code_mail( 'recipient@example.test', $this->code_message() ) );
		$this->assertSame( 'simulated', get_option( 'jlife_mail_health' )['reason'] );
		$this->assertSame( array(), $this->mailer->mock_sent );
	}

	/**
	 * Saving legacy while FluentSMTP still defines wp_mail() says so instead of reporting a rollback.
	 */
	public function test_legacy_rollback_is_reported_accurately() {
		$this->install_fluentsmtp();
		$this->assertTrue( jlife_mail_fluentsmtp_owns_wp_mail() );
		$this->assertSame( 'saved_fluentsmtp_active', jlife_mail_save_selection( 'legacy' ) );
		$this->assertTrue( jlife_mail_legacy_overridden() );
		$this->assertStringContainsString( 'FluentSMTP is still active', jlife_mail_status_text() );
		$this->assertSame( 'legacy', jlife_mail_verdict(), 'an independently configured mail plugin is left alone' );
		$this->assertTrue( $this->send(), 'and still sends' );
	}

	/**
	 * With a legacy transport enabled, owning wp_mail() is not delivery: say sending is blocked.
	 */
	public function test_legacy_rollback_conflict_is_reported_as_blocked() {
		define( 'JLIFE_MAIL_ENABLED', true );
		$this->install_fluentsmtp();
		$this->assertSame( 'saved_blocked', jlife_mail_save_selection( 'legacy' ) );
		$this->assertTrue( jlife_mail_legacy_blocked() );
		$this->assertFalse( jlife_mail_legacy_overridden(), 'it is not still sending' );
		$text = jlife_mail_status_text();
		$this->assertStringContainsString( 'sending is blocked', $text );
		$this->assertStringNotContainsString( 'still sending', $text );
		$this->assertFalse( $this->send(), 'and the guard refuses the message' );
		$this->assertSame( array(), $this->mailer->mock_sent );
	}

	/**
	 * Without FluentSMTP the legacy rollback is a plain save.
	 */
	public function test_legacy_rollback_without_fluentsmtp_is_plain() {
		$this->assertSame( 'saved', jlife_mail_save_selection( 'legacy' ) );
		$this->assertFalse( jlife_mail_legacy_overridden() );
	}

	/**
	 * Selected but not ready: refused, recorded with its reason, and nothing reaches PHP mail.
	 *
	 * @dataProvider unready_provider
	 *
	 * @param string $reason Expected reason code.
	 * @param array  $skip   Constants/functions to leave undefined.
	 * @param array  $conn   Connection replacements.
	 */
	public function test_unready_selection_fails_closed( $reason, array $skip, array $conn ) {
		$this->install_fluentsmtp( $conn, $skip );
		$this->assertFalse( $this->send() );
		$health = get_option( 'jlife_mail_health' );
		$this->assertSame( 'blocked', $health['result'] );
		$this->assertSame( $reason, $health['reason'] );
		$this->assertSame( array(), $this->mailer->mock_sent, 'no transport, including PHP mail, was used' );
		$this->assertFalse( jlife_mail_delivery_ready() );
		$this->assertTrue( jlife_mail_transport_unready() );
	}

	/**
	 * Cases for test_unready_selection_fails_closed.
	 *
	 * @return array
	 */
	public static function unready_provider() {
		return array(
			'plugin inactive'   => array( 'plugin_inactive', array( 'FLUENTMAIL_PLUGIN_VERSION', 'fluentMailSend' ), array() ),
			'wp_mail not owned' => array( 'wp_mail_not_owned', array( 'FLUENTMAIL_PLUGIN_FILE' ), array() ),
			'log not off'       => array( 'log_not_off', array( 'FLUENTMAIL_LOG_OFF' ), array() ),
			'php mail'          => array( 'php_mail', array(), array( 'provider' => 'default' ) ),
		);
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
	 * The legacy route re-enters wp_mail(); if FluentSMTP owns it, FluentSMTP would
	 * carry the message instead of the chosen route, so that is refused, not sent.
	 */
	public function test_legacy_route_is_not_silently_carried_by_fluentsmtp() {
		define( 'JLIFE_MAIL_ENABLED', true );
		define( 'FLUENTMAIL_PLUGIN_FILE', ( new ReflectionFunction( 'wp_mail' ) )->getFileName() );
		$this->assertSame( 'legacy', jlife_mail_transport() );
		$this->assertSame( 'conflicting_transport', jlife_mail_verdict() );
		$this->assertFalse( $this->send() );
		$this->assertSame( array(), $this->mailer->mock_sent );
	}

	/**
	 * With the legacy route not in use, an installed FluentSMTP is left alone.
	 */
	public function test_installed_fluentsmtp_without_selection_is_untouched() {
		define( 'FLUENTMAIL_PLUGIN_FILE', ( new ReflectionFunction( 'wp_mail' ) )->getFileName() );
		$this->assertSame( 'legacy', jlife_mail_verdict() );
		$this->assertTrue( $this->send() );
	}

	/**
	 * A later pre_wp_mail callback that resets the result to null cannot revive a refused send.
	 */
	public function test_later_callback_cannot_clear_the_refusal() {
		$this->install_fluentsmtp( array( 'provider' => 'default' ) );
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
	 * A send started from a wp_mail_succeeded callback in a switched site is still refused.
	 */
	public function test_nested_switched_send_from_a_callback_is_refused() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Also run this class with WP_MULTISITE=1.' );
		}
		$this->install_fluentsmtp();
		$sibling = self::factory()->blog->create();
		$nested  = null;
		add_action(
			'wp_mail_succeeded',
			static function () use ( $sibling, &$nested ) {
				switch_to_blog( $sibling );
				$nested = wp_mail( 'other@example.test', 'Nested', 'Body' );
				restore_current_blog();
			}
		);
		$this->assertTrue( $this->send() );
		$this->assertFalse( $nested, 'the nested switched send was refused' );
		$this->assertCount( 1, $this->mailer->mock_sent );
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
	 * Installer delegated mode (#412) is recognised, does not conflict, and still
	 * needs the explicitly selected, ready FluentSMTP route.
	 */
	public function test_installer_delegated_mode_needs_the_selected_ready_route() {
		eval( 'function latoc_operator_mail_policy() { return array( "mode" => "delegated" ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stands in for the installer runtime in this isolated process.
		$this->assertSame( 'delegated', jlife_mail_installer_mode(), 'recognised, not coerced to blocked' );
		$this->assertNotContains( 'installer_smtp', jlife_mail_competing_transports() );
		$this->assertSame( 'legacy', jlife_mail_transport(), 'the installer never selects the route' );

		$this->install_fluentsmtp();
		$this->assertSame( 'ready', jlife_mail_verdict() );
		$this->assertTrue( $this->send(), 'the selected, ready route carries it' );
		$this->assertCount( 1, $this->mailer->mock_sent );

		update_option( 'fluentmail-settings', array( 'connections' => array() ) );
		$this->assertSame( 'not_configured', jlife_mail_verdict() );
		$this->assertFalse( $this->send(), 'an unready route refuses' );
		$this->assertCount( 1, $this->mailer->mock_sent, 'nothing more was sent' );
	}

	/**
	 * The route does not touch Reply-To, unsubscribe headers or the plain-text alternative.
	 */
	public function test_standard_headers_and_plain_text_pass_through() {
		$this->install_fluentsmtp();
		$headers = array(
			'Reply-To: support@example.test',
			'List-Unsubscribe: <https://example.test/unsubscribe/abc>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
		);
		$this->assertTrue( wp_mail( 'recipient@example.test', 'Reminder', 'Synthetic body', $headers ) );
		$this->assertContains( array( 'support@example.test', '' ), $this->mailer->getReplyToAddresses() );
		$custom = wp_json_encode( $this->mailer->getCustomHeaders() );
		$this->assertStringContainsString( 'List-Unsubscribe', $custom );
		$this->assertStringContainsString( 'One-Click', $custom );

		$this->use_mailer( new MockPHPMailer( true ) );
		$this->assertTrue(
			jlife_auth_send_code_mail(
				'recipient@example.test',
				array(
					'subject' => 'Your code',
					'html'    => '<p>Code 482913</p>',
					'text'    => 'Code 482913 (plain text)',
				)
			)
		);
		$this->assertSame( 'Code 482913 (plain text)', $this->mailer->AltBody );
	}

	/**
	 * WP-CLI status names the selected route and never reports Brevo facts for FluentSMTP.
	 */
	public function test_cli_status_matches_the_selected_route() {
		eval( 'class WP_CLI { public static $out = array(); public static function line( $s ) { self::$out[] = $s; } public static function error( $s ) { throw new RuntimeException( $s ); } public static function success( $s ) { self::$out[] = $s; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- WP-CLI is not loaded under PHPUnit.
		require_once dirname( __DIR__ ) . '/includes/class-jlife-mail-command.php';
		$command = new Jlife_Mail_Command();

		$command->status();
		$legacy = json_decode( WP_CLI::$out[0], true );
		$this->assertSame( 'legacy', $legacy['transport'] );
		$this->assertArrayHasKey( 'configured', $legacy );
		$this->assertFalse( $legacy['fluentsmtp_still_sending'] );
		$this->assertFalse( $legacy['delivery_blocked'] );

		$this->install_fluentsmtp( array( 'provider' => 'default' ) );
		$command->status();
		$fluent = json_decode( WP_CLI::$out[1], true );
		$this->assertSame( 'fluentsmtp', $fluent['transport'] );
		$this->assertFalse( $fluent['ready'] );
		$this->assertSame( 'php_mail', $fluent['state'] );
		$this->assertArrayNotHasKey( 'configured', $fluent );
		$this->assertArrayNotHasKey( 'provider', $fluent );

		$this->expectException( RuntimeException::class );
		$command->probe();
	}

	/**
	 * WP-CLI status tells a blocked rollback apart from FluentSMTP still sending.
	 */
	public function test_cli_status_distinguishes_a_blocked_rollback() {
		eval( 'class WP_CLI { public static $out = array(); public static function line( $s ) { self::$out[] = $s; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- WP-CLI is not loaded under PHPUnit.
		require_once dirname( __DIR__ ) . '/includes/class-jlife-mail-command.php';
		define( 'JLIFE_MAIL_ENABLED', true );
		define( 'FLUENTMAIL_PLUGIN_FILE', ( new ReflectionFunction( 'wp_mail' ) )->getFileName() );
		( new Jlife_Mail_Command() )->status();
		$status = json_decode( WP_CLI::$out[0], true );
		$this->assertTrue( $status['delivery_blocked'] );
		$this->assertFalse( $status['fluentsmtp_still_sending'] );
	}
}
