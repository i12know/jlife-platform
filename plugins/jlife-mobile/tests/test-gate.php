<?php
/**
 * The site/environment gate, transport, caching and capability discovery.
 *
 * @package jlife-mobile
 */

/**
 * Gate tests.
 */
class Test_Mobile_Gate extends Jlife_Mobile_TestCase {

	/**
	 * Every input must hold; anything else keeps the API inert.
	 */
	public function test_gate_decision_matrix() {
		$this->assertTrue( jlife_mobile_gate_open( true, 'local', 1, 1 ) );
		$this->assertTrue( jlife_mobile_gate_open( true, 'staging', '3', 3 ) );
		$this->assertTrue( jlife_mobile_gate_open( true, 'development', 2, 2 ) );
		$this->assertTrue( jlife_mobile_gate_open( true, 'production', 1, 1, true ), 'production with the separate approval' );
		$closed = array(
			'undefined flag'               => array( null, 'staging', 1, 1 ),
			'truthy but not true'          => array( 1, 'staging', 1, 1 ),
			'string true'                  => array( 'true', 'staging', 1, 1 ),
			'production'                   => array( true, 'production', 1, 1 ),
			'empty environment'            => array( true, '', 1, 1 ),
			'no blog configured'           => array( true, 'staging', null, 1 ),
			'blog zero'                    => array( true, 'staging', 0, 0 ),
			'other blog'                   => array( true, 'staging', 2, 1 ),
			'non-numeric blog setting'     => array( true, 'staging', 'study', 1 ),
			'production, approval unset'   => array( true, 'production', 1, 1, null ),
			'production, approval truthy'  => array( true, 'production', 1, 1, 1 ),
			'production, approval string'  => array( true, 'production', 1, 1, 'true' ),
			'production, approval false'   => array( true, 'production', 1, 1, false ),
			'approved, but flag unset'     => array( null, 'production', 1, 1, true ),
			'approved, but other blog'     => array( true, 'production', 2, 1, true ),
			'approval does not open other' => array( true, 'maintenance', 1, 1, true ),
		);
		foreach ( $closed as $label => $args ) {
			$this->assertFalse( jlife_mobile_gate_open( ...$args ), $label );
		}
	}

	/**
	 * Open in the test site: the routes exist; meta advertises versioned capabilities and nothing group-related.
	 */
	public function test_meta_capabilities() {
		$this->assertTrue( jlife_mobile_enabled() );
		$r = $this->api( 'GET', 'meta' );
		$this->assertSame( 200, $r->get_status() );
		$d = $r->get_data();
		$this->assertSame( 'jlife-mobile', $d['api'] );
		$this->assertSame( '0.2-proposed', $d['contract'], 'the contract the pinned client (RPers ddc44d3) checks' );
		// 0.2's seven, in order, then the optional 0.3 ones this test site switches on (exactly 0.2 when both are off: test-optional-off.php).
		$this->assertSame( array( 'session', 'today', 'draft', 'submit', 'selected_day', 'request_id', 'receipt', 'history', 'session_refresh' ), $d['capabilities'] );
		$this->assertSame( 1, $d['capability_versions']['selected_day'] );
		foreach ( array( 'groups', 'group_feed', 'share' ) as $off ) {
			$this->assertContains( $off, $d['unavailable'] );
			$this->assertNotContains( $off, $d['capabilities'] );
		}
		$this->assertSame( 'America/Los_Angeles', $d['campaign_timezone'] );
		$this->assertSame( 3600, $d['session_ttl_seconds'] );
	}

	/**
	 * No route reads or writes group data.
	 */
	public function test_no_group_routes() {
		foreach ( array_keys( rest_get_server()->get_routes( 'jlife-mobile/v1' ) ) as $route ) {
			$this->assertDoesNotMatchRegularExpression( '/group|share|feed|post/i', $route );
		}
		$this->assertCount( 11 + 4 + 1, rest_get_server()->get_routes( 'jlife-mobile/v1' ), "0.2's eleven routes, the four optional 0.3 ones this test site switches on, and the namespace index" );
	}

	/**
	 * Plain HTTP is refused, on public and signed-in routes alike.
	 */
	public function test_http_refused() {
		unset( $_SERVER['HTTPS'] );
		foreach ( array( array( 'GET', 'meta' ), array( 'POST', 'request-code' ), array( 'GET', 'today' ) ) as $call ) {
			$r = $this->api( $call[0], $call[1], array( 'email' => 'mobile-a@example.test' ), str_repeat( 'a', 64 ) );
			$this->assertSame( 403, $r->get_status(), $call[1] );
			$this->assertSame( 'https_required', $r->get_data()['code'] );
		}
		$this->assertCount( 0, $this->sent(), 'no code is sent over plain HTTP' );
	}

	/**
	 * Every response, errors included, is private and not stored.
	 */
	public function test_no_store_on_success_and_error() {
		$ok = $this->api_served( 'GET', 'meta' );
		$this->assertSame( 'private, no-store', $ok->get_headers()['Cache-Control'] ?? '' );
		$err = $this->api_served( 'GET', 'today' );
		$this->assertSame( 401, $err->get_status() );
		$this->assertSame( 'private, no-store', $err->get_headers()['Cache-Control'] ?? '' );
		$bad = $this->api_served( 'POST', 'verify-code', array( 'email' => 'x' ) );
		$this->assertSame( 'private, no-store', $bad->get_headers()['Cache-Control'] ?? '' );
	}

	/**
	 * Where the API is open, the website's form and autosave use the entry guard.
	 */
	public function test_entry_guard_follows_the_gate() {
		$this->assertTrue( jlife_mobile_enabled() );
		$this->assertTrue( jlife_challenges_entry_guard_on( $this->campaign ) );
	}

	/**
	 * Multisite: another site of the network never gets the routes, and a token is bound to its site.
	 */
	public function test_other_site_is_inert() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (run with WP_MULTISITE=1).' );
		}
		$token = $this->sign_in( 'a' );
		$blog  = self::factory()->blog->create();
		switch_to_blog( $blog );
		$this->reset_server();
		$this->assertFalse( jlife_mobile_enabled() );
		$this->assertFalse( jlife_challenges_entry_guard_on( $this->campaign ), 'the website there keeps its own behaviour: no lock, no version check' );
		$this->assertSame( array(), rest_get_server()->get_routes( 'jlife-mobile/v1' ) );
		$this->assertSame( 404, $this->api( 'GET', 'today', array(), $token )->get_status() );
		$this->assertSame( 0, jlife_mobile_identity( self::bearer_request( $token ) ), 'the token is bound to the site that issued it' );
		restore_current_blog();
		$this->reset_server();
		$this->assertSame( 200, $this->api( 'GET', 'today', array(), $token )->get_status() );
	}

	/**
	 * A request carrying a bearer token.
	 *
	 * @param string $token Token.
	 * @return WP_REST_Request
	 */
	private static function bearer_request( $token ) {
		$request = new WP_REST_Request( 'GET', '/jlife-mobile/v1/today' );
		$request->set_header( 'Authorization', 'Bearer ' . $token );
		return $request;
	}
}
