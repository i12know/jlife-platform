<?php
/**
 * Renewable device sessions (contract 0.3-draft.1 §2): off unless switched on;
 * rotation, reuse detection with a short race grace, expiry, the device cap,
 * revocation, sign-out, the device list, hash-only storage and rate limits.
 *
 * @package jlife-mobile
 */

/**
 * Refresh tests.
 */
class Test_Mobile_Refresh extends Jlife_Mobile_TestCase {

	/**
	 * Switch the capability on (a site does it with JLIFE_MOBILE_REFRESH_ENABLED).
	 */
	private function refresh_on() {
		add_filter( 'jlife_mobile_capability_enabled', array( $this, 'only_refresh' ), 10, 2 );
		$this->reset_server();
	}

	/**
	 * Filter callback: the refresh capability on.
	 *
	 * @param bool   $on         Current value.
	 * @param string $capability Capability.
	 * @return bool
	 */
	public function only_refresh( $on, $capability ) {
		return 'session_refresh' === $capability ? true : $on;
	}

	/**
	 * Sign in asking for a refresh pair.
	 *
	 * @param string $who  Participant.
	 * @param string $name Device name.
	 * @return array Response data.
	 */
	private function sign_in_device( $who, $name = 'Test phone' ) {
		$email = 'mobile-' . $who . '@example.test';
		$this->api( 'POST', 'request-code', array( 'email' => $email ) );
		$r = $this->api(
			'POST',
			'verify-code',
			array(
				'email'        => $email,
				'code'         => $this->last_code(),
				'want_refresh' => true,
				'device_name'  => $name,
			)
		);
		$this->assertSame( 200, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
		return $r->get_data();
	}

	/**
	 * Refresh with a token.
	 *
	 * @param string $token Refresh token.
	 * @return WP_REST_Response
	 */
	private function refresh( $token ) {
		return $this->api( 'POST', 'session/refresh', array( 'refresh_token' => $token ) );
	}

	/**
	 * Move a device record's timestamps.
	 *
	 * @param string $id     Device id.
	 * @param array  $fields Fields to set.
	 */
	private function edit_device( $id, array $fields ) {
		$record = get_option( jlife_mobile_device_option( $id ) );
		update_option( jlife_mobile_device_option( $id ), array_merge( $record, $fields ), false );
	}

	/**
	 * Off by default: no routes, not advertised, and want_refresh is ignored (a 0.2 session).
	 */
	public function test_off_by_default() {
		$meta = $this->api( 'GET', 'meta' )->get_data();
		$this->assertNotContains( 'session_refresh', $meta['capabilities'] );
		$this->assertContains( 'session_renewal', $meta['unavailable'] );
		$this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) );
		$d = $this->api(
			'POST',
			'verify-code',
			array(
				'email'        => 'mobile-a@example.test',
				'code'         => $this->last_code(),
				'want_refresh' => true,
			)
		)->get_data();
		$this->assertSame( array( 'token', 'expires_in' ), array_keys( $d ) );
		foreach ( array( 'session/refresh', 'session/devices/revoke' ) as $route ) {
			$this->assertSame( 404, $this->api( 'POST', $route, array(), $d['token'] )->get_status(), $route );
		}
		$this->assertSame( 404, $this->api( 'GET', 'session/devices', array(), $d['token'] )->get_status() );
	}

	/**
	 * On: advertised; without want_refresh, sign-in is exactly 0.2's.
	 */
	public function test_advertised_and_opt_in() {
		$this->refresh_on();
		$meta = $this->api( 'GET', 'meta' )->get_data();
		$this->assertSame( 1, $meta['capability_versions']['session_refresh'] );
		$this->assertNotContains( 'session_renewal', $meta['unavailable'] );
		$this->assertSame( 3600, $meta['session_ttl_seconds'], 'access tokens stay one hour' );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $this->sign_in( 'a' ) );
	}

	/**
	 * Sign-in returns a pair; each refresh rotates both tokens; the access token works.
	 */
	public function test_issue_and_rotate() {
		$this->refresh_on();
		$d = $this->sign_in_device( 'a' );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $d['token'] );
		$this->assertSame( 3600, $d['expires_in'] );
		$this->assertMatchesRegularExpression( '/^ds_[a-f0-9]{16}\.[a-f0-9]{64}$/', $d['refresh_token'] );
		$this->assertSame( 30 * DAY_IN_SECONDS, $d['refresh_expires_in'] );
		$this->assertStringStartsWith( $d['device_session_id'] . '.', $d['refresh_token'] );
		$this->assertSame( 200, $this->api( 'GET', 'today', array(), $d['token'] )->get_status() );

		$r = $this->refresh( $d['refresh_token'] );
		$this->assertSame( 200, $r->get_status() );
		$n = $r->get_data();
		$this->assertNotSame( $d['token'], $n['token'] );
		$this->assertNotSame( $d['refresh_token'], $n['refresh_token'] );
		$this->assertSame( $d['device_session_id'], $n['device_session_id'] );
		$this->assertSame( 200, $this->api( 'GET', 'today', array(), $n['token'] )->get_status() );
		$this->assertSame( 200, $this->refresh( $n['refresh_token'] )->get_status(), 'the new refresh token works once' );
	}

	/**
	 * Two refreshes racing with one token inside 30 s both get the same new pair.
	 */
	public function test_race_grace_returns_the_same_pair() {
		$this->refresh_on();
		$d     = $this->sign_in_device( 'a' );
		$first = $this->refresh( $d['refresh_token'] )->get_data();
		$again = $this->refresh( $d['refresh_token'] );
		$this->assertSame( 200, $again->get_status() );
		$this->assertSame( $first, $again->get_data() );
		$this->assertSame( 200, $this->refresh( $first['refresh_token'] )->get_status() );
	}

	/**
	 * After the grace, the rotated-away token revokes the whole device session.
	 */
	public function test_reuse_after_grace_revokes_the_device() {
		$this->refresh_on();
		$d   = $this->sign_in_device( 'a' );
		$new = $this->refresh( $d['refresh_token'] )->get_data();
		$this->edit_device( $d['device_session_id'], array( 'rotated' => time() - 31 ) );
		$r = $this->refresh( $d['refresh_token'] );
		$this->assertSame( 401, $r->get_status() );
		$this->assertSame( 'refresh_reused', $r->get_data()['code'] );
		$this->assertFalse( get_option( jlife_mobile_device_option( $d['device_session_id'] ) ) );
		$this->assertSame( 'refresh_invalid', $this->refresh( $new['refresh_token'] )->get_data()['code'], 'the thief\'s pair is dead too' );
		$this->assertSame( 401, $this->api( 'GET', 'today', array(), $new['token'] )->get_status(), 'and its access token' );
	}

	/**
	 * A wrong secret for a real device id is refused and revokes nothing; malformed tokens are refused.
	 */
	public function test_guessing_cannot_sign_anyone_out() {
		$this->refresh_on();
		$d = $this->sign_in_device( 'a' );
		foreach ( array( $d['device_session_id'] . '.' . str_repeat( 'a', 64 ), 'nonsense', '', $d['token'], null ) as $bad ) {
			$r = $this->api( 'POST', 'session/refresh', null === $bad ? array() : array( 'refresh_token' => $bad ) );
			$this->assertSame( 401, $r->get_status() );
			$this->assertSame( 'refresh_invalid', $r->get_data()['code'] );
		}
		$this->assertSame( 200, $this->refresh( $d['refresh_token'] )->get_status(), 'the real token still works' );
	}

	/**
	 * Idle (30 days) and absolute (120 days) limits; the refresh lifetime never passes the absolute end.
	 */
	public function test_idle_and_absolute_expiry() {
		$this->refresh_on();
		$d = $this->sign_in_device( 'a' );
		$this->edit_device( $d['device_session_id'], array( 'idle' => time() - 1 ) );
		$this->assertSame( 'refresh_invalid', $this->refresh( $d['refresh_token'] )->get_data()['code'] );
		$this->assertSame( 401, $this->api( 'GET', 'today', array(), $d['token'] )->get_status(), 'its access token ends too' );

		$e = $this->sign_in_device( 'a' );
		$this->edit_device( $e['device_session_id'], array( 'absolute' => time() + 100 ) );
		$n = $this->refresh( $e['refresh_token'] )->get_data();
		$this->assertLessThanOrEqual( 100, $n['refresh_expires_in'] );
		$this->edit_device( $e['device_session_id'], array( 'absolute' => time() - 1 ) );
		$this->assertSame( 'refresh_invalid', $this->refresh( $n['refresh_token'] )->get_data()['code'] );
	}

	/**
	 * At most 5 device sessions: a 6th sign-in drops the least recently used one.
	 */
	public function test_device_cap_drops_least_recently_used() {
		$this->refresh_on();
		$pairs = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			// Straight to the device start: six emailed codes would hit the send limit, which is not under test here.
			$pairs[ $i ] = jlife_mobile_start_device( $this->u['a'], 'Phone ' . $i );
			$this->edit_device( $pairs[ $i ]['device_session_id'], array( 'last_used' => time() - 1000 + $i ) );
		}
		$this->edit_device( $pairs[1]['device_session_id'], array( 'last_used' => time() ) ); // Phone 1 used most recently: phone 2 is the oldest.
		$sixth = $this->sign_in_device( 'a', 'Phone 6' );
		$list  = $this->api( 'GET', 'session/devices', array(), $sixth['token'] )->get_data()['devices'];
		$this->assertCount( 5, $list );
		$this->assertNotContains( $pairs[2]['device_session_id'], array_column( $list, 'id' ) );
		$this->assertSame( 'refresh_invalid', $this->refresh( $pairs[2]['refresh_token'] )->get_data()['code'] );
		$this->assertSame( 401, $this->api( 'GET', 'today', array(), $pairs[2]['token'] )->get_status() );
		$this->assertSame( 200, $this->refresh( $pairs[1]['refresh_token'] )->get_status() );
	}

	/**
	 * Staff promotion and deletion end device sessions at refresh time.
	 */
	public function test_account_changes_revoke() {
		$this->refresh_on();
		$d = $this->sign_in_device( 'a' );
		( new WP_User( $this->u['a'] ) )->set_role( 'editor' );
		$this->assertSame( 'refresh_invalid', $this->refresh( $d['refresh_token'] )->get_data()['code'] );
		$this->assertFalse( get_option( jlife_mobile_device_option( $d['device_session_id'] ) ), 'revoked, not just refused' );

		$e = $this->sign_in_device( 'b' );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->u['b'] );
		$this->assertSame( 'refresh_invalid', $this->refresh( $e['refresh_token'] )->get_data()['code'] );
	}

	/**
	 * Sign-out from a device session ends its refresh tokens too.
	 */
	public function test_sign_out_ends_the_device_session() {
		$this->refresh_on();
		$d = $this->sign_in_device( 'a' );
		$this->assertSame( array( 'ok' => true ), $this->api( 'POST', 'sign-out', array(), $d['token'] )->get_data() );
		$this->assertSame( 'refresh_invalid', $this->refresh( $d['refresh_token'] )->get_data()['code'] );
		$this->assertSame( array(), jlife_mobile_device_ids( $this->u['a'] ) );
	}

	/**
	 * The device list shows only the caller's own devices, marks the current one and cleans the name.
	 */
	public function test_device_list_and_revoke() {
		$this->refresh_on();
		$phone = $this->sign_in_device( 'a', "<b>Reader's</b> phone\n" . str_repeat( 'x', 60 ) );
		$pad   = $this->sign_in_device( 'a', 'Pad' );
		$other = $this->sign_in_device( 'b', 'B phone' );
		$list  = $this->api( 'GET', 'session/devices', array(), $phone['token'] )->get_data()['devices'];
		$this->assertCount( 2, $list );
		$mine = array_column( $list, null, 'id' );
		$this->assertTrue( $mine[ $phone['device_session_id'] ]['current'] );
		$this->assertFalse( $mine[ $pad['device_session_id'] ]['current'] );
		$this->assertSame( "Reader's phone" . str_repeat( 'x', 26 ), $mine[ $phone['device_session_id'] ]['device_name'] );
		$this->assertArrayNotHasKey( $other['device_session_id'], $mine );

		// Someone else's id: same answer, nothing revoked.
		$this->assertSame( array( 'ok' => true ), $this->api( 'POST', 'session/devices/revoke', array( 'device_session_id' => $other['device_session_id'] ), $phone['token'] )->get_data() );
		$this->assertSame( 200, $this->refresh( $other['refresh_token'] )->get_status() );

		// Sign out the pad from the phone.
		$this->assertSame( array( 'ok' => true ), $this->api( 'POST', 'session/devices/revoke', array( 'device_session_id' => $pad['device_session_id'] ), $phone['token'] )->get_data() );
		$this->assertSame( 'refresh_invalid', $this->refresh( $pad['refresh_token'] )->get_data()['code'] );
		$this->assertSame( 401, $this->api( 'GET', 'today', array(), $pad['token'] )->get_status() );
		$this->assertSame( 200, $this->api( 'GET', 'today', array(), $phone['token'] )->get_status() );
	}

	/**
	 * Neither token is stored: the database holds only keyed hashes and a sealed grace copy.
	 */
	public function test_tokens_are_never_stored() {
		$this->refresh_on();
		$d = $this->sign_in_device( 'a' );
		$n = $this->refresh( $d['refresh_token'] )->get_data();
		global $wpdb;
		foreach ( array( $d['token'], $n['token'], explode( '.', $d['refresh_token'] )[1], explode( '.', $n['refresh_token'] )[1] ) as $secret ) {
			$like = '%' . $wpdb->esc_like( $secret ) . '%';
			$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_value LIKE %s", $like, $like ) ) ); // phpcs:ignore WordPress.DB
			$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_value LIKE %s", $like ) ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Switching the capability off refuses refresh at once and leaves 0.2 sessions working.
	 */
	public function test_kill_switch() {
		$this->refresh_on();
		$d = $this->sign_in_device( 'a' );
		remove_filter( 'jlife_mobile_capability_enabled', array( $this, 'only_refresh' ), 10 );
		$this->reset_server();
		$this->assertSame( 404, $this->refresh( $d['refresh_token'] )->get_status() );
		$this->assertSame( 200, $this->api( 'GET', 'today', array(), $d['token'] )->get_status(), 'the hour-long access token runs out as in 0.2' );
	}

	/**
	 * Refresh attempts are rate-limited per device session.
	 */
	public function test_refresh_rate_limit() {
		$this->refresh_on();
		$d   = $this->sign_in_device( 'a' );
		$bad = $d['device_session_id'] . '.' . str_repeat( 'b', 64 );
		for ( $i = 0; $i < 20; $i++ ) {
			$this->refresh( $bad );
		}
		$r = $this->refresh( $d['refresh_token'] );
		$this->assertSame( 429, $r->get_status() );
		$this->assertSame( 'slow_down', $r->get_data()['code'] );
	}

	/**
	 * Multisite: a device session from one site is refused on another.
	 */
	public function test_cross_site_refusal() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'multisite only' );
		}
		$this->refresh_on();
		$d     = $this->sign_in_device( 'a' );
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$this->assertNull( jlife_mobile_device( $d['device_session_id'] ) );
		$this->assertNull( jlife_mobile_refresh_parse( 'x' ) );
		restore_current_blog();
		$this->assertNotNull( jlife_mobile_device( $d['device_session_id'] ) );
	}
}
