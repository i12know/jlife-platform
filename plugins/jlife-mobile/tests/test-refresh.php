<?php
/**
 * Renewable device sessions (contract 0.3-draft.1 §2), switched on for the
 * test site by its constant (off state: test-optional-off.php): rotation, reuse detection with a short race grace, expiry, the device cap,
 * revocation, sign-out, the device list, hash-only storage and rate limits.
 *
 * @package jlife-mobile
 */

/**
 * Refresh tests.
 */
class Test_Mobile_Refresh extends Jlife_Mobile_TestCase {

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
	 * Advertised; without want_refresh, sign-in is exactly 0.2's.
	 */
	public function test_advertised_and_opt_in() {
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
		$d = $this->sign_in_device( 'a' );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $d['token'] );
		$this->assertSame( 3600, $d['expires_in'] );
		$this->assertMatchesRegularExpression( '/^ds_[a-f0-9]{16}\.[a-f0-9]{64}$/', $d['refresh_token'] );
		$this->assertContains( $d['refresh_expires_in'], array( 180 * DAY_IN_SECONDS, 180 * DAY_IN_SECONDS - 1 ), 'as long as a website sign-in (a clock second may pass)' );
		$this->assertSame( JLIFE_AUTH_SESSION_DAYS * DAY_IN_SECONDS, JLIFE_MOBILE_REFRESH_ABSOLUTE );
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
		$d = $this->sign_in_device( 'a' );
		foreach ( array( $d['device_session_id'] . '.' . str_repeat( 'a', 64 ), 'nonsense', '', $d['token'], null ) as $bad ) {
			$r = $this->api( 'POST', 'session/refresh', null === $bad ? array() : array( 'refresh_token' => $bad ) );
			$this->assertSame( 401, $r->get_status() );
			$this->assertSame( 'refresh_invalid', $r->get_data()['code'] );
		}
		$this->assertSame( 200, $this->refresh( $d['refresh_token'] )->get_status(), 'the real token still works' );
	}

	/**
	 * A session ends 180 days after sign-in, computed from `created`; a record stored
	 * with an older version's shorter idle and absolute deadlines still gets 180 days.
	 */
	public function test_idle_and_absolute_expiry() {
		$d = $this->sign_in_device( 'a' );
		$this->edit_device( $d['device_session_id'], array( 'created' => time() - JLIFE_MOBILE_REFRESH_ABSOLUTE ) );
		$this->assertSame( 'refresh_invalid', $this->refresh( $d['refresh_token'] )->get_data()['code'] );
		$this->assertSame( 401, $this->api( 'GET', 'today', array(), $d['token'] )->get_status(), 'its access token ends too' );

		$e = $this->sign_in_device( 'a' );
		$this->edit_device( $e['device_session_id'], array( 'created' => time() - JLIFE_MOBILE_REFRESH_ABSOLUTE + 100 ) );
		$n = $this->refresh( $e['refresh_token'] )->get_data();
		$this->assertLessThanOrEqual( 100, $n['refresh_expires_in'] );
		$this->assertGreaterThan( 90, $n['refresh_expires_in'] );

		$old = $this->sign_in_device( 'a' );
		$this->edit_device(
			$old['device_session_id'],
			array(
				'created'  => time() - 40 * DAY_IN_SECONDS,
				'idle'     => time() - 1,
				'absolute' => time() + DAY_IN_SECONDS,
			)
		);
		$o = $this->refresh( $old['refresh_token'] );
		$this->assertSame( 200, $o->get_status(), 'a passed 30-day idle deadline from an older version no longer ends it' );
		$this->assertGreaterThan( 139 * DAY_IN_SECONDS, $o->get_data()['refresh_expires_in'], 'the older 120-day end is replaced by 180 days from sign-in' );
	}

	/**
	 * At most 5 device sessions: a 6th sign-in drops the least recently used one.
	 */
	public function test_device_cap_drops_least_recently_used() {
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
		$d = $this->sign_in_device( 'a' );
		$this->assertSame( array( 'ok' => true ), $this->api( 'POST', 'sign-out', array(), $d['token'] )->get_data() );
		$this->assertSame( 'refresh_invalid', $this->refresh( $d['refresh_token'] )->get_data()['code'] );
		$this->assertSame( array(), jlife_mobile_device_ids( $this->u['a'] ) );
	}

	/**
	 * The device list shows only the caller's own devices, marks the current one and cleans the name.
	 */
	public function test_device_list_and_revoke() {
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
	 * Revoking checks the record, not the index: a device missing from the index is still revoked, and someone else's never is.
	 */
	public function test_revoke_uses_the_record_not_the_index() {
		$d = $this->sign_in_device( 'a' );
		update_user_option( $this->u['a'], 'jlife_mobile_devices', array() ); // As if a lost index update had dropped it.
		$this->assertSame( array( 'ok' => true ), $this->api( 'POST', 'session/devices/revoke', array( 'device_session_id' => $d['device_session_id'] ), $d['token'] )->get_data() );
		$this->assertFalse( get_option( jlife_mobile_device_option( $d['device_session_id'] ) ) );
		$this->assertSame( 'refresh_invalid', $this->refresh( $d['refresh_token'] )->get_data()['code'] );
		$this->assertSame( 401, $this->api( 'GET', 'today', array(), $d['token'] )->get_status() );
	}

	/**
	 * If the post-grace revocation cannot delete the record, the answer is not a sign-out claim, and the reuse is caught again.
	 */
	public function test_failed_reuse_revocation_is_not_reported_as_signed_out() {
		$d = $this->sign_in_device( 'a' );
		$this->refresh( $d['refresh_token'] );
		$this->edit_device( $d['device_session_id'], array( 'rotated' => time() - 31 ) );
		$option = jlife_mobile_device_option( $d['device_session_id'] );
		// A database failure on exactly that record's DELETE: wpdb runs an empty query, which fails.
		$fail = static function ( $sql ) use ( $option ) {
			return ( 0 === stripos( ltrim( $sql ), 'DELETE' ) && false !== strpos( $sql, $option ) ) ? '' : $sql;
		};
		add_filter( 'query', $fail );
		$r = $this->refresh( $d['refresh_token'] );
		remove_filter( 'query', $fail );
		$this->assertTrue( jlife_mobile_device_row_exists( $d['device_session_id'] ), 'the record survived the failed delete' );
		$this->assertSame( 503, $r->get_status() );
		$this->assertSame( 'session_unavailable', $r->get_data()['code'] );
		wp_cache_delete( $option, 'options' ); // The next request reads the database afresh.
		wp_cache_delete( 'notoptions', 'options' );
		$again = $this->refresh( $d['refresh_token'] );
		$this->assertSame( 'refresh_reused', $again->get_data()['code'], 'detected again once deletion works' );
		$this->assertFalse( jlife_mobile_device_row_exists( $d['device_session_id'] ) );
	}

	/**
	 * Refresh attempts are rate-limited per device session.
	 */
	public function test_refresh_rate_limit() {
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
		$d     = $this->sign_in_device( 'a' );
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$this->assertNull( jlife_mobile_device( $d['device_session_id'] ) );
		$this->assertNull( jlife_mobile_refresh_parse( 'x' ) );
		restore_current_blog();
		$this->assertNotNull( jlife_mobile_device( $d['device_session_id'] ) );
	}
}
