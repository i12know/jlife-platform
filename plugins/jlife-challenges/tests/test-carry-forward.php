<?php
/**
 * Practice entries carry into the Marathon as drafts (#305,
 * docs/challenges-engine-design.md §3e and matrix §4p).
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test fixtures and assertions read the custom tables.

/**
 * Carry-forward tests.
 */
class Test_Carry_Forward extends JLife_Challenges_TestCase {

	/**
	 * The practice campaign.
	 *
	 * @var int
	 */
	private $pilot = 0;

	/**
	 * The official Marathon.
	 *
	 * @var int
	 */
	private $official = 0;

	/**
	 * People: me, peer, solo, newcomer.
	 *
	 * @var int[]
	 */
	private $p = array();

	/**
	 * Practice group IDs: friday, youth, dropped.
	 *
	 * @var int[]
	 */
	private $pg = array();

	/**
	 * Marathon group IDs made from friday and youth.
	 *
	 * @var int[]
	 */
	private $mg = array();

	/**
	 * Private photo folder for this test.
	 *
	 * @var string
	 */
	private $base = '';

	/**
	 * The story: two photo-accepting campaigns; "me" writes d001 (shared to all
	 * three practice groups, with a photo), d002 (private), d003 (a draft only);
	 * the practice closes, people and two of the three groups are rolled over.
	 * It is then Dec 20, Marathon Day 1.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->base = trailingslashit( get_temp_dir() ) . 'jlife-carry-' . wp_generate_password( 10, false );
		add_filter( 'jlife_challenges_photo_dir', array( $this, 'photo_base' ) );
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'status' => 'draft' ), array( 'id' => $this->campaign ) );
		$org = $this->u['organizer'];

		$this->set_now( '2026-11-29 04:00:00' );
		$this->pilot    = (int) jlife_challenges_create_pilot_campaign( $org )['campaign_id'];
		$this->official = (int) jlife_challenges_create_official_campaign( $org )['campaign_id'];
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'campaigns' ) . ' SET accepts_photos = 1 WHERE id IN (%d, %d)', $this->pilot, $this->official ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.

		$codes = array();
		foreach ( array( 'friday', 'youth', 'dropped' ) as $key ) {
			$g                = jlife_challenges_create_group( $org, $this->pilot, 'Group ' . $key );
			$this->pg[ $key ] = (int) $g['id'];
			$codes[ $key ]    = (string) $g['invite_code'];
		}
		foreach ( array( 'me', 'peer', 'solo', 'newcomer' ) as $who ) {
			$this->p[ $who ] = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		}
		foreach ( array( 'friday', 'youth', 'dropped' ) as $key ) {
			$this->assertIsInt( jlife_challenges_join_with_code( $this->p['me'], $codes[ $key ], 'adult' ) );
		}
		$this->assertIsInt( jlife_challenges_join_with_code( $this->p['peer'], $codes['friday'], 'adult' ) );
		$this->assertIsInt( jlife_challenges_enroll_solo( $this->p['solo'], $this->pilot, 'adult' ) );

		// Practice Day 1.
		$this->set_now( '2026-11-29 18:00:00' );
		wp_set_current_user( $this->p['me'] );
		$this->assertIsArray( jlife_challenges_photo_attach( $this->p['me'], $this->pilot, 'd001', $this->upload() ) );
		$this->submitted( 'me', 'd001', 'mine one', array( $this->pg['friday'], $this->pg['youth'], $this->pg['dropped'] ) );
		$this->submitted( 'peer', 'd001', 'peer one', array( $this->pg['friday'] ) );
		$this->submitted( 'solo', 'd001', 'solo one' );
		$this->set_now( '2026-11-30 18:00:00' );
		$this->submitted( 'me', 'd002', 'mine private' );
		$this->set_now( '2026-12-01 18:00:00' );
		$this->assertIsInt( jlife_challenges_save_draft( $this->p['me'], $this->pilot, 'd003', $this->text( 'never sent' ) ) );

		// Dec 14 close; Dec 15 rollover of people and of two groups.
		$this->set_now( '2026-12-14 18:00:00' );
		jlife_challenges_close_campaign( $org, $this->pilot );
		$this->set_now( '2026-12-15 18:00:00' );
		jlife_challenges_rollover_execute( $org, $this->pilot, $this->official );
		$this->assertIsInt( jlife_challenges_enroll_solo( $this->p['newcomer'], $this->official, 'adult' ) );
		$plan = trailingslashit( get_temp_dir() ) . 'jlife-plan-' . wp_generate_password( 8, false ) . '.csv';
		$this->assertIsArray( jlife_challenges_rollover_groups_write_plan( $org, $this->pilot, $this->official, $plan ) );
		$lines = array_filter( file( $plan ), fn( $line ) => 0 !== strpos( $line, 'g' . $this->pg['dropped'] . ',' ) );
		file_put_contents( $plan, implode( '', $lines ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$this->assertIsArray( jlife_challenges_rollover_groups_execute( $org, $this->pilot, $this->official, $plan ) );
		wp_delete_file( $plan );
		wp_delete_file( $plan . '.codes.csv' );
		$map = jlife_challenges_rollover_groups_map( $this->official );
		foreach ( array( 'friday', 'youth' ) as $key ) {
			$this->mg[ $key ] = $map[ 'g' . $this->pg[ $key ] ];
		}

		$this->set_now( '2026-12-20 18:00:00' );
		wp_set_current_user( $this->p['me'] );
	}

	/**
	 * Remove the private folder and the simulated request.
	 */
	public function tear_down() {
		remove_filter( 'jlife_challenges_photo_dir', array( $this, 'photo_base' ) );
		foreach ( (array) glob( $this->base . '/*/*' ) as $file ) {
			wp_delete_file( $file );
		}
		foreach ( array( 'jl_action', 'jl_day', 'jl_text', 'jl_share_groups', 'jl_fresh', '_jlife_soap' ) as $key ) {
			unset( $_POST[ $key ], $_REQUEST[ $key ] );
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Filter callback: where the photos go in tests.
	 *
	 * @return string
	 */
	public function photo_base() {
		return $this->base;
	}

	/**
	 * A text that passes the reflection rule.
	 *
	 * @param string $tag Marker.
	 * @return string
	 */
	private function text( $tag ) {
		return $this->soap( $tag ) . " Today Jesus showed me patience while I was reading quietly this early morning, so I will call my brother ($tag).";
	}

	/**
	 * One uploaded JPEG.
	 *
	 * @return array
	 */
	private function upload() {
		$path = trailingslashit( get_temp_dir() ) . 'jlife-up-' . wp_generate_password( 8, false );
		$im   = imagecreatetruecolor( 400, 300 );
		imagejpeg( $im, $path, 90 );
		imagedestroy( $im );
		return array(
			'tmp_name' => $path,
			'error'    => UPLOAD_ERR_OK,
		);
	}

	/**
	 * Submit a practice entry.
	 *
	 * @param string $who    Person.
	 * @param string $day    Day.
	 * @param string $tag    Text marker.
	 * @param int[]  $groups Boxes ticked.
	 */
	private function submitted( $who, $day, $tag, $groups = array() ) {
		$r = jlife_challenges_save_and_share( $this->p[ $who ], $this->pilot, $day, $this->text( $tag ), $groups );
		$this->assertTrue( $r['passes'] );
	}

	/**
	 * Open a Marathon day as a screen does.
	 *
	 * @param string      $who Person.
	 * @param string|null $day Day.
	 * @return array|null The person's Marathon entry.
	 */
	private function open_day( $who = 'me', $day = 'd001' ) {
		wp_set_current_user( $this->p[ $who ] );
		return jlife_challenges_screen_day_view( $this->p[ $who ], $day )['entry'];
	}

	/**
	 * Every saved Marathon row and photo file.
	 *
	 * @return array
	 */
	private function saved_state() {
		global $wpdb;
		$state = array();
		foreach ( array( 'soap_entries', 'photos', 'group_shares', 'score_ledger' ) as $table ) {
			$state[ $table ] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( $table ) . ' WHERE campaign_id = %d ORDER BY id', $this->official ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
		}
		$state['files'] = $this->sorted( (array) glob( $this->base . '/*/*' ) );
		return $state;
	}

	/**
	 * The form from a page that restored device writing (jl_fresh), a photo chosen too.
	 *
	 * @param string $action draft or submit.
	 * @return array Page state.
	 */
	private function post_stale_form( $action ) {
		wp_set_current_user( $this->p['me'] );
		$view                 = jlife_challenges_screen_day_view( $this->p['me'], 'd001' );
		$_POST['jl_action']   = $action;
		$_POST['jl_text']     = $this->text( 'stale' );
		$_POST['jl_fresh']    = '1';
		$_POST['jl_day']      = 'd001';
		$_POST['jl_campaign'] = (string) $this->official;
		$_POST['_jlife_soap'] = wp_create_nonce( 'jlife_soap_' . $this->official . '_d001' );
		$_FILES['jl_photo']   = $this->upload();
		$state                = jlife_challenges_process_soap_request( $this->p['me'], $view, 'soap' );
		unset( $_POST['jl_action'], $_POST['jl_fresh'], $_FILES['jl_photo'] );
		return $state;
	}

	/**
	 * Give a submitted practice day a photo, as the story's d001 has.
	 *
	 * @param string $day  Day key.
	 * @param string $when A time on that practice day.
	 */
	private function submitted_source_photo( $day, $when ) {
		global $wpdb;
		$this->set_now( $when );
		wp_set_current_user( $this->p['me'] );
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'status' => 'active' ), array( 'id' => $this->pilot ) );
		$got = jlife_challenges_photo_attach( $this->p['me'], $this->pilot, $day, $this->upload() );
		$this->assertIsArray( $got, is_wp_error( $got ) ? $got->get_error_code() : '' );
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'status' => 'closed' ), array( 'id' => $this->pilot ) );
	}

	/**
	 * Count rows of a table in the Marathon.
	 *
	 * @param string $table Short name.
	 * @return int
	 */
	private function official_rows( $table ) {
		return jlife_challenges_close_count( $table, $this->official );
	}

	/**
	 * Sorted copy.
	 *
	 * @param int[] $ids IDs.
	 * @return int[]
	 */
	private function sorted( $ids ) {
		sort( $ids );
		return array_values( $ids );
	}

	/**
	 * The text and the mapped groups come over; the unmapped group stays unticked.
	 */
	public function test_carried_text_and_pre_ticked_groups() {
		$view = jlife_challenges_screen_day_view( $this->p['me'] );
		$this->assertSame( 'd001', $view['day_key'] );
		$this->assertSame( $this->text( 'mine one' ), $view['entry']['body'] );
		$this->assertSame( 'draft', $view['entry']['status'] );
		$this->assertSame( $this->sorted( array_values( $this->mg ) ), $this->sorted( jlife_challenges_carried_ticks( $view['entry'] ) ) );

		$state = jlife_challenges_process_soap_request( $this->p['me'], $view, 'today' );
		$html  = jlife_challenges_today_body( $view, $state );
		$this->assertStringContainsString( 'data-carried="untouched"', $html );
		$this->assertStringContainsString( 'jl-carried-note', $html );
		$this->assertSame( 2, substr_count( $html, "checked='checked'" ) );
		foreach ( $this->mg as $id ) {
			$this->assertStringContainsString( 'value="' . $id . '" checked', $html );
		}
	}

	/**
	 * A mapped group the person left in the Marathon is not ticked.
	 */
	public function test_a_left_group_is_not_ticked() {
		$this->assertTrue( jlife_challenges_leave_group( $this->p['me'], $this->mg['youth'] ) );
		$this->assertSame( array( $this->mg['friday'] ), jlife_challenges_carried_ticks( $this->open_day() ) );
	}

	/**
	 * A post the person removed, or an organizer hid, ticks nothing.
	 */
	public function test_removed_and_hidden_posts_tick_nothing() {
		global $wpdb;
		$t = jlife_challenges_table( 'group_shares' );
		$wpdb->update(
			$t,
			array( 'status' => 'removed' ),
			array(
				'user_id'  => $this->p['me'],
				'group_id' => $this->pg['youth'],
			)
		);
		$wpdb->update(
			$t,
			array( 'status' => 'hidden' ),
			array(
				'user_id'  => $this->p['me'],
				'group_id' => $this->pg['friday'],
			)
		);
		$entry = $this->open_day();
		$this->assertSame( $this->text( 'mine one' ), $entry['body'] );
		$this->assertSame( array(), jlife_challenges_carried_ticks( $entry ) );
	}

	/**
	 * A private entry is carried with no box ticked; a practice draft is not carried.
	 */
	public function test_private_entry_carried_unticked_and_practice_drafts_not() {
		$this->set_now( '2026-12-22 18:00:00' );
		$entry = $this->open_day( 'me', 'd002' );
		$this->assertSame( $this->text( 'mine private' ), $entry['body'] );
		$this->assertSame( array(), jlife_challenges_carried_ticks( $entry ) );
		$this->assertNull( $this->open_day( 'me', 'd003' ) );
	}

	/**
	 * The draft's photo is its own: removing it leaves the practice photo.
	 */
	public function test_photo_copy_is_independent() {
		$source = jlife_challenges_day_photo( $this->p['me'], $this->pilot, 'd001' );
		$this->open_day();
		$copy = jlife_challenges_day_photo( $this->p['me'], $this->official, 'd001' );
		$this->assertNotNull( $copy );
		$this->assertNotSame( $source['id'], $copy['id'] );
		$this->assertNotSame( $source['file'], $copy['file'] );
		$this->assertSame( md5_file( jlife_challenges_photo_path( $source['file'] ) ), md5_file( jlife_challenges_photo_path( $copy['file'] ) ) );
		$this->assertNull( jlife_challenges_photo_file_for( $this->p['peer'], (int) $copy['id'] ) );

		$this->assertTrue( jlife_challenges_photo_remove( $this->p['me'], $this->official, 'd001' ) );
		$this->assertFileExists( jlife_challenges_photo_path( $source['file'] ) );
		$this->assertNotNull( jlife_challenges_day_photo( $this->p['me'], $this->pilot, 'd001' ) );
		// Removed from the draft, not offered again.
		$this->open_day();
		$this->assertNull( jlife_challenges_day_photo( $this->p['me'], $this->official, 'd001' ) );
	}

	/**
	 * A photo-only practice entry carries its photo; a campaign without photos gets nothing.
	 */
	public function test_photo_only_entries_and_photos_off() {
		global $wpdb;
		$wpdb->update(
			jlife_challenges_table( 'soap_entries' ),
			array( 'body' => '' ),
			array(
				'user_id'     => $this->p['me'],
				'campaign_id' => $this->pilot,
				'day_key'     => 'd001',
			)
		);
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'accepts_photos' => 0 ), array( 'id' => $this->official ) );
		$this->assertNull( $this->open_day() );
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'accepts_photos' => 1 ), array( 'id' => $this->official ) );
		$this->assertSame( '', $this->open_day()['body'] );
		$this->assertNotNull( jlife_challenges_day_photo( $this->p['me'], $this->official, 'd001' ) );
	}

	/**
	 * A photo-only carry whose photo copy fails removes only its own untouched placeholder (P1A review). Writing saved
	 * to that row in the meantime, by another tab or the participant API, keeps its text and its point.
	 */
	public function test_failed_photo_copy_never_deletes_saved_writing() {
		global $wpdb;
		$entries = jlife_challenges_table( 'soap_entries' );
		$wpdb->update(
			$entries,
			array( 'body' => '' ),
			array(
				'user_id'     => $this->p['me'],
				'campaign_id' => $this->pilot,
				'day_key'     => 'd001',
			)
		);
		$source = jlife_challenges_day_photo( $this->p['me'], $this->pilot, 'd001' );
		wp_delete_file( jlife_challenges_photo_path( $source['thumb'] ) ); // The source still counts as a photo, but its copy now fails.

		// Nobody else writes: the placeholder goes, and the next view tries again.
		$this->assertNull( $this->open_day() );
		$this->assertSame( 0, $this->official_rows( 'soap_entries' ) );

		// Another writer saves and scores this day between the placeholder and its cleanup.
		$me      = $this->p['me'];
		$text    = $this->text( 'confirmed' );
		$cid     = $this->official;
		$done    = false;
		$between = static function ( $query ) use ( $entries, $me, $cid, $text, &$done ) {
			if ( ! $done && 0 === strpos( ltrim( $query ), "DELETE FROM {$entries} WHERE id =" ) ) {
				$done = true;
				jlife_challenges_submit( $me, $cid, 'd001', $text );
			}
			return $query;
		};
		add_filter( 'query', $between );
		$this->open_day();
		remove_filter( 'query', $between );
		$this->assertTrue( $done, 'the cleanup ran after the other save' );
		$entry = jlife_challenges_find_entry( $me, $cid, 'd001' );
		$this->assertIsArray( $entry, 'the saved row is not deleted' );
		$this->assertSame( $text, $entry['body'] );
		$this->assertSame( 'submitted', $entry['status'] );
		$this->assertSame( 'earned', jlife_challenges_ledger_row( $cid, $me, 'd001' )['status'] );
	}

	/**
	 * While the entry guard is on, the carried draft is made under the day's lock: if another writer holds it, the
	 * page shows without carrying, and the next view carries.
	 */
	public function test_carry_waits_for_the_day_lock_when_the_guard_is_on() {
		add_filter( 'jlife_challenges_entry_guard', '__return_true' );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name  = jlife_challenges_entry_lock_name( $this->p['me'], $this->official, 'd001' );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		try {
			$this->assertNull( $this->open_day() );
			$this->assertSame( 0, $this->official_rows( 'soap_entries' ) );
		} finally {
			$other->close();
		}
		$this->assertStringContainsString( '(mine one)', $this->open_day()['body'] );
	}

	/**
	 * Nothing the person already has for the day is touched, even an empty row.
	 */
	public function test_existing_marathon_writing_is_never_overwritten() {
		jlife_challenges_save_draft( $this->p['me'], $this->official, 'd001', 'My new words.' );
		$entry = $this->open_day();
		$this->assertSame( 'My new words.', $entry['body'] );
		$this->assertFalse( jlife_challenges_is_carried_draft( $entry ) );
		$this->assertNull( jlife_challenges_day_photo( $this->p['me'], $this->official, 'd001' ) );

		jlife_challenges_save_draft( $this->p['peer'], $this->official, 'd001', '' );
		$this->assertSame( '', $this->open_day( 'peer' )['body'] );

		$this->assertIsArray( jlife_challenges_submit( $this->p['solo'], $this->official, 'd001', $this->text( 'marathon' ) ) );
		$this->assertSame( $this->text( 'marathon' ), $this->open_day( 'solo' )['body'] );
	}

	/**
	 * A form post is the person's own writing on its way: no draft is made for it.
	 */
	public function test_a_form_post_does_not_carry() {
		$_POST['jl_action'] = 'submit';
		$this->assertNull( $this->open_day() );
		$this->assertSame( 0, $this->official_rows( 'soap_entries' ) );
	}

	/**
	 * Reopening changes nothing and makes no second row or photo; a cleared draft stays cleared.
	 */
	public function test_no_duplicate_on_reopen() {
		$first = $this->open_day();
		$this->assertSame( $first, $this->open_day() );
		$this->assertFalse( jlife_challenges_carry_forward( $this->p['me'], jlife_challenges_get_campaign( $this->official ), 'd001' ) );
		$this->assertSame( 1, $this->official_rows( 'soap_entries' ) );
		$this->assertSame( 1, $this->official_rows( 'photos' ) );
		jlife_challenges_save_draft( $this->p['me'], $this->official, 'd001', '' );
		$this->assertSame( '', $this->open_day()['body'] );
	}

	/**
	 * Before Submit: no share, point or audit row, and nothing in the organizer's daily view.
	 */
	public function test_nothing_is_shared_scored_or_counted_before_submit() {
		global $wpdb;
		$audit = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'audit_log' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
		$this->open_day();
		$this->assertSame( 0, $this->official_rows( 'group_shares' ) );
		$this->assertSame( 0, $this->official_rows( 'score_ledger' ) );
		$this->assertSame( $audit, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'audit_log' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
		$status = fn() => array_column( jlife_challenges_daily_roster( $this->official, 'd001' ), 'status', 'user_id' )[ $this->p['me'] ];
		$this->assertSame( 'none', $status() );
		jlife_challenges_save_draft( $this->p['me'], $this->official, 'd001', 'Edited.' );
		$this->assertSame( 'draft', $status() );
	}

	/**
	 * Submit shares to the ticked groups and scores the day under the normal rules.
	 */
	public function test_submit_shares_and_scores() {
		$entry = $this->open_day();
		$r     = jlife_challenges_save_and_share( $this->p['me'], $this->official, 'd001', $entry['body'], jlife_challenges_carried_ticks( $entry ) );
		$this->assertSame( 1, $r['points'] );
		$this->assertSame( 'shared', $r['share']['status'] );
		$this->assertSame( 2, $this->official_rows( 'group_shares' ) );
		$after = $this->open_day();
		$this->assertSame( 'submitted', $after['status'] );
		$this->assertSame( array(), jlife_challenges_carried_ticks( $after ) );
		$this->assertSame( '', $after['carried_ticks'] );
		// Replies and encouragements stay with the practice.
		$this->assertSame( 0, $this->official_rows( 'share_replies' ) + $this->official_rows( 'share_encouragements' ) );
	}

	/**
	 * Ticks the person changed are remembered (autosave and Save draft), and only their own groups.
	 */
	public function test_the_persons_ticks_are_remembered() {
		$entry   = $this->open_day();
		$request = new WP_REST_Request( 'POST', '/jlife/v1/soap/draft' );
		$request->set_body_params(
			array(
				'campaign_id'  => $this->official,
				'day_key'      => 'd001',
				'text'         => $entry['body'],
				'share_groups' => array( $this->mg['friday'], $this->g['g1'] ),
			)
		);
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( array( $this->mg['friday'] ), jlife_challenges_carried_ticks( $this->open_day() ) );

		// Save draft without JavaScript, every box unticked.
		$view                 = jlife_challenges_screen_day_view( $this->p['me'], 'd001' );
		$_POST['jl_action']   = 'draft';
		$_POST['jl_text']     = $entry['body'];
		$_POST['jl_day']      = 'd001';
		$_POST['jl_campaign'] = (string) $this->official;
		$_POST['_jlife_soap'] = wp_create_nonce( 'jlife_soap_' . $this->official . '_d001' );
		$this->assertSame( '', jlife_challenges_process_soap_request( $this->p['me'], $view, 'today' )['error'] );
		unset( $_POST['jl_action'] );
		$this->assertSame( array(), jlife_challenges_carried_ticks( $this->open_day() ) );
	}

	/**
	 * The database wins: once the day has a record, writing that was only on the device
	 * is refused over REST and by the form, and the refusal writes nothing.
	 */
	public function test_device_writing_is_refused_once_the_day_has_a_record() {
		$this->open_day();
		$states = array(
			'carried, untouched' => function () {},
			'edited'             => function () {
				// An ordinary save, without the flag, still edits the record.
				$this->assertSame( 200, $this->autosave( 'me', 'd001', 'Changed here.' ) );
				$this->assertSame( 'Changed here.', $this->open_day()['body'] );
			},
			'cleared'            => function () {
				$this->assertSame( 200, $this->autosave( 'me', 'd001', '' ) );
				$this->assertSame( '', $this->open_day()['body'] );
			},
			'submitted'          => function () {
				jlife_challenges_save_and_share( $this->p['me'], $this->official, 'd001', $this->text( 'sent' ), array() );
			},
		);
		foreach ( $states as $label => $make ) {
			$make();
			$before = $this->saved_state();
			$this->assertSame( 409, $this->autosave( 'me', 'd001', 'Written offline.', array( 'fresh' => true ) ), $label );
			foreach ( array( 'draft', 'submit' ) as $action ) {
				$state = $this->post_stale_form( $action );
				$this->assertStringContainsString( 'stale=1', $state['redirect'], $label . ' ' . $action );
				$this->assertSame( '', $state['error'], $label . ' ' . $action );
			}
			$this->assertSame( $before, $this->saved_state(), $label );
		}
	}

	/**
	 * With no record for the day there is nothing to protect: the writing is saved.
	 */
	public function test_device_writing_is_saved_when_the_day_has_no_record() {
		$this->assertNull( $this->open_day( 'newcomer' ) );
		$this->assertSame( 200, $this->autosave( 'newcomer', 'd001', 'Written offline.', array( 'fresh' => true ) ) );
		$this->assertSame( 'Written offline.', $this->open_day( 'newcomer' )['body'] );
	}

	/**
	 * A carried draft posted to a group before any writing keeps its text and both photos
	 * when stale device writing arrives afterwards: before the day and once it is open.
	 */
	public function test_a_refused_device_save_keeps_the_photos_of_a_shared_carried_draft() {
		$this->submitted_source_photo( 'd002', '2026-11-30 18:00:00' );
		$this->read_ahead();
		$entry = $this->open_day();
		$this->assertIsInt( jlife_challenges_share( $this->p['me'], (int) $entry['id'], $this->mg['friday'] ) );
		$this->assertSame( array( 'scheduled' ), $this->share_statuses() );
		$before = $this->saved_state();
		$this->assertCount( 2, $before['photos'], 'the draft photo and the share copy' );
		$this->assertSame( 409, $this->autosave( 'me', 'd001', 'Written offline.', array( 'fresh' => true ) ) );
		$this->assertSame( $before, $this->saved_state() );

		// Day open: a second day, carried at day-open and posted at once.
		$this->set_now( '2026-12-21 18:00:00' );
		$entry = $this->open_day( 'me', 'd002' );
		$this->assertIsInt( jlife_challenges_share( $this->p['me'], (int) $entry['id'], $this->mg['friday'] ) );
		$before = $this->saved_state();
		$this->assertSame( 409, $this->autosave( 'me', 'd002', 'Written offline.', array( 'fresh' => true ) ) );
		$this->assertSame( $before, $this->saved_state() );
	}

	/**
	 * The page says a record exists, and says when a device save was refused.
	 */
	public function test_the_page_marks_a_saved_record_and_reports_a_refusal() {
		wp_set_current_user( $this->p['newcomer'] );
		$none = jlife_challenges_screen_day_view( $this->p['newcomer'], 'd001' );
		$this->assertStringNotContainsString( 'data-entry=', jlife_challenges_render_soap_panel_parts( $none )['writing'] );
		wp_set_current_user( $this->p['me'] );
		$view = jlife_challenges_screen_day_view( $this->p['me'], 'd001' );
		$this->assertStringContainsString( 'data-entry="1"', jlife_challenges_render_soap_panel_parts( $view )['writing'] );

		$_GET['stale'] = '1';
		$flags         = jlife_challenges_return_flags();
		unset( $_GET['stale'] );
		$this->assertStringContainsString( 'This reflection was not saved', jlife_challenges_render_soap_feedback( $view, array( 'flags' => $flags ) ) );
		$this->assertStringNotContainsString( 'This reflection was not saved', jlife_challenges_render_soap_feedback( $view, array() ) );
	}

	/**
	 * Each person gets only their own words; someone new to the Marathon gets nothing.
	 */
	public function test_nobody_gets_another_persons_entry() {
		$this->assertSame( $this->text( 'peer one' ), $this->open_day( 'peer' )['body'] );
		$this->assertSame( $this->text( 'solo one' ), $this->open_day( 'solo' )['body'] );
		$this->assertNull( $this->open_day( 'newcomer' ) );
		$this->set_now( '2026-12-22 18:00:00' );
		$this->assertNull( $this->open_day( 'peer', 'd002' ), 'me wrote Day 2; peer did not' );
		$this->assertNull( jlife_challenges_day_photo( $this->p['peer'], $this->official, 'd001' ) );
	}

	/**
	 * No draft before the day opens, from a campaign no rollover recorded, or after leaving the practice.
	 */
	public function test_when_nothing_is_carried() {
		global $wpdb;
		$this->set_now( '2026-12-19 18:00:00' );
		$this->assertFalse( jlife_challenges_carry_forward( $this->p['me'], jlife_challenges_get_campaign( $this->official ), 'd001' ) );
		$this->set_now( '2026-12-20 18:00:00' );

		$wpdb->update(
			jlife_challenges_table( 'enrollments' ),
			array( 'status' => 'removed' ),
			array(
				'user_id'     => $this->p['solo'],
				'campaign_id' => $this->pilot,
			)
		);
		$this->assertNull( $this->open_day( 'solo' ) );

		$wpdb->delete( jlife_challenges_table( 'audit_log' ), array( 'action' => 'campaign_rollover' ) );
		$this->assertNull( $this->open_day() );
	}

	/**
	 * Account deletion removes the carried draft and its photo copy.
	 */
	public function test_account_deletion_purges_the_draft_and_photo() {
		$this->open_day();
		$copy = jlife_challenges_day_photo( $this->p['me'], $this->official, 'd001' );
		$file = jlife_challenges_photo_path( $copy['file'] );
		$this->assertFileExists( $file );
		jlife_challenges_purge_user_data( $this->p['me'] );
		$this->assertFileDoesNotExist( $file );
		$this->assertNull( jlife_challenges_find_entry( $this->p['me'], $this->official, 'd001' ) );
		$this->assertSame( 0, $this->official_rows( 'photos' ) );
	}

	// ----- Reading ahead before Day 1 (#433) ---------------------------------

	/**
	 * Before Day 1 (the Marathon is upcoming), with "me" the starter of the carried
	 * Friday group (two people) and still an ordinary member of the carried Youth group.
	 *
	 * @param string $now UTC time.
	 */
	private function read_ahead( $now = '2026-12-19 18:00:00' ) {
		$this->set_now( $now );
		$this->member_row( 'me', 'friday', array( 'role' => 'starter' ) );
		wp_set_current_user( $this->p['me'] );
	}

	/**
	 * Change one Marathon group membership.
	 *
	 * @param string $who   Person.
	 * @param string $group friday or youth.
	 * @param array  $set   Columns.
	 */
	private function member_row( $who, $group, $set ) {
		global $wpdb;
		$wpdb->update(
			jlife_challenges_table( 'group_members' ),
			$set,
			array(
				'group_id' => $this->mg[ $group ],
				'user_id'  => $this->p[ $who ],
			)
		);
	}

	/**
	 * One autosave through REST, as the signed-in person.
	 *
	 * @param string $who   Person.
	 * @param string $day   Day.
	 * @param string $text  Text.
	 * @param array  $extra share_groups, fresh.
	 * @return int HTTP status.
	 */
	private function autosave( $who, $day, $text, $extra = array() ) {
		wp_set_current_user( $this->p[ $who ] );
		$request = new WP_REST_Request( 'POST', '/jlife/v1/soap/draft' );
		$request->set_body_params(
			array_merge(
				array(
					'campaign_id' => $this->official,
					'day_key'     => $day,
					'text'        => $text,
				),
				$extra
			)
		);
		return rest_do_request( $request )->get_status();
	}

	/**
	 * The rows that must not appear from viewing: shares, points, queued reminders.
	 *
	 * @return int
	 */
	private function published_rows() {
		return $this->official_rows( 'group_shares' ) + $this->official_rows( 'score_ledger' ) + $this->official_rows( 'reminder_sends' );
	}

	/**
	 * The status of every Marathon share row.
	 *
	 * @return string[]
	 */
	private function share_statuses() {
		global $wpdb;
		return (array) $wpdb->get_col( $wpdb->prepare( 'SELECT status FROM ' . jlife_challenges_table( 'group_shares' ) . ' WHERE campaign_id = %d ORDER BY id', $this->official ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	}

	/**
	 * The starter gets the text, photo and group mapping before Day 1; only the started group is shown.
	 */
	public function test_a_starter_gets_the_draft_before_day_1() {
		$this->read_ahead();
		$view = jlife_challenges_screen_day_view( $this->p['me'], 'd001' );
		$this->assertSame( 'active', $view['state'] );
		$this->assertTrue( $view['ahead'] );
		$this->assertSame( $this->text( 'mine one' ), $view['entry']['body'] );
		$this->assertSame( 'draft', $view['entry']['status'] );
		$this->assertTrue( jlife_challenges_is_carried_draft( $view['entry'] ) );
		$this->assertSame( $this->sorted( array_values( $this->mg ) ), $this->sorted( jlife_challenges_carried_ticks( $view['entry'] ) ) );
		$this->assertSame( array( $this->mg['friday'] ), array_column( $view['share_groups'], 'id' ) );
		$this->assertNotNull( jlife_challenges_day_photo( $this->p['me'], $this->official, 'd001' ) );
		$this->assertSame( 1, $this->official_rows( 'photos' ) );
		$this->assertSame( 0, $this->published_rows() );

		$html = jlife_challenges_today_body( $view, jlife_challenges_process_soap_request( $this->p['me'], $view, 'soap' ) );
		$this->assertStringContainsString( 'jl-ahead-note', $html );
		$this->assertStringContainsString( 'jl-carried-note', $html );
		$this->assertStringContainsString( 'value="' . $this->mg['friday'] . '"', $html );
		$this->assertStringNotContainsString( 'value="' . $this->mg['youth'] . '"', $html );
	}

	/**
	 * Another day brings its own practice text; a private one ticks nothing.
	 */
	public function test_a_starter_gets_another_carried_day_before_it_opens() {
		$this->read_ahead();
		$entry = $this->open_day( 'me', 'd002' );
		$this->assertSame( $this->text( 'mine private' ), $entry['body'] );
		$this->assertSame( array(), jlife_challenges_carried_ticks( $entry ) );
		$this->assertSame( 0, $this->published_rows() );
	}

	/**
	 * A draft carried early is still pre-ticked for every mapped group when the day opens.
	 */
	public function test_an_early_draft_is_still_pre_ticked_when_the_day_opens() {
		$this->read_ahead();
		$this->open_day();
		$this->set_now( '2026-12-20 18:00:00' );
		$view = jlife_challenges_screen_day_view( $this->p['me'], 'd001' );
		$this->assertFalse( $view['ahead'] );
		$this->assertTrue( jlife_challenges_is_carried_draft( $view['entry'] ) );
		$this->assertSame( $this->sorted( array_values( $this->mg ) ), $this->sorted( jlife_challenges_carried_ticks( $view['entry'] ) ) );
		$this->assertCount( 2, $view['share_groups'] );
		$this->assertSame( 1, $this->official_rows( 'soap_entries' ) );
		$this->assertSame( 1, $this->official_rows( 'photos' ) );
		$this->assertSame( 0, $this->published_rows() );
	}

	/**
	 * Members, solo readers and newcomers get nothing before the day, by any route.
	 */
	public function test_only_a_starter_gets_a_draft_before_day_1() {
		$this->set_now( '2026-12-19 18:00:00' );
		$campaign = jlife_challenges_get_campaign( $this->official );
		foreach ( array( 'me', 'peer', 'solo', 'newcomer' ) as $who ) {
			wp_set_current_user( $this->p[ $who ] );
			$this->assertFalse( jlife_challenges_carry_forward( $this->p[ $who ], $campaign, 'd001' ), $who );
			$this->assertSame( 'unavailable', jlife_challenges_screen_day_view( $this->p[ $who ], 'd001' )['state'], $who );
			$this->assertNotSame( 200, $this->autosave( $who, 'd001', 'forged', array( 'share_groups' => array( $this->mg['friday'] ) ) ), $who );
			$this->assertWPError( jlife_challenges_save_and_share( $this->p[ $who ], $this->official, 'd001', $this->text( 'forged' ), array( $this->mg['friday'] ) ) );
		}
		wp_set_current_user( 0 );
		$this->assertFalse( jlife_challenges_carry_forward( 0, $campaign, 'd001' ) );
		$this->assertSame( 0, $this->official_rows( 'soap_entries' ) );
		$this->assertSame( 0, $this->official_rows( 'photos' ) );
		$this->assertSame( 0, $this->published_rows() );
	}

	/**
	 * A starter who no longer qualifies gets no new draft.
	 */
	public function test_a_starter_who_lost_eligibility_gets_no_draft() {
		$this->read_ahead();
		$campaign = jlife_challenges_get_campaign( $this->official );
		$cases    = array(
			'group of one'     => array( 'peer', array( 'status' => 'left' ), array( 'status' => 'active' ) ),
			'no longer starts' => array( 'me', array( 'role' => 'member' ), array( 'role' => 'starter' ) ),
			'membership ended' => array( 'me', array( 'status' => 'left' ), array( 'status' => 'active' ) ),
		);
		foreach ( $cases as $label => $case ) {
			list( $who, $lost, $back ) = $case;
			$this->member_row( $who, 'friday', $lost );
			$this->assertFalse( jlife_challenges_carry_forward( $this->p['me'], $campaign, 'd001' ), $label );
			$this->assertSame( 'unavailable', jlife_challenges_screen_day_view( $this->p['me'], 'd001' )['state'], $label );
			$this->member_row( $who, 'friday', $back );
		}
		$this->assertTrue( jlife_challenges_disable_group( $this->u['organizer'], $this->mg['friday'] ) );
		$this->assertFalse( jlife_challenges_carry_forward( $this->p['me'], $campaign, 'd001' ) );
		$this->assertSame( 0, $this->official_rows( 'soap_entries' ) );
		$this->assertSame( 0, $this->official_rows( 'photos' ) );
	}

	/**
	 * Losing the right afterwards keeps the carried draft: even a late "fresh" autosave cannot empty it.
	 */
	public function test_a_refused_save_leaves_an_early_draft_alone() {
		$this->read_ahead();
		$before = $this->open_day();
		$this->member_row( 'me', 'friday', array( 'role' => 'member' ) );
		$this->assertNotSame( 200, $this->autosave( 'me', 'd001', 'Written offline.', array( 'fresh' => true ) ) );
		$this->assertNotSame( 200, $this->autosave( 'me', 'd001', 'Edited.', array( 'share_groups' => array() ) ) );
		$this->assertSame( $before, jlife_challenges_find_entry( $this->p['me'], $this->official, 'd001' ) );
		$this->assertSame( 1, $this->official_rows( 'photos' ) );
		$this->set_now( '2026-12-20 18:00:00' );
		$this->assertSame( $this->text( 'mine one' ), $this->open_day()['body'] );
	}

	/**
	 * An existing row wins; a missing or unsubmitted source carries nothing.
	 */
	public function test_an_existing_row_or_no_submitted_source_before_day_1() {
		$this->read_ahead();
		$this->assertNull( $this->open_day( 'me', 'd003' ), 'the source is a draft only' );
		$this->assertNull( $this->open_day( 'me', 'd004' ), 'there is no source' );
		jlife_challenges_ensure_entry( $this->p['me'], $this->official, 'd001' );
		$entry = $this->open_day();
		$this->assertSame( '', $entry['body'] );
		$this->assertFalse( jlife_challenges_is_carried_draft( $entry ) );
		$this->assertSame( 0, $this->official_rows( 'photos' ) );
	}

	/**
	 * Repeated views and a second request winning the race make one row and one photo.
	 */
	public function test_repeated_and_concurrent_views_before_day_1() {
		global $wpdb;
		$this->read_ahead();
		$first = $this->open_day();
		$this->assertSame( $first, $this->open_day() );
		$this->assertFalse( jlife_challenges_carry_forward( $this->p['me'], jlife_challenges_get_campaign( $this->official ), 'd001' ) );
		$this->assertSame( 1, $this->official_rows( 'soap_entries' ) );
		$this->assertSame( 1, $this->official_rows( 'photos' ) );

		// Another request inserts d002 between this one's look and its insert.
		$table = jlife_challenges_table( 'soap_entries' );
		$raced = false;
		$race  = function ( $query ) use ( &$raced, $table ) {
			if ( ! $raced && 0 === strpos( $query, "INSERT IGNORE INTO {$table}" ) ) {
				$raced = true;
				jlife_challenges_ensure_entry( $this->p['me'], $this->official, 'd002' );
			}
			return $query;
		};
		add_filter( 'query', $race );
		$made = jlife_challenges_carry_forward( $this->p['me'], jlife_challenges_get_campaign( $this->official ), 'd002' );
		remove_filter( 'query', $race );
		$this->assertTrue( $raced );
		$this->assertFalse( $made );
		$this->assertSame( '', jlife_challenges_find_entry( $this->p['me'], $this->official, 'd002' )['body'] );
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $table . ' WHERE campaign_id = %d', $this->official ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
		$this->assertSame( 1, $this->official_rows( 'photos' ) );
	}

	/**
	 * Draft saves while reading ahead keep the ticks of the group the form does not show,
	 * and remember an untick of the group it does show.
	 */
	public function test_draft_saves_before_the_day_keep_the_hidden_groups_tick() {
		$this->read_ahead();
		$entry = $this->open_day();

		// An autosave that changes nothing leaves the draft untouched.
		$this->assertSame( 200, $this->autosave( 'me', 'd001', $entry['body'], array( 'share_groups' => array( $this->mg['friday'] ) ) ) );
		$same = $this->open_day();
		$this->assertSame( $entry['carried_ticks'], $same['carried_ticks'] );
		$this->assertSame( '1', (string) $same['carried_untouched'] );

		// Unticking the started group stays unticked.
		$this->assertSame( 200, $this->autosave( 'me', 'd001', $entry['body'], array( 'share_groups' => array() ) ) );
		$this->assertSame( array( $this->mg['youth'] ), jlife_challenges_carried_ticks( $this->open_day() ) );

		// Save draft without JavaScript, ticking it again.
		$view                     = jlife_challenges_screen_day_view( $this->p['me'], 'd001' );
		$_POST['jl_action']       = 'draft';
		$_POST['jl_text']         = 'Edited before the day.';
		$_POST['jl_share_groups'] = array( (string) $this->mg['friday'] );
		$_POST['jl_day']          = 'd001';
		$_POST['jl_campaign']     = (string) $this->official;
		$_POST['_jlife_soap']     = wp_create_nonce( 'jlife_soap_' . $this->official . '_d001' );
		$this->assertSame( '', jlife_challenges_process_soap_request( $this->p['me'], $view, 'soap' )['error'] );
		unset( $_POST['jl_action'] );
		$this->assertSame( $this->sorted( array_values( $this->mg ) ), $this->sorted( jlife_challenges_carried_ticks( $this->open_day() ) ) );
		$this->assertSame( 0, $this->published_rows() );

		// Day open: the person can untick the member group like any other.
		$this->set_now( '2026-12-20 18:00:00' );
		$this->assertSame( $this->sorted( array_values( $this->mg ) ), $this->sorted( jlife_challenges_carried_ticks( $this->open_day() ) ) );
		$this->assertSame( 200, $this->autosave( 'me', 'd001', 'Edited before the day.', array( 'share_groups' => array() ) ) );
		$this->assertSame( array(), jlife_challenges_carried_ticks( $this->open_day() ) );
	}

	/**
	 * A draft save before the day cannot add a tick for a group the form does not show.
	 */
	public function test_a_forged_draft_save_adds_no_hidden_tick() {
		global $wpdb;
		$this->read_ahead();
		$this->open_day();
		$wpdb->update(
			jlife_challenges_table( 'soap_entries' ),
			array( 'carried_ticks' => (string) $this->mg['friday'] ),
			array(
				'user_id'     => $this->p['me'],
				'campaign_id' => $this->official,
				'day_key'     => 'd001',
			)
		);
		$this->assertSame( 200, $this->autosave( 'me', 'd001', 'Edited.', array( 'share_groups' => array( $this->mg['friday'], $this->mg['youth'], $this->g['g1'] ) ) ) );
		$this->assertSame( array( $this->mg['friday'] ), jlife_challenges_carried_ticks( $this->open_day() ) );
	}

	/**
	 * An early Submit earns one point, schedules the started group only, and ends the pre-ticks for good.
	 */
	public function test_an_early_submit_scores_once_and_schedules_the_started_group_only() {
		$this->read_ahead();
		$entry = $this->open_day();
		$r     = jlife_challenges_save_and_share( $this->p['me'], $this->official, 'd001', $entry['body'], array( $this->mg['friday'], $this->mg['youth'] ) );
		$this->assertSame( 1, $r['points'] );
		$this->assertSame( 'shared', $r['share']['results'][ $this->mg['friday'] ]['status'], 'the result word; the row is only scheduled' );
		$this->assertSame( 'jlife_schedule_starter_only', $r['share']['results'][ $this->mg['youth'] ]['code'] );
		$this->assertSame( array( 'scheduled' ), $this->share_statuses() );
		$this->assertSame( 1, $this->official_rows( 'score_ledger' ) );
		$this->assertSame( '', $this->open_day()['carried_ticks'] );
		$this->assertSame( array(), jlife_challenges_group_feed( $this->p['peer'], $this->mg['friday'] ) );

		$this->set_now( '2026-12-20 18:00:00' );
		jlife_challenges_release_due_shares();
		$after = $this->open_day();
		$this->assertSame( 'submitted', $after['status'] );
		$this->assertSame( array(), jlife_challenges_carried_ticks( $after ) );
		$this->assertSame( array( 'shared' ), $this->share_statuses(), 'released, and nothing is shared again when the day opens' );
		$this->assertSame( 1, $this->official_rows( 'score_ledger' ) );
		$this->assertCount( 1, jlife_challenges_group_feed( $this->p['peer'], $this->mg['friday'] ) );
		// The other group only by the person's own, explicit choice.
		$this->assertIsInt( jlife_challenges_share( $this->p['me'], (int) $after['id'], $this->mg['youth'] ) );
		$this->assertSame( 1, $this->official_rows( 'score_ledger' ) );
	}

	/**
	 * The early draft renders in Vietnamese with the read-ahead and carried notices.
	 */
	public function test_an_early_draft_page_in_vietnamese() {
		$this->read_ahead();
		$force = static fn() => 'vi';
		add_filter( 'determine_locale', $force, 99 );
		add_filter(
			'lang_dir_for_domain',
			static fn( $path, $domain ) => 'jlife-challenges' === $domain ? dirname( __DIR__ ) . '/languages/' : $path,
			10,
			2
		);
		unload_textdomain( 'jlife-challenges', true );
		$view = jlife_challenges_screen_day_view( $this->p['me'], 'd001' );
		$html = jlife_challenges_today_body( $view, jlife_challenges_process_soap_request( $this->p['me'], $view, 'soap' ) );
		remove_filter( 'determine_locale', $force, 99 );
		unload_textdomain( 'jlife-challenges', true );
		$this->assertStringContainsString( 'Đọc trước', $html );
		$this->assertStringContainsString( 'Đây là bài suy ngẫm bạn viết cho ngày này', $html );
		$this->assertStringContainsString( $this->text( 'mine one' ), $html );
	}
}
