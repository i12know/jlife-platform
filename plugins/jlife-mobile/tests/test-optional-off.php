<?php
/**
 * The optional 0.3 capabilities are switched on only by their site constants,
 * exactly true. The test site defines both, so their off state is checked
 * here through the pure decisions that every path uses: the switch, the
 * capability list, the unavailable list, the route list and the sign-in's
 * refresh decision. No filter or other code path can switch them on.
 *
 * @package jlife-mobile
 */

/**
 * Off-state tests.
 */
class Test_Mobile_Optional_Off extends Jlife_Mobile_TestCase {

	/**
	 * Only exactly true switches a capability on.
	 */
	public function test_only_exact_true() {
		$this->assertTrue( jlife_mobile_flag_on( true ) );
		foreach ( array( null, false, 1, '1', 'true', array( true ) ) as $value ) {
			$this->assertFalse( jlife_mobile_flag_on( $value ), (string) wp_json_encode( $value ) );
		}
		$this->assertTrue( jlife_mobile_history_enabled() && jlife_mobile_refresh_enabled(), 'the test site defines both constants as true' );
	}

	/**
	 * Both off: exactly 0.2's capabilities, unavailable list and routes.
	 */
	public function test_both_off_is_exactly_0_2() {
		$this->assertSame( JLIFE_MOBILE_CAPABILITIES, jlife_mobile_capabilities( false, false ) );
		$this->assertSame( array( 'groups', 'group_feed', 'share', 'session_renewal', 'enrollment', 'progress_history' ), jlife_mobile_unavailable_list( false, false ) );
		$this->assertSame( JLIFE_MOBILE_ROUTES, jlife_mobile_routes( false, false ) );
	}

	/**
	 * Each one on its own adds only its own capability and routes.
	 */
	public function test_each_switch_is_independent() {
		$this->assertSame( array_merge( JLIFE_MOBILE_CAPABILITIES, array( 'history' => 1 ) ), jlife_mobile_capabilities( true, false ) );
		$this->assertSame( array_merge( JLIFE_MOBILE_ROUTES, array( 'history' => 'GET' ) ), jlife_mobile_routes( true, false ) );
		$this->assertNotContains( 'progress_history', jlife_mobile_unavailable_list( true, false ) );
		$this->assertContains( 'session_renewal', jlife_mobile_unavailable_list( true, false ) );

		$this->assertSame( array_merge( JLIFE_MOBILE_CAPABILITIES, array( 'session_refresh' => 1 ) ), jlife_mobile_capabilities( false, true ) );
		$this->assertSame(
			array_merge(
				JLIFE_MOBILE_ROUTES,
				array(
					'session/refresh'        => 'POST',
					'session/devices'        => 'GET',
					'session/devices/revoke' => 'POST',
				)
			),
			jlife_mobile_routes( false, true )
		);
		$this->assertContains( 'progress_history', jlife_mobile_unavailable_list( false, true ) );
	}

	/**
	 * Refresh off: sign-in never issues a refresh pair, whatever the client asks.
	 */
	public function test_refresh_off_means_a_0_2_sign_in() {
		$this->assertFalse( jlife_mobile_wants_refresh( false, array( 'want_refresh' => true ) ) );
		$this->assertTrue( jlife_mobile_wants_refresh( true, array( 'want_refresh' => true ) ) );
		foreach ( array( array(), array( 'want_refresh' => 1 ), array( 'want_refresh' => 'true' ) ) as $body ) {
			$this->assertFalse( jlife_mobile_wants_refresh( true, $body ), (string) wp_json_encode( $body ) );
		}
	}

	/**
	 * Every route the server registers comes from the route list.
	 */
	public function test_registered_routes_come_from_the_list() {
		$registered = array();
		foreach ( array_keys( rest_get_server()->get_routes( 'jlife-mobile/v1' ) ) as $route ) {
			if ( '/jlife-mobile/v1' !== $route ) {
				$registered[] = substr( $route, strlen( '/jlife-mobile/v1/' ) );
			}
		}
		sort( $registered );
		$expected = array_keys( jlife_mobile_routes() );
		sort( $expected );
		$this->assertSame( $expected, $registered );
	}
}
