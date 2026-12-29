<?php
/**
 * Ask the Pastors (#249, docs/challenges-engine-design.md §4k): a participant's
 * private Bible question, the wp-admin queue only site administrators read, the
 * de-identified export, and the guarantee that a question never becomes a
 * share, a point, a log line or an email. Written before the feature.
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tests read the custom tables directly.

/**
 * Bible questions tests.
 */
class Test_Bible_Questions extends Jlife_Challenges_TestCase {

	/**
	 * A question long enough to pass, with a marker the leak checks look for.
	 */
	const Q = 'Why did Jesus say the Word became flesh? SECRETMARK';

	/**
	 * Captured error_log lines.
	 *
	 * @var string
	 */
	private $log = '';

	/**
	 * Previous error_log target.
	 *
	 * @var string|false
	 */
	private $old_log = false;

	/**
	 * Mail sent during a test.
	 *
	 * @var array[]
	 */
	private $mails = array();

	/**
	 * More people: a starter, an editor, an author and a minor. The feature is on.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'jlife_questions_enabled', '1' );
		$this->record_pastor();
		$this->u['editor']  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->u['author']  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->u['starter'] = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->u['minor']   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertIsInt( jlife_challenges_enroll_solo( $this->u['starter'], $this->campaign, 'adult' ) );
		$this->assertIsArray( jlife_challenges_start_group( $this->u['starter'], 'Started Group' ) );
		$this->assertIsInt( jlife_challenges_enroll_solo( $this->u['minor'], $this->campaign, 'minor' ) );
		$this->log     = '';
		$this->old_log = ini_get( 'error_log' );
		$tmp           = tempnam( sys_get_temp_dir(), 'jlq' );
		ini_set( 'error_log', $tmp ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- capture log lines for the no-logging test.
		$this->mails = array();
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	/**
	 * Back to nobody, no request data.
	 */
	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
		ini_set( 'error_log', (string) $this->old_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restore.
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Record an email instead of sending it.
	 *
	 * @param null|bool $pre  Short-circuit.
	 * @param array     $atts Mail arguments.
	 * @return bool
	 */
	public function capture_mail( $pre, $atts ) {
		unset( $pre );
		$this->mails[] = $atts;
		return true;
	}

	/**
	 * Ask as a fixture user.
	 *
	 * @param string $who  Fixture user.
	 * @param string $text Question.
	 * @param string $day  Day key.
	 * @param string $ref  Reference.
	 * @return int|WP_Error
	 */
	private function ask( $who, $text = self::Q, $day = 'd001', $ref = 'John 1:14' ) {
		return jlife_questions_submit( $this->u[ $who ], $day, $ref, $text );
	}

	/**
	 * Every row, as stored.
	 *
	 * @return array[]
	 */
	private function rows() {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( 'bible_questions' ) . ' ORDER BY id', ARRAY_A );
	}

	/**
	 * The tables a question must never touch, as rows.
	 *
	 * @return array
	 */
	private function other_tables() {
		global $wpdb;
		$out = array();
		foreach ( array( 'soap_entries', 'soap_revisions', 'group_shares', 'score_ledger', 'enrollments', 'group_members' ) as $table ) {
			$out[ $table ] = $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( $table ) . ' ORDER BY id', ARRAY_A );
		}
		return $out;
	}

	/**
	 * Audit rows for an action.
	 *
	 * @param string $action Action.
	 * @return array[]
	 */
	private function audits( $action ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'audit_log' ) . ' WHERE action = %s ORDER BY id', $action ), ARRAY_A );
	}

	/**
	 * Apply an admin operation as a fixture user, with a valid nonce unless overridden.
	 *
	 * @param string $op     Operation.
	 * @param array  $fields Fields.
	 * @param string $who    Fixture user.
	 * @param string $method HTTP method.
	 * @return array
	 */
	private function apply( $op, array $fields = array(), $who = 'organizer', $method = 'POST' ) {
		wp_set_current_user( $this->u[ $who ] );
		$id      = (int) ( $fields['id'] ?? 0 );
		$fields += array(
			'op'    => $op,
			'id'    => $id,
			'nonce' => wp_create_nonce( jlife_questions_nonce_action( $op, $id ) ),
		);
		return jlife_questions_apply( $method, $fields );
	}

	/**
	 * Who may review: only site administrators, through one filterable helper.
	 */
	public function test_only_site_administrators_pass_the_review_gate() {
		$this->assertTrue( jlife_questions_can_review( $this->u['organizer'] ) );
		foreach ( array( 'a', 'b', 'c', 'outsider', 'starter', 'minor', 'editor', 'author' ) as $who ) {
			$this->assertFalse( jlife_questions_can_review( $this->u[ $who ] ), $who );
		}
		$this->assertFalse( jlife_questions_can_review( 0 ) );
	}

	/**
	 * The filter can add a reviewer later; no call site changes.
	 */
	public function test_the_gate_filter_can_widen_and_narrow_access() {
		$editor = $this->u['editor'];
		$this->ask( 'a' );
		$widen = static fn( $ok, $user_id ) => $ok || (int) $user_id === $editor;
		add_filter( 'jlife_questions_can_review', $widen, 10, 2 );
		$this->assertTrue( jlife_questions_can_review( $editor ) );
		$this->assertIsArray( jlife_questions_list( $editor ) );
		remove_filter( 'jlife_questions_can_review', $widen, 10 );
		$this->assertFalse( jlife_questions_can_review( $editor ) );
		$this->assertTrue( is_wp_error( jlife_questions_list( $editor ) ) );
	}

	/**
	 * No role or capability is added: a participant account stays a participant.
	 */
	public function test_no_new_role_or_capability_exists() {
		$this->assertNull( get_role( 'jlife_pastor' ) );
		foreach ( wp_roles()->role_objects as $role ) {
			$this->assertFalse( $role->has_cap( 'jlife_pastoral_review' ) );
		}
		if ( function_exists( 'jlife_auth_email_code_allowed' ) ) {
			$this->assertTrue( jlife_auth_email_code_allowed( $this->u['a'] ) );
		}
	}

	/**
	 * A signed-in enrolled participant, solo or in a group, can ask.
	 */
	public function test_solo_group_and_minor_participants_can_ask() {
		foreach ( array( 'a', 'c', 'starter', 'minor' ) as $who ) {
			$id = $this->ask( $who, self::Q . ' ' . $who );
			$this->assertIsInt( $id, $who );
		}
		$this->assertCount( 4, $this->rows() );
		$minor = array_values( array_filter( $this->rows(), fn( $r ) => (int) $r['user_id'] === $this->u['minor'] ) );
		$this->assertSame( '1', (string) $minor[0]['minor'] );
	}

	/**
	 * Anonymous, not enrolled, an unknown day and a day that has not opened are refused.
	 */
	public function test_only_enrolled_readers_on_an_open_day_can_ask() {
		$this->assertTrue( is_wp_error( jlife_questions_submit( 0, 'd001', '', self::Q ) ) );
		$this->assertTrue( is_wp_error( $this->ask( 'outsider' ) ) );
		$this->assertTrue( is_wp_error( $this->ask( 'a', self::Q, 'd999' ) ) );
		$this->assertTrue( is_wp_error( $this->ask( 'a', self::Q, 'd050' ) ), 'a day that has not opened' );
		$this->assertTrue( is_wp_error( $this->ask( 'starter', self::Q, 'd050' ) ), 'a starter reading ahead still cannot ask about a day not open' );
		$this->assertSame( array(), $this->rows() );
		$this->assertIsInt( $this->ask( 'a', self::Q, '' ), 'a general question without a day' );
	}

	/**
	 * The feature is off until an administrator switches it on.
	 */
	public function test_nothing_is_stored_while_the_feature_is_off() {
		delete_option( 'jlife_questions_enabled' );
		$this->assertFalse( jlife_questions_enabled() );
		$r = $this->ask( 'a' );
		$this->assertTrue( is_wp_error( $r ) );
		$this->assertSame( 'jlife_questions_off', $r->get_error_code() );
		$this->assertSame( array(), $this->rows() );
	}

	/**
	 * A closed campaign takes no questions.
	 */
	public function test_a_closed_campaign_takes_no_question() {
		global $wpdb;
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'status' => 'closed' ), array( 'id' => $this->campaign ) );
		$this->assertTrue( is_wp_error( $this->ask( 'a' ) ) );
		$this->assertSame( array(), $this->rows() );
	}

	/**
	 * Length: 10 to 1000 characters after trimming; tags are stripped.
	 */
	public function test_length_limits_and_plain_text() {
		$short = $this->ask( 'a', '  too short ' );
		$this->assertSame( 'jlife_question_short', $short->get_error_code() );
		$this->assertSame( 'jlife_question_short', $this->ask( 'a', "<b></b>   \n  <i> </i>" )->get_error_code() );
		$long = $this->ask( 'a', str_repeat( 'x', 1001 ) );
		$this->assertSame( 'jlife_question_long', $long->get_error_code() );
		$this->assertIsInt( $this->ask( 'a', str_repeat( 'y', 1000 ), 'd001' ) );
		$id = $this->ask( 'b', '<script>alert(1)</script>What does this verse mean?' );
		$this->assertIsInt( $id );
		$rows = $this->rows();
		$this->assertStringNotContainsString( '<script', end( $rows )['body'] );
		$this->assertSame( 'jlife_question_long', $this->ask( 'a', 'ok question here', 'd001', str_repeat( 'r', 101 ) )->get_error_code() );
	}

	/**
	 * Three a day and fifteen a campaign.
	 */
	public function test_rate_limits_per_day_and_per_campaign() {
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->assertIsInt( $this->ask( 'a', "Question number $i about the reading" ) );
		}
		$fourth = $this->ask( 'a', 'Question number 4 about the reading' );
		$this->assertSame( 'jlife_question_rate_day', $fourth->get_error_code() );
		$this->assertIsInt( $this->ask( 'b' ), 'another reader is not limited by a' );
		$day = 20;
		for ( $n = 4; $n <= 15; $n++ ) { // Twelve more on later days, three a day: 15 in all.
			if ( 0 === ( $n - 1 ) % 3 ) {
				++$day;
				$this->set_now( '2026-12-' . $day . ' 18:00:00' );
			}
			$this->assertIsInt( jlife_questions_submit( $this->u['a'], '', '', "Question number $n about the reading" ), "n=$n" );
		}
		$this->set_now( '2026-12-27 18:00:00' );
		$over = jlife_questions_submit( $this->u['a'], '', '', 'Question number 16 about the reading' );
		$this->assertSame( 'jlife_question_rate_campaign', $over->get_error_code() );
	}

	/**
	 * A double submit stores one row.
	 */
	public function test_a_repeated_question_is_stored_once() {
		$first  = $this->ask( 'a' );
		$second = $this->ask( 'a' );
		$this->assertSame( $first, $second );
		$this->assertCount( 1, $this->rows() );
		$this->assertSame( 1, count( $this->audits( 'question_submitted' ) ) );
	}

	/**
	 * A question earns nothing and touches no journal, share, point or membership.
	 */
	public function test_a_question_creates_no_points_shares_or_entries_and_keeps_drafts() {
		jlife_challenges_save_draft( $this->u['a'], $this->campaign, 'd001', $this->soap( 'draft' ) );
		$before = $this->other_tables();
		$this->assertIsInt( $this->ask( 'a' ) );
		$this->assertSame( $before, $this->other_tables() );
		$entry = jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' );
		$this->assertStringContainsString( '(draft)', (string) $entry['body'] );
		$this->assertSame( 0, $this->ledger_rows( $this->u['a'] ) );
	}

	/**
	 * Admin reads: identity and question for an administrator, nothing for anyone else.
	 */
	public function test_an_administrator_sees_identity_and_question() {
		$id   = $this->ask( 'a' );
		$list = jlife_questions_list( $this->u['organizer'] );
		$this->assertCount( 1, $list );
		$this->assertSame( self::Q, $list[0]['body'] );
		$this->assertSame( 'Aname Private', $list[0]['display_name'] );
		$this->assertSame( 'new', $list[0]['status'] );
		$one = jlife_questions_get( $this->u['organizer'], $id );
		$this->assertSame( 'John 1:14', $one['reference'] );
	}

	/**
	 * Every non-administrator is refused on list and detail, same as "not found".
	 */
	public function test_nobody_else_can_list_or_read() {
		$id = $this->ask( 'a' );
		foreach ( array( 'a', 'b', 'c', 'outsider', 'starter', 'minor', 'editor', 'author' ) as $who ) {
			$this->assertTrue( is_wp_error( jlife_questions_list( $this->u[ $who ] ) ), "$who list" );
			$this->assertTrue( is_wp_error( jlife_questions_get( $this->u[ $who ], $id ) ), "$who get" );
		}
		$this->assertTrue( is_wp_error( jlife_questions_list( 0 ) ) );
		$this->assertTrue( is_wp_error( jlife_questions_get( 0, $id ) ) );
		$missing = jlife_questions_get( $this->u['organizer'], 99999 );
		$denied  = jlife_questions_get( $this->u['a'], $id );
		$this->assertSame( $missing->get_error_code(), $denied->get_error_code(), 'denied looks like not found' );
	}

	/**
	 * The question is never in the asker's group feed, share data or share views.
	 */
	public function test_the_asker_s_group_cannot_see_the_question() {
		$this->ask( 'a' );
		$view = jlife_challenges_group_view( $this->u['b'], $this->g['g1'] );
		$this->assertStringNotContainsString( 'SECRETMARK', (string) wp_json_encode( $view ) );
		global $wpdb;
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'group_shares' ) . " WHERE body LIKE '%SECRETMARK%'" ) );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'soap_entries' ) . " WHERE body LIKE '%SECRETMARK%'" ) );
	}

	/**
	 * Admin writes: status, note, delete, export; each denied to non-administrators.
	 */
	public function test_every_admin_write_is_refused_to_everyone_but_administrators() {
		$id = $this->ask( 'a' );
		foreach ( array( 'a', 'b', 'starter', 'editor', 'author', 'outsider' ) as $who ) {
			foreach ( array(
				'status' => array(
					'id'     => $id,
					'status' => 'selected',
				),
				'note'   => array(
					'id'   => $id,
					'note' => 'hello',
				),
				'delete' => array( 'id' => $id ),
				'export' => array( 'ids' => array( $id ) ),
				'enable' => array( 'enabled' => '0' ),
			) as $op => $fields ) {
				$r = $this->apply( $op, $fields, $who );
				$this->assertSame( 'forbidden', $r['code'], "$who $op" );
			}
		}
		$row = $this->rows()[0];
		$this->assertSame( 'new', $row['status'] );
		$this->assertSame( '', (string) $row['pastor_note'] );
		$this->assertSame( '1', (string) get_option( 'jlife_questions_enabled' ) );
		$this->assertSame( array(), $this->audits( 'question_status' ) );
	}

	/**
	 * A request needs POST and a nonce bound to the action and the question.
	 */
	public function test_requests_need_post_and_a_nonce_for_that_action_and_question() {
		$id    = $this->ask( 'a' );
		$other = $this->ask( 'b' );
		$get   = $this->apply(
			'status',
			array(
				'id'     => $id,
				'status' => 'selected',
			),
			'organizer',
			'GET'
		);
		$this->assertSame( 'bad_method', $get['code'] );
		$none = $this->apply(
			'status',
			array(
				'id'     => $id,
				'status' => 'selected',
				'nonce'  => '',
			)
		);
		$this->assertSame( 'bad_nonce', $none['code'] );
		$wrong = $this->apply(
			'status',
			array(
				'id'     => $id,
				'status' => 'selected',
				'nonce'  => wp_create_nonce( jlife_questions_nonce_action( 'status', $other ) ),
			)
		);
		$this->assertSame( 'bad_nonce', $wrong['code'], 'a nonce for another question' );
		$cross = $this->apply(
			'delete',
			array(
				'id'    => $id,
				'nonce' => wp_create_nonce( jlife_questions_nonce_action( 'status', $id ) ),
			)
		);
		$this->assertSame( 'bad_nonce', $cross['code'], 'a nonce for another action' );
		$this->assertSame( 'bad_op', $this->apply( 'drop', array( 'id' => $id ) )['code'] );
		$this->assertSame( 'new', $this->rows()[0]['status'] );
	}

	/**
	 * Statuses: the four, nothing else, each change audited without text.
	 */
	public function test_status_changes_are_audited_without_the_question() {
		$id = $this->ask( 'a' );
		foreach ( array( 'selected', 'addressed', 'archived', 'new' ) as $status ) {
			$r = $this->apply(
				'status',
				array(
					'id'     => $id,
					'status' => $status,
				)
			);
			$this->assertSame( 'saved', $r['code'], $status );
			$this->assertSame( $status, jlife_questions_get( $this->u['organizer'], $id )['status'] );
		}
		$bad = $this->apply(
			'status',
			array(
				'id'     => $id,
				'status' => 'deleted',
			)
		);
		$this->assertSame( 'bad_status', $bad['code'] );
		$rows = $this->audits( 'question_status' );
		$this->assertCount( 4, $rows );
		$this->assertStringNotContainsString( 'SECRETMARK', (string) wp_json_encode( $rows ) );
		$missing = $this->apply(
			'status',
			array(
				'id'     => 99999,
				'status' => 'selected',
			)
		);
		$this->assertSame( 'not_found', $missing['code'] );
	}

	/**
	 * The private pastor note is saved, trimmed and kept out of the export.
	 */
	public function test_the_pastor_note_is_saved_and_never_exported() {
		$id = $this->ask( 'a' );
		$r  = $this->apply(
			'note',
			array(
				'id'   => $id,
				'note' => "  Follow up with John 1 <b>context</b> NOTEMARK  \n",
			)
		);
		$this->assertSame( 'saved', $r['code'] );
		$this->assertSame( 'Follow up with John 1 context NOTEMARK', jlife_questions_get( $this->u['organizer'], $id )['pastor_note'] );
		$ex = $this->apply( 'export', array( 'ids' => array( $id ) ) );
		$this->assertSame( 'exported', $ex['code'] );
		$this->assertStringNotContainsString( 'NOTEMARK', $ex['text'] );
		$this->assertStringNotContainsString( 'NOTEMARK', (string) wp_json_encode( $this->audits( 'question_note' ) ) );
		$long = $this->apply(
			'note',
			array(
				'id'   => $id,
				'note' => str_repeat( 'n', 2001 ),
			)
		);
		$this->assertSame( 'bad_note', $long['code'] );
	}

	/**
	 * Delete: archived rows only, an administrator only, audited by id.
	 */
	public function test_only_archived_questions_can_be_deleted() {
		$id = $this->ask( 'a' );
		$this->assertSame( 'not_archived', $this->apply( 'delete', array( 'id' => $id ) )['code'] );
		$this->assertCount( 1, $this->rows() );
		$this->apply(
			'status',
			array(
				'id'     => $id,
				'status' => 'archived',
			)
		);
		$this->assertSame( 'deleted', $this->apply( 'delete', array( 'id' => $id ) )['code'] );
		$this->assertSame( array(), $this->rows() );
		$rows = $this->audits( 'question_deleted' );
		$this->assertCount( 1, $rows );
		$this->assertStringNotContainsString( 'SECRETMARK', (string) wp_json_encode( $rows ) );
		$this->assertSame( 'not_found', $this->apply( 'delete', array( 'id' => $id ) )['code'] );
	}

	/**
	 * The export: question text and passage only, no one who asked, no date, no note.
	 */
	public function test_the_export_is_de_identified() {
		$a  = $this->ask( 'a', 'First question about creation SECRETMARK', 'd001', 'Genesis 1' );
		$m  = $this->ask( 'minor', 'Second question about light SECRETMARK', 'd001', 'John 1:5' );
		$ex = $this->apply( 'export', array( 'ids' => array( $a, $m ) ) );
		$this->assertSame( 'exported', $ex['code'] );
		$text = $ex['text'];
		$this->assertStringContainsString( 'First question about creation', $text );
		$this->assertStringContainsString( 'Second question about light', $text );
		$this->assertStringContainsString( 'Genesis 1', $text );
		foreach ( array( 'Aname', 'Private', gmdate( 'Y' ), 'new', 'minor', 'under 18', '@' ) as $leak ) {
			$this->assertStringNotContainsString( $leak, $text, $leak );
		}
		$rows = $this->audits( 'questions_exported' );
		$this->assertCount( 1, $rows );
		$this->assertStringNotContainsString( 'SECRETMARK', (string) wp_json_encode( $rows ) );
		$this->assertSame( 'no_selection', $this->apply( 'export', array( 'ids' => array() ) )['code'] );
		$this->assertSame( 'no_selection', $this->apply( 'export', array( 'ids' => array( 99999 ) ) )['code'] );
	}

	/**
	 * Marking a question Selected for Q&A does not publish or copy it anywhere.
	 */
	public function test_selecting_publishes_nothing() {
		$id     = $this->ask( 'a' );
		$before = $this->other_tables();
		$this->apply(
			'status',
			array(
				'id'     => $id,
				'status' => 'selected',
			)
		);
		$this->assertSame( $before, $this->other_tables() );
		$this->assertSame( array(), $this->mails );
	}

	/**
	 * The switch: a nonce'd administrator action, default off.
	 */
	public function test_the_switch_is_an_administrator_action_default_off() {
		delete_option( 'jlife_questions_enabled' );
		$this->assertFalse( jlife_questions_enabled() );
		$this->assertSame( 'enabled', $this->apply( 'enable', array( 'enabled' => '1' ) )['code'] );
		$this->assertTrue( jlife_questions_enabled() );
		$bad = $this->apply(
			'enable',
			array(
				'enabled' => '0',
				'nonce'   => 'nope',
			)
		);
		$this->assertSame( 'bad_nonce', $bad['code'] );
		$this->assertTrue( jlife_questions_enabled() );
		$this->assertSame( 'disabled', $this->apply( 'enable', array( 'enabled' => '0' ) )['code'] );
		$this->assertFalse( jlife_questions_enabled() );
		$this->assertCount( 2, $this->audits( 'questions_switch' ) );
	}

	/**
	 * Search and filters on the queue.
	 */
	public function test_the_queue_filters_by_status_day_and_text() {
		$one = $this->ask( 'a', 'Question about the Word becoming flesh', 'd001', 'John 1:14' );
		$this->set_now( '2026-12-21 18:00:00' );
		$two = $this->ask( 'b', 'Question about the baptism of Jesus', 'd002', 'Matthew 3' );
		$this->apply(
			'status',
			array(
				'id'     => $two,
				'status' => 'selected',
			)
		);
		$me = $this->u['organizer'];
		$this->assertCount( 2, jlife_questions_list( $me ) );
		$this->assertSame( array( $two ), array_map( 'intval', array_column( jlife_questions_list( $me, array( 'status' => 'selected' ) ), 'id' ) ) );
		$this->assertSame( array( $one ), array_map( 'intval', array_column( jlife_questions_list( $me, array( 'day_key' => 'd001' ) ), 'id' ) ) );
		$this->assertSame( array( $two ), array_map( 'intval', array_column( jlife_questions_list( $me, array( 's' => 'baptism' ) ), 'id' ) ) );
		$this->assertSame( array( $one ), array_map( 'intval', array_column( jlife_questions_list( $me, array( 's' => 'John 1' ) ), 'id' ) ) );
		$this->assertSame( array(), jlife_questions_list( $me, array( 's' => '100%_' ) ), 'LIKE wildcards are literal' );
	}

	/**
	 * The admin page: forbidden for everyone else, escaped for the administrator, shows an under-18 badge.
	 */
	public function test_the_admin_page_is_gated_escaped_and_marks_minors() {
		$this->ask( 'a', '<img src=x onerror=alert(1)> what is this verse about?' );
		$this->ask( 'minor', 'A question from a young reader about prayer' );
		wp_set_current_user( $this->u['editor'] );
		$this->assertTrue( is_wp_error( jlife_questions_admin_view( $this->u['editor'], array() ) ) );
		wp_set_current_user( $this->u['organizer'] );
		$view = jlife_questions_admin_view( $this->u['organizer'], array() );
		$html = jlife_questions_admin_html( $view );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( 'Aname Private', $html );
		$this->assertStringContainsString( 'Under 18', $html );
		$this->assertStringContainsString( 'name="jl_nonce"', $html );
		$this->assertStringNotContainsString( 'user_email', $html );
	}

	/**
	 * Nothing about a question reaches the log, the audit detail or an email.
	 */
	public function test_no_question_text_in_logs_audit_or_mail() {
		$id = $this->ask( 'a' );
		$this->apply(
			'status',
			array(
				'id'     => $id,
				'status' => 'selected',
			)
		);
		$this->apply( 'export', array( 'ids' => array( $id ) ) );
		global $wpdb;
		$audit = (string) wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( 'audit_log' ), ARRAY_A ) );
		$this->assertStringNotContainsString( 'SECRETMARK', $audit );
		$this->assertStringNotContainsString( 'John 1:14', $audit );
		$this->assertSame( array(), $this->mails, 'no email on submit or on any admin action' );
		$logfile = (string) ini_get( 'error_log' );
		$this->assertStringNotContainsString( 'SECRETMARK', (string) file_get_contents( $logfile ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the capture file.
	}

	/**
	 * A deleted account takes its questions with it.
	 */
	public function test_account_deletion_removes_the_questions() {
		$this->ask( 'a' );
		$this->ask( 'b' );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->u['a'] );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( $this->u['b'], (int) $rows[0]['user_id'] );
	}

	/**
	 * Removing a test campaign removes its questions; there is no retention cron.
	 */
	public function test_no_retention_cron_and_test_campaign_removal_covers_the_table() {
		$this->assertContains( 'bible_questions', JLIFE_CHALLENGES_TEST_TABLES );
		$this->assertFalse( wp_next_scheduled( 'jlife_questions_purge' ) );
		$this->assertFalse( has_action( 'jlife_questions_purge' ) );
	}

	/**
	 * The reader's form: group-first copy, accurate privacy words, no promise, no SOAP fields, its own nonce.
	 */
	public function test_the_form_is_separate_and_says_what_is_true() {
		$view            = jlife_challenges_day_view( $this->u['a'], 'd001' );
		$view['reading'] = array( 'day' => array( 'passages' => array( array( 'display' => 'John 1:14' ) ) ) );
		$html            = jlife_questions_form_html( $view );
		$this->assertStringContainsString( 'discussing your question with your group first', $html );
		$this->assertStringContainsString( 'not to your group or other participants', $html );
		$this->assertStringContainsString( 'immediate or personal reply', $html );
		$this->assertStringContainsString( 'not watched for urgent', $html );
		$this->assertStringContainsString( 'name="_jlife_ask"', $html );
		$this->assertStringContainsString( 'name="jl_question"', $html );
		$this->assertStringNotContainsString( 'name="jl_text"', $html );
		$this->assertStringNotContainsString( '_jlife_soap', $html );
		$this->assertStringNotContainsString( 'rest/draft', $html );
		$this->assertStringNotContainsString( 'name="jl_share', $html );
		$this->assertStringNotContainsString( 'anonymous', strtolower( $html ) );
		$this->assertStringNotContainsString( 'mailto:', $html );
		$this->assertStringContainsString( 'name="jl_ref" maxlength="100" value="John 1:14"', $html, 'the passage is prefilled but editable' );
	}

	/**
	 * Processing the reader's form: nonce, redirect, receipt, typed text kept on error.
	 */
	public function test_the_form_post_needs_its_nonce_and_keeps_typed_text_on_error() {
		$view = jlife_challenges_day_view( $this->u['a'], 'd001' );
		$ok   = jlife_questions_process_request(
			$this->u['a'],
			$view,
			array(
				'_jlife_ask'  => wp_create_nonce( 'jlife_ask_d001' ),
				'jl_question' => self::Q,
				'jl_ref'      => 'John 1:14',
			)
		);
		$this->assertSame( 'sent', $ok['result'] );
		$this->assertCount( 1, $this->rows() );
		$forged = jlife_questions_process_request(
			$this->u['a'],
			$view,
			array(
				'_jlife_ask'  => wp_create_nonce( 'jlife_soap_d001' ),
				'jl_question' => 'A different question for the pastors',
				'jl_ref'      => '',
			)
		);
		$this->assertSame( 'bad_nonce', $forged['result'] );
		$short = jlife_questions_process_request(
			$this->u['a'],
			$view,
			array(
				'_jlife_ask'  => wp_create_nonce( 'jlife_ask_d001' ),
				'jl_question' => 'short',
				'jl_ref'      => '',
			)
		);
		$this->assertSame( 'error', $short['result'] );
		$this->assertSame( 'short', $short['values']['jl_question'] );
		$this->assertCount( 1, $this->rows() );
	}

	/**
	 * The entry point shows on Today and on an earlier day when the feature is on, and never when it is off or the campaign is closed.
	 */
	public function test_the_entry_point_on_today_and_earlier_days() {
		$view = jlife_challenges_day_view( $this->u['a'], 'd001' );
		$html = jlife_challenges_today_body( $view );
		$this->assertStringContainsString( 'Ask the Pastors', $html );
		$this->assertStringContainsString( '/ask/?day=d001', $html );
		$this->assertGreaterThan( strpos( $html, '</form>', strpos( $html, 'class="jl-soap"' ) ), strpos( $html, 'Ask the Pastors' ), 'after the reflection form and outside it (#333)' );
		$this->set_now( '2026-12-22 18:00:00' );
		$old = jlife_challenges_soap_body( jlife_challenges_day_view( $this->u['a'], 'd001' ) );
		$this->assertStringContainsString( '/ask/?day=d001', $old );
		update_option( 'jlife_questions_enabled', '0' );
		$this->assertStringNotContainsString( 'Ask the Pastors', jlife_challenges_today_body( jlife_challenges_day_view( $this->u['a'], 'd001' ) ) );
	}

	/**
	 * The My Marathon link shows only when on.
	 */
	public function test_the_marathon_link() {
		$this->assertStringContainsString( '/ask/', jlife_questions_marathon_link_html() );
		update_option( 'jlife_questions_enabled', '0' );
		$this->assertSame( '', jlife_questions_marathon_link_html() );
	}

	/**
	 * Every new string reads in Vietnamese, including the privacy line.
	 */
	public function test_the_strings_have_vietnamese_drafts() {
		$catalog = include dirname( __DIR__ ) . '/languages/jlife-challenges-vi.l10n.php';
		foreach ( array(
			'Have a Bible question? Ask the Pastors',
			'Submit Question to Pastors',
			'Bible Questions',
			'Under 18',
			'Pastor on Record',
		) as $english ) {
			$this->assertArrayHasKey( $english, $catalog['messages'], $english );
		}
		$this->assertStringNotContainsString( 'contact church leadership', implode( ' ', array_keys( $catalog['messages'] ) ) );
	}

	/**
	 * Valid raw fields for a save, all synthetic.
	 *
	 * @param array $over Overrides.
	 * @return array
	 */
	private function pastor_fields( array $over = array() ) {
		return $over + array(
			'name'     => 'Pastor SAVEMARK',
			'email'    => 'savemark@example.test',
			'ministry' => 'SAVEMINISTRY Test Church',
		);
	}

	/**
	 * The admin screen as the administrator sees it.
	 *
	 * @return string
	 */
	private function admin_html() {
		wp_set_current_user( $this->u['organizer'] );
		return jlife_questions_admin_html( jlife_questions_admin_view( $this->u['organizer'], array() ) );
	}

	/**
	 * Every participant surface that could offer the question screen.
	 *
	 * @return string
	 */
	private function participant_html() {
		wp_set_current_user( $this->u['a'] );
		$view = jlife_challenges_day_view( $this->u['a'], 'd001' );
		return jlife_challenges_today_body( $view )
			. jlife_challenges_soap_body( $view )
			. jlife_challenges_marathon_body( jlife_challenges_marathon_view( $this->u['a'] ), $this->u['a'], $this->campaign )
			. jlife_questions_form_html( $view );
	}

	/**
	 * An administrator saves and updates the record; the WordPress administrator's own settings are untouched.
	 */
	public function test_an_administrator_saves_and_updates_the_pastor_record() {
		delete_option( JLIFE_QUESTIONS_PASTOR );
		$admin_email = get_option( 'admin_email' );
		$account     = get_userdata( $this->u['organizer'] );
		$this->assertStringContainsString( 'Pastor on record: required', $this->admin_html() );
		$this->assertSame( 'pastor_saved_off', $this->apply( 'pastor', $this->pastor_fields() )['code'] );
		$this->assertFalse( jlife_questions_open() );
		$html = $this->admin_html();
		$this->assertStringContainsString( 'Pastor on record: configured', $html );
		$this->assertStringContainsString( 'value="savemark@example.test"', $html );
		$this->assertLessThan( strpos( $html, 'Readers can ask' ), strpos( $html, 'Pastor on Record' ), 'directly above the switch' );
		$this->assertSame( 'pastor_saved', $this->apply( 'pastor', $this->pastor_fields( array( 'name' => '  Second <b>Pastor</b> ' ) ) )['code'] );
		$this->assertSame( 'Second Pastor', jlife_questions_pastor()['name'] );
		$this->assertSame( $admin_email, get_option( 'admin_email' ) );
		$this->assertSame( $account->user_email, get_userdata( $this->u['organizer'] )->user_email );
		$this->assertSame( $account->roles, get_userdata( $this->u['organizer'] )->roles );
		$this->assertSame( array(), $this->mails );
		// The same person can be recorded on purpose.
		$this->assertSame( 'pastor_saved', $this->apply( 'pastor', $this->pastor_fields( array( 'email' => $account->user_email ) ) )['code'] );
	}

	/**
	 * Nothing is prefilled from the administrator's account or WordPress settings.
	 */
	public function test_the_empty_form_prefills_nothing() {
		delete_option( JLIFE_QUESTIONS_PASTOR );
		$html    = $this->admin_html();
		$account = get_userdata( $this->u['organizer'] );
		$this->assertStringNotContainsString( $account->user_email, $html );
		$this->assertStringNotContainsString( (string) get_option( 'admin_email' ), $html );
		$this->assertSame( 3, substr_count( $html, 'autocomplete="off" required value=""' ) );
	}

	/**
	 * Saving needs the reviewer permission, POST and its own nonce.
	 */
	public function test_saving_the_record_needs_permission_post_and_its_nonce() {
		$before = get_option( JLIFE_QUESTIONS_PASTOR );
		foreach ( array( 'a', 'b', 'starter', 'minor', 'editor', 'author', 'outsider' ) as $who ) {
			$this->assertSame( 'forbidden', $this->apply( 'pastor', $this->pastor_fields(), $who )['code'], $who );
		}
		$this->assertSame( 'bad_method', $this->apply( 'pastor', $this->pastor_fields(), 'organizer', 'GET' )['code'] );
		$this->assertSame( 'bad_nonce', $this->apply( 'pastor', $this->pastor_fields( array( 'nonce' => '' ) ) )['code'] );
		wp_set_current_user( $this->u['organizer'] );
		$other = wp_create_nonce( jlife_questions_nonce_action( 'enable', 0 ) );
		$this->assertSame( 'bad_nonce', $this->apply( 'pastor', $this->pastor_fields( array( 'nonce' => $other ) ) )['code'] );
		$this->assertSame( $before, get_option( JLIFE_QUESTIONS_PASTOR ) );
		wp_set_current_user( $this->u['editor'] );
		$this->assertTrue( is_wp_error( jlife_questions_admin_view( $this->u['editor'], array() ) ), 'no one else reads the record' );
	}

	/**
	 * A missing, blank, malformed or oversized value is refused and the earlier record kept.
	 */
	public function test_an_invalid_record_is_refused() {
		$before = get_option( JLIFE_QUESTIONS_PASTOR );
		$bad    = array(
			array( 'name' => '' ),
			array( 'name' => "  \n " ),
			array( 'name' => '<b></b>' ),
			array( 'name' => array( 'x' ) ),
			array( 'email' => '' ),
			array( 'email' => 'not-an-address' ),
			array( 'email' => 'two@example.test, three@example.test' ),
			array( 'ministry' => '' ),
			array( 'ministry' => str_repeat( 'm', 151 ) ),
		);
		foreach ( $bad as $over ) {
			$this->assertSame( 'pastor_invalid', $this->apply( 'pastor', $this->pastor_fields( $over ) )['code'], (string) wp_json_encode( $over ) );
		}
		$this->assertSame( $before, get_option( JLIFE_QUESTIONS_PASTOR ) );
		$this->assertSame( array(), $this->audits( 'questions_pastor' ) );
		$this->assertStringContainsString( 'Nothing was saved', jlife_questions_admin_message( 'pastor_invalid' ) );
	}

	/**
	 * The real POST handler reads the three fields and redirects with a result code only.
	 */
	public function test_the_post_handler_saves_and_puts_no_value_in_the_address() {
		delete_option( JLIFE_QUESTIONS_PASTOR );
		wp_set_current_user( $this->u['organizer'] );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'jl_op'              => 'pastor',
			'jl_id'              => '0',
			'jl_nonce'           => wp_create_nonce( jlife_questions_nonce_action( 'pastor', 0 ) ),
			'jl_pastor_name'     => 'Pastor SAVEMARK',
			'jl_pastor_email'    => 'savemark@example.test',
			'jl_pastor_ministry' => 'SAVEMINISTRY Test Church',
		);
		$to                        = $this->redirect_of( 'jlife_questions_admin_post' );
		$this->assertStringContainsString( 'jl_result=pastor_saved_off', $to );
		$this->assertStringNotContainsString( 'SAVEM', strtoupper( $to ) );
		$this->assertSame( 'savemark@example.test', jlife_questions_pastor()['email'] );
	}

	/**
	 * Run a handler up to its redirect.
	 *
	 * @param callable $handler Handler.
	 * @return string The address it redirects to.
	 */
	private function redirect_of( callable $handler ) {
		$stop = static function ( $location ) {
			throw new RuntimeException( esc_url_raw( $location ) );
		};
		add_filter( 'wp_redirect', $stop );
		try {
			$handler();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $stop );
		}
		return '';
	}

	/**
	 * Without a record the switch cannot be turned on; it can always be turned off. Default stays off.
	 */
	public function test_the_switch_cannot_be_turned_on_without_a_record() {
		delete_option( JLIFE_QUESTIONS_PASTOR );
		delete_option( 'jlife_questions_enabled' );
		$this->assertFalse( jlife_questions_enabled() );
		$this->assertSame( 'pastor_required', $this->apply( 'enable', array( 'enabled' => '1' ) )['code'] );
		$this->assertFalse( jlife_questions_enabled() );
		$this->assertSame( array(), $this->audits( 'questions_switch' ) );
		$this->apply( 'pastor', $this->pastor_fields() );
		$this->assertFalse( jlife_questions_enabled(), 'saving the record does not switch the feature on' );
		$this->assertFalse( jlife_questions_open() );
		$this->assertSame( 'enabled', $this->apply( 'enable', array( 'enabled' => '1' ) )['code'] );
		$this->assertTrue( jlife_questions_open() );
		delete_option( JLIFE_QUESTIONS_PASTOR );
		$this->assertSame( 'disabled', $this->apply( 'enable', array( 'enabled' => '0' ) )['code'] );
	}

	/**
	 * A site upgraded with the switch already on and no record: closed everywhere, a forged post stores nothing, the queue stays.
	 */
	public function test_an_already_enabled_site_without_a_record_is_closed() {
		$id = $this->ask( 'a' );
		delete_option( JLIFE_QUESTIONS_PASTOR );
		$this->assertTrue( jlife_questions_enabled(), 'the switch itself is not changed' );
		$this->assertFalse( jlife_questions_open() );
		$this->assertSame( 'jlife_questions_off', $this->ask( 'b' )->get_error_code() );
		wp_set_current_user( $this->u['b'] );
		$forged = jlife_questions_process_request(
			$this->u['b'],
			jlife_challenges_day_view( $this->u['b'], 'd001' ),
			array(
				'_jlife_ask'  => wp_create_nonce( 'jlife_ask_d001' ),
				'jl_question' => 'A forged question sent without a link',
			)
		);
		$this->assertSame( 'error', $forged['result'] );
		$this->assertCount( 1, $this->rows() );
		$this->assertStringNotContainsString( '/ask/?day=', jlife_challenges_today_body( jlife_challenges_day_view( $this->u['a'], 'd001' ) ) );
		$this->assertStringNotContainsString( '/ask/?day=', jlife_challenges_soap_body( jlife_challenges_day_view( $this->u['a'], 'd001' ) ) );
		$this->assertSame( '', jlife_questions_marathon_link_html() );

		// Direct /ask/, both reading and posting.
		foreach ( array( 'GET', 'POST' ) as $method ) {
			$_SERVER['REQUEST_METHOD'] = $method;
			$_POST                     = array( 'jl_question' => 'A direct post to the question screen' );
			$this->assertSame( home_url( '/today/' ), $this->redirect_of( 'jlife_questions_screen_ask' ), $method );
		}
		$this->assertCount( 1, $this->rows() );

		// The queue and the reviewer are unaffected.
		$this->assertCount( 1, jlife_questions_list( $this->u['organizer'] ) );
		$this->assertSame(
			'saved',
			$this->apply(
				'status',
				array(
					'id'     => $id,
					'status' => 'addressed',
				)
			)['code']
		);
		$this->assertSame( 'exported', $this->apply( 'export', array( 'ids' => array( $id ) ) )['code'] );
		$html = $this->admin_html();
		$this->assertStringContainsString( 'Save it, then choose Turn on.', $html );
		$this->assertStringContainsString( 'Aname Private', $html );
	}

	/**
	 * The dashboard warning: reviewers only, only while the switch is on without a record.
	 */
	public function test_the_admin_notice() {
		$notice = function ( $who ) {
			wp_set_current_user( $this->u[ $who ] );
			ob_start();
			jlife_questions_admin_notice();
			return (string) ob_get_clean();
		};
		$this->assertSame( '', $notice( 'organizer' ), 'complete record' );
		delete_option( JLIFE_QUESTIONS_PASTOR );
		$this->assertStringContainsString( 'Save it, then choose Turn on.', $notice( 'organizer' ) );
		$this->assertSame( '', $notice( 'editor' ) );
		$this->assertSame( '', $notice( 'a' ) );
		update_option( 'jlife_questions_enabled', '0' );
		$this->assertSame( '', $notice( 'organizer' ) );
	}

	/**
	 * A record that loses a value closes intake.
	 */
	public function test_an_incomplete_stored_record_closes_intake() {
		$good = get_option( JLIFE_QUESTIONS_PASTOR );
		foreach ( array( array( 'name' => '' ), array( 'email' => 'broken' ), array( 'ministry' => '   ' ) ) as $damage ) {
			update_option( JLIFE_QUESTIONS_PASTOR, $damage + $good );
			$this->assertFalse( jlife_questions_open(), (string) wp_json_encode( $damage ) );
		}
		update_option( JLIFE_QUESTIONS_PASTOR, 'not a record' );
		$this->assertFalse( jlife_questions_open() );
		update_option( JLIFE_QUESTIONS_PASTOR, $good );
		$this->assertTrue( jlife_questions_open() );
	}

	/**
	 * The stored option exactly as it is in the database, or null.
	 *
	 * @return string|null
	 */
	private function stored_raw() {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", JLIFE_QUESTIONS_PASTOR ) );
	}

	/**
	 * Count writes to the record while a callback runs.
	 *
	 * @param callable $run What to run.
	 * @return int
	 */
	private function writes_during( callable $run ) {
		$writes = 0;
		$count  = static function ( $option ) use ( &$writes ) {
			$writes += JLIFE_QUESTIONS_PASTOR === $option ? 1 : 0;
		};
		foreach ( array( 'add_option', 'update_option', 'delete_option' ) as $hook ) {
			add_action( $hook, $count );
		}
		$run();
		foreach ( array( 'add_option', 'update_option', 'delete_option' ) as $hook ) {
			remove_action( $hook, $count );
		}
		return $writes;
	}

	/**
	 * Everything a reader and a reviewer do without saving.
	 */
	private function read_every_way() {
		jlife_questions_pastor();
		jlife_questions_open();
		$this->participant_html();
		$this->ask( 'a' );
		$this->admin_html();
		ob_start();
		jlife_questions_admin_notice();
		ob_end_clean();
	}

	/**
	 * From a closed site with the switch on: save keeps it closed and turns the switch off; Turn on opens it.
	 */
	private function assert_save_then_turn_on_opens() {
		$this->assertTrue( jlife_questions_enabled() );
		$this->assertFalse( jlife_questions_open() );
		$this->assertSame( 'jlife_questions_off', $this->ask( 'b' )->get_error_code() );
		$switches = count( $this->audits( 'questions_switch' ) );
		$this->assertSame( 'pastor_saved_off', $this->apply( 'pastor', $this->pastor_fields() )['code'] );
		$this->assertSame( jlife_questions_site_key(), get_option( JLIFE_QUESTIONS_PASTOR )['site'] );
		$this->assertFalse( jlife_questions_enabled() );
		$this->assertFalse( jlife_questions_open() );
		$audits = $this->audits( 'questions_switch' );
		$this->assertCount( $switches + 1, $audits );
		$this->assertSame( '{"on":0}', end( $audits )['detail'] );
		$this->assertSame( 'jlife_questions_off', $this->ask( 'b' )->get_error_code() );
		$this->assertSame( 'enabled', $this->apply( 'enable', array( 'enabled' => '1' ) )['code'] );
		$this->assertTrue( jlife_questions_open() );
	}

	/**
	 * A record with no site key is not adopted: closed, and reading leaves it byte for byte.
	 */
	public function test_an_unbound_record_is_never_adopted_by_reading() {
		update_option( JLIFE_QUESTIONS_PASTOR, $this->pastor_fields(), false );
		$before = $this->stored_raw();
		$this->assertSame( 0, $this->writes_during( array( $this, 'read_every_way' ) ) );
		$this->assertSame( array(), jlife_questions_pastor() );
		$this->assertFalse( jlife_questions_open() );
		$this->assertSame( array(), $this->rows() );
		$this->assertSame( $before, $this->stored_raw() );
		update_option( JLIFE_QUESTIONS_PASTOR, $this->pastor_fields( array( 'site' => '' ) ), false );
		$this->assertFalse( jlife_questions_open(), 'an empty site key' );
	}

	/**
	 * An unbound record with the switch on needs a save, then Turn on.
	 */
	public function test_saving_over_an_unbound_record_needs_turn_on() {
		update_option( JLIFE_QUESTIONS_PASTOR, $this->pastor_fields(), false );
		$this->assert_save_then_turn_on_opens();
	}

	/**
	 * So does a switched-on site with no record at all.
	 */
	public function test_saving_with_no_record_and_the_switch_on_needs_turn_on() {
		delete_option( JLIFE_QUESTIONS_PASTOR );
		$this->assert_save_then_turn_on_opens();
	}

	/**
	 * A copied site: the record names another address. Closed, not rewritten, and saving does not open it.
	 */
	public function test_a_copy_at_another_address_stays_closed_until_turned_on() {
		$before = $this->stored_raw();
		$move   = static fn() => 'https://another-ministry.example.test';
		add_filter( 'option_home', $move, 99 );
		$this->assertSame( 0, $this->writes_during( array( $this, 'read_every_way' ) ) );
		$this->assertSame( $before, $this->stored_raw() );
		$this->assertStringNotContainsString( 'PASTORMARK', strtoupper( $this->admin_html() ) );
		$this->assert_save_then_turn_on_opens();
		remove_filter( 'option_home', $move, 99 );
		$this->assertFalse( jlife_questions_open(), 'and the record saved there does not apply here' );
	}

	/**
	 * A restore to the same address brings the same option values and stays open.
	 */
	public function test_a_restore_to_the_same_address_stays_open() {
		$record = get_option( JLIFE_QUESTIONS_PASTOR );
		delete_option( JLIFE_QUESTIONS_PASTOR );
		update_option( JLIFE_QUESTIONS_PASTOR, $record, false );
		$this->assertTrue( jlife_questions_open() );
		$this->assertIsInt( $this->ask( 'a' ) );
	}

	/**
	 * A new domain, including adding www, closes intake until a save and Turn on.
	 */
	public function test_a_domain_change_needs_save_then_turn_on() {
		foreach ( array( 'https://www.' . wp_parse_url( home_url(), PHP_URL_HOST ), 'https://new-domain.example.test' ) as $address ) {
			$this->record_pastor();
			update_option( 'jlife_questions_enabled', '1' );
			$move = static fn() => $address;
			add_filter( 'option_home', $move, 99 );
			$this->assert_save_then_turn_on_opens();
			remove_filter( 'option_home', $move, 99 );
		}
	}

	/**
	 * A same-site upgrade with a pre-seeded bound record and the switch on is open at once, with no write.
	 */
	public function test_a_preseeded_upgrade_is_open_at_once() {
		update_option( JLIFE_QUESTIONS_PASTOR, $this->pastor_fields( array( 'site' => jlife_questions_site_key() ) ), false );
		$this->assertSame(
			0,
			$this->writes_during(
				function () {
					$this->assertTrue( jlife_questions_open() );
					$this->assertIsInt( $this->ask( 'a' ) );
					$this->assertStringContainsString( '/ask/', $this->participant_html() );
				}
			)
		);
		$this->assertTrue( jlife_questions_enabled() );
	}

	/**
	 * A fresh install: no record, off. Saving does not turn it on.
	 */
	public function test_a_fresh_install_needs_save_then_turn_on() {
		delete_option( JLIFE_QUESTIONS_PASTOR );
		delete_option( 'jlife_questions_enabled' );
		$this->assertFalse( jlife_questions_open() );
		$this->assertSame( 'pastor_saved', $this->apply( 'pastor', $this->pastor_fields() )['code'] );
		$this->assertFalse( jlife_questions_enabled() );
		$this->assertSame( array(), $this->audits( 'questions_switch' ) );
		$this->assertSame( 'enabled', $this->apply( 'enable', array( 'enabled' => '1' ) )['code'] );
		$this->assertTrue( jlife_questions_open() );
	}

	/**
	 * Updating a valid record on an open site leaves it open.
	 */
	public function test_updating_a_valid_record_stays_open() {
		$this->assertTrue( jlife_questions_open() );
		$this->assertSame( 'pastor_saved', $this->apply( 'pastor', $this->pastor_fields() )['code'] );
		$this->assertTrue( jlife_questions_open() );
		$this->assertSame( array(), $this->audits( 'questions_switch' ) );
	}

	/**
	 * The documented pre-seed computes this formula itself, so it is pinned: sha256 of the lower-cased address without scheme or trailing slash.
	 */
	public function test_the_site_key_formula_is_pinned() {
		$fixed = static fn() => 'https://Example.test/Study/';
		add_filter( 'option_home', $fixed, 99 );
		$this->assertSame( '0171ae8f0f6d6d15f29b12c72dfdd6af0456159d4e9a403745997fef050f6a32', jlife_questions_site_key() );
		remove_filter( 'option_home', $fixed, 99 );
		$plain = static fn() => 'http://example.test/study';
		add_filter( 'option_home', $plain, 99 );
		$this->assertSame( '0171ae8f0f6d6d15f29b12c72dfdd6af0456159d4e9a403745997fef050f6a32', jlife_questions_site_key(), 'the scheme alone does not matter' );
		remove_filter( 'option_home', $plain, 99 );
	}

	/**
	 * The stored switch exactly as it is in the database, or null.
	 *
	 * @return string|null
	 */
	private function switch_raw() {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'jlife_questions_enabled' ) );
	}

	/**
	 * Save the pastor while the database fails one kind of query on one option.
	 *
	 * @param string $what switch_write, switch_read or record_write.
	 * @return array{code:string,failed:int} The result code and how many queries were failed.
	 */
	private function save_while_failing( $what ) {
		global $wpdb;
		$option = 'record_write' === $what ? JLIFE_QUESTIONS_PASTOR : 'jlife_questions_enabled';
		$failed = 0;
		$break  = static function ( $query ) use ( $what, $option, &$failed ) {
			$kind = 'switch_read' === $what ? '/ AS jl_stored /' : '/^\s*(INSERT|UPDATE)\b/i';
			if ( false === strpos( $query, "'" . $option . "'" ) || ! preg_match( $kind, $query ) ) {
				return $query;
			}
			++$failed;
			return 'SELECT jl_synthetic_failure FROM jl_no_such_table';
		};
		$shown  = $wpdb->hide_errors();
		add_filter( 'query', $break );
		try {
			$code = $this->apply( 'pastor', $this->pastor_fields() )['code'];
		} finally {
			remove_filter( 'query', $break );
			$wpdb->show_errors( $shown );
		}
		return array(
			'code'   => $code,
			'failed' => $failed,
		);
	}

	/**
	 * A copied site: a record for another address, with the switch as given.
	 *
	 * @param string $on '1' or '0'.
	 * @return string The stored record.
	 */
	private function copied_site( $on ) {
		update_option( JLIFE_QUESTIONS_PASTOR, $this->pastor_fields( array( 'site' => 'another-address' ) ), false );
		update_option( 'jlife_questions_enabled', $on, false );
		return $this->stored_raw();
	}

	/**
	 * The switch and pastor audit rows, as action and detail.
	 *
	 * @return string[]
	 */
	private function save_audits() {
		global $wpdb;
		return $wpdb->get_col( 'SELECT CONCAT(action, \' \', detail) FROM ' . jlife_challenges_table( 'audit_log' ) . " WHERE action IN ('questions_switch', 'questions_pastor') ORDER BY id" );
	}

	/**
	 * The switch cannot be written while on: nothing is saved, so the copied site does not reopen.
	 */
	public function test_a_failed_switch_write_saves_nothing() {
		$record = $this->copied_site( '1' );
		$done   = $this->save_while_failing( 'switch_write' );
		$this->assertSame( 1, $done['failed'] );
		$this->assertSame( 'pastor_not_saved', $done['code'] );
		$this->assertSame( '1', $this->switch_raw() );
		$this->assertSame( $record, $this->stored_raw() );
		$this->assertFalse( jlife_questions_open() );
		$this->assertSame( array(), $this->save_audits() );
	}

	/**
	 * Already off, a switch write that would fail leaves it off and the save goes through.
	 */
	public function test_a_failing_switch_write_does_not_matter_when_already_off() {
		foreach ( array( '0', null ) as $before ) {
			$this->copied_site( '0' );
			if ( null === $before ) {
				delete_option( 'jlife_questions_enabled' ); // No row: the write is an insert, and it fails.
			}
			$done = $this->save_while_failing( 'switch_write' );
			$this->assertSame( null === $before ? 1 : 0, $done['failed'] );
			$this->assertSame( 'pastor_saved', $done['code'] );
			$this->assertSame( $before, $this->switch_raw() );
			$this->assertSame( jlife_questions_site_key(), maybe_unserialize( $this->stored_raw() )['site'] );
			$this->assertFalse( jlife_questions_open() );
		}
		$this->assertSame( array( 'questions_pastor []', 'questions_pastor []' ), $this->save_audits() );
	}

	/**
	 * The switch cannot be confirmed: nothing is saved and nothing is audited, whether it was on or off.
	 */
	public function test_a_failed_switch_read_saves_nothing() {
		foreach ( array( '1', '0' ) as $on ) {
			$record = $this->copied_site( $on );
			$done   = $this->save_while_failing( 'switch_read' );
			$this->assertSame( 1, $done['failed'], $on );
			$this->assertSame( 'pastor_not_saved', $done['code'], $on );
			$this->assertSame( '0', $this->switch_raw(), $on );
			$this->assertSame( $record, $this->stored_raw(), $on );
			$this->assertFalse( jlife_questions_open(), $on );
			$this->assertSame( array(), $this->save_audits(), $on );
		}
	}

	/**
	 * The record cannot be written after the switch went off: the switch audit stays, the notice says both.
	 */
	public function test_a_failed_record_write_after_switching_off() {
		$record = $this->copied_site( '1' );
		$done   = $this->save_while_failing( 'record_write' );
		$this->assertSame( 1, $done['failed'] );
		$this->assertSame( 'pastor_not_saved_off', $done['code'] );
		$this->assertSame( '0', $this->switch_raw() );
		$this->assertSame( $record, $this->stored_raw() );
		$this->assertFalse( jlife_questions_open() );
		$this->assertSame( array( 'questions_switch {"on":0}' ), $this->save_audits() );
		$this->assertStringContainsString( 'now off, and the Pastor on Record was not saved', jlife_questions_admin_message( $done['code'] ) );
		$this->assertStringNotContainsString( 'SAVEMARK', strtoupper( (string) file_get_contents( (string) ini_get( 'error_log' ) ) ), 'the failed query is not logged' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the capture file.
	}

	/**
	 * The record cannot be written with the switch already off.
	 */
	public function test_a_failed_record_write_with_the_switch_off() {
		$record = $this->copied_site( '0' );
		$done   = $this->save_while_failing( 'record_write' );
		$this->assertSame( 1, $done['failed'] );
		$this->assertSame( 'pastor_not_saved', $done['code'] );
		$this->assertSame( '0', $this->switch_raw() );
		$this->assertSame( $record, $this->stored_raw() );
		$this->assertFalse( jlife_questions_open() );
		$this->assertSame( array(), $this->save_audits() );
		$this->assertStringContainsString( 'was not saved', jlife_questions_admin_message( $done['code'] ) );
	}

	/**
	 * A failed update of a valid record keeps the old one, and the site stays open.
	 */
	public function test_a_failed_update_of_a_valid_record_keeps_it() {
		$record = $this->stored_raw();
		$done   = $this->save_while_failing( 'record_write' );
		$this->assertSame( 1, $done['failed'] );
		$this->assertSame( 'pastor_not_saved', $done['code'] );
		$this->assertSame( '1', $this->switch_raw() );
		$this->assertSame( $record, $this->stored_raw() );
		$this->assertTrue( jlife_questions_open() );
		$this->assertSame( array(), $this->save_audits() );
	}

	/**
	 * Saving the same valid values again succeeds although nothing changes.
	 */
	public function test_an_unchanged_valid_save_succeeds() {
		$this->assertSame( 'pastor_saved', $this->apply( 'pastor', $this->pastor_fields() )['code'] );
		$record = $this->stored_raw();
		$this->assertSame( 'pastor_saved', $this->apply( 'pastor', $this->pastor_fields() )['code'] );
		$this->assertSame( $record, $this->stored_raw() );
		$this->assertSame( '1', $this->switch_raw() );
		$this->assertTrue( jlife_questions_open() );
		$this->assertSame( array( 'questions_pastor []', 'questions_pastor []' ), $this->save_audits() );
	}

	/**
	 * On a network each site has its own record.
	 */
	public function test_another_site_on_the_network_has_no_record() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs WP_MULTISITE=1.' );
		}
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$record  = get_option( JLIFE_QUESTIONS_PASTOR );
		$enabled = jlife_questions_enabled();
		$ready   = array() !== jlife_questions_pastor();
		restore_current_blog();
		$this->assertFalse( $record );
		$this->assertFalse( $enabled );
		$this->assertFalse( $ready );
		$this->assertTrue( jlife_questions_open() );
	}

	/**
	 * The values appear on no participant page, export, audit row, log or email.
	 */
	public function test_contact_values_never_leave_the_admin_screen() {
		delete_option( JLIFE_QUESTIONS_PASTOR );
		$this->apply( 'pastor', $this->pastor_fields() );
		$this->apply( 'enable', array( 'enabled' => '1' ) );
		$id     = $this->ask( 'a' );
		$export = $this->apply( 'export', array( 'ids' => array( $id ) ) )['text'];
		global $wpdb;
		$audit = (string) wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( 'audit_log' ), ARRAY_A ) );
		$this->assertCount( 1, $this->audits( 'questions_pastor' ) );
		$pages  = $this->participant_html() . jlife_questions_receipt_html();
		$rows   = (string) wp_json_encode( $this->rows() );
		$logged = (string) file_get_contents( (string) ini_get( 'error_log' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the capture file.
		$this->assertStringContainsString( '/ask/', $pages );
		foreach ( array( $pages, $export, $audit, $rows, $logged ) as $text ) {
			$this->assertStringNotContainsString( 'SAVEMARK', $text );
			$this->assertStringNotContainsString( 'savemark@', $text );
			$this->assertStringNotContainsString( 'SAVEMINISTRY', $text );
		}
		$this->assertSame( array(), $this->mails );
	}
}
