<?php
/**
 * Daily reading reminders, part 2 (#63 Phase B): the send queue, the scheduler,
 * the sender, retries and the modes. Written before the feature.
 *
 * Mail is captured with a pre_wp_mail filter (nothing leaves the test), and the
 * clock is fixed through jlife_challenges_now. Campaign time is Pacific:
 * 14:00 UTC is 06:00 in December (PST) and 13:00 UTC is 06:00 in summer (PDT).
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- tests read the custom tables directly.

/**
 * Reminder send tests.
 */
class Test_Reminder_Sends extends Jlife_Challenges_TestCase {

	/**
	 * Messages "sent" by wp_mail: to, subject, message, headers.
	 *
	 * @var array[]
	 */
	private $sent = array();

	/**
	 * What the fake mail transport answers: true, false, or 'throw'.
	 *
	 * @var bool|string
	 */
	private $mail_result = true;

	/**
	 * Test-mode recipient list (lowercase addresses), or null for none defined.
	 *
	 * @var string[]|null
	 */
	private $test_list = null;

	/**
	 * Locale filter (vi tests).
	 *
	 * @var callable|null
	 */
	private $force = null;

	/**
	 * The reading-day fixtures need the studies plugin's functions, and the
	 * localization needs the auth plugin's helper. The challenges suite loads
	 * neither by default.
	 */
	public static function wpSetUpBeforeClass() {
		parent::wpSetUpBeforeClass();
		foreach ( array(
			'jlife_studies_get_reading_day' => 'jlife-studies/jlife-studies.php',
			'jlife_auth_in_locale'          => 'jlife-auth/jlife-auth.php',
		) as $fn => $file ) {
			if ( ! function_exists( $fn ) ) {
				require_once dirname( __DIR__, 2 ) . '/' . $file;
			}
		}
	}

	/**
	 * Consent for a, b and c, three reading days, and a captured mail transport.
	 */
	public function set_up() {
		parent::set_up();
		foreach ( array( 'a', 'b', 'c' ) as $n ) {
			jlife_challenges_record_consent( $this->u[ $n ], $this->campaign, 'test-version' );
		}
		$this->sent        = array();
		$this->mail_result = true;
		$this->test_list   = null;
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 5, 2 );
		add_filter( 'jlife_challenges_reminder_test_recipients', array( $this, 'filter_test_list' ) );
		update_option( 'jlife_reminders_mode', 'live' );
		delete_option( 'jlife_reminders_lock' );
		foreach ( array( 1, 2, 85 ) as $i ) {
			$this->make_reading_day( $i );
		}
	}

	/**
	 * Remove the fakes.
	 */
	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 5 );
		remove_filter( 'jlife_challenges_reminder_test_recipients', array( $this, 'filter_test_list' ) );
		if ( $this->force ) {
			remove_filter( 'determine_locale', $this->force, 99 );
			unload_textdomain( 'jlife-challenges', true );
		}
		remove_all_filters( 'jlife_challenges_reminder_include_devotional_body' );
		delete_option( 'jlife_reminders_mode' );
		delete_option( 'jlife_reminders_lock' );
		parent::tear_down();
	}

	/**
	 * Fake transport (the pre_wp_mail filter): record the message and answer as configured.
	 *
	 * @param null|bool $pre  Short-circuit value.
	 * @param array     $atts wp_mail arguments.
	 * @return bool
	 * @throws RuntimeException When the fake transport is set to throw.
	 */
	public function capture_mail( $pre, $atts ) {
		if ( 'throw' === $this->mail_result ) {
			throw new RuntimeException( 'boom to@example.test secret body' );
		}
		$this->sent[] = $atts;
		return (bool) $this->mail_result;
	}

	/**
	 * Filter callback for the test-mode list.
	 *
	 * @param string[] $addresses Addresses from the constant.
	 * @return string[]
	 */
	public function filter_test_list( $addresses ) {
		return null === $this->test_list ? $addresses : $this->test_list;
	}

	/**
	 * Create a reading-day post for the campaign's plan.
	 *
	 * @param int $i Day index.
	 */
	private function make_reading_day( $i ) {
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'jlife_reading_day',
				'post_status' => 'publish',
				'post_title'  => 'Day ' . $i,
			)
		);
		update_post_meta( $id, '_jlife_plan_id', 'rpl-life-and-teachings-of-jesus-2026' );
		update_post_meta( $id, '_jlife_day_id', jlife_challenges_day_key( $i ) );
		jlife_studies_put_json_meta(
			$id,
			'_jlife_reading_day',
			array(
				'day_id'   => jlife_challenges_day_key( $i ),
				'title'    => 'Jesus and Nicodemus | Jesus and John the Baptizer',
				'titles'   => array( 'Jesus and Nicodemus', 'Jesus and John the Baptizer' ),
				'passages' => array(
					array( 'display' => 'John 3:1-21' ),
					array( 'display' => 'John 3:22-4:3' ),
				),
				'i18n'     => array(
					'vi' => array(
						'title'    => 'Chúa Giê-xu và Ni-cô-đem | Chúa Giê-xu và Giăng Báp-tít',
						'passages' => array( 'Giăng 3:1-21', 'Giăng 3:22-4:3' ),
					),
				),
			)
		);
		jlife_studies_put_json_meta( $id, '_jlife_plan', array() );
	}

	/**
	 * Create a reading day with the given section titles (English, and optionally Vietnamese).
	 *
	 * @param int      $i  Day index.
	 * @param string[] $en English section titles.
	 * @param string[] $vi Vietnamese section titles, or none.
	 */
	private function make_titled_day( $i, $en, $vi = array() ) {
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'jlife_reading_day',
				'post_status' => 'publish',
				'post_title'  => 'Day ' . $i,
			)
		);
		update_post_meta( $id, '_jlife_plan_id', 'rpl-life-and-teachings-of-jesus-2026' );
		update_post_meta( $id, '_jlife_day_id', jlife_challenges_day_key( $i ) );
		$day = array(
			'day_id'   => jlife_challenges_day_key( $i ),
			'title'    => implode( ' | ', $en ),
			'titles'   => $en,
			'passages' => array( array( 'display' => 'John 1:1' ) ),
		);
		if ( $vi ) {
			$day['i18n'] = array( 'vi' => array( 'title' => implode( ' | ', $vi ) ) );
		}
		jlife_studies_put_json_meta( $id, '_jlife_reading_day', $day );
		jlife_studies_put_json_meta( $id, '_jlife_plan', array() );
	}

	/**
	 * Subject for a made-up day, in a language.
	 *
	 * @param int      $i      Day index.
	 * @param string[] $en     English titles.
	 * @param string[] $vi     Vietnamese titles.
	 * @param string   $locale en_US or vi.
	 * @return array Preview (subject, text, html).
	 */
	private function preview_titled( $i, $en, $vi, $locale ) {
		$this->use_catalogs();
		$this->make_titled_day( $i, $en, $vi );
		return jlife_challenges_reminder_preview( $this->campaign_row(), $i, $locale );
	}

	/**
	 * A single short section: the subject is unchanged.
	 */
	public function test_subject_single_section_is_unchanged() {
		$p = $this->preview_titled( 10, array( 'Jesus Teaches about Anger' ), array(), 'en_US' );
		$this->assertSame( 'Day 10: Jesus Teaches about Anger', $p['subject'] );
	}

	/**
	 * Several sections: the first title and a count; the body keeps all of them.
	 */
	public function test_subject_with_several_sections_shows_a_count_and_body_keeps_all() {
		$en = array( 'Jesus Teaches about Anger', 'Adultery', 'Divorce', 'Oaths', 'Retaliation' );
		$vi = array( 'Chúa Giê-xu dạy về sự giận dữ', 'Ngoại tình', 'Ly dị', 'Thề nguyền', 'Báo trả' );
		$p  = $this->preview_titled( 23, $en, $vi, 'en_US' );
		$this->assertSame( 'Day 23: Jesus Teaches about Anger (+4 more)', $p['subject'] );
		foreach ( $en as $t ) {
			$this->assertStringContainsString( $t, $p['text'] );
			$this->assertStringContainsString( $t, $p['html'] );
		}
		$pv = jlife_challenges_reminder_preview( $this->campaign_row(), 23, 'vi' );
		$this->assertSame( 'Ngày 23: Chúa Giê-xu dạy về sự giận dữ (+4 phần nữa)', $pv['subject'] );
		$this->assertStringContainsString( 'Báo trả', $pv['text'] );
		$this->assertStringContainsString( 'Báo trả', $pv['html'] );
	}

	/**
	 * A day with no Vietnamese titles falls back to the English ones in a Vietnamese email.
	 */
	public function test_vietnamese_subject_falls_back_to_english_titles() {
		$p = $this->preview_titled( 11, array( 'First Title', 'Second Title' ), array(), 'vi' );
		$this->assertSame( 'Ngày 11: First Title (+1 phần nữa)', $p['subject'] );
	}

	/**
	 * A long single title is cut at a word boundary with an ellipsis, multibyte-safe.
	 */
	public function test_long_title_is_cut_at_a_word_boundary() {
		$long = 'The Sermon on the Mount: Blessed Are the Poor in Spirit and Those Who Mourn and Hunger';
		$p    = $this->preview_titled( 12, array( $long ), array(), 'en_US' );
		$this->assertLessThanOrEqual( 70, mb_strlen( $p['subject'] ) );
		$this->assertStringEndsWith( '…', $p['subject'] );
		$title = substr( $p['subject'], strlen( 'Day 12: ' ), -strlen( '…' ) );
		$this->assertStringStartsWith( $title, $long );
		$this->assertSame( ' ', substr( $long, strlen( $title ), 1 ), 'cut where a word ended' );
		$this->assertStringContainsString( $long, $p['text'], 'the body keeps the full title' );

		$vi_long = 'Chúa Giê-xu giảng bài giảng trên núi: phước cho những kẻ có lòng khó khăn và những người than khóc';
		$pv      = $this->preview_titled( 13, array( 'x' ), array( $vi_long ), 'vi' );
		$this->assertLessThanOrEqual( 70, mb_strlen( $pv['subject'] ) );
		$this->assertStringEndsWith( '…', $pv['subject'] );
		$this->assertTrue( mb_check_encoding( $pv['subject'], 'UTF-8' ) );
	}

	/**
	 * Opt people in (English unless said).
	 *
	 * @param string[] $names Participant keys.
	 * @param string   $locale en_US or vi.
	 */
	private function opt_in( $names, $locale = 'en_US' ) {
		foreach ( $names as $n ) {
			$this->assertTrue( jlife_challenges_set_reminder( $this->u[ $n ], $this->u[ $n ], $this->campaign, true, $locale ) );
		}
	}

	/**
	 * Rows in the send log for the campaign, oldest first.
	 *
	 * @return array[]
	 */
	private function rows() {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'reminder_sends' ) . ' WHERE campaign_id = %d ORDER BY id', $this->campaign ), ARRAY_A );
	}

	/**
	 * One person's row for a day.
	 *
	 * @param string $name Participant key.
	 * @param string $day  Day key.
	 * @return array|null
	 */
	private function row_of( $name, $day = 'd001' ) {
		foreach ( $this->rows() as $r ) {
			if ( (int) $r['user_id'] === $this->u[ $name ] && $day === $r['day_key'] ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * Run one scheduler tick now.
	 */
	private function tick() {
		jlife_challenges_reminders_tick();
	}

	/**
	 * Addresses that received a message, sorted.
	 *
	 * @return string[]
	 */
	private function recipients_mailed() {
		$to = array();
		foreach ( $this->sent as $m ) {
			$to[] = is_array( $m['to'] ) ? $m['to'][0] : $m['to'];
		}
		sort( $to );
		return $to;
	}

	/**
	 * Email of a participant.
	 *
	 * @param string $name Participant key.
	 * @return string
	 */
	private function email( $name ) {
		return get_userdata( $this->u[ $name ] )->user_email;
	}

	/**
	 * Run Vietnamese and English catalogs from the repository (the suite loads the plugin outside WP_PLUGIN_DIR).
	 */
	private function use_catalogs() {
		add_filter(
			'lang_dir_for_domain',
			static fn( $path, $domain ) => 'jlife-challenges' === $domain ? dirname( __DIR__ ) . '/languages/' : $path,
			10,
			2
		);
		unload_textdomain( 'jlife-challenges', true );
		$this->force = static fn() => 'en_US';
		add_filter( 'determine_locale', $this->force, 99 );
	}

	/**
	 * Exactly one email per opted-in person per day, however many ticks run.
	 */
	public function test_one_email_per_person_per_day_across_repeated_ticks() {
		$this->opt_in( array( 'a', 'b' ) ); // c never asked.
		$this->set_now( '2026-12-20 14:00:00' ); // 06:00 PST, day 1.
		$this->tick();
		$this->tick();
		$this->set_now( '2026-12-20 14:05:00' );
		$this->tick();
		$this->set_now( '2026-12-20 17:55:00' );
		$this->tick();
		$expected = array( $this->email( 'a' ), $this->email( 'b' ) );
		sort( $expected );
		$this->assertSame( $expected, $this->recipients_mailed() );
		$this->assertCount( 2, $this->rows() );
		$this->assertSame( 'accepted', $this->row_of( 'a' )['status'] );
		$this->assertSame( '1', $this->row_of( 'a' )['attempts'] );
		$this->assertNull( $this->row_of( 'c' ), 'someone who never opted in has no row' );

		// The next morning is a new day with its own email.
		$this->set_now( '2026-12-21 14:00:00' );
		$this->tick();
		$this->assertCount( 4, $this->sent );
		$this->assertNotNull( $this->row_of( 'a', 'd002' ) );
	}

	/**
	 * Nothing before 06:00 campaign time, nothing from noon on.
	 */
	public function test_send_window_is_six_to_noon_local() {
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-20 13:59:00' ); // 05:59 PST.
		$this->tick();
		$this->assertCount( 0, $this->sent );
		$this->assertCount( 0, $this->rows(), 'no queue before 06:00' );

		$this->set_now( '2026-12-20 20:00:00' ); // 12:00 PST sharp: closed.
		$this->tick();
		$this->assertCount( 0, $this->sent );
		$this->assertCount( 0, $this->rows(), 'no new queue at noon' );

		$this->set_now( '2026-12-20 19:59:00' ); // 11:59: still open.
		$this->tick();
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * Outside the campaign's days nothing is queued.
	 */
	public function test_no_reminders_outside_the_campaign_days() {
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-19 15:00:00' ); // The day before day 1.
		$this->tick();
		$this->set_now( '2027-04-03 14:00:00' ); // The day after day 104.
		$this->tick();
		$this->assertCount( 0, $this->sent );
		$this->assertCount( 0, $this->rows() );
		$this->set_now( '2027-04-02 14:00:00' ); // Day 104 itself is fine.
		$this->make_reading_day( 104 );
		$this->tick();
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'd104', $this->rows()[0]['day_key'] );
	}

	/**
	 * The window follows daylight saving time: 06:00 local both before and after the change.
	 */
	public function test_dst_day_is_still_six_local() {
		$this->opt_in( array( 'a' ) );
		// 2027-03-14 (day 85): clocks go forward at 02:00, so 06:00 is 13:00 UTC, not 14:00.
		$this->set_now( '2027-03-14 12:59:00' ); // 05:59 PDT.
		$this->tick();
		$this->assertCount( 0, $this->sent, 'not yet 06:00 PDT' );
		$this->set_now( '2027-03-14 13:00:00' ); // 06:00 PDT.
		$this->tick();
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'd085', $this->rows()[0]['day_key'] );
		// The window still closes at 12:00 PDT = 19:00 UTC.
		$this->sent = array();
		$this->set_now( '2027-03-14 19:00:00' );
		$this->tick();
		$this->assertCount( 0, $this->sent );
	}

	/**
	 * Opted-out, left, never-consented and never-enrolled people are skipped;
	 * so is someone who opts out after the queue was built but before their send.
	 */
	public function test_only_current_recipients_get_mail_including_between_queue_and_send() {
		$this->opt_in( array( 'a', 'b', 'c' ) );
		$late = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		jlife_challenges_enroll_solo( $late, $this->campaign, 'adult' );
		jlife_challenges_set_reminder( $late, $late, $this->campaign, true, 'en_US' ); // Ticked, but never consented.

		$this->set_now( '2026-12-20 14:00:00' );
		$campaign = $this->campaign_row();
		jlife_challenges_reminders_enqueue( $campaign, jlife_challenges_now() );
		$this->assertCount( 3, $this->rows(), 'the unconsented person is not even queued' );

		// Between queueing and sending: a opts out, b leaves, c stays.
		jlife_challenges_set_reminder( $this->u['a'], $this->u['a'], $this->campaign, false );
		jlife_challenges_remove_member( $this->u['organizer'], $this->campaign, $this->u['b'] );
		$this->tick();

		$this->assertSame( array( $this->email( 'c' ) ), $this->recipients_mailed() );
		$this->assertSame( 'skipped', $this->row_of( 'a' )['status'] );
		$this->assertSame( 'not_recipient', $this->row_of( 'a' )['last_error_class'] );
		$this->assertSame( 'skipped', $this->row_of( 'b' )['status'] );
		$this->assertSame( 'accepted', $this->row_of( 'c' )['status'] );

		// An unsubscribe link between ticks stops the next day's mail as well.
		$q = array();
		wp_parse_str( (string) wp_parse_url( jlife_challenges_unsubscribe_url( $this->u['c'], $this->campaign ), PHP_URL_QUERY ), $q );
		jlife_challenges_unsubscribe_request( 'POST', $q, array( 'List-Unsubscribe' => 'One-Click' ) );
		$this->sent = array();
		$this->set_now( '2026-12-21 14:00:00' );
		$this->tick();
		$this->assertCount( 0, $this->sent );
	}

	/**
	 * A paused (back to draft) campaign sends nothing, even for rows already
	 * queued. A closed one cancels them instead (test-campaign-close.php).
	 */
	public function test_an_inactive_campaign_sends_nothing() {
		global $wpdb;
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		jlife_challenges_reminders_enqueue( $this->campaign_row(), jlife_challenges_now() );
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'status' => 'draft' ), array( 'id' => $this->campaign ) );
		$this->tick();
		$this->assertCount( 0, $this->sent );
		$this->assertSame( 'campaign_inactive', $this->row_of( 'a' )['last_error_class'] );
	}

	/**
	 * A failed send is retried at +10, +30 and +60 minutes without duplicates,
	 * and stops after four attempts.
	 */
	public function test_retries_then_fails_after_four_attempts() {
		$this->opt_in( array( 'a' ) );
		$this->mail_result = false;
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'queued', $this->row_of( 'a' )['status'] );
		$this->assertSame( '2026-12-20 14:10:00', $this->row_of( 'a' )['next_attempt'] );
		$this->assertSame( 'send_failed', $this->row_of( 'a' )['last_error_class'] );

		$this->set_now( '2026-12-20 14:09:00' );
		$this->tick();
		$this->assertCount( 1, $this->sent, 'not due yet' );

		$this->set_now( '2026-12-20 14:10:00' );
		$this->tick();
		$this->assertCount( 2, $this->sent );
		$this->assertSame( '2026-12-20 14:40:00', $this->row_of( 'a' )['next_attempt'], '+30' );

		$this->set_now( '2026-12-20 14:40:00' );
		$this->tick();
		$this->assertCount( 3, $this->sent );
		$this->assertSame( '2026-12-20 15:40:00', $this->row_of( 'a' )['next_attempt'], '+60' );

		$this->set_now( '2026-12-20 15:40:00' );
		$this->tick();
		$this->assertCount( 4, $this->sent );
		$this->assertSame( 'failed', $this->row_of( 'a' )['status'] );
		$this->assertSame( '4', $this->row_of( 'a' )['attempts'] );

		$this->set_now( '2026-12-20 16:30:00' );
		$this->tick();
		$this->assertCount( 4, $this->sent, 'no fifth attempt' );
	}

	/**
	 * After a failure the next tick that works sends once and stops retrying.
	 */
	public function test_a_retry_that_works_is_accepted_once() {
		$this->opt_in( array( 'a', 'b' ) );
		$this->mail_result = false;
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertCount( 2, $this->sent );
		$this->mail_result = true;
		$this->sent        = array();
		$this->set_now( '2026-12-20 14:10:00' );
		$this->tick();
		$this->tick();
		$this->set_now( '2026-12-20 15:30:00' );
		$this->tick();
		$this->assertCount( 2, $this->sent, 'one successful email each, no duplicates' );
		$this->assertSame( 'accepted', $this->row_of( 'a' )['status'] );
		$this->assertSame( '2', $this->row_of( 'a' )['attempts'] );
		$this->assertNull( $this->row_of( 'a' )['last_error_class'] );
	}

	/**
	 * A retry is never scheduled at or past 12:00 campaign time.
	 */
	public function test_retries_never_run_past_noon() {
		$this->opt_in( array( 'a' ) );
		$this->mail_result = false;
		$this->set_now( '2026-12-20 19:20:00' ); // 11:20 PST.
		$this->tick();
		$this->assertSame( '2026-12-20 19:30:00', $this->row_of( 'a' )['next_attempt'] );
		$this->set_now( '2026-12-20 19:30:00' ); // 11:30: the next retry would be 12:00.
		$this->tick();
		$this->assertCount( 2, $this->sent );
		$this->assertSame( 'failed', $this->row_of( 'a' )['status'], 'no retry at or after noon' );
		$this->set_now( '2026-12-20 20:30:00' );
		$this->tick();
		$this->assertCount( 2, $this->sent );
	}

	/**
	 * A row still waiting at noon is skipped as expired and sends nothing.
	 */
	public function test_queued_rows_expire_at_noon() {
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		jlife_challenges_reminders_enqueue( $this->campaign_row(), jlife_challenges_now() );
		$this->set_now( '2026-12-20 20:00:00' ); // Noon.
		$this->tick();
		$this->assertCount( 0, $this->sent );
		$this->assertSame( 'skipped', $this->row_of( 'a' )['status'] );
		$this->assertSame( 'expired', $this->row_of( 'a' )['last_error_class'] );
	}

	/**
	 * Yesterday's unsent row is not sent today.
	 */
	public function test_yesterdays_rows_are_not_sent_today() {
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		jlife_challenges_reminders_enqueue( $this->campaign_row(), jlife_challenges_now() );
		$this->set_now( '2026-12-21 14:00:00' );
		$this->tick();
		$this->assertSame( 'skipped', $this->row_of( 'a', 'd001' )['status'] );
		$this->assertCount( 1, $this->sent, 'only today\'s email' );
		$this->assertSame( 'accepted', $this->row_of( 'a', 'd002' )['status'] );
	}

	/**
	 * A tick sends at most 25 and the rest go on the next tick.
	 */
	public function test_each_tick_sends_at_most_25() {
		$ids = array();
		for ( $i = 0; $i < 27; $i++ ) {
			$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			jlife_challenges_enroll_solo( $id, $this->campaign, 'adult' );
			jlife_challenges_record_consent( $id, $this->campaign, 'test-version' );
			jlife_challenges_set_reminder( $id, $id, $this->campaign, true, 'en_US' );
			$ids[] = $id;
		}
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertCount( 25, $this->sent );
		$this->set_now( '2026-12-20 14:05:00' );
		$this->tick();
		$this->assertCount( 27, $this->sent );
		$this->tick();
		$this->assertCount( 27, $this->sent );
	}

	/**
	 * Mode off (the default) does nothing at all.
	 */
	public function test_mode_off_does_nothing() {
		delete_option( 'jlife_reminders_mode' );
		$this->assertSame( 'off', jlife_challenges_reminders_mode() );
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertCount( 0, $this->sent );
		$this->assertCount( 0, $this->rows() );
		update_option( 'jlife_reminders_mode', 'bogus' );
		$this->assertSame( 'off', jlife_challenges_reminders_mode(), 'an unknown value is off' );
		$this->assertWPError( jlife_challenges_reminders_set_mode( 'bogus' ) );
		$this->assertTrue( jlife_challenges_reminders_set_mode( 'dry_run' ) );
		$this->assertSame( 'dry_run', jlife_challenges_reminders_mode() );
	}

	/**
	 * Dry run builds the queue and marks everything skipped; nothing is sent.
	 */
	public function test_dry_run_sends_nothing() {
		update_option( 'jlife_reminders_mode', 'dry_run' );
		$this->opt_in( array( 'a', 'b' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->tick();
		$this->assertCount( 0, $this->sent );
		$this->assertCount( 2, $this->rows() );
		foreach ( $this->rows() as $r ) {
			$this->assertSame( 'skipped', $r['status'] );
			$this->assertSame( 'dry_run', $r['last_error_class'] );
		}
		// Going live the same day does not send what the dry run already logged.
		update_option( 'jlife_reminders_mode', 'live' );
		$this->tick();
		$this->assertCount( 0, $this->sent );
	}

	/**
	 * A dry run still builds the message, so a day with no reading shows up as failed.
	 */
	public function test_dry_run_reports_a_missing_reading() {
		update_option( 'jlife_reminders_mode', 'dry_run' );
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-22 14:00:00' ); // Day 3 has no reading post in the fixtures.
		$this->tick();
		$this->assertSame( 'failed', $this->row_of( 'a', 'd003' )['status'] );
		$this->assertSame( 'no_reading', $this->row_of( 'a', 'd003' )['last_error_class'] );
		$this->assertCount( 0, $this->sent );
	}

	/**
	 * Test mode sends only to listed account addresses (any letter case); everyone else is skipped.
	 */
	public function test_test_mode_sends_only_to_the_listed_addresses() {
		update_option( 'jlife_reminders_mode', 'test' );
		$this->opt_in( array( 'a', 'b' ) );
		$this->test_list = array( strtolower( $this->email( 'a' ) ) );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertSame( array( $this->email( 'a' ) ), $this->recipients_mailed() );
		$this->assertSame( 'accepted', $this->row_of( 'a' )['status'] );
		$this->assertSame( 'skipped', $this->row_of( 'b' )['status'] );
		$this->assertSame( 'not_test_recipient', $this->row_of( 'b' )['last_error_class'] );
	}

	/**
	 * Test mode with no list sends to nobody.
	 */
	public function test_test_mode_with_an_empty_list_sends_nothing() {
		update_option( 'jlife_reminders_mode', 'test' );
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertCount( 0, $this->sent );
		$this->assertSame( 'not_test_recipient', $this->row_of( 'a' )['last_error_class'] );
	}

	/**
	 * The constant is a comma-separated list; spaces, case and junk are tolerated.
	 */
	public function test_the_test_recipient_list_parser() {
		$this->assertSame( array( 'a@x.test', 'b@x.test' ), jlife_challenges_parse_address_list( ' A@x.test, b@X.test ,, not-an-email ' ) );
		$this->assertSame( array(), jlife_challenges_parse_address_list( '' ) );
		$this->assertSame( array(), jlife_challenges_parse_address_list( null ) );
	}

	/**
	 * When Brevo is enabled but not configured, the row fails with a fixed class and nothing falls back to host mail.
	 */
	public function test_missing_mail_configuration_fails_without_sending() {
		$this->opt_in( array( 'a' ) );
		add_filter( 'jlife_challenges_reminder_mail_state', static fn() => 'configuration_missing' );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertCount( 0, $this->sent );
		$this->assertSame( 'failed', $this->row_of( 'a' )['status'] );
		$this->assertSame( 'configuration_missing', $this->row_of( 'a' )['last_error_class'] );
		$this->assertSame( '1', $this->row_of( 'a' )['attempts'] );
		remove_all_filters( 'jlife_challenges_reminder_mail_state' );
	}

	/**
	 * An account with no usable address fails with no_email.
	 */
	public function test_an_account_without_an_email_fails() {
		global $wpdb;
		$this->opt_in( array( 'a' ) );
		$wpdb->update( $wpdb->users, array( 'user_email' => '' ), array( 'ID' => $this->u['a'] ) );
		clean_user_cache( $this->u['a'] );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertCount( 0, $this->sent );
		$this->assertSame( 'failed', $this->row_of( 'a' )['status'] );
		$this->assertSame( 'no_email', $this->row_of( 'a' )['last_error_class'] );
	}

	/**
	 * A transport that throws is contained: the tick finishes, the row retries, and no message text is stored.
	 */
	public function test_a_throwing_transport_is_contained_and_never_stored() {
		global $wpdb;
		$this->opt_in( array( 'a', 'b' ) );
		$this->mail_result = 'throw';
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertSame( 'queued', $this->row_of( 'a' )['status'] );
		$this->assertSame( 'send_failed', $this->row_of( 'a' )['last_error_class'] );
		$dump = wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( 'reminder_sends' ), ARRAY_A ) );
		$this->assertStringNotContainsString( 'boom', $dump );
		$this->assertStringNotContainsString( 'example.test', $dump );
		$this->assertStringNotContainsString( '@', $dump );
	}

	/**
	 * The log holds no address, subject, body or error text.
	 */
	public function test_the_log_holds_no_personal_data() {
		global $wpdb;
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . jlife_challenges_table( 'reminder_sends' ) );
		$this->assertSame( array( 'id', 'campaign_id', 'day_key', 'user_id', 'status', 'attempts', 'next_attempt', 'last_error_class', 'created', 'updated' ), $columns );
		$indexes = $wpdb->get_results( 'SHOW INDEX FROM ' . jlife_challenges_table( 'reminder_sends' ), ARRAY_A );
		$unique  = array();
		foreach ( $indexes as $ix ) {
			if ( '0' === (string) $ix['Non_unique'] && 'PRIMARY' !== $ix['Key_name'] ) {
				$unique[ $ix['Key_name'] ][] = $ix['Column_name'];
			}
		}
		$this->assertSame( array( 'campaign_day_user' => array( 'campaign_id', 'day_key', 'user_id' ) ), $unique, 'the duplicate guard' );
	}

	/**
	 * The database itself refuses a second row for the same person and day.
	 */
	public function test_the_unique_key_blocks_a_duplicate_row() {
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		jlife_challenges_reminders_enqueue( $this->campaign_row(), jlife_challenges_now() );
		jlife_challenges_reminders_enqueue( $this->campaign_row(), jlife_challenges_now() );
		$this->assertCount( 1, $this->rows() );
	}

	/**
	 * Two overlapping ticks cannot both send: a held lock stops the second, and a claimed row cannot be claimed again.
	 */
	public function test_overlapping_ticks_do_not_double_send() {
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		update_option( 'jlife_reminders_lock', time() + 60, false ); // Another tick is running.
		$this->tick();
		$this->assertCount( 0, $this->sent );
		delete_option( 'jlife_reminders_lock' );
		jlife_challenges_reminders_enqueue( $this->campaign_row(), jlife_challenges_now() );
		$row = $this->row_of( 'a' );
		$this->assertTrue( jlife_challenges_reminders_claim( $row, jlife_challenges_now() ) );
		$this->assertFalse( jlife_challenges_reminders_claim( $row, jlife_challenges_now() ), 'a second claim of the same row loses' );
		update_option( 'jlife_reminders_lock', time() - 600, false ); // A stale lock from a crashed tick does not block.
		$this->set_now( '2026-12-20 14:20:00' ); // The claim's lease has passed.
		$this->tick();
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * Content in the recipient's language: Vietnamese gets Vietnamese words and "Giăng"; English gets English.
	 */
	public function test_each_email_is_in_the_recipients_language() {
		$this->use_catalogs();
		$this->opt_in( array( 'a' ), 'vi' );
		$this->opt_in( array( 'b' ), 'en_US' );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$by = array();
		foreach ( $this->sent as $m ) {
			$by[ $m['to'] ] = $m;
		}
		$vi = $by[ $this->email( 'a' ) ];
		$en = $by[ $this->email( 'b' ) ];
		$this->assertStringStartsWith( 'Ngày 1', $vi['subject'] );
		$this->assertStringContainsString( 'Chúa Giê-xu và Ni-cô-đem', $vi['subject'] );
		$this->assertStringContainsString( '(+1 phần nữa)', $vi['subject'] );
		$this->assertStringContainsString( 'Giăng Báp-tít', $vi['message'], 'the body keeps every section' );
		$this->assertStringContainsString( 'Giăng 3:1-21', $vi['message'] );
		$this->assertStringContainsString( 'Giăng 3:22-4:3', $vi['message'] );
		$this->assertStringNotContainsString( 'John 3', $vi['message'] );
		$this->assertStringContainsString( 'Ngày 1', $vi['message'] );
		$this->assertStringNotContainsString( 'Open today', $vi['message'] );

		$this->assertStringStartsWith( 'Day 1', $en['subject'] );
		$this->assertSame( 'Day 1: Jesus and Nicodemus (+1 more)', $en['subject'] );
		$this->assertStringContainsString( 'Jesus and John the Baptizer', $en['message'], 'the body keeps every section' );
		$this->assertStringContainsString( 'John 3:1-21', $en['message'] );
		$this->assertStringNotContainsString( 'Giăng', $en['message'] );
		$this->assertStringNotContainsString( 'Ngày', $en['message'] );
		$this->assertSame( 'en_US', determine_locale(), 'the page language is restored' );
	}

	/**
	 * What the email holds and what it must not: Today link, unsubscribe link, headers; no Bible text, SOAP, sign-in token or login link.
	 */
	public function test_message_content_headers_and_no_secrets() {
		$this->use_catalogs();
		$this->opt_in( array( 'a' ) );
		$this->assertIsInt( jlife_challenges_save_draft( $this->u['a'], $this->campaign, 'd001', $this->soap( 'PRIVATE-SOAP-MARKER' ) ) );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertCount( 1, $this->sent );
		$m     = $this->sent[0];
		$today = home_url( '/today/' );
		$unsub = jlife_challenges_unsubscribe_url( $this->u['a'], $this->campaign );

		$this->assertStringContainsString( $today, $m['message'] );
		$this->assertStringContainsString( esc_url( $unsub ), $m['message'] );
		$this->assertStringNotContainsString( 'PRIVATE-SOAP-MARKER', $m['message'] . $m['subject'] );
		$this->assertStringNotContainsString( 'Aname', $m['message'], 'no names' );
		$urls = array();
		preg_match_all( '#https?://[^\s"<>\']+#', html_entity_decode( $m['message'] ), $found );
		foreach ( $found[0] as $u ) {
			$urls[ $u ] = true;
		}
		$this->assertSame( array( $today, $unsub ), array_keys( $urls ), 'only the Today link and the unsubscribe link' );
		$this->assertDoesNotMatchRegularExpression( '#signin|sign-in|login|code=|jlife_auth#i', $m['message'] );

		$headers = implode( "\n", (array) $m['headers'] );
		$this->assertStringContainsString( 'List-Unsubscribe: <' . $unsub . '>', $headers );
		$this->assertStringContainsString( 'List-Unsubscribe-Post: List-Unsubscribe=One-Click', $headers );
		$this->assertStringContainsString( 'text/html', $headers );
	}

	/**
	 * Through the real mailer: a multipart message with the plain-text part and the one-click headers.
	 * Sent as SMTP, as Brevo sends it: PHPMailer's mail() transport limits header lines to 63
	 * characters and would Q-encode the long List-Unsubscribe URL, which mail clients cannot read.
	 */
	public function test_real_mailer_message_has_plain_text_and_one_click_headers() {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 5 );
		reset_phpmailer_instance();
		add_filter( 'wp_mail_from', static fn() => 'reminders@example.test' ); // The suite's default sender host is not a valid domain.
		$smtp = static function ( $mailer ) {
			$mailer->Mailer = 'smtp'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property; the test mailer never connects.
		};
		add_action( 'phpmailer_init', $smtp );
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$mailer = tests_retrieve_phpmailer_instance();
		$sent   = $mailer->get_sent();
		$this->assertNotFalse( $sent, 'the mailer got a message' );
		$this->assertStringContainsString( 'List-Unsubscribe: <' . jlife_challenges_unsubscribe_url( $this->u['a'], $this->campaign ) . '>', $sent->header );
		$this->assertStringContainsString( 'List-Unsubscribe-Post: List-Unsubscribe=One-Click', $sent->header );
		$this->assertStringContainsString( 'multipart/alternative', $sent->header );
		$this->assertStringContainsString( 'John 3:1-21', $sent->body );
		$this->assertStringContainsString( 'Content-Type: text/plain', $sent->body );
		$this->assertStringContainsString( 'Content-Type: text/html', $sent->body );
		$this->assertSame( 'accepted', $this->row_of( 'a' )['status'] );
		remove_action( 'phpmailer_init', $smtp );
		reset_phpmailer_instance();
	}

	/**
	 * Deleting an account removes its reminder send rows.
	 */
	public function test_account_deletion_purges_sends() {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$this->opt_in( array( 'a', 'b' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertCount( 2, $this->rows() );
		wp_delete_user( $this->u['a'] );
		$this->assertNull( $this->row_of( 'a' ) );
		$this->assertNotNull( $this->row_of( 'b' ) );
	}

	/**
	 * Status for today: counts by outcome, no addresses.
	 */
	public function test_status_counts_today_by_status() {
		$this->opt_in( array( 'a', 'b' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$s = jlife_challenges_reminders_status( $this->campaign_row() );
		$this->assertSame( 'live', $s['mode'] );
		$this->assertSame( 'd001', $s['day_key'] );
		$this->assertSame( 2, $s['counts']['accepted'] );
		$this->assertSame( 0, $s['counts']['queued'] );
		$this->assertTrue( $s['window_open'] );
		$this->assertStringNotContainsString( '@', wp_json_encode( $s ) );
	}

	/**
	 * The scheduler: a five-minute schedule, one event, cleared on deactivation.
	 */
	public function test_cron_event_is_scheduled_and_cleared() {
		$schedules = wp_get_schedules();
		$this->assertSame( 300, $schedules['jlife_five_minutes']['interval'] );
		wp_clear_scheduled_hook( JLIFE_CHALLENGES_REMINDERS_HOOK );
		jlife_challenges_reminders_schedule();
		jlife_challenges_reminders_schedule();
		$this->assertSame( 'jlife_five_minutes', wp_get_schedule( JLIFE_CHALLENGES_REMINDERS_HOOK ) );
		$this->assertCount( 1, _get_cron_array() ? array_filter( _get_cron_array(), static fn( $e ) => isset( $e[ JLIFE_CHALLENGES_REMINDERS_HOOK ] ) ) : array(), 'one event' );
		jlife_challenges_reminders_unschedule();
		$this->assertFalse( wp_next_scheduled( JLIFE_CHALLENGES_REMINDERS_HOOK ) );
		$this->assertSame( '16', JLIFE_CHALLENGES_DB_VERSION );
		$this->assertTrue( has_action( JLIFE_CHALLENGES_REMINDERS_HOOK, 'jlife_challenges_reminders_cron' ) !== false );
	}

	/**
	 * Nothing about reminders runs on a page request: the scheduler hook is the only trigger.
	 */
	public function test_sending_is_only_wired_to_cron() {
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/reminder-sends.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the plugin's own source.
		preg_match_all( '/add_action\(\s*\'([a-z_]+)\'/', $src, $m );
		foreach ( $m[1] as $hook ) {
			$this->assertNotContains( $hook, array( 'wp_footer', 'wp_head', 'template_redirect', 'shutdown' ), 'no page-request trigger' );
		}
		$this->assertStringContainsString( "add_action( JLIFE_CHALLENGES_REMINDERS_HOOK, 'jlife_challenges_reminders_cron' )", $src );
	}

	/**
	 * Preview builds a message for a fake recipient without sending or logging.
	 */
	public function test_preview_builds_without_sending_or_logging() {
		$this->use_catalogs();
		$p = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'vi' );
		$this->assertStringStartsWith( 'Ngày 1', $p['subject'] );
		$this->assertStringContainsString( 'Giăng 3:1-21', $p['text'] );
		$this->assertCount( 0, $this->sent );
		$this->assertCount( 0, $this->rows() );
		$this->assertNull( jlife_challenges_reminder_preview( $this->campaign_row(), 3, 'vi' ), 'no reading for that day' );
		$this->assertNull( jlife_challenges_reminder_preview( $this->campaign_row(), 500, 'vi' ), 'outside the campaign' );
	}

	/**
	 * The urls in a message body, decoded.
	 *
	 * @param string $message Message.
	 * @return string[]
	 */
	private function urls_in( $message ) {
		preg_match_all( '#https?://[^\s"<>\']+#', html_entity_decode( $message ), $found );
		return array_values( array_unique( $found[0] ) );
	}

	/**
	 * Run the scheduler on day 1 and return the one captured message.
	 *
	 * @param string $name Participant key.
	 * @return array|null
	 */
	private function mail_for( $name ) {
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		foreach ( $this->sent as $m ) {
			if ( ( is_array( $m['to'] ) ? $m['to'][0] : $m['to'] ) === $this->email( $name ) ) {
				return $m;
			}
		}
		return null;
	}

	/**
	 * #444: the released devotional and its questions ride in the one daily email, with the
	 * "Write my reflection" button to Today, the fixed credit and the unsubscribe link.
	 */
	public function test_devotional_questions_button_and_credit_in_the_one_email() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$this->use_catalogs();
		$this->make_devotional( 'publish', $this->marked_content( array( 'What did Nicodemus need to hear?', 'Write a few sentences.' ) ) . '<p>Second paragraph.</p>' );
		$this->opt_in( array( 'a' ) );
		$this->assertIsInt( jlife_challenges_save_draft( $this->u['a'], $this->campaign, 'd001', $this->soap( 'PRIVATE-SOAP-MARKER' ) ) );
		$m = $this->mail_for( 'a' );
		$this->assertNotNull( $m );
		$this->assertCount( 1, $this->sent, 'one email, not a second campaign' );
		$this->assertStringContainsString( 'Devotional d001 en', $m['message'] );
		$this->assertStringContainsString( 'Lead-in.', $m['message'] );
		$this->assertStringContainsString( 'Second paragraph.', $m['message'] );
		$this->assertStringContainsString( 'What did Nicodemus need to hear?', $m['message'] );
		$this->assertStringNotContainsString( 'Write a few sentences.', $m['message'], 'only the questions, as Today shows them' );
		$this->assertSame( 1, substr_count( $m['message'], 'Reflection questions' ), 'the marked section is not repeated' );
		$this->assertMatchesRegularExpression( '#<a href="' . preg_quote( home_url( '/today/' ), '#' ) . '"[^>]*>Write my reflection</a>#', $m['message'] );
		$this->assertStringContainsString( "Bumble's gleaning", html_entity_decode( $m['message'], ENT_QUOTES ) );
		$this->assertStringNotContainsString( 'SonLife', $m['message'], 'no author or source claim beyond the credit' );
		$this->assertStringContainsString( 'Stop these emails', $m['message'] );
		$this->assertStringNotContainsString( 'Open today', $m['message'] );
		$this->assertStringNotContainsString( 'PRIVATE-SOAP-MARKER', $m['message'] . $m['subject'] );
		$this->assertSame( array( home_url( '/today/' ), jlife_challenges_unsubscribe_url( $this->u['a'], $this->campaign ) ), $this->urls_in( $m['message'] ), 'only Today and the unsubscribe link, no day or user in the Today link' );
		$this->assertStringContainsString( 'List-Unsubscribe: <', implode( "\n", (array) $m['headers'] ) );

		$text = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' )['text'];
		$this->assertStringContainsString( 'Lead-in.', $text );
		$this->assertStringContainsString( '- What did Nicodemus need to hear?', $text );
		$this->assertStringContainsString( 'Write my reflection: ' . home_url( '/today/' ), $text );
		$this->assertStringNotContainsString( '<', $text );
	}

	/**
	 * #444: Vietnamese recipients get the Vietnamese devotional and labels; a language with no
	 * devotional gets the reminder as it was, never the other language's text.
	 */
	public function test_devotional_follows_the_recipients_language() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$this->use_catalogs();
		$this->make_devotional( 'publish', $this->marked_content( array( 'Bạn học được gì?' ), 'Câu hỏi' ) . '<p>Nội dung tiếng Việt.</p>', 'd001', 'vi' );
		$this->opt_in( array( 'a' ), 'vi' );
		$this->opt_in( array( 'b' ), 'en_US' );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$by = array();
		foreach ( $this->sent as $m ) {
			$by[ $m['to'] ] = $m['message'];
		}
		$vi = $by[ $this->email( 'a' ) ];
		$this->assertStringContainsString( 'Nội dung tiếng Việt.', $vi );
		$this->assertStringContainsString( 'Bạn học được gì?', $vi );
		$this->assertStringContainsString( 'Viết suy ngẫm của tôi', $vi );
		$this->assertStringContainsString( 'Câu hỏi suy ngẫm', $vi );
		$this->assertStringContainsString( "Bumble's gleaning", html_entity_decode( $vi, ENT_QUOTES ), 'the credit is verbatim in Vietnamese too' );
		$this->assertStringNotContainsString( 'Write my reflection', $vi );
		$this->assertStringNotContainsString( 'SonLife', $vi );
		$en = $by[ $this->email( 'b' ) ];
		$this->assertStringContainsString( 'Open today&#039;s reading', $en, 'no English devotional: the legacy reminder' );
		$this->assertStringNotContainsString( 'Nội dung', $en );
		$this->assertStringNotContainsString( 'Write my reflection', $en );
	}

	/**
	 * #444: a draft, a day that has not opened, a trashed post or no post at all leaves the reminder unchanged.
	 */
	public function test_missing_or_unreleased_devotional_falls_back_to_the_plain_reminder() {
		$plain = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' );
		$this->assertStringContainsString( 'Open today&#039;s reading', $plain['html'] );
		$this->assertStringNotContainsString( 'Write my reflection', $plain['html'] . $plain['text'] );

		$this->make_devotional( 'draft', '<p>Draft body</p>', 'd001', 'en' );
		$this->make_devotional( 'publish', '<p>Day two body</p>', 'd002', 'en' );
		$this->set_now( '2026-12-20 14:00:00' ); // Day 1 only.
		$p = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' );
		$this->assertSame( $plain['html'], $p['html'], 'a draft is not shown' );
		$this->assertSame( $plain['text'], $p['text'] );
		$two = jlife_challenges_reminder_preview( $this->campaign_row(), 2, 'en_US' );
		$this->assertStringNotContainsString( 'Day two body', $two['html'] . $two['text'], 'a day that has not opened is not shown' );
		$this->assertStringContainsString( 'Open today&#039;s reading', $two['html'] );

		$this->set_now( '2026-12-21 14:00:00' ); // Day 2 has opened.
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$two = jlife_challenges_reminder_preview( $this->campaign_row(), 2, 'en_US' );
		$this->assertStringContainsString( 'Day two body', $two['html'] );
		$this->assertStringContainsString( 'Write my reflection', $two['text'] );
	}

	/**
	 * #444: consent and unsubscribe are untouched: no opt-in or an unsubscribe means no email, devotional or not.
	 */
	public function test_devotional_changes_nothing_about_consent_or_unsubscribe() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$this->make_devotional( 'publish', '<p>Body text.</p>' );
		$this->opt_in( array( 'a', 'b' ) );
		jlife_challenges_unsubscribe( $this->u['b'], $this->campaign );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertSame( array( $this->email( 'a' ) ), $this->recipients_mailed(), 'c never asked, b unsubscribed' );
		$this->assertStringContainsString( 'Body text.', $this->sent[0]['message'] );
	}

	/**
	 * #444: ticks and retries still make one row and one accepted send per person per day, with the devotional each try.
	 */
	public function test_devotional_email_is_deduplicated_and_retried_like_any_reminder() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$this->make_devotional( 'publish', '<p>Retry body.</p>' );
		$this->opt_in( array( 'a' ) );
		$this->mail_result = false;
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$this->assertSame( 'queued', $this->row_of( 'a' )['status'] );
		$this->mail_result = true;
		$this->set_now( '2026-12-20 14:11:00' );
		$this->tick();
		$this->tick();
		$this->set_now( '2026-12-20 15:30:00' );
		$this->tick();
		$this->assertSame( 'accepted', $this->row_of( 'a' )['status'] );
		$this->assertCount( 1, $this->rows() );
		$this->assertCount( 2, $this->sent, 'the failed try and the accepted one' );
		foreach ( $this->sent as $m ) {
			$this->assertStringContainsString( 'Retry body.', $m['message'] );
		}
	}

	/**
	 * #444: opened late, the same Today link stays plain: it carries no day, so Today's own gates decide what shows.
	 */
	public function test_late_open_link_is_the_plain_today_link() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$this->make_devotional( 'publish', '<p>Body.</p>' );
		$this->opt_in( array( 'a' ) );
		$m = $this->mail_for( 'a' );
		$this->assertStringContainsString( 'Day 1', $m['message'], 'the email says which day it is for' );
		$this->assertContains( home_url( '/today/' ), $this->urls_in( $m['message'] ) );
		foreach ( $this->urls_in( $m['message'] ) as $url ) {
			$this->assertDoesNotMatchRegularExpression( '#d001|[?&](day|d|g|token|key)=#', jlife_challenges_unsubscribe_url( $this->u['a'], $this->campaign ) === $url ? '' : $url );
		}
	}

	/**
	 * #444: a very long devotional is cut at a paragraph and stays small; hostile markup cannot add scripts, images or links.
	 */
	public function test_long_devotional_is_bounded_and_markup_is_safe() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$long = '<p>Opening <script>alert(1)</script><img src="https://evil.test/x.png" onerror="y()"><a href="https://evil.test/p">link</a> text.</p>';
		for ( $i = 1; $i <= 60; $i++ ) {
			$long .= '<p>Paragraph ' . $i . ' ' . str_repeat( 'word ', 200 ) . '</p>';
		}
		$this->make_devotional( 'publish', $long . $this->marked_content( array( 'Final question?' ) ) );
		$this->opt_in( array( 'a' ) );
		$m = $this->mail_for( 'a' );
		$this->assertLessThan( 40000, strlen( $m['message'] ), 'well under the size mail apps clip at' );
		$this->assertStringContainsString( 'Read the rest on the site.', $m['message'] );
		$this->assertStringNotContainsString( 'Paragraph 60 ', $m['message'] );
		$this->assertStringContainsString( 'Final question?', $m['message'], 'the questions are always kept' );
		$this->assertStringContainsString( 'Write my reflection', $m['message'] );
		$this->assertStringNotContainsString( '<script', $m['message'] );
		$this->assertStringNotContainsString( '<img', $m['message'] );
		$this->assertStringNotContainsString( 'evil.test', $m['message'] );
		$this->assertSame( array( home_url( '/today/' ), jlife_challenges_unsubscribe_url( $this->u['a'], $this->campaign ) ), $this->urls_in( $m['message'] ) );
	}

	/**
	 * #444 review: by default the devotional body (which may hold Scripture quotations) is not mailed;
	 * the reading's references, the questions, the button and the credit are.
	 */
	public function test_body_is_left_out_by_default() {
		$this->make_devotional( 'publish', $this->marked_content( array( 'What stands out to you?' ) ) . '<p>BODY-WITH-A-VERSE "For God so loved the world".</p>' );
		$this->opt_in( array( 'a' ) );
		$m = $this->mail_for( 'a' );
		$this->assertNotNull( $m );
		foreach ( array( $m['message'], jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' )['text'] ) as $out ) {
			$this->assertStringNotContainsString( 'BODY-WITH-A-VERSE', $out );
			$this->assertStringNotContainsString( 'For God so loved', $out );
			$this->assertStringNotContainsString( 'Devotional d001 en', $out, 'no body, so no title either' );
			$this->assertStringContainsString( 'John 3:1-21', $out, 'the reading references stay' );
			$this->assertStringContainsString( 'What stands out to you?', $out );
			$this->assertStringContainsString( 'Write my reflection', $out );
			$this->assertStringContainsString( "Bumble's gleaning", html_entity_decode( $out, ENT_QUOTES ) );
		}
		$this->assertFalse( jlife_challenges_reminder_devotional_body_allowed() );
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$this->assertStringContainsString( 'BODY-WITH-A-VERSE', jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' )['text'] );
		remove_all_filters( 'jlife_challenges_reminder_include_devotional_body' );
		add_filter( 'jlife_challenges_reminder_include_devotional_body', static fn() => 'yes' );
		$this->assertFalse( jlife_challenges_reminder_devotional_body_allowed() );
		$this->assertStringNotContainsString( 'BODY-WITH-A-VERSE', jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' )['text'] );
	}

	/**
	 * #444 review: a password-protected devotional is not public, with the gate on or off.
	 */
	public function test_password_protected_devotional_is_never_used() {
		$id = $this->make_devotional( 'publish', $this->marked_content( array( 'Secret question?' ) ) . '<p>Secret body.</p>' );
		wp_update_post(
			array(
				'ID'            => $id,
				'post_password' => 'pw',
			)
		);
		$plain = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' );
		foreach ( array( false, true ) as $on ) {
			remove_all_filters( 'jlife_challenges_reminder_include_devotional_body' );
			if ( $on ) {
				add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
			}
			$out = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' );
			$this->assertStringNotContainsString( 'Secret', $out['html'] . $out['text'] );
			$this->assertStringNotContainsString( 'Write my reflection', $out['html'] . $out['text'] );
			$this->assertSame( $plain['html'], $out['html'] );
		}
	}

	/**
	 * #444 review: questions come from the saved markup only; a dynamic block cannot inject text into them.
	 */
	public function test_dynamic_block_cannot_inject_questions() {
		register_block_type(
			'jltest/dynamic',
			array(
				'render_callback' => static fn() => '<section class="jl-reflection-questions" aria-labelledby="x"><h3 id="x">Q</h3><p>INJECTED-DYNAMIC-QUESTION?</p></section>',
			)
		);
		$this->make_devotional( 'publish', '<!-- wp:jltest/dynamic /-->' );
		$this->assertStringContainsString( 'INJECTED-DYNAMIC-QUESTION?', do_blocks( '<!-- wp:jltest/dynamic /-->' ), 'the block renders on the web' );
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$out = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' );
		unregister_block_type( 'jltest/dynamic' );
		$this->assertStringNotContainsString( 'INJECTED', $out['html'] . $out['text'] );
		$this->assertStringContainsString( 'Open today&#039;s reading', $out['html'], 'nothing static to carry: the plain reminder' );
	}

	/**
	 * #444 review: the whole message is budgeted: questions are capped in number and length, and the
	 * assembled HTML and text stay small even in Vietnamese (three bytes a character).
	 */
	public function test_questions_and_whole_message_are_budgeted() {
		$questions = array();
		for ( $i = 1; $i <= 20; $i++ ) {
			$questions[] = 'Question ' . $i . ' ' . str_repeat( 'Câu hỏi dài ', 400 ) . '?';
		}
		$body = '';
		for ( $i = 1; $i <= 80; $i++ ) {
			$body .= '<p>' . str_repeat( 'Đoạn văn ', 30 ) . $i . '</p>';
		}
		$this->make_devotional( 'publish', $body . $this->marked_content( $questions ) );
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$out = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' );
		$this->assertLessThanOrEqual( JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_HTML, strlen( $out['html'] ) );
		$this->assertLessThanOrEqual( JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_TEXT, strlen( $out['text'] ) );
		$this->assertSame( JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_QUESTIONS, preg_match_all( '/<li style="margin-bottom:6px">/', $out['html'] ) );
		$this->assertStringContainsString( 'Question 8 ', $out['html'] );
		$this->assertStringNotContainsString( 'Question 9 ', $out['html'] );
		$this->assertStringNotContainsString( str_repeat( 'Câu hỏi dài ', 100 ), $out['html'], 'one question is cut' );
		$this->assertStringContainsString( '…', $out['text'] );
		$this->assertStringContainsString( 'Read the rest on the site.', $out['html'] );
		$this->assertStringContainsString( 'Write my reflection', $out['html'], 'the button always survives the cut' );
		$this->assertTrue( mb_check_encoding( $out['html'] . $out['text'], 'UTF-8' ) );
	}

	/**
	 * #444 review: through the real mailer, the multipart message has a plain-text part with the
	 * questions and the Today link, and no markup.
	 */
	public function test_real_mailer_text_part_carries_the_devotional_parts() {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 5 );
		reset_phpmailer_instance();
		add_filter( 'wp_mail_from', static fn() => 'reminders@example.test' );
		$smtp = static function ( $mailer ) {
			$mailer->Mailer = 'smtp'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property; the test mailer never connects.
		};
		add_action( 'phpmailer_init', $smtp );
		$this->make_devotional( 'publish', $this->marked_content( array( 'What did you notice?' ) ) . '<p>Mailer body.</p>' );
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$this->opt_in( array( 'a' ) );
		$this->set_now( '2026-12-20 14:00:00' );
		$this->tick();
		$sent = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertNotFalse( $sent, 'the mailer got a message' );
		$this->assertStringContainsString( 'multipart/alternative', $sent->header );
		$this->assertSame( 1, preg_match( '#boundary="?([^"\s;]+)"?#', $sent->header, $bm ), 'a boundary' );
		$plain = '';
		foreach ( explode( '--' . $bm[1], $sent->body ) as $part ) {
			if ( false !== strpos( $part, 'Content-Type: text/plain' ) ) {
				$pieces = preg_split( '/\r?\n\r?\n/', $part, 2 );
				$plain  = quoted_printable_decode( (string) ( $pieces[1] ?? '' ) );
			}
		}
		$this->assertNotSame( '', $plain, 'a text part' );
		$this->assertStringContainsString( '- What did you notice?', $plain );
		$this->assertStringContainsString( 'Mailer body.', $plain );
		$this->assertStringContainsString( 'Write my reflection: ' . home_url( '/today/' ), $plain );
		$this->assertStringContainsString( "Bumble's gleaning", $plain );
		$this->assertDoesNotMatchRegularExpression( '#<(p|a|li|ul|h3)\b#', $plain, 'no markup in the text part' );
		$this->assertStringContainsString( 'Content-Type: text/html', $sent->body );
		$this->assertSame( 'accepted', $this->row_of( 'a' )['status'] );
		remove_action( 'phpmailer_init', $smtp );
		reset_phpmailer_instance();
	}

	/**
	 * #444 review: with no recognisable question, no line of the questions section is mailed, whatever the
	 * gate says: a section holding only a quoted verse sends the plain reminder (and no verse).
	 */
	public function test_questions_section_without_a_question_sends_no_lines() {
		$this->make_devotional( 'publish', $this->marked_content( array( 'For God so loved the world, that he gave his only Son.', 'John 3:16' ) ) );
		foreach ( array( false, true ) as $on ) {
			remove_all_filters( 'jlife_challenges_reminder_include_devotional_body' );
			if ( $on ) {
				add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
			}
			$out = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' );
			$this->assertStringNotContainsString( 'For God so loved', $out['html'] . $out['text'] );
			$this->assertStringNotContainsString( 'Reflection questions', $out['html'] . $out['text'] );
			$this->assertStringContainsString( 'John 3:1-21', $out['text'], 'the reading references stay' );
			$this->assertStringContainsString( home_url( '/today/' ), $out['text'], 'and the button or link to Today' );
		}
		// The import record is judged the same way.
		$id = $this->make_devotional( 'publish', '<p>Plain.</p>', 'd002', 'en', "In the beginning was the Word.\nJohn 1:1" );
		$this->assertIsInt( $id );
		$this->set_now( '2026-12-21 14:00:00' );
		remove_all_filters( 'jlife_challenges_reminder_include_devotional_body' );
		$two = jlife_challenges_reminder_preview( $this->campaign_row(), 2, 'en_US' );
		$this->assertStringNotContainsString( 'In the beginning', $two['html'] . $two['text'] );
	}

	/**
	 * #444 review: the limits apply to the whole assembled message, also for one huge block, in the
	 * final HTML and text parts (greeting, reading and footer included).
	 */
	public function test_one_huge_block_cannot_exceed_the_whole_message_budget() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$cases = array(
			'paragraph'  => '<p>' . str_repeat( 'Đoạn văn rất dài. ', 6000 ) . '</p>',
			'list'       => '<ul><li>' . str_repeat( 'Mục dài ', 5000 ) . '</li></ul>',
			'one-word'   => '<p>' . str_repeat( 'Ư', 30000 ) . '</p>',
			'questioned' => '<p>' . str_repeat( 'a ', 20000 ) . '</p>' . $this->marked_content( array_fill( 0, 8, str_repeat( 'Câu hỏi? ', 40 ) . '?' ) ),
		);
		foreach ( $cases as $name => $content ) {
			$id = $this->make_devotional( 'publish', $content, 'd00' . ( 3 + array_search( $name, array_keys( $cases ), true ) ), 'en' );
			$this->assertIsInt( $id );
		}
		$this->set_now( '2026-12-25 14:00:00' ); // Day 6: all four days have opened.
		$i = 3;
		foreach ( array_keys( $cases ) as $name ) {
			$this->make_reading_day( $i );
			$out = jlife_challenges_reminder_preview( $this->campaign_row(), $i, 'en_US' );
			$this->assertNotNull( $out, $name );
			$this->assertLessThanOrEqual( JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_HTML, strlen( $out['html'] ), $name . ' html' );
			$this->assertLessThanOrEqual( JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_TEXT, strlen( $out['text'] ), $name . ' text' );
			$this->assertStringContainsString( 'Write my reflection', $out['html'], $name );
			$this->assertStringContainsString( 'Stop these emails', $out['html'], $name . ': the footer is inside the budget' );
			$this->assertStringContainsString( 'Stop these emails', $out['text'], $name );
			$this->assertTrue( mb_check_encoding( $out['html'] . $out['text'], 'UTF-8' ), $name );
			$this->assertStringContainsString( 'Read the rest on the site.', $out['text'], $name );
			++$i;
		}
	}

	/**
	 * Convert a fixture Markdown file the way the importer does, and make it a Ready devotional.
	 *
	 * @param string $file  Fixture file name.
	 * @param string $day   Day ID.
	 * @param string $lang  en or vi.
	 * @param string $extra Markdown to add after the first heading's paragraph (for example a quote).
	 * @return int Post ID.
	 */
	private function devotional_from_fixture( $file, $day, $lang, $extra = '' ) {
		$markdown = (string) file_get_contents( __DIR__ . '/fixtures/devotionals/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local fixture.
		if ( '' !== $extra ) {
			$markdown = (string) preg_replace( '/\n\n/', "\n\n" . $extra . "\n\n", $markdown, 1 );
		}
		$converted = jlife_challenges_devotional_convert( $markdown );
		$id        = $this->make_devotional( 'publish', $converted['html'], $day, $lang, implode( "\n", $converted['questions'] ) );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => $converted['title'],
			)
		);
		return $id;
	}

	/**
	 * Owner decision on #450: the credit is "Bumble's gleaning", verbatim, in English and Vietnamese,
	 * and the real D001 devotionals (gate on) carry their authored text and questions, not their Markdown links or images.
	 */
	public function test_d001_fixtures_in_english_and_vietnamese_with_the_gate_on() {
		$this->use_catalogs();
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$this->devotional_from_fixture( 'D001-EN_Before-Bethlehem.md', 'd001', 'en' );
		$this->devotional_from_fixture( 'D001-VI_Truoc-Bethlehem.md', 'd001', 'vi' );
		$en = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' );
		$vi = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'vi' );
		$this->assertStringContainsString( 'Luke wrote so that you may', $en['text'] );
		$this->assertStringContainsString( '- Where have you seen God keep a promise this week?', $en['text'] );
		$this->assertStringContainsString( '- First point', $en['text'] );
		$this->assertStringContainsString( 'Lu-ca viết để bạn biết chắc chắn', $vi['text'] );
		$this->assertStringContainsString( '- Tuần này bạn đã thấy Chúa giữ lời hứa ở đâu?', $vi['text'] );
		$this->assertStringContainsString( 'Viết suy ngẫm của tôi', $vi['html'] );
		$this->assertStringNotContainsString( 'Luke wrote', $vi['text'], 'no English in the Vietnamese email' );
		foreach ( array( $en, $vi ) as $out ) {
			$this->assertStringContainsString( "Bumble's gleaning", $out['text'] );
			$this->assertStringContainsString( "Bumble's gleaning", html_entity_decode( $out['html'], ENT_QUOTES ) );
			$this->assertStringNotContainsString( 'SonLife', $out['html'] . $out['text'] );
			$this->assertStringNotContainsString( 'example.test/map', $out['html'], 'no image' );
			$this->assertStringNotContainsString( 'example.test/plan', $out['html'], 'no link from the body' );
		}
	}

	/**
	 * Owner decision on #450: quoted Scripture never goes into the email, in the body or the questions, however it is marked.
	 */
	public function test_quoted_scripture_is_excluded_from_the_email() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		// Markdown quote through the real importer, in the body and inside the questions section.
		$this->devotional_from_fixture( 'D001-EN_Before-Bethlehem.md', 'd001', 'en', '> VERSE-ONE: it seemed good to me also, to write an orderly account.' );
		$out = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' );
		$this->assertStringNotContainsString( 'VERSE-ONE', $out['html'] . $out['text'] );
		$this->assertStringContainsString( 'Luke wrote so that you may', $out['text'], 'the authored text stays' );

		$markings = array(
			'blockquote'   => '<blockquote><p>VERSE-X</p></blockquote>',
			'wp:quote'     => '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>VERSE-X</p><!-- /wp:paragraph --></blockquote><!-- /wp:quote -->',
			'wp:pullquote' => '<!-- wp:pullquote --><figure class="wp-block-pullquote"><blockquote><p>VERSE-X</p></blockquote></figure><!-- /wp:pullquote -->',
			'wp:verse'     => '<!-- wp:verse --><pre class="wp-block-verse">VERSE-X</pre><!-- /wp:verse -->',
			'q and cite'   => '<p>Text <q>VERSE-X</q> <cite>VERSE-X</cite> after.</p>',
			'class marked' => '<div class="scripture-passage"><p>VERSE-X</p></div>',
			'block class'  => '<!-- wp:paragraph {"className":"is-bible-verse"} --><p class="is-bible-verse">VERSE-X</p><!-- /wp:paragraph -->',
			'nested'       => '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Kept inner.</p><!-- /wp:paragraph --><!-- wp:quote --><blockquote class="wp-block-quote"><p>VERSE-X</p></blockquote><!-- /wp:quote --></div><!-- /wp:group -->',
			'quote in ask' => $this->marked_content( array( 'A question?' ) ) . '<blockquote><p>VERSE-X?</p></blockquote>',
		);
		foreach ( $markings as $name => $markup ) {
			$post = get_posts(
				array(
					'post_type'   => JLIFE_DEVOTIONAL_CPT,
					'post_status' => 'any',
					'numberposts' => -1,
				)
			);
			foreach ( $post as $p ) {
				wp_delete_post( $p->ID, true );
			}
			$this->make_devotional( 'publish', '<p>Authored sentence.</p>' . $markup . '<p>Closing sentence.</p>' );
			$out = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' );
			$this->assertStringNotContainsString( 'VERSE-X', $out['html'] . $out['text'], $name );
			$this->assertStringContainsString( 'Authored sentence.', $out['text'], $name );
			$this->assertStringContainsString( 'Closing sentence.', $out['text'], $name );
		}
		$this->assertStringContainsString( 'Kept inner.', $out['text'] . jlife_challenges_reminder_without_quotes( $markings['nested'] ), 'a group keeps its other inner blocks' );
		$this->assertStringNotContainsString( 'VERSE-X', jlife_challenges_reminder_without_quotes( $markings['wp:quote'] . $markings['q and cite'] ) );
	}

	/**
	 * Owner decision on #450 (3): an unwritten, draft, unreleased or untranslated day keeps the plain reminder, with nothing made up.
	 */
	public function test_no_synthetic_substitute_for_a_missing_untranslated_or_unreleased_day() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$plain_vi = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'vi' );
		$this->devotional_from_fixture( 'D001-EN_Before-Bethlehem.md', 'd001', 'en' ); // No Vietnamese D001.
		$this->devotional_from_fixture( 'D001-VI_Truoc-Bethlehem.md', 'd002', 'vi' ); // Day 2 has not opened.
		$vi = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'vi' );
		$this->assertSame( $plain_vi['html'], $vi['html'], 'untranslated: the plain reminder, not the English devotional' );
		$this->assertSame( $plain_vi['text'], $vi['text'] );
		$two = jlife_challenges_reminder_preview( $this->campaign_row(), 2, 'vi' );
		$this->assertStringNotContainsString( 'Lu-ca viết', $two['text'], 'unreleased: nothing' );
		$this->assertStringNotContainsString( "Bumble's gleaning", $two['html'] . $two['text'] );
	}

	/**
	 * Preview of day 1 with one devotional built from the content and (optionally) a scripture version.
	 *
	 * @param string      $content Post content.
	 * @param string|null $version Value of _jlife_dev_scripture_version, or null for none.
	 * @param string      $lang    en or vi.
	 * @return array subject/html/text.
	 */
	private function preview_with_version( $content, $version, $lang = 'en' ) {
		foreach ( get_posts(
			array(
				'post_type'   => JLIFE_DEVOTIONAL_CPT,
				'post_status' => 'any',
				'numberposts' => -1,
			)
		) as $p ) {
			wp_delete_post( $p->ID, true );
		}
		$id = $this->make_devotional( 'publish', $content, 'd001', $lang );
		if ( null !== $version ) {
			update_post_meta( $id, '_jlife_dev_scripture_version', $version );
		}
		return jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'vi' === $lang ? 'vi' : 'en_US' );
	}

	/**
	 * Quote allowlist: with the body gate on, an allowlisted version keeps marked quotations and ends the body with its notice, once.
	 */
	public function test_allowlisted_version_keeps_quotes_with_one_notice() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$notices = jlife_challenges_reminder_quote_notices();
		$markup  = '<p>Authored sentence.</p><blockquote><p>QUOTE-X</p></blockquote><p>Closing sentence.</p>' . $this->marked_content( array( 'A question?' ) );
		foreach ( array( 'NLT', 'NKJV', 'CSB' ) as $code ) {
			foreach ( array( $code, ' ' . strtolower( $code ) . ' ' ) as $stored ) {
				$out = $this->preview_with_version( $markup, $stored );
				$this->assertStringContainsString( 'QUOTE-X', $out['html'], $stored );
				$this->assertStringContainsString( 'QUOTE-X', $out['text'], $stored );
				$this->assertSame( 1, substr_count( $out['html'], esc_html( $notices[ $code ] ) ), $code . ' html notice once' );
				$this->assertSame( 1, substr_count( $out['text'], $notices[ $code ] ), $code . ' text notice once' );
				$this->assertGreaterThan( strpos( $out['text'], 'Closing sentence.' ), strpos( $out['text'], $notices[ $code ] ), 'after the body' );
				$this->assertLessThan( strpos( $out['text'], 'Reflection questions' ), strpos( $out['text'], $notices[ $code ] ) );
				$this->assertStringContainsString( 'Write my reflection', $out['html'] );
				$this->assertStringContainsString( "Bumble's gleaning", $out['text'] );
			}
		}
		$this->assertStringStartsWith( 'Scripture quotations are taken from the Holy Bible, New Living Translation, copyright © 1996, 2004, 2015 by Tyndale House Foundation.', $notices['NLT'] );
		$this->assertSame( 'Scripture taken from the New King James Version®. Copyright © 1982 by Thomas Nelson. Used by permission. All rights reserved.', $notices['NKJV'] );
	}

	/**
	 * Quote allowlist (Vietnamese): KT1925 (public domain) keeps the quotation with a translated notice.
	 */
	public function test_kt1925_keeps_quotes_with_a_translated_notice() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$markup = '<p>Câu mở đầu.</p><blockquote><p>TRICH-X</p></blockquote><p>Câu kết.</p>';
		$out    = $this->preview_with_version( $markup, 'KT1925', 'vi' );
		$this->assertStringContainsString( 'TRICH-X', $out['text'] );
		$this->assertSame( 1, substr_count( $out['text'], 'thuộc phạm vi công cộng. Văn bản: eBible.org.' ) );
		$this->assertSame( 1, substr_count( $out['html'], 'thuộc phạm vi công cộng. Văn bản: eBible.org.' ) );
		$this->assertStringNotContainsString( 'William Cadman translation', $out['text'], 'not the English wording' );
		$en = $this->preview_with_version( '<p>Opening.</p><blockquote><p>QUOTE-X</p></blockquote>', 'kt1925' );
		$this->assertStringContainsString( 'public domain. Text: eBible.org.', $en['text'] );
	}

	/**
	 * Quote allowlist: an empty, unknown or look-alike version strips exactly as before, with no notice.
	 */
	public function test_other_versions_still_strip_quotes() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$markup = '<p>Authored sentence.</p><blockquote><p>QUOTE-X</p></blockquote><p>Closing sentence.</p>';
		$base   = $this->preview_with_version( $markup, null );
		$this->assertStringNotContainsString( 'QUOTE-X', $base['text'] );
		foreach ( array( '', 'ESV', 'NIV', 'NLT2', 'NLT NKJV', 'nlt,csb', 'KJV' ) as $value ) {
			$out = $this->preview_with_version( $markup, $value );
			$this->assertStringNotContainsString( 'QUOTE-X', $out['html'] . $out['text'], $value );
			$this->assertStringNotContainsString( 'Used by permission', $out['html'] . $out['text'], $value );
			$this->assertSame( $base['html'], $out['html'], $value );
			$this->assertSame( $base['text'], $out['text'], $value );
		}
	}

	/**
	 * Quote allowlist: a non-string version meta (array) is no version and raises no warning.
	 */
	public function test_non_string_version_meta_is_ignored() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$id = $this->make_devotional( 'publish', '<p>Authored.</p><blockquote><p>QUOTE-X</p></blockquote>' );
		update_post_meta( $id, '_jlife_dev_scripture_version', array( 'NLT' ) );
		$this->assertSame( '', jlife_challenges_reminder_quote_version( $id ) );
		$out = jlife_challenges_reminder_preview( $this->campaign_row(), 1, 'en_US' );
		$this->assertStringNotContainsString( 'QUOTE-X', $out['html'] . $out['text'] );
		$this->assertStringContainsString( 'Authored.', $out['text'] );
	}

	/**
	 * Quote allowlist: with the body gate off nothing changes, whatever the version meta says.
	 */
	public function test_gate_off_output_is_unchanged_by_the_version() {
		$markup = '<p>Authored sentence.</p><blockquote><p>QUOTE-X</p></blockquote>' . $this->marked_content( array( 'A question?' ) );
		$base   = $this->preview_with_version( $markup, null );
		foreach ( array( 'NLT', 'NKJV', 'CSB', 'KT1925', 'ESV' ) as $code ) {
			$out = $this->preview_with_version( $markup, $code );
			$this->assertSame( $base['html'], $out['html'], $code );
			$this->assertSame( $base['text'], $out['text'], $code );
			$this->assertStringNotContainsString( 'QUOTE-X', $out['html'] . $out['text'] );
			$this->assertStringNotContainsString( 'Authored sentence.', $out['html'] . $out['text'] );
		}
	}

	/**
	 * Quote allowlist: the notice counts in the whole-message budget, and the button, credit and notice survive trimming.
	 */
	public function test_notice_is_inside_the_budget() {
		add_filter( 'jlife_challenges_reminder_include_devotional_body', '__return_true' );
		$long = '<p>Opening.</p><blockquote><p>QUOTE-X</p><p>QUOTE-Y</p></blockquote>';
		for ( $i = 1; $i <= 60; $i++ ) {
			$long .= '<p>Paragraph ' . $i . ' ' . str_repeat( 'word ', 200 ) . '</p>';
		}
		$out    = $this->preview_with_version( $long . $this->marked_content( array( 'Final question?' ) ), 'NLT' );
		$notice = jlife_challenges_reminder_quote_notices()['NLT'];
		$this->assertLessThanOrEqual( JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_HTML, strlen( $out['html'] ) );
		$this->assertLessThanOrEqual( JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_TEXT, strlen( $out['text'] ) );
		$this->assertSame( 1, substr_count( $out['text'], $notice ) );
		$this->assertStringContainsString( 'Read the rest on the site.', $out['text'] );
		$this->assertStringContainsString( 'QUOTE-Y', $out['text'], 'a quotation is one block' );
		$this->assertSame( substr_count( $out['html'], '<blockquote' ), substr_count( $out['html'], '</blockquote>' ), 'balanced' );
		$this->assertStringContainsString( 'Write my reflection', $out['html'] );
		$this->assertStringContainsString( 'Bumble&#039;s gleaning', $out['html'] );
		// A tight budget: the parts shed body first and never exceed it.
		$devotional = jlife_challenges_reminder_devotional( $this->campaign_row(), 1, 'en' );
		$this->assertSame( 'NLT', array_search( $devotional['notice'], array( 'NLT' => $notice ), true ) );
		$parts = jlife_challenges_reminder_devotional_parts(
			$devotional,
			home_url( '/today/' ),
			array(
				'html' => 2500,
				'text' => 1800,
			)
		);
		$this->assertLessThanOrEqual( 2500, strlen( $parts['html'] ) );
		$this->assertLessThanOrEqual( 1800, strlen( $parts['text'] ) );
		$this->assertLessThanOrEqual( 1, substr_count( $parts['text'], $notice ) );
		$this->assertStringContainsString( 'Write my reflection', $parts['html'] );
	}
}
