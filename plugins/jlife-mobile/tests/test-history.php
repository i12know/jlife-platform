<?php
/**
 * My Marathon history (contract 0.3-draft.1 §1): the website's own grid, own
 * data only, no text, no group changes. The off state: test-optional-off.php.
 *
 * @package jlife-mobile
 */

/**
 * History tests.
 */
class Test_Mobile_History extends Jlife_Mobile_TestCase {

	/**
	 * Switched on (the test site defines JLIFE_MOBILE_HISTORY_ENABLED): advertised, version 1, no longer unavailable.
	 */
	public function test_advertised_when_on() {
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
		$r = $this->api( 'GET', 'history', array(), str_repeat( 'f', 64 ) );
		$this->assertSame( 401, $r->get_status() );
		$this->assertSame( 'signed_out', $r->get_data()['code'] );
	}

	/**
	 * The payload is the website's grid, cell for cell, through earned, draft, open, not_done, today and future.
	 */
	public function test_parity_with_the_website_grid() {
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
	 * Setup and enrollment answer as `today` does, and a history request changes no group or enrollment row.
	 */
	public function test_setup_enrollment_and_no_group_changes() {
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

	/**
	 * Building the history runs no query against any group table, even for a starter of an active group.
	 */
	public function test_no_group_queries() {
		$token = $this->sign_in( 'a' );
		$d1    = $this->api( 'GET', 'today', array(), $token )->get_data();
		$this->assertSame( 200, $this->write( 'submit', $token, $d1, $this->soap() )->get_status() );
		global $wpdb;
		$wpdb->update( jlife_challenges_table( 'group_members' ), array( 'role' => 'starter' ), array( 'user_id' => $this->u['a'] ) ); // phpcs:ignore WordPress.DB
		$seen   = array();
		$record = static function ( $sql ) use ( &$seen ) {
			$seen[] = $sql;
			return $sql;
		};
		add_filter( 'query', $record );
		$h = jlife_mobile_history( $this->u['a'] );
		remove_filter( 'query', $record );
		$this->assertSame( 'earned', $h['cells'][0]['state'] );
		$this->assertNotEmpty( $seen, 'the recorder saw the history queries' );
		foreach ( $seen as $sql ) {
			// Every jlife-challenges table except the participant's own enrollment, entries, ledger and the campaign itself.
			foreach ( array( 'groups', 'group_members', 'group_shares', 'share_encouragements', 'share_replies', 'content_reports', 'photos', 'reminder_prefs', 'reminder_sends', 'audit_log', 'bible_questions', 'soap_revisions' ) as $table ) {
				$this->assertDoesNotMatchRegularExpression( '/\\b' . preg_quote( jlife_challenges_table( $table ), '/' ) . '\\b/', $sql, $table );
			}
		}
		$this->assertSame( array( false ), array_values( array_unique( array_column( $h['cells'], 'ahead' ) ) ), 'no read-ahead eligibility here' );
	}

	/**
	 * A saved draft for a day that has not opened shows as `future`: telling a read-ahead draft apart needs group data.
	 */
	public function test_unopened_day_with_a_draft_is_future() {
		$this->sign_in( 'a' );
		$campaign = jlife_challenges_participant_campaign( $this->u['a'] )['campaign'];
		$day      = (int) jlife_challenges_current_day( $campaign ) + 2;
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			jlife_challenges_table( 'soap_entries' ),
			array(
				'campaign_id' => (int) $campaign['id'],
				'user_id'     => $this->u['a'],
				'day_key'     => jlife_challenges_day_key( $day ),
				'status'      => 'draft',
			)
		);
		$this->assertNotNull( jlife_challenges_find_entry( $this->u['a'], (int) $campaign['id'], jlife_challenges_day_key( $day ) ) );
		$h = jlife_mobile_history( $this->u['a'] );
		$this->assertSame( 'future', $h['cells'][ $day - 1 ]['state'] );
	}
}
