<?php
/**
 * Combined discovery on the #441 fixture (history and refresh already on).
 *
 * @package jlife-mobile
 */

/** The four capabilities must coexist without changing auth or opening group writes. */
class Test_Mobile_Combined_Discovery extends Jlife_Mobile_TestCase {
	/**
	 * Exercise the registered routes, not just their declared names.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_four_read_and_session_features_together() {
		define( 'JLIFE_MOBILE_PUBLIC_READING_ENABLED', true );
		define( 'JLIFE_MOBILE_GROUP_READ_ENABLED', true );
		$server = $this->reset_server();
		$meta   = $this->api( 'GET', 'meta' )->get_data();
		foreach ( array( 'public_reading', 'group_read', 'history', 'session_refresh' ) as $cap ) {
			$this->assertContains( $cap, $meta['capabilities'] );
			$this->assertSame( 1, $meta['capability_versions'][ $cap ] );
		}
		$this->assertContains( 'share', $meta['unavailable'] );
		$this->assertNotContains( 'group_feed', $meta['unavailable'] );
		$routes = $server->get_routes();
		foreach ( array( 'public-reading', 'my-group', 'history', 'session/refresh', 'session/devices', 'session/devices/revoke' ) as $route ) {
			$this->assertArrayHasKey( '/jlife-mobile/v1/' . $route, $routes );
		}
		foreach ( array( 'my-group', 'history', 'session/devices' ) as $route ) {
			$this->assertSame( 401, $this->api( 'GET', $route )->get_status(), $route );
		}
		$this->assertSame( 400, $this->api( 'GET', 'public-reading' )->get_status(), 'anonymous request reached input validation' );
		$this->assertSame( 404, $this->api( 'POST', 'my-group' )->get_status() );
	}
}
