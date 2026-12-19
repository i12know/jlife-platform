<?php
/**
 * Request-ID replay and all-or-nothing writes.
 *
 * @package jlife-mobile
 */

// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- tests read and age a participant's own replay rows.

/**
 * Replay and persistence tests.
 */
class Test_Mobile_Replay extends Jlife_Mobile_TestCase {

	const RID = 'dddddddd-0000-4000-8000-000000000001';

	/**
	 * A request ID numbered $n.
	 *
	 * @param int $n Number.
	 * @return string
	 */
	private function rid( $n ) {
		return sprintf( 'eeeeeeee-0000-4000-8000-%012d', $n );
	}

	/**
	 * A participant's replay rows, as the database holds them.
	 *
	 * @param int $user User.
	 * @return array[] { umeta_id, meta_value }
	 */
	private function replay_rows( $user ) {
		return jlife_mobile_replay_rows( $user );
	}

	/**
	 * All of a participant's stored replay values, joined ('' when none).
	 *
	 * @param int $user User.
	 * @return string
	 */
	private function stored_record( $user ) {
		return implode( '|', array_column( $this->replay_rows( $user ), 'meta_value' ) );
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
	 * An expired record is no longer honoured, and is deleted after the participant's next confirmed write with a
	 * request ID. A live record is never deleted.
	 */
	public function test_replay_records_expire_and_are_pruned() {
		global $wpdb;
		$a   = $this->sign_in( 'a' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();
		$this->write( 'draft', $a, $day, 'Words.', array( 'request_id' => self::RID ) );
		$rows = $this->replay_rows( $this->u['a'] );
		$this->assertCount( 1, $rows );
		$rec      = maybe_unserialize( $rows[0]['meta_value'] );
		$rec['e'] = time() - 1;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- age the stored record.
		$wpdb->update( $wpdb->usermeta, array( 'meta_value' => maybe_serialize( $rec ) ), array( 'umeta_id' => (int) $rows[0]['umeta_id'] ) );
		$this->assertSame( 409, $this->write( 'draft', $a, $day, 'Words.', array( 'request_id' => self::RID ) )->get_status(), 'expired: an ordinary stale write' );
		$this->assertCount( 1, $this->replay_rows( $this->u['a'] ), 'kept until the next confirmed write' );
		$now = $this->api( 'GET', 'today', array(), $a )->get_data();
		$this->assertSame( 200, $this->write( 'draft', $a, $now, 'More.', array( 'request_id' => $this->rid( 1 ) ) )->get_status() );
		$left = $this->replay_rows( $this->u['a'] );
		$this->assertCount( 1, $left, 'the expired row is gone; the new one stays' );
		$this->assertNotSame( $rows[0]['umeta_id'], $left[0]['umeta_id'] );
	}

	/**
	 * Writers of different days never rewrite each other's records. Each scope is its own row, read from the database
	 * under its own day's lock, so even a writer holding a stale cached copy keeps the other day's record.
	 */
	public function test_writers_of_different_days_keep_each_others_records() {
		$this->set_now( '2027-01-26 18:00:00' ); // Day 38: d038 is today, d001 is a past open day.
		$a      = $this->sign_in( 'a' );
		$d001   = $this->api( 'GET', 'day', array( 'day_key' => 'd001' ), $a )->get_data();
		$d038   = $this->api( 'GET', 'day', array( 'day_key' => 'd038' ), $a )->get_data();
		$before = wp_cache_get( $this->u['a'], 'user_meta' ); // What a parallel writer might have read before d001 saved.
		$first  = $this->write( 'day/draft', $a, $d001, 'Day one.', array( 'request_id' => $this->rid( 1 ) ) )->get_data();
		$row    = $this->replay_rows( $this->u['a'] )[0];
		if ( false !== $before ) {
			wp_cache_set( $this->u['a'], $before, 'user_meta' );
		} else {
			wp_cache_delete( $this->u['a'], 'user_meta' );
			get_user_meta( $this->u['a'] ); // Prime the cache now that d001 is stored ...
			$cached = wp_cache_get( $this->u['a'], 'user_meta' );
			foreach ( array_keys( $cached ) as $k ) { // ... and take d001's record back out of it.
				if ( false !== strpos( $k, JLIFE_MOBILE_REPLAY_PREFIX ) ) {
					unset( $cached[ $k ] );
				}
			}
			wp_cache_set( $this->u['a'], $cached, 'user_meta' );
		}
		$this->assertSame( 200, $this->write( 'day/draft', $a, $d038, 'Day thirty-eight.', array( 'request_id' => $this->rid( 2 ) ) )->get_status() );
		$rows = array_column( $this->replay_rows( $this->u['a'] ), 'meta_value', 'umeta_id' );
		$this->assertCount( 2, $rows );
		$this->assertSame( $row['meta_value'], $rows[ $row['umeta_id'] ], "d001's row is untouched" );
		$retry = $this->write( 'day/draft', $a, $d001, 'Day one.', array( 'request_id' => $this->rid( 1 ) ) )->get_data();
		$this->assertTrue( $retry['replayed'] );
		$this->assertSame( $first['receipt'], $retry['receipt'] );
	}

	/**
	 * No live record is dropped to make room: more records than the old cap of 50 are all honoured. Past the limit,
	 * a new request ID is refused, nothing is written, and a write without a request ID still works.
	 */
	public function test_live_records_are_never_dropped() {
		global $wpdb;
		$a     = $this->sign_in( 'a' );
		$first = null;
		for ( $i = 1; $i <= 60; $i++ ) {
			$day = $this->api( 'GET', 'today', array(), $a )->get_data();
			$r   = $this->write( 'draft', $a, $day, "Words {$i}.", array( 'request_id' => $this->rid( $i ) ) );
			$this->assertSame( 200, $r->get_status() );
			$first = $first ?? array( $day, $r->get_data()['receipt'] );
		}
		$retry = $this->write( 'draft', $a, $first[0], 'Words 1.', array( 'request_id' => $this->rid( 1 ) ) )->get_data();
		$this->assertTrue( $retry['replayed'], 'the first of 60 is still honoured' );
		$this->assertSame( $first[1], $retry['receipt'] );

		$live = maybe_serialize(
			array(
				'f' => 'x',
				'e' => time() + HOUR_IN_SECONDS,
				'r' => array(),
			)
		);
		for ( $i = 61; $i <= JLIFE_MOBILE_REPLAY_MAX; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fill up to the limit.
			$wpdb->insert(
				$wpdb->usermeta,
				array(
					'user_id'    => $this->u['a'],
					'meta_key'   => jlife_mobile_replay_key( 'fill' . $i ),
					'meta_value' => $live,
				)
			);
		}
		$day  = $this->api( 'GET', 'today', array(), $a )->get_data();
		$full = $this->write( 'draft', $a, $day, 'One more.', array( 'request_id' => $this->rid( 999 ) ) );
		$this->assertSame( 429, $full->get_status() );
		$this->assertSame( 'slow_down', $full->get_data()['code'] );
		$this->assertSame( 'Words 60.', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );
		$this->assertCount( JLIFE_MOBILE_REPLAY_MAX, $this->replay_rows( $this->u['a'] ) );
		$this->assertSame( 200, $this->write( 'draft', $a, $day, 'Without an ID.' )->get_status() );
	}

	/**
	 * A retry after the participant's current campaign changed still gets its original outcome while they can still
	 * write to the request's campaign. `day` is then null. A new request to the old campaign is refused.
	 */
	public function test_replay_survives_a_campaign_change() {
		$a     = $this->sign_in( 'a' );
		$day   = $this->api( 'GET', 'today', array(), $a )->get_data();
		$first = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) )->get_data();
		$this->set_now( '2026-12-01 18:00:00' );
		$newer = jlife_challenges_create_campaign(
			$this->u['organizer'],
			array(
				'campaign_key' => 'second-' . wp_generate_password( 6, false ),
				'plan_id'      => 'rpl-life-and-teachings-of-jesus-2026',
				'title'        => 'Second campaign (test)',
				'start_date'   => '2026-12-20',
				'end_date'     => '2027-04-02',
				'status'       => 'active',
			)
		);
		$group = jlife_challenges_create_group( $this->u['organizer'], $newer, 'Second group' )['id'];
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $this->u['a'], $group ) );
		$this->set_now( '2026-12-20 18:00:00' );
		$this->assertSame( $newer, (int) jlife_challenges_participant_campaign( $this->u['a'] )['campaign']['id'], 'the newer campaign is now current' );
		$this->assertTrue( jlife_challenges_can_write_entry( $this->u['a'], $this->campaign ), 'the first campaign is still writable' );

		$retry = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) );
		$this->assertSame( 200, $retry->get_status(), wp_json_encode( $retry->get_data() ) );
		$this->assertTrue( $retry->get_data()['replayed'] );
		$this->assertNull( $retry->get_data()['day'] );
		$this->assertSame( $first['receipt'], $retry->get_data()['receipt'] );
		$this->assertTrue( $retry->get_data()['current']['current'] );
		$this->assertSame( 'day_changed', $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => $this->rid( 5 ) ) )->get_data()['code'] );
	}

	/**
	 * A replay returns the original outcome and receipt as first confirmed. `current` and `day` show what happened
	 * since: a later edit makes the writing not current, and a moderation makes the score not current.
	 */
	public function test_replay_after_a_later_edit_or_moderation() {
		global $wpdb;
		$a     = $this->sign_in( 'a' );
		$day   = $this->api( 'GET', 'today', array(), $a )->get_data();
		$first = $this->write( 'submit', $a, $day, $this->soap( 'first' ), array( 'request_id' => self::RID ) )->get_data();
		$this->assertTrue( $this->write( 'submit', $a, $day, $this->soap( 'first' ), array( 'request_id' => self::RID ) )->get_data()['current']['current'] );

		$this->write( 'submit', $a, $first['day'], $this->soap( 'edited' ) );
		$edit = $this->write( 'submit', $a, $day, $this->soap( 'first' ), array( 'request_id' => self::RID ) )->get_data();
		$this->assertSame( $first['receipt'], $edit['receipt'] );
		$this->assertSame( $first['result'], $edit['result'] );
		$this->assertFalse( $edit['current']['writing_current'] );
		$this->assertTrue( $edit['current']['score_current'], 'an edit keeps the day\'s point' );
		$this->assertStringContainsString( '(edited)', $edit['day']['reflection'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a reviewer removes the point.
		$wpdb->update(
			jlife_challenges_table( 'score_ledger' ),
			array(
				'points' => 0,
				'status' => 'removed_by_review',
			),
			array(
				'campaign_id' => $this->campaign,
				'user_id'     => $this->u['a'],
				'day_key'     => 'd001',
			)
		);
		$mod = $this->write( 'submit', $a, $day, $this->soap( 'first' ), array( 'request_id' => self::RID ) )->get_data();
		$this->assertSame( $first['result'], $mod['result'], 'the original outcome, as it was' );
		$this->assertFalse( $mod['current']['score_current'] );
		$this->assertSame( 'removed_by_review', $mod['day']['day_result']['status'] );
	}

	/**
	 * A failed replay-record insert undoes the whole write: no entry, no point, no record.
	 */
	public function test_failed_replay_record_undoes_the_write() {
		global $wpdb;
		$a      = $this->sign_in( 'a' );
		$day    = $this->api( 'GET', 'today', array(), $a )->get_data();
		$table  = $wpdb->usermeta;
		$break  = static function ( $query ) use ( $table ) {
			return 0 === strpos( ltrim( $query ), "INSERT INTO `{$table}`" ) && false !== strpos( $query, JLIFE_MOBILE_REPLAY_PREFIX ) ? 'INSERT INTO `jlife_no_such_table` (x) VALUES (1)' : $query;
		};
		$errors = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$r = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $errors );
		$this->assertSame( 503, $r->get_status() );
		$this->assertSame( 'not_saved', $r->get_data()['code'] );
		$this->assertNull( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' ) );
		$this->assertSame( 0, $this->rows( 'score_ledger', $this->u['a'] ) );
		$this->assertSame( array(), $this->replay_rows( $this->u['a'] ) );
	}

	/**
	 * When the database cannot confirm the transaction, the answer is save_uncertain, never success; a retry with the
	 * same request ID then shows what is stored.
	 */
	public function test_an_unconfirmed_commit_is_uncertain() {
		global $wpdb;
		$a      = $this->sign_in( 'a' );
		$day    = $this->api( 'GET', 'today', array(), $a )->get_data();
		$break  = static function ( $query ) {
			return 'RELEASE SAVEPOINT jlife_atomic' === trim( $query ) ? 'SELECT * FROM jlife_no_such_table' : $query;
		};
		$errors = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$r = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $errors );
		$this->assertSame( 503, $r->get_status() );
		$this->assertSame( 'save_uncertain', $r->get_data()['code'] );
		$this->assertArrayNotHasKey( 'receipt', (array) $r->get_data() );
		$retry = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) );
		$this->assertSame( 200, $retry->get_status() );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );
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

	/**
	 * The live-record limit is per participant, so a write with a request ID holds the participant's replay lock:
	 * while another write of any day holds it, the write waits and then answers busy, writing nothing. A write without
	 * a request ID does not need it.
	 */
	public function test_request_id_writes_take_the_participant_lock() {
		global $wpdb;
		$a     = $this->sign_in( 'a' );
		$day   = $this->api( 'GET', 'today', array(), $a )->get_data();
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name  = 'jlife_r_' . substr( hash( 'sha256', $wpdb->prefix . '|replay|' . $this->u['a'] ), 0, 40 );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ); // phpcs:ignore WordPress.DB
		try {
			$r = $this->write( 'draft', $a, $day, 'With an ID.', array( 'request_id' => self::RID ) );
			$this->assertSame( 409, $r->get_status() );
			$this->assertSame( 'busy', $r->get_data()['code'] );
			$this->assertNull( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' ) );
			$this->assertSame( 200, $this->write( 'draft', $a, $day, 'Without an ID.' )->get_status() );
		} finally {
			$other->close();
		}
	}

	/**
	 * A replay lookup or count that fails is not "none": nothing is written and the answer is not_saved.
	 */
	public function test_unreadable_replay_storage_writes_nothing() {
		global $wpdb;
		$a   = $this->sign_in( 'a' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();
		foreach ( array( 'ORDER BY umeta_id DESC LIMIT 1', 'meta_key LIKE' ) as $marker ) {
			$break  = static function ( $query ) use ( $marker, $wpdb ) {
				return false !== strpos( $query, $wpdb->usermeta ) && false !== strpos( $query, $marker ) ? 'SELECT * FROM jlife_no_such_table' : $query;
			};
			$errors = $wpdb->suppress_errors( true );
			add_filter( 'query', $break );
			$r = $this->write( 'submit', $a, $day, $this->soap(), array( 'request_id' => self::RID ) );
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $errors );
			$this->assertSame( 503, $r->get_status(), $marker );
			$this->assertSame( 'not_saved', $r->get_data()['code'], $marker );
			$this->assertNull( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' ), $marker );
			$this->assertSame( 0, $this->rows( 'score_ledger', $this->u['a'] ), $marker );
		}
	}

	/**
	 * A failed statement that carries reflection text reaches neither the error log, the output nor the answer; the
	 * log gets only a generic line.
	 */
	public function test_failed_sql_with_reflection_text_is_not_logged() {
		global $wpdb, $EZSQL_ERROR; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		$a        = $this->sign_in( 'a' );
		$day      = $this->api( 'GET', 'today', array(), $a )->get_data();
		$marker   = 'ZZPRIVATEMARKER' . wp_rand( 1000, 9999 );
		$break    = static function ( $query ) use ( $marker ) {
			// The first write that carries the text goes to a missing table; the failed SQL still holds the text.
			return false !== strpos( $query, $marker ) && preg_match( '/^\s*(INSERT|UPDATE)/i', $query ) ? preg_replace( '/`[^`]+`/', '`jlife_no_such_table`', $query, 1 ) : $query;
		};
		$log      = wp_tempnam( 'jlife-log' );
		$previous = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$shown    = $wpdb->show_errors( true );
		$before   = is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		add_filter( 'query', $break );
		ob_start();
		$r       = $this->write( 'submit', $a, $day, $this->soap( $marker ), array( 'request_id' => self::RID ) );
		$printed = ob_get_clean();
		remove_filter( 'query', $break );
		$wpdb->show_errors( $shown );
		ini_set( 'error_log', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$logged = (string) file_get_contents( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		unlink( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertSame( 503, $r->get_status() );
		$this->assertStringNotContainsString( $marker, wp_json_encode( $r->get_data() ) );
		$this->assertStringNotContainsString( $marker, $printed );
		$this->assertStringNotContainsString( $marker, $logged );
		$this->assertStringContainsString( 'SQL withheld', $logged );
		$this->assertSame( $before, is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0 ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		$this->assertFalse( $wpdb->suppress_errors, 'the setting is restored' );
	}
}
