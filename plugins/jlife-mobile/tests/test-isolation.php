<?php
/**
 * S5 for the participant API: no group content is read and no group state
 * changes (scheduled shares, roster participation) on any API call; receipt
 * verification is gated like an entry read; receipt freshness covers the
 * official score.
 *
 * @package jlife-mobile
 */

/**
 * Isolation tests.
 */
class Test_Mobile_Isolation extends Jlife_Mobile_TestCase {

	/**
	 * Every row of the group tables that a share release could change.
	 *
	 * @return array
	 */
	private function group_state() {
		global $wpdb;
		$out = array();
		foreach ( array( 'group_shares', 'group_members', 'audit_log' ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- test snapshot of a custom table.
			$out[ $table ] = $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( $table ) . ' ORDER BY id', ARRAY_A );
		}
		return $out;
	}

	/**
	 * A share by b to the group a reads, waiting in `scheduled`. Any call to the release routine changes it
	 * (b is not a starter, so it would be withdrawn).
	 *
	 * @return int Share ID.
	 */
	private function scheduled_share() {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture row.
		$wpdb->insert(
			jlife_challenges_table( 'group_shares' ),
			array(
				'entry_id'    => 999001,
				'user_id'     => $this->u['b'],
				'group_id'    => $this->g['g1'],
				'campaign_id' => $this->campaign,
				'day_key'     => 'd001',
				'body'        => 'Synthetic scheduled share.',
				'status'      => 'scheduled',
				'created'     => $now,
				'updated'     => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * No API call reads group content or runs the share release; the website's own day view does (control).
	 */
	public function test_api_calls_never_touch_group_state() {
		$share  = $this->scheduled_share();
		$before = $this->group_state();
		$a      = $this->sign_in( 'a' );
		$day    = $this->api( 'GET', 'today', array(), $a )->get_data();
		$this->assertArrayNotHasKey( 'leader_thoughts', $day );
		$this->assertArrayNotHasKey( 'share_groups', $day );
		$this->api( 'GET', 'day', array( 'day_key' => 'd001' ), $a );
		$this->write( 'draft', $a, $day, 'Draft.' );
		$this->assertSame( 409, $this->write( 'submit', $a, $day, $this->soap( 'stale' ) )->get_status(), 'a write refused as stale' );
		$now = $this->api( 'GET', 'today', array(), $a )->get_data();
		$s   = $this->write( 'submit', $a, $now, $this->soap(), array( 'request_id' => 'cccccccc-0000-4000-8000-000000000001' ) )->get_data();
		$this->write( 'submit', $a, $now, $this->soap(), array( 'request_id' => 'cccccccc-0000-4000-8000-000000000001' ) );
		$this->write( 'submit', $a, $s['day'], $this->soap( 'edit' ) );
		$this->api( 'POST', 'receipt-verify', array( 'receipt' => $s['receipt'] ), $a );
		$this->assertSame( $before, $this->group_state(), 'group shares, memberships (roster participation) and the audit log are unchanged' );

		// Control: the website's full day view runs the release, so the check above would have seen it.
		jlife_challenges_day_view( $this->u['a'] );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- test read of a custom table.
		$status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . jlife_challenges_table( 'group_shares' ) . ' WHERE id = %d', $share ) );
		$this->assertNotSame( 'scheduled', $status );
	}

	/**
	 * The private view the API uses reads no group content at all.
	 */
	public function test_private_view_has_no_group_content() {
		$this->scheduled_share();
		$view = jlife_mobile_view( $this->u['a'] );
		$this->assertSame( array(), $view['leader_thoughts'] );
		$this->assertSame( array(), $view['share_groups'] );
	}

	/**
	 * A participant who loses their enrollment after a receipt was issued learns nothing from verifying it.
	 */
	public function test_receipt_verify_after_losing_enrollment() {
		$a       = $this->sign_in( 'a' );
		$receipt = $this->write( 'submit', $a, $this->api( 'GET', 'today', array(), $a )->get_data(), $this->soap() )->get_data()['receipt'];
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- revoke the enrollment directly.
		$wpdb->update(
			jlife_challenges_table( 'enrollments' ),
			array( 'status' => 'removed' ),
			array(
				'user_id'     => $this->u['a'],
				'campaign_id' => $this->campaign,
			)
		);
		$r = $this->api( 'POST', 'receipt-verify', array( 'receipt' => $receipt ), $a );
		$this->assertSame( 403, $r->get_status() );
		$this->assertSame( 'not_enrolled', $r->get_data()['code'] );
		$this->assertArrayNotHasKey( 'current', (array) $r->get_data() );
	}

	/**
	 * Receipt verification needs finished account setup, like every other participant route.
	 */
	public function test_receipt_verify_needs_setup() {
		$a       = $this->sign_in( 'a' );
		$receipt = $this->write( 'submit', $a, $this->api( 'GET', 'today', array(), $a )->get_data(), $this->soap() )->get_data()['receipt'];
		delete_user_meta( $this->u['a'], 'jlife_consent_version' );
		$r = $this->api( 'POST', 'receipt-verify', array( 'receipt' => $receipt ), $a );
		$this->assertSame( 403, $r->get_status() );
		$this->assertSame( 'setup_required', $r->get_data()['code'] );
	}

	/**
	 * A later change to the official score (moderation) makes an unchanged entry's receipt no longer current.
	 */
	public function test_receipt_freshness_covers_the_official_score() {
		$a       = $this->sign_in( 'a' );
		$receipt = $this->write( 'submit', $a, $this->api( 'GET', 'today', array(), $a )->get_data(), $this->soap() )->get_data()['receipt'];
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a moderation outcome, written directly.
		$wpdb->update(
			jlife_challenges_table( 'score_ledger' ),
			array(
				'status' => 'removed_by_review',
				'points' => 0,
			),
			array(
				'user_id'     => $this->u['a'],
				'campaign_id' => $this->campaign,
				'day_key'     => 'd001',
			)
		);
		$this->assertSame(
			array(
				'valid'           => true,
				'current'         => false,
				'writing_current' => true,
				'score_current'   => false,
			),
			$this->api( 'POST', 'receipt-verify', array( 'receipt' => $receipt ), $a )->get_data()
		);
	}

	/**
	 * A zero-point ledger row that disappears makes the receipt's score not current, although points and total are
	 * unchanged.
	 */
	public function test_score_not_current_when_a_zero_point_row_disappears() {
		global $wpdb;
		$this->set_now( '2026-12-25 18:00:00' ); // Day 6: d001 is past its grace.
		$a   = $this->sign_in( 'a' );
		$day = $this->api( 'GET', 'day', array( 'day_key' => 'd001' ), $a )->get_data();
		$w   = $this->write( 'day/submit', $a, $day, $this->soap() )->get_data();
		$this->assertSame( 0, $w['result']['points'] );
		$this->assertNotSame( 'earned', $w['result']['status'] );
		$this->assertTrue( $this->api( 'POST', 'receipt-verify', array( 'receipt' => $w['receipt'] ), $a )->get_data()['score_current'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the row disappears.
		$wpdb->delete(
			jlife_challenges_table( 'score_ledger' ),
			array(
				'campaign_id' => $this->campaign,
				'user_id'     => $this->u['a'],
				'day_key'     => 'd001',
			)
		);
		$v = $this->api( 'POST', 'receipt-verify', array( 'receipt' => $w['receipt'] ), $a )->get_data();
		$this->assertTrue( $v['writing_current'] );
		$this->assertFalse( $v['score_current'] );
		$this->assertFalse( $v['current'] );
	}

	/**
	 * A participant's token writes only their own entry. Naming another participant's day, campaign or account in the
	 * body changes nothing of theirs; a token of someone not enrolled writes nothing at all.
	 */
	public function test_cross_account_writes_are_denied() {
		$b     = $this->sign_in( 'b' );
		$bday  = $this->api( 'GET', 'today', array(), $b )->get_data();
		$bw     = $this->write( 'submit', $b, $bday, $this->soap( 'b own' ) );
		$this->assertSame( 200, $bw->get_status() );
		$bday   = $bw->get_data()['day']; // B's day as saved: B's version.
		$before = jlife_challenges_find_entry( $this->u['b'], $this->campaign, 'd001' );

		$a = $this->sign_in( 'a' );
		$w = $this->write(
			'submit',
			$a,
			$bday, // B's day payload: B's version, the same campaign and day.
			$this->soap( 'a into b' ),
			array(
				'user_id'  => $this->u['b'],
				'author'   => $this->u['b'],
				'entry_id' => (int) $before['id'],
			)
		);
		$this->assertSame( 409, $w->get_status(), 'B\'s version is not A\'s' );
		$this->assertSame( 'entry_changed', $w->get_data()['code'] );
		$this->assertSame( '', $w->get_data()['data']['day']['reflection'], 'A sees only A\'s own (empty) day' );
		$after = jlife_challenges_find_entry( $this->u['b'], $this->campaign, 'd001' );
		$this->assertSame( $before, $after, 'B\'s entry is untouched' );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['b'] ) );
		$this->assertSame( 1, $this->revisions( (int) $before['id'] ) );

		$own = $this->write( 'submit', $a, $this->api( 'GET', 'today', array(), $a )->get_data(), $this->soap( 'a own' ), array( 'user_id' => $this->u['b'] ) );
		$this->assertSame( 200, $own->get_status() );
		$this->assertStringContainsString( '(a own)', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );
		$this->assertSame( $before, jlife_challenges_find_entry( $this->u['b'], $this->campaign, 'd001' ) );

		$o = $this->sign_in( 'outsider' );
		$x = $this->write( 'submit', $o, $bday, $this->soap( 'outsider' ), array( 'user_id' => $this->u['b'] ) );
		$this->assertSame( 403, $x->get_status() );
		$this->assertSame( 'not_enrolled', $x->get_data()['code'] );
		$this->assertSame( $before, jlife_challenges_find_entry( $this->u['b'], $this->campaign, 'd001' ) );
		$this->assertSame( 0, $this->rows( 'soap_entries', $this->u['outsider'] ) );
	}
}
