<?php
/**
 * My Marathon history (contract 0.3-draft.1 §1): off unless switched on, the
 * website's own grid when on, own data only, no text and no group reads.
 *
 * @package jlife-mobile
 */

/**
 * History tests.
 */
class Test_Mobile_History extends Jlife_Mobile_TestCase {

	/**
	 * Switch the capability on for this test (a site does it with JLIFE_MOBILE_HISTORY_ENABLED).
	 */
	private function history_on() {
		add_filter(
			'jlife_mobile_capability_enabled',
			static function ( $on, $capability ) {
				return 'history' === $capability ? true : $on;
			},
			10,
			2
		);
		$this->reset_server();
	}

	/**
	 * Off by default: no route, not advertised, still listed as unavailable.
	 */
	public function test_off_by_default() {
		$token = $this->sign_in( 'a' );
		$this->assertSame( 404, $this->api( 'GET', 'history', array(), $token )->get_status() );
		$meta = $this->api( 'GET', 'meta' )->get_data();
		$this->assertNotContains( 'history', $meta['capabilities'] );
		$this->assertArrayNotHasKey( 'history', $meta['capability_versions'] );
		$this->assertContains( 'progress_history', $meta['unavailable'] );
	}

	/**
	 * A constant that is truthy but not exactly true does not switch it on.
	 */
	public function test_only_exact_true_switches_it_on() {
		$this->assertFalse( jlife_mobile_history_enabled(), 'the test site does not define the constant' );
		add_filter( 'jlife_mobile_capability_enabled', static fn( $on, $capability ) => 'history' === $capability ? 1 : $on, 10, 2 );
		$this->assertFalse( jlife_mobile_history_enabled(), 'a filter returning 1 is not true' );
	}

	/**
	 * On: advertised, version 1, and no longer listed as unavailable.
	 */
	public function test_advertised_when_on() {
		$this->history_on();
		$meta = $this->api( 'GET', 'meta' )->get_data();
		$this->assertContains( 'history', $meta['capabilities'] );
		$this->assertSame( 1, $meta['capability_versions']['history'] );
		$this->assertNotContains( 'progress_history', $meta['unavailable'] );
		$this->assertSame( '0.2-proposed', $meta['contract'], 'additive: the pinned client still pairs' );
	}

	/**
	 * Signed out: 401, as for every session route.
	 */
	public function test_needs_a_session() {
		$this->history_on();
		$r = $this->api( 'GET', 'history', array(), str_repeat( 'f', 64 ) );
		$this->assertSame( 401, $r->get_status() );
		$this->assertSame( 'signed_out', $r->get_data()['code'] );
	}

	/**
	 * The payload is the website's grid, cell for cell, through earned, draft, open, not_done, today and future.
	 */
	public function test_parity_with_the_website_grid() {
		$this->history_on();
		$token = $this->sign_in( 'a' );
		// Day 1: submit (earned). Day 38: a draft (the fixture plan has readings for days 1, 38 and 53).
		$d1 = $this->api( 'GET', 'today', array(), $token )->get_data();
		$this->assertSame( 200, $this->write( 'submit', $token, $d1, $this->soap( 'marker-d1' ) )->get_status() );
		$this->set_now( '2027-01-26 18:00:00' );
		$d38 = $this->api( 'GET', 'today', array(), $token )->get_data();
		$this->assertSame( 'd038', $d38['day_key'] );
		$w = $this->write( 'draft', $token, $d38, 'marker-d38 draft text' );
		$this->assertSame( 200, $w->get_status(), (string) wp_json_encode( $w->get_data() ) );
		$this->set_now( '2027-01-28 18:00:00' ); // Day 40: day 37 is past its grace, day 39 still open.

		$r = $this->api( 'GET', 'history', array(), $token );
		$this->assertSame( 200, $r->get_status() );
		$h    = $r->get_data();
		$grid = jlife_challenges_marathon_view( $this->u['a'] );

		$this->assertSame( 'active', $h['state'] );
		$this->assertSame( $this->campaign, $h['campaign_id'] );
		$this->assertSame( (int) $grid['points'], $h['points'] );
		$this->assertSame( 104, $h['day_count'] );
		$this->assertSame( 40, $h['today'] );
		$this->assertCount( 104, $h['cells'] );
		foreach ( $grid['cells'] as $i => $cell ) {
			$this->assertSame(
				array(
					'index'   => (int) $cell['index'],
					'day_key' => $cell['day_key'],
					'date'    => $cell['date'],
					'state'   => $cell['state'],
					'ahead'   => (bool) $cell['ahead'],
					'photo'   => (bool) $cell['photo'],
				),
				$h['cells'][ $i ],
				$cell['day_key']
			);
		}
		$this->assertSame( 'earned', $h['cells'][0]['state'] );
		$states = array_column( array_slice( $h['cells'], 36, 5 ), 'state' );
		$this->assertSame( array( 'not_done', 'draft', 'open', 'today', 'future' ), $states, 'days 37 to 41' );
		$this->assertSame( '2026-12-20', $h['cells'][0]['date'] );

		// No reflection text anywhere in the answer.
		$json = (string) wp_json_encode( $h );
		$this->assertStringNotContainsString( 'marker-d1', $json );
		$this->assertStringNotContainsString( 'marker-d38', $json );
	}

	/**
	 * A point removed by review shows as `late`, exactly as the website shows it.
	 */
	public function test_removed_by_review_shows_as_late() {
		$this->history_on();
		$token = $this->sign_in( 'a' );
		$d1    = $this->api( 'GET', 'today', array(), $token )->get_data();
		$this->assertSame( 200, $this->write( 'submit', $token, $d1, $this->soap() )->get_status() );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- simulates a moderator's ledger change.
		$wpdb->update(
			jlife_challenges_table( 'score_ledger' ),
			array(
				'status' => 'removed_by_review',
				'points' => 0,
			),
			array(
				'user_id' => $this->u['a'],
				'day_key' => 'd001',
			)
		); // phpcs:ignore WordPress.DB
		$h = $this->api( 'GET', 'history', array(), $token )->get_data();
		$this->assertSame( 'late', $h['cells'][0]['state'] );
		$this->assertSame( 0, $h['points'] );
	}

	/**
	 * Only the caller's own grid: another participant's submission never shows, and nothing in the request can name someone else.
	 */
	public function test_own_grid_only() {
		$this->history_on();
		$b  = $this->sign_in( 'b' );
		$d1 = $this->api( 'GET', 'today', array(), $b )->get_data();
		$this->assertSame( 200, $this->write( 'submit', $b, $d1, $this->soap() )->get_status() );
		$a = $this->sign_in( 'a' );
		$h = $this->api(
			'GET',
			'history',
			array(
				'user_id'     => $this->u['b'],
				'campaign_id' => $this->campaign,
			),
			$a
		)->get_data();
		$this->assertSame( 'today', $h['cells'][0]['state'], "b's point is not a's" );
		$this->assertSame( 0, $h['points'] );
		$this->assertSame( 'earned', $this->api( 'GET', 'history', array(), $b )->get_data()['cells'][0]['state'] );
	}

	/**
	 * Before Day 1 every day is future; after the campaign the grid keeps its final states.
	 */
	public function test_before_and_after_the_campaign() {
		$this->history_on();
		$token = $this->sign_in( 'a' );
		$this->set_now( '2026-12-10 18:00:00' );
		$h = $this->api( 'GET', 'history', array(), $token )->get_data();
		$this->assertSame( 'before', $h['state'] );
		$this->assertSame( 0, $h['today'] );
		$this->assertSame( array( 'future' ), array_values( array_unique( array_column( $h['cells'], 'state' ) ) ) );

		$this->set_now( '2026-12-20 18:00:00' );
		$d1 = $this->api( 'GET', 'today', array(), $token )->get_data();
		$this->assertSame( 200, $this->write( 'submit', $token, $d1, $this->soap() )->get_status() );
		$this->set_now( '2027-05-01 18:00:00' );
		$h = $this->api( 'GET', 'history', array(), $token )->get_data();
		$this->assertSame( 'closed', $h['state'] );
		$this->assertSame( 0, $h['today'] );
		$this->assertSame( 'earned', $h['cells'][0]['state'] );
		$this->assertSame( 'not_done', $h['cells'][103]['state'] );
	}

	/**
	 * Setup and enrollment answer as `today` does; group state is never touched.
	 */
	public function test_setup_enrollment_and_no_group_reads() {
		$this->history_on();
		$outsider = $this->sign_in( 'outsider' );
		$this->assertSame( array( 'state' => 'not_enrolled' ), $this->api( 'GET', 'history', array(), $outsider )->get_data() );
		$a = $this->sign_in( 'a' );
		delete_user_meta( $this->u['a'], 'jlife_consent_version' );
		$this->assertSame( array( 'state' => 'setup_required' ), $this->api( 'GET', 'history', array(), $a )->get_data() );
		update_user_meta( $this->u['a'], 'jlife_consent_version', JLIFE_AUTH_CONSENT_VERSION );

		global $wpdb;
		$before = array();
		foreach ( array( 'group_members', 'groups', 'enrollments' ) as $t ) {
			$before[ $t ] = $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( $t ) . ' ORDER BY id', ARRAY_A ); // phpcs:ignore WordPress.DB
		}
		$this->assertSame( 200, $this->api( 'GET', 'history', array(), $a )->get_status() );
		foreach ( $before as $t => $rows ) {
			$this->assertSame( $rows, $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( $t ) . ' ORDER BY id', ARRAY_A ), $t ); // phpcs:ignore WordPress.DB
		}
	}
}
