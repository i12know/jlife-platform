<?php
/**
 * Two synthetic participants on the real local ledger: drafts, first award,
 * edits, retries, replay, receipts, grace boundaries, the selected day across
 * midnight, read-ahead, closure, unavailable days, and no group posts.
 *
 * Time control: the engine's `jlife_challenges_now` filter (test only; set by
 * Jlife_Challenges_TestCase::set_now). Campaign: 2026-12-20 .. 2027-04-02,
 * America/Los_Angeles, grace_days as asserted in test_local_grace_configuration.
 *
 * @package jlife-mobile
 */

/**
 * Ledger tests.
 */
class Test_Mobile_Ledger extends Jlife_Mobile_TestCase {

	/**
	 * Record the actual local campaign grace configuration these boundaries use.
	 */
	public function test_local_grace_configuration() {
		$c = $this->campaign_row();
		$this->assertSame( 1, (int) $c['grace_days'] );
		$this->assertSame( '2026-12-20', $c['start_date'] );
		$this->assertSame( 'America/Los_Angeles', (string) $c['timezone'] );
	}

	/**
	 * Today: the server's day; private draft never scores; another participant sees only their own.
	 */
	public function test_draft_is_private_and_never_scores() {
		$a   = $this->sign_in( 'a' );
		$b   = $this->sign_in( 'b' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();
		$this->assertSame( array( 'active', 'd001', true, 'not_started' ), array( $day['state'], $day['day_key'], $day['is_today'], $day['day_result']['status'] ) );
		$this->assertSame( jlife_challenges_entry_version( null ), $day['version'] );
		$this->assertSame( array(), $day['questions'], 'devotional prompts are off unless the site opts in' );
		$this->assertArrayNotHasKey( 'text', $day['passages'][0], 'no native Scripture text unless approved' );

		$w = $this->write( 'draft', $a, $day, 'Private draft words (a).' );
		$this->assertSame( 200, $w->get_status(), wp_json_encode( $w->get_data() ) );
		$d = $w->get_data();
		$this->assertSame( array( 'draft', 0 ), array( $d['day']['day_result']['status'], $d['day']['day_result']['points'] ) );
		$this->assertNull( $d['passes'] );
		$this->assertSame( 'draft', $d['receipt']['action'] );
		$this->assertSame( 0, $this->rows( 'score_ledger', $this->u['a'] ) );

		$other = $this->api( 'GET', 'today', array(), $b )->get_data();
		$this->assertSame( '', $other['reflection'], 'b never sees a\'s draft' );
		$this->assertSame( 'not_started', $other['day_result']['status'] );
	}

	/**
	 * First passing submit earns 1 point, with a signed receipt; an edit keeps it; revisions are kept.
	 */
	public function test_first_award_then_edit() {
		$a   = $this->sign_in( 'a' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();
		$s   = $this->write( 'submit', $a, $day, $this->soap( 'first' ) )->get_data();
		$this->assertTrue( $s['passes'] );
		$this->assertSame( array( true, 'earned', 1 ), array( $s['result']['first_submission'], $s['result']['status'], $s['result']['points'] ) );
		$this->assertSame( array( 'earned', 1 ), array( $s['day']['day_result']['status'], $s['day']['day_result']['points'] ) );
		$this->assertSame( 1, $s['day']['campaign_total']['points'] );
		$this->assertSame( 1, $s['receipt']['day_points'] );
		$this->assertTrue( $s['receipt']['first_submission'] );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );

		$verify = $this->api( 'POST', 'receipt-verify', array( 'receipt' => $s['receipt'] ), $a )->get_data();
		$this->assertSame(
			array(
				'valid'           => true,
				'current'         => true,
				'writing_current' => true,
				'score_current'   => true,
			),
			$verify
		);

		$e = $this->write( 'submit', $a, $s['day'], $this->soap( 'edited' ) )->get_data();
		$this->assertSame( array( false, 'earned', 1 ), array( $e['result']['first_submission'], $e['result']['status'], $e['result']['points'] ) );
		$this->assertSame( 1, $e['day']['campaign_total']['points'], 'an edit never adds a point' );
		$this->assertSame( 2, $e['day']['revision'] );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );
		$entry = jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' );
		$this->assertSame( 2, $this->revisions( (int) $entry['id'] ), 'revision history kept' );
		$this->assertSame(
			array(
				'valid'           => true,
				'current'         => false,
				'writing_current' => false,
				'score_current'   => true,
			),
			$this->api( 'POST', 'receipt-verify', array( 'receipt' => $s['receipt'] ), $a )->get_data(),
			'the first receipt is genuine but no longer current'
		);
	}

	/**
	 * A forged or someone else's receipt does not verify.
	 */
	public function test_receipt_cannot_be_forged_or_borrowed() {
		$a       = $this->sign_in( 'a' );
		$b       = $this->sign_in( 'b' );
		$day     = $this->api( 'GET', 'today', array(), $a )->get_data();
		$receipt = $this->write( 'submit', $a, $day, $this->soap() )->get_data()['receipt'];
		$this->assertFalse( $this->api( 'POST', 'receipt-verify', array( 'receipt' => $receipt ), $b )->get_data()['valid'], 'another participant\'s receipt' );
		$forged               = $receipt;
		$forged['day_points'] = 2;
		$this->assertFalse( $this->api( 'POST', 'receipt-verify', array( 'receipt' => $forged ), $a )->get_data()['valid'], 'an edited receipt' );
		$this->assertSame( 400, $this->api( 'POST', 'receipt-verify', array( 'receipt' => 'x' ), $a )->get_status() );
	}

	/**
	 * Not meeting the rule: saved privately, no point, reasons returned.
	 */
	public function test_ineligible_submit_saves_without_point() {
		$a   = $this->sign_in( 'a' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();
		$s   = $this->write( 'submit', $a, $day, $this->soap_without_prayer() )->get_data();
		$this->assertFalse( $s['passes'] );
		$this->assertNotEmpty( $s['reasons'] );
		$this->assertSame( array( false, 0 ), array( $s['result']['first_submission'], $s['result']['points'] ) );
		$this->assertSame( 'draft', $s['day']['day_result']['status'] );
		$this->assertSame( 0, $this->rows( 'score_ledger', $this->u['a'] ) );
	}

	/**
	 * A retry after a lost response, without a request ID: refused as stale, nothing written, no second point.
	 */
	public function test_stale_retry_never_duplicates() {
		$a     = $this->sign_in( 'a' );
		$day   = $this->api( 'GET', 'today', array(), $a )->get_data();
		$first = $this->write( 'submit', $a, $day, $this->soap() );
		$this->assertSame( 200, $first->get_status() );
		$retry = $this->write( 'submit', $a, $day, $this->soap() );
		$this->assertSame( 409, $retry->get_status() );
		$this->assertSame( 'entry_changed', $retry->get_data()['code'] );
		$this->assertSame( 'earned', $retry->get_data()['data']['day']['day_result']['status'], 'the conflict carries the current saved day' );
		$this->assertSame( 1, $retry->get_data()['data']['day']['campaign_total']['points'] );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );
		$entry = jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' );
		$this->assertSame( 1, (int) $entry['revision'], 'the stale retry wrote nothing' );
	}

	/**
	 * A retry with the same request ID replays the first confirmed response; a reused ID with other text is refused.
	 */
	public function test_request_id_replay() {
		$a     = $this->sign_in( 'a' );
		$day   = $this->api( 'GET', 'today', array(), $a )->get_data();
		$extra = array( 'request_id' => '3f2c1d4e-0000-4000-8000-00000000a001' );
		$one   = $this->write( 'submit', $a, $day, $this->soap(), $extra )->get_data();
		$two   = $this->write( 'submit', $a, $day, $this->soap(), $extra );
		$this->assertSame( 200, $two->get_status() );
		$this->assertTrue( $two->get_data()['replayed'] );
		$this->assertFalse( $one['replayed'] );
		$this->assertSame( $one['receipt'], $two->get_data()['receipt'], 'the same signed receipt' );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );
		$this->assertSame( 1, (int) jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['revision'] );

		$other = $this->write( 'submit', $a, $day, $this->soap( 'different' ), $extra );
		$this->assertSame( 409, $other->get_status() );
		$this->assertSame( 'request_id_reused', $other->get_data()['code'] );

		// The same request ID belongs to one participant only.
		$b    = $this->sign_in( 'b' );
		$bday = $this->api( 'GET', 'today', array(), $b )->get_data();
		$bw   = $this->write( 'submit', $b, $bday, $this->soap( 'b' ), $extra );
		$this->assertSame( 200, $bw->get_status() );
		$this->assertFalse( $bw->get_data()['replayed'] );
		$this->assertSame( 400, $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => 'bad id!' ) )->get_status() );
	}

	/**
	 * Grace boundary: the last eligible second earns; the first late second saves with no point.
	 */
	public function test_grace_boundary_before_and_after_cutoff() {
		$a = $this->sign_in( 'a' );
		$b = $this->sign_in( 'b' );
		// Day 1 is Sun Dec 20 Pacific; with 1 grace day it is on time through Mon Dec 21 23:59:59 PST (08:00Z Dec 22).
		$this->set_now( '2026-12-22 07:59:59' );
		$da = $this->api( 'GET', 'day', array( 'day_key' => 'd001' ), $a )->get_data();
		$this->assertTrue( $da['day_result']['on_time'] );
		$this->assertSame( 'earned', $this->write( 'day/submit', $a, $da, $this->soap( 'a' ) )->get_data()['result']['status'] );

		$this->set_now( '2026-12-22 08:00:00' );
		$db = $this->api( 'GET', 'day', array( 'day_key' => 'd001' ), $b )->get_data();
		$this->assertFalse( $db['day_result']['on_time'] );
		$late = $this->write( 'day/submit', $b, $db, $this->soap( 'b' ) )->get_data();
		$this->assertSame( array( 'late_no_point', 0 ), array( $late['result']['status'], $late['result']['points'] ) );
		$this->assertSame( 'late_no_point', $late['receipt']['day_status'] );
		$this->assertSame( 0, $late['day']['campaign_total']['points'] );
	}

	/**
	 * The selected day survives midnight during sign-in: Day 1 read at 23:59 PT, submitted after midnight, still Day 1.
	 */
	public function test_selected_day_across_midnight() {
		$this->set_now( '2026-12-21 07:59:00' ); // Sun Dec 20, 23:59 PST.
		$a   = $this->sign_in( 'a' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();
		$this->assertSame( 'd001', $day['day_key'] );
		$this->set_now( '2026-12-21 08:01:00' ); // Mon Dec 21, 00:01 PST.
		$this->assertSame( 'd002', $this->api( 'GET', 'today', array(), $a )->get_data()['day_key'], 'today moved on' );
		$stale_today = $this->write( 'submit', $a, $day, $this->soap() );
		$this->assertSame( 'day_changed', $stale_today->get_data()['code'], 'the today route never writes to a day the client did not name' );
		$s = $this->write( 'day/submit', $a, $day, $this->soap() )->get_data();
		$this->assertSame( array( 'd001', 'earned', 1 ), array( $s['day']['day_key'], $s['result']['status'], $s['result']['points'] ) );
		$this->assertSame( 0, (int) ( jlife_challenges_ledger_row( $this->campaign, $this->u['a'], 'd002' )['points'] ?? 0 ) );
	}

	/**
	 * A future day is unavailable to an ordinary participant and open to an authorized starter (#209, inherited).
	 */
	public function test_read_ahead_authorized_vs_denied() {
		$a = $this->sign_in( 'a' );
		$r = $this->api( 'GET', 'day', array( 'day_key' => 'd038' ), $a );
		$this->assertSame( 409, $r->get_status() );
		$this->assertSame( array( 'day_unavailable', 'not_open' ), array( $r->get_data()['code'], $r->get_data()['data']['reason'] ) );
		$w = $this->api(
			'POST',
			'day/submit',
			array(
				'campaign_id' => $this->campaign,
				'day_key'     => 'd038',
				'version'     => jlife_challenges_entry_version( null ),
				'text'        => $this->soap(),
			),
			$a
		);
		$this->assertSame( 'day_unavailable', $w->get_data()['code'] );
		$this->assertNull( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd038' ) );

		$starter = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_email' => 'mobile-starter@example.test',
			)
		);
		update_user_meta( $starter, 'jlife_consent_version', JLIFE_AUTH_CONSENT_VERSION );
		$this->assertIsInt( jlife_challenges_enroll_solo( $starter, $this->campaign, 'adult' ) );
		$group = jlife_challenges_start_group( $starter, 'Alpha' );
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], self::factory()->user->create(), (int) $group['id'] ) );
		$this->u['starter'] = $starter;
		$t                  = $this->sign_in( 'starter' );
		$ahead              = $this->api( 'GET', 'day', array( 'day_key' => 'd038' ), $t )->get_data();
		$this->assertSame( array( 'active', true ), array( $ahead['state'], $ahead['ahead'] ) );
		$this->assertSame( 200, $this->write( 'day/draft', $t, $ahead, 'Read-ahead draft.' )->get_status() );
	}

	/**
	 * Outside the campaign, and an opened day with no reading, are distinct unavailable reasons; malformed keys are invalid.
	 */
	public function test_unavailable_reasons_and_invalid_keys() {
		$a = $this->sign_in( 'a' );
		$this->assertSame( 'outside_campaign', $this->api( 'GET', 'day', array( 'day_key' => 'd105' ), $a )->get_data()['data']['reason'] );
		$this->set_now( '2026-12-25 18:00:00' ); // Day 6: d004 has opened, but the fixture plan has readings only for d001, d038 and d053.
		$this->assertSame( 'no_reading', $this->api( 'GET', 'day', array( 'day_key' => 'd004' ), $a )->get_data()['data']['reason'] );
		foreach ( array( 'd000', 'd1', '001', 'd0001', '' ) as $bad ) {
			$this->assertSame( 'invalid_day', $this->api( 'GET', 'day', array( 'day_key' => $bad ), $a )->get_data()['code'], $bad );
		}
	}

	/**
	 * Before the campaign: `before` with the start date.
	 */
	public function test_before_campaign() {
		$this->set_now( '2026-12-10 18:00:00' );
		$a = $this->sign_in( 'a' );
		$this->assertSame(
			array(
				'state'      => 'before',
				'start_date' => '2026-12-20',
			),
			$this->api( 'GET', 'today', array(), $a )->get_data()
		);
	}

	/**
	 * A closed campaign is read-only: the payload says so and writes are refused without touching the ledger.
	 */
	public function test_closed_campaign() {
		$a   = $this->sign_in( 'a' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();
		$this->write( 'submit', $a, $day, $this->soap() );
		global $wpdb;
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'status' => 'closed' ), array( 'id' => $this->campaign ) ); // phpcs:ignore WordPress.DB
		$now = $this->api( 'GET', 'day', array( 'day_key' => 'd001' ), $a )->get_data();
		$this->assertSame( array( true, false, false ), array( $now['closed'], $now['can_write'], $now['can_save_draft'] ) );
		foreach ( array( 'submit', 'draft', 'day/submit', 'day/draft' ) as $route ) {
			$r = $this->write( $route, $a, $now, $this->soap( 'after close' ) );
			$this->assertSame( 409, $r->get_status(), $route );
			$this->assertSame( 'jlife_campaign_closed', $r->get_data()['code'], $route );
		}
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );
	}

	/**
	 * Submitting, editing and replaying never create a group post, for members of groups.
	 */
	public function test_no_group_posts() {
		$a   = $this->sign_in( 'a' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();
		$s   = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-000000000001' ) )->get_data();
		$this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-000000000001' ) );
		$this->write( 'submit', $a, $s['day'], $this->soap( 'edit' ) );
		$this->assertSame( 0, $this->rows( 'group_shares', $this->u['a'] ) );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );
	}
}
