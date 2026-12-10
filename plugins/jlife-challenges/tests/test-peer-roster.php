<?php
/**
 * Access and consent tests for the My Group roster.
 *
 * @package jlife-challenges
 */

/**
 * A roster may disclose only approved names in the viewer's active group.
 */
class Test_Peer_Roster extends Jlife_Challenges_TestCase {

	/**
	 * Group access requires participation consent when the auth plugin is loaded.
	 */
	public function set_up() {
		parent::set_up();
		if ( function_exists( 'jlife_auth_record_consent' ) ) {
			foreach ( array( 'a', 'b', 'c' ) as $name ) {
				jlife_auth_record_consent( $this->u[ $name ] );
			}
		}
	}

	/**
	 * Request the actual roster route with a nonce tied to the synthetic viewer.
	 *
	 * @param int  $viewer   Participant ID.
	 * @param int  $group    Group ID.
	 * @param int  $campaign Optional campaign override.
	 * @param bool $nonce    Send a current nonce.
	 * @return WP_REST_Response
	 */
	private function request_roster( $viewer, $group, $campaign = 0, $nonce = true ) {
		$previous = get_current_user_id();
		wp_set_current_user( $viewer );
		try {
			$request = new WP_REST_Request( 'POST', '/jlife/v1/group/roster' );
			$request->set_body_params(
				array(
					'campaign_id' => $campaign > 0 ? $campaign : $this->campaign,
					'group_id'    => $group,
				)
			);
			if ( $nonce ) {
				$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
			}
			$server   = rest_get_server();
			$response = $server->dispatch( $request );
			return apply_filters( 'rest_post_dispatch', $response, $server, $request );
		} finally {
			wp_set_current_user( $previous );
		}
	}

	/**
	 * Legacy reflection consent does not disclose a name, even in collapsed markup.
	 */
	public function test_only_current_agreement_discloses_names_to_active_peers() {
		$a     = $this->u['a'];
		$b     = $this->u['b'];
		$group = $this->g['g1'];
		update_user_meta( $a, 'first_name', 'Roster Ada' );
		update_user_meta( $b, 'first_name', 'Roster Beau' );
		jlife_challenges_record_consent( $b, $this->campaign, 'draft-2026-11-28' );
		$this->assertTrue( jlife_challenges_record_roster_agreement( $a, JLIFE_CHALLENGES_ROSTER_VERSION ) );

		$view = jlife_challenges_group_view( $b, $group );
		$this->assertSame( 2, $view['member_count'] );
		$html = jlife_challenges_group_body( $view );
		$this->assertStringContainsString( '<details class="jl-group-roster">', $html );
		$this->assertStringNotContainsString( 'Roster Ada', $html, 'even already authorized names are absent from page HTML' );
		$this->assertStringNotContainsString( 'Roster Beau', $html );
		$fresh = $this->request_roster( $b, $group );
		$this->assertSame( 200, $fresh->get_status(), (string) wp_json_encode( $fresh->get_data() ) );
		$this->assertSame( JLIFE_CHALLENGES_GROUP_CACHE_CONTROL, $fresh->get_headers()['Cache-Control'] );
		$this->assertSame( '(2 members)', $fresh->get_data()['count'] );
		$this->assertSame( '<p>2 additional members not displayed</p>', $fresh->get_data()['html'] );
		$this->assertStringNotContainsString( 'Roster Ada', $fresh->get_data()['html'] );
		$this->assertMatchesRegularExpression( '#<div data-roster-names></div><form[^>]*>.*name="jl_roster_agree".*</form></div></details>#', $html );
		$this->assertStringNotContainsString( 'Roster Beau', $fresh->get_data()['html'] );
		$this->assertFalse( jlife_challenges_record_roster_agreement( $b, 'older-wording' ) );
		$this->assertStringNotContainsString( 'Roster Ada', $this->request_roster( $b, $group )->get_data()['html'] );
		$this->assertTrue( jlife_challenges_record_roster_agreement( $b, JLIFE_CHALLENGES_ROSTER_VERSION ) );
		$this->assertStringContainsString( 'Roster Beau', $this->request_roster( $a, $group )->get_data()['html'] );
		$this->assertSame( $this->request_roster( $a, $group )->get_data(), $this->request_roster( $b, $group )->get_data() );
		$opened = jlife_challenges_group_body( jlife_challenges_group_view( $b, $group ), '', '', array( 'roster_open' => true ) );
		$this->assertStringContainsString( '<details class="jl-group-roster" open>', $opened );
		$this->assertStringContainsString( 'value="remove_group"', $opened );
		$this->assertStringContainsString( 'value="remove_site"', $opened );
		$this->assertStringNotContainsString( 'Roster Ada', $opened );

		foreach ( array( 0, $this->u['c'], $this->u['organizer'] ) as $viewer ) {
			$this->assert_roster_denied( $this->request_roster( $viewer, $group ) );
		}
		$this->assertTrue( jlife_challenges_leave_group( $b, $group ) );
		$this->assert_roster_denied( $this->request_roster( $b, $group ) );
		$this->assertSame( '<ul><li>Roster Ada</li></ul>', $this->request_roster( $a, $group )->get_data()['html'] );
	}

	/**
	 * Named sharing and replying establish eligibility without explicit consent.
	 */
	public function test_named_contributions_establish_persistent_group_eligibility() {
		$a     = $this->u['a'];
		$b     = $this->u['b'];
		$group = $this->g['g1'];
		$other = $this->g['g2'];
		$entry = jlife_challenges_submit( $a, $this->campaign, null, $this->soap( 'private at first' ) );
		$this->assertIsArray( $entry );
		$this->assertSame( '', jlife_challenges_roster_eligible( $a, $group, 0 ) );
		$share = jlife_challenges_share( $a, (int) $entry['entry_id'], $group );
		$this->assertIsInt( $share );
		update_option( JLIFE_CHALLENGES_REPLIES_OPTION, '1' );
		$reply = jlife_challenges_post_reply( $b, $share, 1, 'A named reply', jlife_challenges_new_reply_key() );
		$this->assertIsInt( $reply );
		$this->assertStringContainsString( 'Bname', $this->request_roster( $a, $group )->get_data()['html'] );
		$this->assertStringContainsString( 'Aname', $this->request_roster( $b, $group )->get_data()['html'] );
		$this->assertFalse( jlife_challenges_has_roster_agreement( $a ) );
		$this->assertSame( '', jlife_challenges_roster_eligible( $a, $other, 0 ) );

		// Simulate two already-visible contributions when the release command first runs.
		delete_user_meta( $a, jlife_challenges_roster_option_key() );
		delete_user_meta( $b, jlife_challenges_roster_option_key() );
		$this->assertTrue( jlife_challenges_seed_roster_participation( $group ) );
		$this->assertStringContainsString( 'Aname', $this->request_roster( $b, $group )->get_data()['html'] );
		$this->assertTrue( jlife_challenges_delete_reply( $b, $reply ) );
		$this->assertTrue( jlife_challenges_unshare( $a, $share ) );
		$this->assertStringContainsString( 'Aname', $this->request_roster( $b, $group )->get_data()['html'] );
		$this->assertTrue( jlife_challenges_set_roster_choice( $a, $group, 'remove_group', '' ) );
		$this->assertIsInt( jlife_challenges_share( $a, (int) $entry['entry_id'], $group ) );
		$this->assertNotEmpty( jlife_challenges_group_feed( $b, $group ) );
		$this->assertStringNotContainsString( 'Aname', $this->request_roster( $b, $group )->get_data()['html'] );
		$this->assertSame( '<p>2 additional members not displayed</p>', $this->request_roster( $a, $group )->get_data()['html'] );
	}

	/**
	 * Group overrides, clearing by site actions and mapped rollover precedence.
	 */
	public function test_scope_and_rollover_precedence() {
		$user = $this->u['a'];
		$old  = $this->g['g1'];
		$new  = $this->g['g2'];
		$v    = JLIFE_CHALLENGES_ROSTER_VERSION;
		$this->assertTrue( jlife_challenges_record_roster_participation( $user, $old ) );
		$this->assertSame( '', jlife_challenges_roster_eligible( $user, $new, 0 ) );
		$this->assertNotSame( '', jlife_challenges_roster_eligible( $user, $new, $old ) );
		$this->assertTrue( jlife_challenges_set_roster_choice( $user, $old, 'remove_group', '' ) );
		$this->assertSame( '', jlife_challenges_roster_eligible( $user, $new, $old ) );
		$this->assertTrue( jlife_challenges_set_roster_choice( $user, $new, 'agree_group', $v ) );
		$this->assertNotSame( '', jlife_challenges_roster_eligible( $user, $new, $old ) );
		$this->assertTrue( jlife_challenges_set_roster_choice( $user, $new, 'remove_site', '' ) );
		$this->assertSame( '', jlife_challenges_roster_eligible( $user, $new, $old ) );
		$this->assertSame( '', jlife_challenges_roster_eligible( $user, $old, 0 ) );
		$this->assertTrue( jlife_challenges_set_roster_choice( $user, $old, 'agree_group', $v ) );
		$this->assertNotSame( '', jlife_challenges_roster_eligible( $user, $old, 0 ) );
		$this->assertSame( '', jlife_challenges_roster_eligible( $user, $new, 0 ) );
		$this->assertTrue( jlife_challenges_set_roster_choice( $user, $new, 'agree_site', $v ) );
		$this->assertSame( array(), jlife_challenges_roster_preferences( get_user_meta( $user, jlife_challenges_roster_option_key(), true ) )['groups'] );
		$this->assertNotSame( '', jlife_challenges_roster_eligible( $user, $new, 0 ) );
	}

	/**
	 * A different database session holding the first-write lock excludes contributions.
	 */
	public function test_first_write_is_serialized_with_an_explicit_withdrawal() {
		global $wpdb;
		$user  = $this->u['a'];
		$group = $this->g['g1'];
		$key   = jlife_challenges_roster_option_key();
		$lock  = hash( 'sha256', DB_NAME . ':' . $wpdb->usermeta . ':' . $key . ':' . $user );
		$peer  = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertFalse( metadata_exists( 'user', $user, $key ) );
		$this->assertSame( '1', (string) $peer->get_var( $peer->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- second database session for the race fixture.
		try {
			$this->assertFalse( jlife_challenges_record_roster_participation( $user, $group ) );
			$this->assertFalse( metadata_exists( 'user', $user, $key ) );
		} finally {
			$peer->get_var( $peer->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- release the second session's lock.
			$peer->close();
		}
		$this->assertTrue( jlife_challenges_set_roster_choice( $user, $group, 'remove_site', '' ) );
		$this->assertTrue( jlife_challenges_record_roster_participation( $user, $group ) );
		$this->assertSame( '', jlife_challenges_roster_eligible( $user, $group, 0 ) );
		$this->assertCount( 1, get_user_meta( $user, $key, false ) );
	}

	/**
	 * A failed group-list read is distinct from a campaign without groups.
	 */
	public function test_group_listing_reports_a_query_failure() {
		global $wpdb;
		$actor = $this->u['organizer'];
		$this->assertSame( array(), jlife_challenges_list_groups( $actor, $this->campaign + 100000 ) );
		$break = static fn( $sql ) => str_starts_with( $sql, 'SELECT g.id, g.campaign_id, g.name, g.status, g.started_by' ) ? 'SELECT missing_roster_fixture_column' : $sql;
		$prior = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		try {
			$result = jlife_challenges_list_groups( $actor, $this->campaign );
			$this->assertWPError( $result );
			$this->assertSame( 'jlife_group_list_failed', $result->get_error_code() );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $prior );
		}
	}

	/**
	 * Refused fragment requests cannot return name or role markup.
	 *
	 * @param WP_REST_Response $response Response to inspect.
	 */
	private function assert_roster_denied( WP_REST_Response $response ) {
		$this->assertContains( $response->get_status(), array( 401, 403 ) );
		$this->assertArrayNotHasKey( 'html', $response->get_data() );
		$this->assertSame( JLIFE_CHALLENGES_GROUP_CACHE_CONTROL, $response->get_headers()['Cache-Control'] );
	}

	/**
	 * Youth agreement needs any required campaign guardian permission for the roster itself.
	 */
	public function test_youth_guardian_permission_is_separate_and_checked_each_time() {
		$teen  = self::factory()->user->create( array( 'first_name' => 'Roster Teen' ) );
		$group = $this->g['g1'];
		$actor = $this->u['organizer'];
		$this->assertIsInt( jlife_challenges_enroll( $actor, $teen, $group, 'minor' ) );
		if ( function_exists( 'jlife_auth_record_consent' ) ) {
			jlife_auth_record_consent( $teen );
		}
		$this->assertTrue( jlife_challenges_record_roster_agreement( $teen, JLIFE_CHALLENGES_ROSTER_VERSION ) );
		$this->assertTrue( jlife_challenges_record_roster_agreement( $this->u['a'], JLIFE_CHALLENGES_ROSTER_VERSION ) );
		$names = fn() => $this->request_roster( $this->u['a'], $group )->get_data()['html'];
		$peers = fn() => $this->request_roster( $teen, $group )->get_data()['html'];
		$this->assertStringContainsString( 'Roster Teen', $names(), 'D19 default relies on existing church consent' );
		update_option( 'jlife_challenges_require_guardian_consent', '1' );
		$this->assertStringNotContainsString( 'Roster Teen', $names() );
		$this->assertSame( '<p>3 additional members not displayed</p>', $peers() );
		$this->assertTrue( jlife_challenges_record_guardian_consent( $actor, $this->campaign, $teen ) );
		update_user_option( $teen, 'jlife_roster_guardian_' . ( $this->campaign + 1 ), JLIFE_CHALLENGES_ROSTER_VERSION );
		$this->assertStringNotContainsString( 'Roster Teen', $names(), 'reflection-sharing permission and another campaign do not cover this roster' );
		$this->assertSame( '<p>3 additional members not displayed</p>', $peers() );
		update_user_option( $teen, 'jlife_roster_guardian_' . $this->campaign, JLIFE_CHALLENGES_ROSTER_VERSION );
		$this->assertStringContainsString( 'Roster Teen', $names() );
		$this->assertStringContainsString( 'Aname', $peers() );
		delete_user_option( $teen, 'jlife_roster_guardian_' . $this->campaign );
		$this->assertStringNotContainsString( 'Roster Teen', $names() );
		$this->assertSame( '<p>3 additional members not displayed</p>', $peers() );
		$this->assertNotWPError( jlife_challenges_group_feed( $teen, $group ) );
		$this->assertSame( 3, jlife_challenges_group_view( $this->u['a'], $group )['member_count'] );
	}

	/**
	 * The starter and an ordinary peer see the same roster. A contact-like name is withheld.
	 */
	public function test_starter_designation_and_contact_suppression() {
		$starter = $this->u['a'];
		$member  = $this->u['b'];
		$group   = jlife_challenges_start_group( $starter, 'Roster test' );
		$this->assertNotWPError( $group );
		$this->assertNotWPError( jlife_challenges_join_with_code( $member, $group['invite_code'], 'adult' ) );
		update_user_meta( $starter, 'first_name', 'Roster Starter' );
		update_user_meta( $member, 'first_name', 'hidden@example.test' );
		jlife_challenges_record_roster_agreement( $starter, JLIFE_CHALLENGES_ROSTER_VERSION );
		jlife_challenges_record_roster_agreement( $member, JLIFE_CHALLENGES_ROSTER_VERSION );

		$id   = (int) $group['id'];
		$html = $this->request_roster( $starter, $id )->get_data()['html'];
		$this->assertSame( '<p>2 additional members not displayed</p>', $this->request_roster( $member, $id )->get_data()['html'] );
		$this->assertStringContainsString( 'Roster Starter <span>(Group starter)</span>', $html );
		$this->assertStringNotContainsString( 'hidden@example.test', $html );
	}

	/**
	 * Site-local agreement, selected group, and current enrollment determine what reaches the fragment.
	 */
	public function test_switching_groups_and_wrong_scope_never_reuse_names() {
		global $wpdb;
		$a = $this->u['a'];
		$b = $this->u['b'];
		$c = $this->u['c'];
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $a, $this->g['g2'] ) );
		jlife_challenges_record_roster_agreement( $a, JLIFE_CHALLENGES_ROSTER_VERSION );
		jlife_challenges_record_roster_agreement( $c, JLIFE_CHALLENGES_ROSTER_VERSION );
		update_user_meta( $b, 'jlife_roster_agreement', JLIFE_CHALLENGES_ROSTER_VERSION );
		update_user_meta( $b, $wpdb->base_prefix . '999_jlife_roster_agreement', JLIFE_CHALLENGES_ROSTER_VERSION );
		$this->assertStringNotContainsString( 'Bname', $this->request_roster( $a, $this->g['g1'] )->get_data()['html'] );
		update_user_option( $b, 'jlife_roster_agreement', 'obsolete' );
		$this->assertStringNotContainsString( 'Bname', $this->request_roster( $a, $this->g['g1'] )->get_data()['html'] );
		jlife_challenges_record_roster_agreement( $b, JLIFE_CHALLENGES_ROSTER_VERSION );

		$one = $this->request_roster( $a, $this->g['g1'] )->get_data()['html'];
		$two = $this->request_roster( $a, $this->g['g2'] )->get_data()['html'];
		$this->assertStringContainsString( 'Bname', $one );
		$this->assertStringNotContainsString( 'Cname', $one );
		$this->assertStringContainsString( 'Cname', $two );
		$this->assertStringNotContainsString( 'Bname', $two );
		$this->assert_roster_denied( $this->request_roster( $a, $this->g['g1'], $this->campaign + 1 ) );
		$this->assert_roster_denied( $this->request_roster( $a, $this->g['g1'], 0, false ) );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- inactive enrollment fixture.
			jlife_challenges_table( 'enrollments' ),
			array( 'status' => 'removed' ),
			array(
				'user_id'     => $b,
				'campaign_id' => $this->campaign,
			)
		);
		$this->assertStringNotContainsString( 'Bname', $this->request_roster( $a, $this->g['g1'] )->get_data()['html'] );
		$this->assert_roster_denied( $this->request_roster( $b, $this->g['g1'] ) );
		$this->assertNotWPError( jlife_challenges_disable_group( $this->u['organizer'], $this->g['g2'] ) );
		$this->assert_roster_denied( $this->request_roster( $a, $this->g['g2'] ) );
		$denied_page = jlife_challenges_group_body( jlife_challenges_group_view( $a, $this->g['g2'] ) );
		$this->assertStringNotContainsString( 'Cname', $denied_page );
		$this->assertStringNotContainsString( 'Group starter', $denied_page );
		$this->assertStringNotContainsString( 'data-roster-url', $denied_page );
	}

	/**
	 * The actual WordPress My Group request reaches the no-store header hook.
	 */
	public function test_my_group_route_sends_private_no_store() {
		$observed = array();
		$capture  = static function ( $headers ) use ( &$observed ) {
			$observed = $headers;
			return $headers;
		};
		add_filter( 'wp_headers', $capture, PHP_INT_MAX );
		try {
			$this->go_to( home_url( '/?jlife_screen=group' ) );
			$this->assertSame( 'group', get_query_var( 'jlife_screen' ) );
			$this->assertSame( JLIFE_CHALLENGES_GROUP_CACHE_CONTROL, $observed['Cache-Control'] );
		} finally {
			remove_filter( 'wp_headers', $capture, PHP_INT_MAX );
		}
	}

	/**
	 * Exercise a real alternate blog on the WordPress multisite runner.
	 */
	public function test_multisite_roster_agreement_does_not_follow_the_user_to_another_blog() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Covered by the multisite roster CI step.' );
		}
		$this->assertTrue( jlife_challenges_record_roster_agreement( $this->u['a'], JLIFE_CHALLENGES_ROSTER_VERSION ) );
		$subject = $this->u['b'];
		$blog    = self::factory()->blog->create();
		switch_to_blog( $blog );
		try {
			$this->assertTrue( jlife_challenges_record_roster_agreement( $subject, JLIFE_CHALLENGES_ROSTER_VERSION ) );
		} finally {
			restore_current_blog();
		}
		update_user_meta( $subject, 'jlife_roster_agreement', JLIFE_CHALLENGES_ROSTER_VERSION );
		$html = $this->request_roster( $this->u['a'], $this->g['g1'] )->get_data()['html'];
		$this->assertStringNotContainsString( 'Bname', $html );
		$this->assertStringContainsString( '1 additional member not displayed', $html );
		$this->assertSame( '<p>2 additional members not displayed</p>', $this->request_roster( $subject, $this->g['g1'] )->get_data()['html'] );
	}

	/**
	 * A nonce is not enough to record agreement via a forged group ID.
	 */
	public function test_existing_member_can_agree_only_through_their_own_group() {
		$user = $this->u['a'];
		wp_set_current_user( $user );
		$post = array(
			'jl_group_action'  => 'roster_agree',
			'jl_roster_choice' => 'agree_group',
			'jl_group_id'      => (string) $this->g['g2'],
			'jl_roster_agree'  => JLIFE_CHALLENGES_ROSTER_VERSION,
			'_jlife_group'     => wp_create_nonce( 'jlife_group_manage' ),
		);
		try {
			$_POST    = $post;
			$_REQUEST = $post;
			$this->assertNotSame( '', jlife_challenges_handle_manage_post( $user )['error'] );
			$this->assertFalse( jlife_challenges_has_roster_agreement( $user ) );
			$_POST['jl_group_id'] = (string) $this->g['g1'];
			unset( $_POST['jl_roster_agree'] );
			$this->assertNotSame( '', jlife_challenges_handle_manage_post( $user )['error'] );
			$this->assertFalse( jlife_challenges_has_roster_agreement( $user ) );
			$this->assertSame( $user, jlife_challenges_require_participant() );
			$draft = jlife_challenges_save_draft( $user, $this->campaign, 'd001', 'Private journal despite no roster agreement' );
			$this->assertIsInt( $draft );
			$this->assertNotWPError( jlife_challenges_get_entry( $user, $draft ) );
			$_POST['jl_roster_agree'] = JLIFE_CHALLENGES_ROSTER_VERSION;
			$this->assertSame( home_url( '/group/?g=' . $this->g['g1'] . '&roster=1&roster_saved=1' ), jlife_challenges_handle_manage_post( $user )['redirect'] );
			$this->assertNotSame( '', jlife_challenges_roster_eligible( $user, $this->g['g1'], 0 ) );
			$this->assertFalse( jlife_challenges_has_roster_agreement( $user ) );
		} finally {
			$_POST    = array();
			$_REQUEST = array();
			wp_set_current_user( 0 );
		}
	}
}
