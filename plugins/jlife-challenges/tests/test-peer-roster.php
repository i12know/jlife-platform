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
		$this->assertSame( array( 'Roster Ada' ), array_column( $view['roster'], 'name' ) );
		$this->assertSame( array( false ), array_column( $view['roster'], 'starter' ) );
		$html = jlife_challenges_group_body( $view );
		$this->assertStringContainsString( '<details class="jl-group-roster">', $html );
		$this->assertStringContainsString( '1 additional member not displayed', $html );
		$this->assertStringNotContainsString( 'Roster Beau', $html );
		$this->assertFalse( jlife_challenges_record_roster_agreement( $b, 'older-wording' ) );
		$this->assertTrue( jlife_challenges_record_roster_agreement( $b, JLIFE_CHALLENGES_ROSTER_VERSION ) );
		$this->assertSame( array( 'Roster Ada', 'Roster Beau' ), array_column( jlife_challenges_group_view( $a, $group )['roster'], 'name' ) );

		foreach ( array( 0, $this->u['c'], $this->u['organizer'] ) as $viewer ) {
			$this->assertArrayNotHasKey( 'roster', jlife_challenges_group_view( $viewer, $group ) );
		}
		$this->assertTrue( jlife_challenges_leave_group( $b, $group ) );
		$this->assertArrayNotHasKey( 'roster', jlife_challenges_group_view( $b, $group ) );
		$this->assertSame( array( 'Roster Ada' ), array_column( jlife_challenges_group_view( $a, $group )['roster'], 'name' ) );
	}

	/**
	 * Youth agreement needs any required campaign guardian permission for the roster itself.
	 */
	public function test_youth_guardian_permission_is_separate_and_checked_each_time() {
		$teen  = self::factory()->user->create( array( 'first_name' => 'Roster Teen' ) );
		$group = $this->g['g1'];
		$actor = $this->u['organizer'];
		$this->assertIsInt( jlife_challenges_enroll( $actor, $teen, $group, 'minor' ) );
		$this->assertTrue( jlife_challenges_record_roster_agreement( $teen, JLIFE_CHALLENGES_ROSTER_VERSION ) );
		$names = fn() => array_column( jlife_challenges_group_view( $this->u['a'], $group )['roster'], 'name' );
		$this->assertContains( 'Roster Teen', $names(), 'D19 default relies on existing church consent' );
		update_option( 'jlife_challenges_require_guardian_consent', '1' );
		$this->assertNotContains( 'Roster Teen', $names() );
		$this->assertTrue( jlife_challenges_record_guardian_consent( $actor, $this->campaign, $teen ) );
		$this->assertNotContains( 'Roster Teen', $names(), 'reflection-sharing permission does not cover the roster' );
		update_user_option( $teen, 'jlife_roster_guardian_' . $this->campaign, JLIFE_CHALLENGES_ROSTER_VERSION );
		$this->assertContains( 'Roster Teen', $names() );
		delete_user_option( $teen, 'jlife_roster_guardian_' . $this->campaign );
		$this->assertNotContains( 'Roster Teen', $names() );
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
		$view = jlife_challenges_group_view( $member, $id );
		$this->assertSame( jlife_challenges_group_view( $starter, $id )['roster'], $view['roster'] );
		$this->assertSame( array( 'Roster Starter' ), array_column( $view['roster'], 'name' ) );
		$this->assertSame( array( true ), array_column( $view['roster'], 'starter' ) );
		$html = jlife_challenges_group_body( $view );
		$this->assertStringContainsString( 'Roster Starter <span>(Group starter)</span>', $html );
		$this->assertStringNotContainsString( 'hidden@example.test', $html );
	}

	/**
	 * A nonce is not enough to record agreement via a forged group ID.
	 */
	public function test_existing_member_can_agree_only_through_their_own_group() {
		$user = $this->u['a'];
		wp_set_current_user( $user );
		$post = array(
			'jl_group_action' => 'roster_agree',
			'jl_group_id'     => (string) $this->g['g2'],
			'jl_roster_agree' => JLIFE_CHALLENGES_ROSTER_VERSION,
			'_jlife_group'    => wp_create_nonce( 'jlife_group_manage' ),
		);
		try {
			$_POST    = $post;
			$_REQUEST = $post;
			$this->assertNotSame( '', jlife_challenges_handle_manage_post( $user )['error'] );
			$this->assertFalse( jlife_challenges_has_roster_agreement( $user ) );
			$_POST['jl_group_id'] = (string) $this->g['g1'];
			$this->assertNotSame( '', jlife_challenges_handle_manage_post( $user )['redirect'] );
			$this->assertTrue( jlife_challenges_has_roster_agreement( $user ) );
		} finally {
			$_POST    = array();
			$_REQUEST = array();
			wp_set_current_user( 0 );
		}
	}
}
