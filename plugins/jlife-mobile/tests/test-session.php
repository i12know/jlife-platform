<?php
/**
 * App sign-in codes, the one-hour session, revocation, staff and eligibility.
 *
 * @package jlife-mobile
 */

/**
 * Session tests.
 */
class Test_Mobile_Session extends Jlife_Mobile_TestCase {

	/**
	 * The app code email is code-only: no website button, link or resume token.
	 */
	public function test_request_code_sends_code_only_email() {
		$r = $this->api( 'POST', 'request-code', array( 'email' => 'Mobile-A@Example.test' ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( array( 'ok' => true ), $r->get_data() );
		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertMatchesRegularExpression( '/\b\d{6}\b/', $sent[0]['body'] );
		$this->assertStringNotContainsString( 'resume=', $sent[0]['body'] );
		$this->assertStringNotContainsString( '/signin/', $sent[0]['body'] );
		$this->assertStringNotContainsString( 'http', $sent[0]['body'] );
	}

	/**
	 * Unknown and staff addresses get the same answer; no code goes out for either.
	 */
	public function test_unknown_and_staff_get_same_answer_and_no_code() {
		$staff = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'mobile-staff@example.test',
			)
		);
		$this->assertIsInt( $staff );
		$unknown = $this->api( 'POST', 'request-code', array( 'email' => 'nobody@example.test' ) );
		$this->assertSame( array( 200, array( 'ok' => true ) ), array( $unknown->get_status(), $unknown->get_data() ) );
		$this->assertCount( 0, $this->sent() );
		$staffed = $this->api( 'POST', 'request-code', array( 'email' => 'mobile-staff@example.test' ) );
		$this->assertSame( array( 200, array( 'ok' => true ) ), array( $staffed->get_status(), $staffed->get_data() ) );
		$this->assertCount( 1, $this->sent(), 'staff get the notice' );
		$this->assertDoesNotMatchRegularExpression( '/\b\d{6}\b/', $this->sent()[0]['body'], 'and no code' );
		$this->assertSame( 400, $this->api( 'POST', 'request-code', array( 'email' => 'not an address' ) )->get_status() );
	}

	/**
	 * A website code is not an app code: refused here without being spent, and still works on the website.
	 */
	public function test_web_code_is_refused_and_not_spent() {
		$this->assertTrue( jlife_auth_request_code( 'mobile-a@example.test', 'signin' ) );
		$code = $this->last_code();
		$r    = $this->api(
			'POST',
			'verify-code',
			array(
				'email' => 'mobile-a@example.test',
				'code'  => $code,
			)
		);
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'invalid_code', $r->get_data()['code'] );
		$this->assertSame( 'signin', jlife_auth_complete( 'mobile-a@example.test', $code )['purpose'], 'web sign-in regression: the code still signs in on the website' );
	}

	/**
	 * An app code works once, issues a 64-hex one-hour token, and cannot be reused.
	 */
	public function test_verify_issues_one_hour_token_once() {
		$this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) );
		$code = $this->last_code();
		$body = array(
			'email' => 'mobile-a@example.test',
			'code'  => $code,
		);
		$r    = $this->api( 'POST', 'verify-code', $body );
		$this->assertSame( 200, $r->get_status() );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $r->get_data()['token'] );
		$this->assertSame( 3600, $r->get_data()['expires_in'] );
		$again = $this->api( 'POST', 'verify-code', $body );
		$this->assertSame( 'invalid_code', $again->get_data()['code'] );
		// The token itself is never stored: only a keyed hash names the session.
		global $wpdb;
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_value LIKE %s", '%' . $wpdb->esc_like( $r->get_data()['token'] ) . '%', '%' . $wpdb->esc_like( $r->get_data()['token'] ) . '%' ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * A newer web request replaces an unused app code (one live code per address).
	 */
	public function test_newer_web_request_replaces_app_code() {
		$this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) );
		$app = $this->last_code();
		$this->assertTrue( jlife_auth_request_code( 'mobile-a@example.test', 'signin' ) );
		$r = $this->api(
			'POST',
			'verify-code',
			array(
				'email' => 'mobile-a@example.test',
				'code'  => $app,
			)
		);
		$this->assertSame( 'invalid_code', $r->get_data()['code'] );
	}

	/**
	 * Sign-out revokes the token; a revoked, malformed or missing token is signed out.
	 */
	public function test_sign_out_revokes() {
		$token = $this->sign_in( 'a' );
		$this->assertSame( 200, $this->api( 'GET', 'today', array(), $token )->get_status() );
		$this->assertSame( array( 'ok' => true ), $this->api( 'POST', 'sign-out', array(), $token )->get_data() );
		foreach ( array( $token, str_repeat( 'f', 64 ), 'short', null ) as $bad ) {
			$r = $this->api( 'GET', 'today', array(), $bad );
			$this->assertSame( 401, $r->get_status() );
			$this->assertSame( 'signed_out', $r->get_data()['code'] );
		}
	}

	/**
	 * After an hour the session is over, even if storage still holds it.
	 */
	public function test_expired_session_is_signed_out() {
		$token        = $this->sign_in( 'a' );
		$key          = jlife_mobile_session_key( $token );
		$s            = get_transient( $key );
		$s['expires'] = time() - 1;
		set_transient( $key, $s, 60 );
		$this->assertSame( 401, $this->api( 'GET', 'today', array(), $token )->get_status() );
	}

	/**
	 * Promotion to staff or account deletion ends a live session at once; no staff privileges ever.
	 */
	public function test_staff_promotion_and_deletion_end_session() {
		$token = $this->sign_in( 'a' );
		( new WP_User( $this->u['a'] ) )->set_role( 'editor' );
		$this->assertSame( 401, $this->api( 'GET', 'today', array(), $token )->get_status() );

		$token_b = $this->sign_in( 'b' );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->u['b'] );
		$this->assertSame( 401, $this->api( 'GET', 'today', array(), $token_b )->get_status() );
	}

	/**
	 * Missing consent: reads say setup_required, writes are refused.
	 */
	public function test_consent_gate() {
		$token = $this->sign_in( 'a' );
		delete_user_meta( $this->u['a'], 'jlife_consent_version' );
		$this->assertSame( array( 'state' => 'setup_required' ), $this->api( 'GET', 'today', array(), $token )->get_data() );
		$this->assertSame( array( 'state' => 'setup_required' ), $this->api( 'GET', 'day', array( 'day_key' => 'd001' ), $token )->get_data() );
		$w = $this->api(
			'POST',
			'submit',
			array(
				'campaign_id' => $this->campaign,
				'day_key'     => 'd001',
				'version'     => jlife_challenges_entry_version( null ),
				'text'        => $this->soap(),
			),
			$token
		);
		$this->assertSame( 403, $w->get_status() );
		$this->assertSame( 'setup_required', $w->get_data()['code'] );
		$this->assertSame( 0, $this->rows( 'soap_entries', $this->u['a'] ) );
	}

	/**
	 * Not enrolled: reads say so, writes are refused, nothing is created.
	 */
	public function test_enrollment_gate() {
		$token = $this->sign_in( 'outsider' );
		$this->assertSame( array( 'state' => 'not_enrolled' ), $this->api( 'GET', 'today', array(), $token )->get_data() );
		$this->assertSame( array( 'state' => 'not_enrolled' ), $this->api( 'GET', 'day', array( 'day_key' => 'd001' ), $token )->get_data() );
		foreach ( array( 'submit', 'day/submit' ) as $route ) {
			$w = $this->api(
				'POST',
				$route,
				array(
					'campaign_id' => $this->campaign,
					'day_key'     => 'd001',
					'version'     => jlife_challenges_entry_version( null ),
					'text'        => $this->soap(),
				),
				$token
			);
			$this->assertSame( 403, $w->get_status(), $route );
			$this->assertSame( 'not_enrolled', $w->get_data()['code'] );
		}
		$this->assertSame( 0, $this->rows( 'soap_entries', $this->u['outsider'] ) );
	}

	/**
	 * The verify limit per network applies.
	 */
	public function test_verify_rate_limit() {
		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
		$codes                  = array();
		for ( $i = 0; $i < 41; $i++ ) {
			$codes[] = $this->api(
				'POST',
				'verify-code',
				array(
					'email' => 'mobile-a@example.test',
					'code'  => '000000',
				)
			)->get_data()['code'];
		}
		$this->assertSame( 'invalid_code', $codes[0] );
		$this->assertSame( 'slow_down', end( $codes ) );
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	/**
	 * App code checks for one address never interleave: while another holds the address, a check waits, then answers
	 * busy without spending the code or counting a guess.
	 */
	public function test_app_code_checks_are_serialized_per_address() {
		$this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) );
		$code  = $this->last_code();
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		global $wpdb;
		$name = 'jlife_m_' . substr( jlife_auth_hash( 'address-lock|' . $wpdb->prefix . '|mobile-a@example.test' ), 0, 40 );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ); // phpcs:ignore WordPress.DB
		try {
			$busy = $this->api(
				'POST',
				'verify-code',
				array(
					'email' => 'mobile-a@example.test',
					'code'  => $code,
				)
			);
			$this->assertSame( 409, $busy->get_status() );
			$this->assertSame( 'busy', $busy->get_data()['code'] );
			$this->assertSame( 'busy', $this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) )->get_data()['code'] );
		} finally {
			$other->close();
		}
		$ok = $this->api(
			'POST',
			'verify-code',
			array(
				'email' => 'mobile-a@example.test',
				'code'  => $code,
			)
		);
		$this->assertSame( 200, $ok->get_status(), 'the code was not spent while busy' );
	}

	/**
	 * With a persistent object cache (transients outside the options table), an app code is still single use and
	 * wrong guesses still lock it. Uses WordPress's in-request object cache as the external store.
	 */
	public function test_app_code_on_an_object_cache() {
		$was = wp_using_ext_object_cache( true );
		try {
			$this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) );
			$code = $this->last_code();
			$body = array(
				'email' => 'mobile-a@example.test',
				'code'  => $code,
			);
			$this->assertSame( 200, $this->api( 'POST', 'verify-code', $body )->get_status() );
			$this->assertSame( 'invalid_code', $this->api( 'POST', 'verify-code', $body )->get_data()['code'], 'single use' );

			reset_phpmailer_instance();
			delete_transient( jlife_auth_asked_key( 'mobile-a@example.test' ) );
			$this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) );
			$code = $this->last_code();
			for ( $i = 0; $i < JLIFE_AUTH_MAX_ATTEMPTS; $i++ ) {
				$this->api(
					'POST',
					'verify-code',
					array(
						'email' => 'mobile-a@example.test',
						'code'  => '000000' === $code ? '111111' : '000000',
					)
				);
			}
			$this->assertSame(
				'invalid_code',
				$this->api(
					'POST',
					'verify-code',
					array(
						'email' => 'mobile-a@example.test',
						'code'  => $code,
					)
				)->get_data()['code'],
				'guessed out'
			);
		} finally {
			wp_using_ext_object_cache( $was );
		}
	}

	/**
	 * The app code email has an HTML part and a plain-text part, both with the code, in English and in Vietnamese.
	 */
	public function test_app_code_mail_parts_in_english_and_vietnamese() {
		foreach ( array(
			'en' => array( '', 'Enter this code in', 'lang="en"' ),
			'vi' => array( 'vi', 'Nhập mã này trong', 'lang="vi"' ),
		) as $lang => $want ) {
			update_user_meta( $this->u['a'], 'locale', $want[0] );
			reset_phpmailer_instance();
			$this->assertSame( 200, $this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) )->get_status() );
			$mailer = tests_retrieve_phpmailer_instance();
			$html   = $mailer->mock_sent[0]['body'];
			$text   = (string) $mailer->AltBody; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property.
			$code   = $this->last_code();
			$this->assertStringContainsString( '<html', $html, $lang . ': an HTML part' );
			$this->assertNotSame( '', $text, $lang . ': a plain-text part' );
			$this->assertStringContainsString( $want[2], $html, $lang );
			foreach ( array( $html, $text ) as $part ) {
				$this->assertStringContainsString( $code, $part, $lang );
				$this->assertStringContainsString( $want[1], $part, $lang );
				$this->assertStringNotContainsString( 'http', $part, $lang . ': code only, no link' );
			}
			$this->assertStringNotContainsString( '<', $text, $lang . ': the text part is plain' );
		}
	}

	/**
	 * End to end: an app code past its ten minutes is refused by verify-code and gives no session.
	 */
	public function test_app_code_expiry_end_to_end() {
		$this->assertSame( 200, $this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) )->get_status() );
		$code             = $this->last_code();
		$key              = jlife_auth_code_key( 'mobile-a@example.test' );
		$state            = get_transient( $key );
		$state['expires'] = time() - 1;
		set_transient( $key, $state, 60 );
		$r = $this->api(
			'POST',
			'verify-code',
			array(
				'email' => 'mobile-a@example.test',
				'code'  => $code,
			)
		);
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'invalid_code', $r->get_data()['code'] );
		$this->assertArrayNotHasKey( 'token', (array) $r->get_data() );
		$this->assertSame( 600, JLIFE_AUTH_CODE_TTL, 'ten minutes' );
	}

	/**
	 * Website and app code requests for one address share one send limit, in either order.
	 */
	public function test_app_and_website_requests_share_the_send_limit() {
		$this->assertTrue( jlife_auth_request_code( 'mobile-a@example.test', 'signin' ) );
		$this->assertSame( 200, $this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) )->get_status() );
		$this->assertTrue( jlife_auth_request_code( 'mobile-a@example.test', 'signin' ) );
		$this->assertCount( 3, $this->sent() );
		$app = $this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) );
		$this->assertSame( 429, $app->get_status() );
		$this->assertSame( 'slow_down', $app->get_data()['code'] );
		$this->assertSame( 'jlife_auth_slow_down', jlife_auth_request_code( 'mobile-a@example.test', 'signin' )->get_error_code() );
		$this->assertCount( 3, $this->sent(), 'nothing more is sent' );
	}
}
