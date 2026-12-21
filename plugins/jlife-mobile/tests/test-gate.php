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

	/** With the switch unset, the REST server must not expose or advertise this route. */
	public function test_group_read_is_absent_by_default() {
		$this->assertFalse( defined( 'JLIFE_MOBILE_GROUP_READ_ENABLED' ) );
		$this->assertArrayNotHasKey( '/jlife-mobile/v1/my-group', $this->reset_server()->get_routes() );
		$meta = $this->api( 'GET', 'meta' )->get_data();
		$this->assertNotContains( 'group_read', $meta['capabilities'] );
		$this->assertArrayNotHasKey( 'group_read', $meta['capability_versions'] );
		$this->assertSame( 404, $this->api( 'GET', 'my-group' )->get_status() );
	}

	/**
	 * Exercise the proposed read-only route through WordPress with real fixture
	 * memberships. The constant is local to this child process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_group_read_is_scoped_to_the_session_member() {
		define( 'JLIFE_MOBILE_GROUP_READ_ENABLED', true );
		$this->reset_server();
		$this->assertSame( 401, $this->api( 'GET', 'my-group' )->get_status() );
		$a   = $this->sign_in( 'a' );
		$c   = $this->sign_in( 'c' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();
		$this->assertSame( 200, $this->write( 'draft', $a, $day, 'Private fixture reflection.' )->get_status() );
		$shares = array();
		foreach ( array(
			'g1' => 'b',
			'g2' => 'c',
		) as $group => $who ) {
			$entry = jlife_challenges_save_draft( $this->u[ $who ], $this->campaign, 'd001', 'Shared fixture ' . $group );
			$this->assertIsInt( $entry );
			$shares[ $group ] = jlife_challenges_share( $this->u[ $who ], $entry, $this->g[ $group ] );
			$this->assertIsInt( $shares[ $group ] );
		}
		update_option( JLIFE_CHALLENGES_REPLIES_OPTION, '1' );
		$this->assertIsInt( jlife_challenges_post_reply( $this->u['a'], $shares['g1'], 1, 'Fixture reply', str_repeat( 'a', 32 ) ) );
		foreach ( array( array( $a, 'g1', 'g2' ), array( $c, 'g2', 'g1' ) ) as $member ) {
			list( $token, $own, $other ) = $member;

			// The release worker scans for scheduled rows even with an empty
			// fixture. A mobile GET must neither invoke it nor mutate shares.
			$queries = array();
			$record  = static function ( $sql ) use ( &$queries ) {
				$queries[] = $sql;
				return $sql;
			};
			add_filter( 'query', $record );
			try {
				$response = $this->api( 'GET', 'my-group', array(), $token );
			} finally {
				remove_filter( 'query', $record );
			}
			$this->assertStringContainsString( jlife_challenges_table( 'group_shares' ), implode( "\n", $queries ) );
			$this->assertStringNotContainsString( jlife_challenges_table( 'share_replies' ), implode( "\n", $queries ) );
			foreach ( $queries as $sql ) {
				$this->assertMatchesRegularExpression( '/^\s*SELECT\b/i', $sql );
				$this->assertStringNotContainsString( "'scheduled'", $sql );
			}
			$this->assertSame( 200, $response->get_status() );
			$data = $response->get_data();
			$this->assertSame( 'ok', $data['state'] );
			$this->assertSame( array( $this->g[ $own ] ), array_column( $data['groups'], 'id' ) );
			$this->assertCount( 1, $data['posts'] );
			$post = $data['posts'][0];
			$this->assertEqualsCanonicalizing( array( 'id', 'day_key', 'author', 'body', 'mine', 'edited' ), array_keys( $post ) );
			$this->assertSame( $shares[ $own ], $post['id'] );
			$this->assertSame( 'Shared fixture ' . $own, $post['body'] );
			$this->assertSame( 'g2' === $own, $post['mine'] );
			$this->assertSame( 'd001', $post['day_key'] );
			$this->assertSame( jlife_challenges_feed_name( $this->u[ 'g1' === $own ? 'b' : 'c' ] ), $post['author'] );
			// A rejected request must not read the other group's shares at all.
			$queries = array();
			add_filter( 'query', $record );
			try {
				$denied = $this->api( 'GET', 'my-group', array( 'group_id' => $this->g[ $other ] ), $token )->get_data();
			} finally {
				remove_filter( 'query', $record );
			}
			$this->assertSame( array( 'state' => 'denied' ), $denied );
			$this->assertStringNotContainsString( jlife_challenges_table( 'group_shares' ), implode( "\n", $queries ) );
			foreach ( $queries as $sql ) {
				$this->assertMatchesRegularExpression( '/^\s*SELECT\b/i', $sql );
			}
		}
	}

	/**
	 * Regression (#441 review): a member who still holds an active membership
	 * in a group from a previous campaign must get "denied" without that
	 * group's feed being read.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_group_read_never_reads_a_previous_campaign_group() {
		define( 'JLIFE_MOBILE_GROUP_READ_ENABLED', true );
		$this->reset_server();
		global $wpdb;
		$old_campaign = $this->campaign + 1000;
		$enrollment   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . jlife_challenges_table( 'enrollments' ) . ' WHERE user_id = %d AND campaign_id = %d', $this->u['a'], $this->campaign ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- test fixture.
		$this->assertGreaterThan( 0, $enrollment );
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
		$wpdb->insert(
			jlife_challenges_table( 'groups' ),
			array(
				'campaign_id' => $old_campaign,
				'name'        => 'Old Group',
				'status'      => 'active',
				'created'     => $now,
			)
		);
		$old_group = (int) $wpdb->insert_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
		$wpdb->insert(
			jlife_challenges_table( 'group_members' ),
			array(
				'campaign_id'   => $old_campaign,
				'enrollment_id' => $enrollment,
				'user_id'       => $this->u['a'],
				'group_id'      => $old_group,
				'status'        => 'active',
				'joined_at'     => $now,
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
		$wpdb->insert(
			jlife_challenges_table( 'group_shares' ),
			array(
				'entry_id'    => 999999,
				'user_id'     => $this->u['b'],
				'group_id'    => $old_group,
				'campaign_id' => $old_campaign,
				'day_key'     => 'd001',
				'body'        => 'Old campaign share',
				'status'      => 'shared',
				'created'     => $now,
				'updated'     => $now,
			)
		);

		// The fixture is meaningful: the feed itself would let this member read it.
		$feed = jlife_challenges_group_feed( $this->u['a'], $old_group, 50, false );
		$this->assertIsArray( $feed );
		$this->assertCount( 1, $feed );

		$token   = $this->sign_in( 'a' );
		$queries = array();
		$record  = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $record );
		try {
			$denied = $this->api( 'GET', 'my-group', array( 'group_id' => $old_group ), $token )->get_data();
		} finally {
			remove_filter( 'query', $record );
		}
		$this->assertSame( 'denied', $denied['state'] );
		$this->assertStringNotContainsString( 'Old campaign share', wp_json_encode( $denied ) );
		$this->assertStringNotContainsString( jlife_challenges_table( 'group_shares' ), implode( "\n", $queries ) );
	}

	/**
	 * A feed author is a first name, never a contact detail: an empty first
	 * name with an email as the display name must not leak the address.
	 */
	public function test_feed_name_never_returns_an_email() {
		$id = self::factory()->user->create(
			array(
				'first_name'   => '',
				'display_name' => 'someone@example.test',
			)
		);
		$this->assertStringNotContainsString( '@', jlife_challenges_feed_name( $id ) );
		$this->assertNotSame( '', jlife_challenges_feed_name( $id ) );
		wp_update_user(
			array(
				'ID'         => $id,
				'first_name' => 'Anh',
			)
		);
		$this->assertSame( 'Anh', jlife_challenges_feed_name( $id ) );
	}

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
		$this->assertFalse( jlife_huddles_app_session_can( 'group_read' ) );
		$this->assertSame( 404, $this->api( 'GET', 'my-group' )->get_status() );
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
