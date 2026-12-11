<?php
/**
 * Regression tests for the J-Life mail guard against the REAL FluentSMTP.
 *
 * The normal suite (../test-mail-transport.php) stands in for FluentSMTP's
 * wp_mail(). That is fast, but a stand-in can hide defects in how the guard
 * meets the real plugin, so this opt-in harness loads the pinned release.
 *
 * Safety: every send is synthetic. Brevo's HTTP API is mocked (a fake key never
 * leaves the process), any other HTTP request is refused, and PHPMailer is
 * neutralised before it could hand anything to PHP mail or a socket.
 *
 * Run (not part of CI): see README.md in this directory.
 *
 * @package jlife-auth
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's own property names.

/**
 * Constants such as FLUENTMAIL_LOG_OFF are runtime config: one test per process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Real_FluentSMTP_Regression extends WP_UnitTestCase {
	/**
	 * Requests the Brevo mock received.
	 *
	 * @var array
	 */
	private $brevo_requests = array();

	/**
	 * Mailer types PHPMailer was initialised with (observed, then neutralised).
	 *
	 * @var string[]
	 */
	private $mailers = array();

	/**
	 * How many times the wp_mail filter ran.
	 *
	 * @var int
	 */
	private $wp_mail_filter_runs = 0;

	/**
	 * Temporary operational log.
	 *
	 * @var string
	 */
	private $log_file = '';

	/**
	 * Mock Brevo, refuse everything else, neutralise PHPMailer.
	 */
	public function set_up() {
		parent::set_up();
		$this->log_file = wp_tempnam( 'jlife-real-fluentsmtp' );
		ini_set( 'error_log', $this->log_file ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- keep expected operational logs out of the test output.

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( false === strpos( $url, 'brevo.com' ) ) {
					return new WP_Error( 'blocked', 'Outbound HTTP is blocked in this harness.' );
				}
				$this->brevo_requests[] = array(
					'url'  => $url,
					'body' => (string) ( $args['body'] ?? '' ),
				);
				return $this->brevo_response( 201, '{"messageId":"synthetic"}' );
			},
			10,
			3
		);
		add_action(
			'phpmailer_init',
			function ( $mailer ) {
				$this->mailers[] = $mailer->Mailer;
				// Nothing may reach PHP mail or an SMTP socket from here.
				$mailer->Mailer   = 'sendmail';
				$mailer->Sendmail = '/bin/false';
			},
			PHP_INT_MAX
		);
		add_filter(
			'wp_mail',
			function ( $atts ) {
				++$this->wp_mail_filter_runs;
				return $atts;
			}
		);
	}

	/**
	 * Remove the temporary log.
	 */
	public function tear_down() {
		wp_delete_file( $this->log_file );
		parent::tear_down();
	}

	/**
	 * A canned HTTP response.
	 *
	 * @param int    $code HTTP status.
	 * @param string $body Response body.
	 * @return array
	 */
	private function brevo_response( $code, $body ) {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => 'synthetic',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Configure ONE Brevo (API) connection with a fake key and select FluentSMTP.
	 *
	 * @param array $settings_extra Replacements for the stored FluentSMTP settings.
	 * @return void
	 */
	private function configure_brevo( array $settings_extra = array() ) {
		update_option(
			'fluentmail-settings',
			array_merge(
				array(
					'connections' => array(
						'k1' => array(
							'provider_settings' => array(
								'provider'         => 'sendinblue',
								'sender_email'     => 'latoc@example.test',
								'api_key'          => 'test-key-not-real',
								'force_from_email' => 'yes',
								'key_store'        => 'db',
							),
						),
					),
					'mappings'    => array( 'latoc@example.test' => 'k1' ),
					'misc'        => array( 'default_connection' => 'k1' ),
				),
				$settings_extra
			)
		);
		jlife_mail_save_selection( 'fluentsmtp' );
	}

	/**
	 * One plain synthetic send.
	 *
	 * @return bool
	 */
	private function send() {
		return wp_mail( 'recipient@example.test', 'Subject', '<p>Body</p>', array( 'Content-Type: text/html; charset=UTF-8' ) );
	}

	/**
	 * The harness really runs the pinned release.
	 */
	public function test_pinned_release_is_loaded() {
		$this->assertTrue( defined( 'FLUENTMAIL_PLUGIN_FILE' ) );
		$this->assertMatchesRegularExpression( '/^\s*Version:\s*2\.5\.0\s*$/m', (string) file_get_contents( FLUENTMAIL_PLUGIN_FILE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local file.
	}

	/**
	 * Nothing leaves the process except the mocked Brevo call.
	 */
	public function test_unmocked_http_and_php_mail_are_blocked() {
		$this->assertInstanceOf( 'WP_Error', wp_remote_get( 'https://other.example.test/' ) );
		$this->assertSame( array(), $this->brevo_requests );

		$mailer = new PHPMailer\PHPMailer\PHPMailer( true );
		do_action_ref_array( 'phpmailer_init', array( &$mailer ) );
		$this->assertSame( 'sendmail', $mailer->Mailer );
		$this->assertSame( '/bin/false', $mailer->Sendmail );
	}

	/**
	 * Baseline: one send reaches the Brevo API once, and the guard says ready.
	 */
	public function test_baseline_sends_once_through_the_brevo_api() {
		define( 'FLUENTMAIL_LOG_OFF', true );
		$this->configure_brevo();

		$this->assertSame( 'ready', jlife_mail_verdict() );
		$this->assertTrue( (bool) $this->send() );
		$this->assertCount( 1, $this->brevo_requests );
		$this->assertSame( 1, $this->wp_mail_filter_runs );
	}

	/**
	 * The guard must not call wp_mail() again: one call runs the filter once.
	 */
	public function test_one_wp_mail_call_runs_the_wp_mail_filter_once() {
		define( 'FLUENTMAIL_LOG_OFF', true );
		$this->configure_brevo();

		$this->send();

		$this->assertSame( 1, $this->wp_mail_filter_runs );
	}

	/**
	 * A send started from inside a blog switch (here, from a success callback) is refused.
	 */
	public function test_nested_switched_send_from_a_success_callback_is_refused() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite: run with WP_MULTISITE=1.' );
		}
		define( 'FLUENTMAIL_LOG_OFF', true );
		$this->configure_brevo();

		$sibling = self::factory()->blog->create();
		$nested  = null;
		add_action(
			'wp_mail_succeeded',
			static function () use ( $sibling, &$nested ) {
				static $done = false;
				if ( $done ) {
					return;
				}
				$done = true;
				switch_to_blog( $sibling );
				$nested = wp_mail( 'other@example.test', 'Nested', 'Body' );
				restore_current_blog();
			}
		);

		$this->send();

		$this->assertFalse( $nested );
		$this->assertCount( 1, $this->brevo_requests );
	}

	/**
	 * A connection with no provider must not fall back to PHP mail.
	 */
	public function test_connection_without_a_provider_is_not_ready_and_never_uses_php_mail() {
		define( 'FLUENTMAIL_LOG_OFF', true );
		update_option(
			'fluentmail-settings',
			array(
				'connections' => array( 'k1' => array( 'provider_settings' => array() ) ),
				'mappings'    => array(),
				'misc'        => array(),
			)
		);
		jlife_mail_save_selection( 'fluentsmtp' );

		$this->assertSame( 'not_configured', jlife_mail_verdict() );
		$this->assertFalse( (bool) $this->send() );
		$this->assertSame( array(), $this->mailers );
		$this->assertSame( array(), $this->brevo_requests );
	}

	/**
	 * FLUENTMAIL_SIMULATE_EMAILS makes the route simulated, never ready or accepted.
	 */
	public function test_simulate_constant_is_reported_and_nothing_is_recorded_as_accepted() {
		define( 'FLUENTMAIL_LOG_OFF', true );
		define( 'FLUENTMAIL_SIMULATE_EMAILS', true );
		$this->configure_brevo();

		$this->assertSame( 'simulated', jlife_mail_verdict() );
		$this->send();

		$health = get_option( 'jlife_mail_health' );
		$this->assertSame( 'blocked', $health['result'] );
		$this->assertSame( 'simulated', $health['reason'] );
		$this->assertSame( array(), $this->brevo_requests );
	}

	/**
	 * Legacy selected while FluentSMTP still owns wp_mail(): say so, do not claim "nothing changed".
	 */
	public function test_legacy_selected_while_fluentsmtp_is_still_active_is_reported() {
		define( 'FLUENTMAIL_LOG_OFF', true );
		$this->configure_brevo();

		$saved = jlife_mail_save_selection( 'legacy' );
		$text  = jlife_mail_status_text();
		$this->send();

		$this->assertSame( 'saved_fluentsmtp_active', $saved );
		$this->assertStringContainsString( 'FluentSMTP is still active', $text );
		$this->assertCount( 1, $this->brevo_requests, 'FluentSMTP still sent it, as the status says.' );
	}

	/**
	 * Real results are recorded at the call site: a 201 is accepted, a 400 is send_failed.
	 */
	public function test_real_results_are_recorded_at_the_call_site() {
		define( 'FLUENTMAIL_LOG_OFF', true );
		$this->configure_brevo();
		$message = array(
			'subject' => 'Code',
			'html'    => '<p>1</p>',
			'text'    => 'one',
		);

		$this->assertTrue( (bool) jlife_auth_send_code_mail( 'recipient@example.test', $message ) );
		$accepted = get_option( 'jlife_mail_health' );

		add_filter(
			'pre_http_request',
			function () {
				return $this->brevo_response( 400, '{"message":"synthetic failure"}' );
			},
			20
		);
		$failed_send = jlife_auth_send_code_mail( 'recipient@example.test', $message );
		$failed      = get_option( 'jlife_mail_health' );

		$this->assertSame( 'accepted', $accepted['result'] );
		$this->assertFalse( (bool) $failed_send );
		$this->assertSame( 'send_failed', $failed['result'] );
	}
}
