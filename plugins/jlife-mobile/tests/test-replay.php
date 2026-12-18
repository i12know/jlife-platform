<?php
/**
 * Request-ID replay and all-or-nothing writes.
 *
 * @package jlife-mobile
 */

/**
 * Replay and persistence tests.
 */
class Test_Mobile_Replay extends Jlife_Mobile_TestCase {

	const RID = 'dddddddd-0000-4000-8000-000000000001';

	/**
	 * The replay record stored for a participant, as the database holds it.
	 *
	 * @param int $user User.
	 * @return string Raw stored value ('' when none).
	 */
	private function stored_record( $user ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read straight from the table, not a cache.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $user, $wpdb->get_blog_prefix() . JLIFE_MOBILE_REPLAY_META ) );
	}

	/**
	 * A retry after the campaign closed still gets its original outcome.
	 */
	public function test_replay_survives_closure() {
		$a     = $this->sign_in( 'a' );
		$day   = $this->api( 'GET', 'today', array(), $a )->get_data();
		$first = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) )->get_data();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- close the campaign.
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'status' => 'closed' ), array( 'id' => $this->campaign ) );
		$retry = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) );
		$this->assertSame( 200, $retry->get_status(), wp_json_encode( $retry->get_data() ) );
		$this->assertTrue( $retry->get_data()['replayed'] );
		$this->assertSame( $first['receipt'], $retry->get_data()['receipt'] );
		$this->assertSame( 'jlife_campaign_closed', $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => 'dddddddd-0000-4000-8000-000000000002' ) )->get_data()['code'], 'a new request is refused' );
	}

	/**
	 * A `today` write retried after midnight still gets its original outcome, not day_changed.
	 */
	public function test_replay_survives_midnight() {
		$this->set_now( '2026-12-21 07:59:00' ); // Sun Dec 20, 23:59 PST.
		$a     = $this->sign_in( 'a' );
		$day   = $this->api( 'GET', 'today', array(), $a )->get_data();
		$first = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) )->get_data();
		$this->set_now( '2026-12-21 08:01:00' );
		$retry = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) );
		$this->assertSame( 200, $retry->get_status() );
		$this->assertTrue( $retry->get_data()['replayed'] );
		$this->assertSame( $first['receipt'], $retry->get_data()['receipt'] );
	}

	/**
	 * A request ID is unique per participant, campaign and day: the lock's scope. The same ID on two days is two requests.
	 */
	public function test_request_id_scope_matches_the_lock() {
		$this->set_now( '2027-01-26 18:00:00' ); // Day 38: d038 is today, d001 is a past open day.
		$a    = $this->sign_in( 'a' );
		$d001 = $this->api( 'GET', 'day', array( 'day_key' => 'd001' ), $a )->get_data();
		$d038 = $this->api( 'GET', 'day', array( 'day_key' => 'd038' ), $a )->get_data();
		$one  = $this->write( 'day/draft', $a, $d001, 'Day one words.', array( 'request_id' => self::RID ) );
		$two  = $this->write( 'day/draft', $a, $d038, 'Day thirty-eight words.', array( 'request_id' => self::RID ) );
		$this->assertSame( array( 200, 200 ), array( $one->get_status(), $two->get_status() ) );
		$this->assertSame( array( false, false ), array( $one->get_data()['replayed'], $two->get_data()['replayed'] ) );
		$this->assertSame( 'Day one words.', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );
		$this->assertSame( 'Day thirty-eight words.', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd038' )['body'] );
	}

	/**
	 * The replay record is in the database (not a cache), keeps no reflection text, and survives a cache flush.
	 */
	public function test_replay_record_is_durable_and_keeps_no_text() {
		$a   = $this->sign_in( 'a' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();
		$this->write( 'submit', $a, $day, $this->soap( 'private-words-7f3a' ), array( 'request_id' => self::RID ) );
		$raw = $this->stored_record( $this->u['a'] );
		$this->assertNotSame( '', $raw );
		$this->assertStringNotContainsString( 'private-words-7f3a', $raw );
		$this->assertStringNotContainsString( 'Scripture', $raw );
		wp_cache_flush();
		$retry = $this->write( 'submit', $a, $day, $this->soap( 'private-words-7f3a' ), array( 'request_id' => self::RID ) );
		$this->assertTrue( $retry->get_data()['replayed'] );
		$this->assertStringContainsString( 'private-words-7f3a', $retry->get_data()['day']['reflection'], 'the day is rebuilt from what is saved' );
	}

	/**
	 * Expired records are dropped and the record is bounded.
	 */
	public function test_replay_records_expire() {
		$a   = $this->sign_in( 'a' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();
		$this->write( 'draft', $a, $day, 'Words.', array( 'request_id' => self::RID ) );
		$records = get_user_option( JLIFE_MOBILE_REPLAY_META, $this->u['a'] );
		foreach ( $records as $slot => $r ) {
			$records[ $slot ]['e'] = time() - 1;
		}
		update_user_option( $this->u['a'], JLIFE_MOBILE_REPLAY_META, $records );
		$this->assertSame( array(), jlife_mobile_replay_records( $this->u['a'] ) );
		$this->assertSame( 409, $this->write( 'draft', $a, $day, 'Words.', array( 'request_id' => self::RID ) )->get_status(), 'expired: an ordinary stale write' );
	}

	/**
	 * A failed revision-history insert undoes the whole submit: no entry change, no point, no receipt, no replay record.
	 */
	public function test_partial_persistence_is_undone() {
		global $wpdb;
		$a      = $this->sign_in( 'a' );
		$day    = $this->api( 'GET', 'today', array(), $a )->get_data();
		$table  = jlife_challenges_table( 'soap_revisions' );
		$break  = static function ( $query ) use ( $table ) {
			return 0 === strpos( ltrim( $query ), "INSERT INTO `{$table}`" ) ? 'INSERT INTO `jlife_no_such_table` (x) VALUES (1)' : $query;
		};
		$errors = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$r = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $errors );
		$this->assertSame( 503, $r->get_status() );
		$this->assertSame( 'not_saved', $r->get_data()['code'] );
		$this->assertArrayNotHasKey( 'receipt', (array) $r->get_data() );
		$this->assertNull( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' ), 'the entry row is undone too' );
		$this->assertSame( 0, $this->rows( 'score_ledger', $this->u['a'] ) );
		$this->assertSame( '', $this->stored_record( $this->u['a'] ) );
		$this->assertNotNull( $this->campaign_row(), 'only the write was undone, not the test fixture' );

		// The same request, retried once the database works, saves normally.
		$ok = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertFalse( $ok->get_data()['replayed'] );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );
		$this->assertSame( 1, $this->revisions( (int) jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['id'] ) );
	}

	/**
	 * An edit whose history insert fails keeps the earlier saved text and revision.
	 */
	public function test_failed_edit_keeps_the_previous_save() {
		global $wpdb;
		$a      = $this->sign_in( 'a' );
		$first  = $this->write( 'submit', $a, $this->api( 'GET', 'today', array(), $a )->get_data(), $this->soap( 'first' ) )->get_data();
		$table  = jlife_challenges_table( 'soap_revisions' );
		$break  = static function ( $query ) use ( $table ) {
			return 0 === strpos( ltrim( $query ), "INSERT INTO `{$table}`" ) ? 'INSERT INTO `jlife_no_such_table` (x) VALUES (1)' : $query;
		};
		$errors = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$r = $this->write( 'submit', $a, $first['day'], $this->soap( 'edit' ) );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $errors );
		$this->assertSame( 'not_saved', $r->get_data()['code'] );
		$entry = jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' );
		$this->assertSame( 1, (int) $entry['revision'] );
		$this->assertStringContainsString( '(first)', $entry['body'] );
		$this->assertSame( $first['day']['version'], jlife_challenges_entry_version( $entry ) );
	}
}
