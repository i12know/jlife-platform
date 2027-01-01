<?php
/**
 * The optional notice to a devotional's confirmed contributor (#462,
 * docs/challenges-engine-design.md §4k): who is offered the choice, what is sent,
 * to whom, what is recorded, and everything that must send nothing. Written
 * before the feature.
 *
 * Everything is made up: only .test addresses.
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.Security.NonceVerification -- tests read the custom tables and set request globals.

/**
 * Contributor notice tests.
 */
class Test_Question_Contributor_Notice extends Jlife_Challenges_TestCase {

	const PLAN   = 'rpl-life-and-teachings-of-jesus-2026';
	const PASTOR = 'pastormark@example.test';
	const AUTHOR = 'authormark@example.test';
	const OTHER  = 'secondauthormark@example.test';
	const Q      = 'Why did Jesus say the Word became flesh? QUESTIONMARK';
	const TITLE  = 'The Word & “God\'s” Light';

	/**
	 * Mail captured.
	 *
	 * @var array[]
	 */
	private $mails = array();

	/**
	 * How the transport answers, by recipient: 'refuse' or 'throw'.
	 *
	 * @var array<string,string>
	 */
	private $transport = array();

	/**
	 * Previous error_log target.
	 *
	 * @var string|false
	 */
	private $old_log = false;

	/**
	 * Devotional IDs made, by "day lang".
	 *
	 * @var array<string,int>
	 */
	private $posts = array();

	/**
	 * The Studies plugin is not loaded by this suite.
	 */
	public static function wpSetUpBeforeClass() {
		parent::wpSetUpBeforeClass();
		if ( ! function_exists( 'jlife_studies_get_reading_day' ) ) {
			require_once dirname( __DIR__, 2 ) . '/jlife-studies/jlife-studies.php';
		}
	}

	/**
	 * Reading pages, a Pastor on Record, intake on, and a confirmed contributor on
	 * the Day 1 English devotional.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		jlife_studies_register_reading_day();
		jlife_challenges_register_devotional();
		$plan = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/jlife-studies/tests/fixtures/plan-primary.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		jlife_studies_import_reading_plan( $plan );
		update_option( 'jlife_questions_enabled', '1' );
		$this->record_pastor();
		$this->posts = array();
		$this->contributor( $this->devotional( 'd001', 'en', self::TITLE ), self::AUTHOR );
		$this->transport = array();
		$this->old_log   = ini_get( 'error_log' );
		ini_set( 'error_log', (string) tempnam( sys_get_temp_dir(), 'jlc' ) ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- capture log lines.
		$this->mails = array();
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	/**
	 * Clean up.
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
	 * Record an email instead of sending it; answer as the test says.
	 *
	 * @param null|bool $pre  Short-circuit.
	 * @param array     $atts Mail arguments.
	 * @return bool
	 * @throws RuntimeException When the test says the transport throws.
	 */
	public function capture_mail( $pre, $atts ) {
		unset( $pre );
		$this->mails[] = $atts;
		$how           = $this->transport[ $atts['to'] ] ?? '';
		if ( 'throw' === $how ) {
			throw new RuntimeException( 'THROWMARK ' . $atts['to'] );
		}
		return 'refuse' !== $how;
	}

	// -- Helpers -------------------------------------------------------------

	/**
	 * A devotional of the plan.
	 *
	 * @param string $day    Day ID.
	 * @param string $lang   en or vi.
	 * @param string $title  Title.
	 * @param string $status Post status.
	 * @return int
	 */
	private function devotional( $day = 'd001', $lang = 'en', $title = self::TITLE, $status = 'publish' ) {
		$id = $this->make_devotional( $status, '<p>PASSAGEMARK body</p>', $day, $lang );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => wp_slash( $title ),
			)
		);
		$this->posts[ "$day $lang" ] = $id;
		return $id;
	}

	/**
	 * Store an address and, unless told not to, confirm it.
	 *
	 * @param int    $post    Devotional.
	 * @param string $email   Address.
	 * @param bool   $confirm Confirm it.
	 */
	private function contributor( $post, $email, $confirm = true ) {
		jlife_challenges_devotional_set_contributor( $this->u['organizer'], $post, $email );
		if ( $confirm ) {
			$this->assertTrue( jlife_challenges_devotional_confirm_contributor( $this->u['organizer'], $post ) );
		}
	}

	/**
	 * The /ask/ form as the screen builds it.
	 *
	 * @param string $who    Fixture user.
	 * @param string $day    Day key.
	 * @param array  $values Kept values.
	 * @return string
	 */
	private function form( $who = 'a', $day = 'd001', $values = array() ) {
		wp_set_current_user( $this->u[ $who ] );
		$view = jlife_challenges_day_view( $this->u[ $who ], '' === $day ? null : $day );
		return jlife_questions_form_html( $view, $values, '', jlife_questions_contributor_offer( $this->u[ $who ], jlife_questions_view_day( $view ) ) );
	}

	/**
	 * What a browser would post for the ticked box of a form: empty without an offer.
	 *
	 * @param string $html Form.
	 * @return array
	 */
	private function tick( $html ) {
		if ( ! preg_match_all( '/name="(jl_contrib_[a-z]+)" value="([^"]*)"/', $html, $m ) ) {
			return array();
		}
		return array( 'jl_contrib' => '1' ) + array_combine( $m[1], $m[2] );
	}

	/**
	 * Post the question form.
	 *
	 * @param array  $extra Further posted fields.
	 * @param string $who   Fixture user.
	 * @param string $day   Day key.
	 * @param string $text  Question.
	 * @return array Result of jlife_questions_process_request().
	 */
	private function post( array $extra = array(), $who = 'a', $day = 'd001', $text = self::Q ) {
		wp_set_current_user( $this->u[ $who ] );
		$view = jlife_challenges_day_view( $this->u[ $who ], '' === $day ? null : $day );
		return jlife_questions_process_request(
			$this->u[ $who ],
			$view,
			$extra + array(
				'_jlife_ask'  => wp_create_nonce( 'jlife_ask_' . jlife_questions_view_day( $view ) ),
				'jl_question' => $text,
				'jl_ref'      => 'John 1:14',
			)
		);
	}

	/**
	 * Recipients in the order mail was tried.
	 *
	 * @return string[]
	 */
	private function recipients() {
		return array_column( $this->mails, 'to' );
	}

	/**
	 * Detail of every audit row of an action.
	 *
	 * @param string $action Action.
	 * @return array[]
	 */
	private function audits( $action = 'question_contributor_notice' ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'audit_log' ) . ' WHERE action = %s ORDER BY id', $action ), ARRAY_A );
	}

	/**
	 * Stored questions.
	 *
	 * @return array[]
	 */
	private function rows() {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( 'bible_questions' ) . ' ORDER BY id', ARRAY_A );
	}

	/**
	 * The error log so far.
	 *
	 * @return string
	 */
	private function logged() {
		return (string) file_get_contents( (string) ini_get( 'error_log' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/**
	 * Only the pastor got mail, the question is stored and the box left no trace
	 * beyond the recorded "not attempted".
	 *
	 * @param string $why Case.
	 */
	private function assert_pastor_only( $why ) {
		$this->assertSame( array( self::PASTOR ), $this->recipients(), $why );
	}

	/**
	 * A second campaign of the same plan, five days later, with its own reader.
	 *
	 * @param string $status Campaign status.
	 * @return array{campaign:int,user:int}
	 */
	private function second_campaign( $status = 'active' ) {
		$id = jlife_challenges_create_campaign(
			$this->u['organizer'],
			array(
				'campaign_key' => 'second-' . wp_generate_password( 6, false ),
				'plan_id'      => self::PLAN,
				'title'        => 'Second round (test)',
				'start_date'   => '2026-12-25',
				'end_date'     => '2027-04-07',
				'status'       => $status,
			)
		);
		$this->assertIsInt( $id );
		$user            = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->u['late'] = $user;
		$this->assertIsInt( jlife_challenges_enroll_solo( $user, $id, 'adult' ) );
		return array(
			'campaign' => $id,
			'user'     => $user,
		);
	}

	// -- The offer -----------------------------------------------------------

	/**
	 * The box: unticked, names the devotional, carries plain values and one keyed hash.
	 */
	public function test_the_offer_is_an_unticked_box_naming_the_devotional() {
		$html = $this->form();
		$this->assertStringContainsString( esc_html( 'My question is about the devotional “' . self::TITLE . '”. Let its contributor know that a question came in.' ), $html );
		$this->assertStringContainsString( esc_html( 'The contributor will not see your question, your name or anything about you. Leave this unticked if your question is personal or about something else.' ), $html );
		$this->assertStringContainsString( 'type="checkbox" name="jl_contrib" value="1"', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="jl_contrib"[^>]*checked/', $html );
		$fields = $this->tick( $html );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $fields['jl_contrib_offer'] );
		$this->assertSame(
			array(
				'jl_contrib'          => '1',
				'jl_contrib_campaign' => (string) $this->campaign,
				'jl_contrib_post'     => (string) $this->posts['d001 en'],
				'jl_contrib_lang'     => 'en',
				'jl_contrib_offer'    => $fields['jl_contrib_offer'],
			),
			$fields
		);
		// Neither the address nor an unkeyed hash of it or of the saved state.
		$post = $this->posts['d001 en'];
		foreach ( array(
			self::AUTHOR,
			hash( 'sha256', self::AUTHOR ),
			md5( self::AUTHOR ),
			jlife_challenges_devotional_contributor_fingerprint( self::AUTHOR ),
			jlife_challenges_devotional_contributor_state( $post ),
		) as $secret ) {
			$this->assertStringNotContainsString( $secret, $html );
		}
		$this->assertStringNotContainsString( 'authormark', $html );
		$this->assertStringNotContainsString( '@', $html );
		$this->assertDoesNotMatchRegularExpression( '#jl_contrib_url|href="[^"]*jl_contrib#', $html );
	}

	/**
	 * Without an offer the form is, byte for byte, what it was before #462.
	 */
	public function test_without_an_offer_the_form_is_unchanged() {
		jlife_challenges_devotional_set_contributor( $this->u['organizer'], $this->posts['d001 en'], '' );
		wp_set_current_user( $this->u['a'] );
		$view            = jlife_challenges_day_view( $this->u['a'], 'd001' );
		$view['reading'] = array( 'day' => array( 'passages' => array( array( 'display' => 'John 1:14' ) ) ) );
		$expected        = '<section class="jl-ask"><h1>Have a Bible question?</h1>'
			. '<p>' . esc_html( "Questions are part of growing in God's Word. If you're comfortable, consider discussing your question with your group first—we learn together. You can also ask our pastors privately, whether or not you're in a group." ) . '</p>'
			. '<form method="post" class="jl-soap jl-ask-form" action="' . esc_url( jlife_challenges_screen_url( 'ask', 'd001' ) ) . '">'
			. wp_nonce_field( 'jlife_ask_d001', '_jlife_ask', true, false )
			. '<input type="hidden" name="jl_day" value="d001">'
			. '<label for="jl-ask-ref">Scripture passage (optional)</label>'
			. '<input type="text" id="jl-ask-ref" name="jl_ref" maxlength="100" value="John 1:14" style="width:100%">'
			. '<label for="jl-ask-q">Your question</label>'
			. '<textarea id="jl-ask-q" name="jl_question" rows="7" maxlength="1000" required style="min-height:9rem"></textarea>'
			. '<div class="jl-note"><p>What happens next?</p>'
			. '<p style="font-weight:400">Your question is visible to authorized pastors, not to your group or other participants. Pastors may choose questions for an optional Bible Q&amp;A after Sunday worship and discuss them without saying who asked. Please do not expect an immediate or personal reply; not every question can be covered.</p></div>'
			. '<p class="jl-soap-def">This form is for Bible questions. It is not watched for urgent needs.</p>'
			. '<button type="submit" class="jl-button jl-primary">Submit Question to Pastors</button>'
			. '</form></section>';
		$this->assertSame( $expected, jlife_questions_form_html( $view ) );
		$this->assertSame( $expected, jlife_questions_form_html( $view, array(), '', jlife_questions_contributor_offer( $this->u['a'], 'd001' ) ) );
	}

	/**
	 * Everything that gives no offer, and therefore no mail even when ticked.
	 *
	 * @return array[]
	 */
	public function no_offer_cases() {
		$names = array( 'intake off', 'no pastor', 'general question', 'only the other language', 'draft', 'trashed', 'unopened day', 'read ahead', 'closed campaign', 'no contributor', 'unconfirmed', 'replaced, unconfirmed', 'removed', 'copied site', 'pastor address', 'pastor address, other case', 'minor', 'unknown band', 'minor elsewhere', 'unknown band elsewhere', 'waiting list minor', 'untitled' );
		return array_combine( $names, array_map( static fn( $n ) => array( $n ), $names ) );
	}

	/**
	 * No offer, and a ticked post with the values a form would have had sends nothing.
	 *
	 * @dataProvider no_offer_cases
	 * @param string $which Case.
	 */
	public function test_no_offer( $which ) {
		global $wpdb;
		$shown = $this->tick( $this->form() );
		$this->assertNotEmpty( $shown );
		$post        = $this->posts['d001 en'];
		$day         = 'd001';
		$who         = 'a';
		$enrollments = jlife_challenges_table( 'enrollments' );
		$campaigns   = jlife_challenges_table( 'campaigns' );
		switch ( $which ) {
			case 'intake off':
				update_option( 'jlife_questions_enabled', '0' );
				break;
			case 'no pastor':
				delete_option( JLIFE_QUESTIONS_PASTOR );
				break;
			case 'general question':
				$this->assertNull( jlife_questions_contributor_offer( $this->u['a'], '' ) );
				$this->assertIsInt( jlife_questions_submit( $this->u['a'], '', '', self::Q, array( 'campaign' => $shown['jl_contrib_campaign'], 'post' => $shown['jl_contrib_post'], 'lang' => 'en' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				$this->assert_pastor_only( $which );
				return;
			case 'only the other language':
				update_post_meta( $post, '_jlife_dev_lang', 'vi' );
				break;
			case 'draft':
				wp_update_post( array( 'ID' => $post, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				break;
			case 'trashed':
				wp_trash_post( $post );
				break;
			case 'unopened day':
			case 'read ahead':
				$day = 'd005';
				$this->contributor( $this->devotional( 'd005' ), self::AUTHOR );
				if ( 'read ahead' === $which ) {
					$who             = 'starter';
					$this->u[ $who ] = self::factory()->user->create( array( 'role' => 'subscriber' ) );
					$this->assertIsInt( jlife_challenges_enroll_solo( $this->u[ $who ], $this->campaign, 'adult' ) );
					$group = jlife_challenges_start_group( $this->u[ $who ], 'Ahead Group' );
					for ( $i = 1; $i < JLIFE_CHALLENGES_READ_AHEAD_MIN_MEMBERS; $i++ ) {
						$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], self::factory()->user->create(), $group['id'] ) );
					}
					$this->assertTrue( jlife_challenges_can_read_ahead( $this->u[ $who ], $this->campaign_row() ) );
				}
				break;
			case 'closed campaign':
				$wpdb->update( $campaigns, array( 'status' => 'closed' ), array( 'id' => $this->campaign ) );
				break;
			case 'no contributor':
				delete_post_meta( $post, '_jlife_dev_contributor_email' );
				delete_post_meta( $post, '_jlife_dev_contributor_confirmed' );
				break;
			case 'unconfirmed':
				delete_post_meta( $post, '_jlife_dev_contributor_confirmed' );
				break;
			case 'replaced, unconfirmed':
				$this->contributor( $post, self::OTHER, false );
				break;
			case 'removed':
				jlife_challenges_devotional_set_contributor( $this->u['organizer'], $post, '' );
				break;
			case 'copied site':
				add_filter( 'pre_option_home', static fn() => 'https://copied-site.example.test' );
				$this->record_pastor();
				break;
			case 'pastor address':
				$this->contributor( $post, self::PASTOR );
				break;
			case 'pastor address, other case':
				$this->contributor( $post, 'PastorMark@Example.TEST' );
				break;
			case 'minor':
				$wpdb->update( $enrollments, array( 'age_band' => 'minor' ), array( 'user_id' => $this->u['a'] ) );
				break;
			case 'unknown band':
				$wpdb->update( $enrollments, array( 'age_band' => '' ), array( 'user_id' => $this->u['a'] ) );
				break;
			case 'minor elsewhere':
			case 'unknown band elsewhere':
				$wpdb->insert(
					$enrollments,
					array(
						'campaign_id' => $this->campaign + 1000,
						'user_id'     => $this->u['a'],
						'status'      => 'left',
						'age_band'    => 'minor elsewhere' === $which ? 'minor' : '',
					)
				);
				break;
			case 'waiting list minor':
				jlife_challenges_set_waiting_for_official( $this->u['a'], 'minor' );
				break;
			case 'untitled':
				wp_update_post( array( 'ID' => $post, 'post_title' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				break;
		}
		$this->assertNull( jlife_questions_contributor_offer( $this->u[ $who ], $day ), $which );
		if ( ! in_array( $which, array( 'intake off', 'no pastor', 'closed campaign' ), true ) ) {
			$this->assertStringNotContainsString( 'jl_contrib', $this->form( $who, $day ), $which );
		}
		$this->post( $shown, $who, $day );
		$this->assertNotContains( self::AUTHOR, $this->recipients(), $which );
		$this->assertNotContains( self::OTHER, $this->recipients(), $which );
		foreach ( $this->audits() as $audit ) {
			$this->assertSame( '{"result":"not_attempted"}', $audit['detail'], $which );
		}
	}

	// -- Sending -------------------------------------------------------------

	/**
	 * Ticked: the pastor's notice first and unchanged, then one to the contributor.
	 */
	public function test_a_ticked_question_sends_one_separate_notice_after_the_pastors() {
		$this->post( array(), 'b' );
		$plain       = $this->mails[0];
		$this->mails = array();
		$done        = $this->post( $this->tick( $this->form() ) );
		$this->assertSame( 'sent', $done['result'] );
		$this->assertSame( array( self::PASTOR, self::AUTHOR ), $this->recipients() );
		$this->assertSame( $plain, $this->mails[0], "the pastor's message is the same ticked or not" );
		$mail = $this->mails[1];
		$this->assertSame( '', $mail['headers'], 'no Cc, Bcc, Reply-To or From' );
		$this->assertSame( array(), $mail['attachments'] );
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$url  = (string) get_permalink( jlife_studies_find_reading_day( self::PLAN, 'd001' ) );
		$this->assertStringNotContainsString( '?', $url );
		$this->assertSame( "$site: a reader asked about your devotional", $mail['subject'] );
		$this->assertSame( $this->english( self::TITLE, $url ), $mail['message'] );

		$audits = $this->audits();
		$this->assertCount( 1, $audits, 'none for the unticked question' );
		$this->assertSame( '{"result":"accepted"}', $audits[0]['detail'] );
		$this->assertSame( '0', $audits[0]['actor_user_id'] );
		$this->assertSame( 'question', $audits[0]['object_type'] );
		$this->assertSame( (int) $this->rows()[1]['id'], (int) $audits[0]['object_id'] );
		$this->assertSame( $this->campaign, (int) $audits[0]['campaign_id'] );
		$this->assertCount( 2, $this->audits( 'question_notice' ) );
	}

	/**
	 * The English notice, exactly.
	 *
	 * @param string $title Title.
	 * @param string $url   Reading page, or ''.
	 * @return string
	 */
	private function english( $title, $url ) {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . "\n\n"
			. "A reader has asked a Bible question about your devotional:\n$title\n"
			. ( '' !== $url ? "Devotional page: $url\n" : '' ) . "\n"
			. "This notice does not include the question or say who asked. The Pastor on Record is responsible for questions on this site.\n"
			. "You are welcome to contact the Pastor on Record to coordinate.\n"
			. "If you do not want these notices, please tell the ministry.\n\n"
			. 'This is an automatic notice.';
	}

	/**
	 * Existing callers and an unticked box stay pastor-only.
	 */
	public function test_pastor_only_is_the_default() {
		$this->assertNotEmpty( $this->tick( $this->form() ) );
		$this->assertIsInt( jlife_questions_submit( $this->u['a'], 'd001', 'John 1:14', self::Q ) );
		$fields = $this->tick( $this->form( 'b' ) );
		unset( $fields['jl_contrib'] );
		$this->post( $fields, 'b' );
		$this->assertSame( array( self::PASTOR, self::PASTOR ), $this->recipients() );
		$this->assertSame( array(), $this->audits() );
	}

	/**
	 * The screen itself passes the ticked box on, and keeps nothing of it in the address.
	 */
	public function test_the_screen_post_sends_both() {
		$fields = $this->tick( $this->form() );
		wp_set_current_user( $this->u['a'] );
		if ( function_exists( 'jlife_auth_record_consent' ) ) {
			jlife_auth_record_consent( $this->u['a'] ); // The screen's own gate, when jlife-auth is loaded.
		}
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = $fields + array(
			'_jlife_ask'  => wp_create_nonce( 'jlife_ask_d001' ),
			'jl_day'      => 'd001',
			'jl_question' => self::Q,
			'jl_ref'      => '',
		);
		$stop                      = static function ( $location ) {
			throw new RuntimeException( esc_url_raw( $location ) );
		};
		add_filter( 'wp_redirect', $stop );
		$to = '';
		try {
			jlife_questions_screen_ask();
		} catch ( RuntimeException $e ) {
			$to = $e->getMessage();
		}
		remove_filter( 'wp_redirect', $stop );
		$this->assertStringContainsString( 'sent=1', $to );
		$this->assertStringNotContainsString( 'contrib', $to );
		$this->assertSame( array( self::PASTOR, self::AUTHOR ), $this->recipients() );
	}

	/**
	 * A refused question keeps the tick, for the same devotional only.
	 */
	public function test_the_tick_is_kept_after_a_validation_error() {
		$fields = $this->tick( $this->form() );
		$done   = $this->post( $fields, 'a', 'd001', 'short' );
		$this->assertSame( 'error', $done['result'] );
		$this->assertMatchesRegularExpression( '/name="jl_contrib" value="1"[^>]* checked/', $this->form( 'a', 'd001', $done['values'] ) );
		$other = $this->devotional( 'd001', 'vi', 'Bài khác' );
		$this->contributor( $other, self::OTHER );
		update_user_meta( $this->u['a'], 'locale', 'vi' );
		$this->assertDoesNotMatchRegularExpression( '/name="jl_contrib" value="1"[^>]* checked/', $this->form( 'a', 'd001', $done['values'] ), 'a tick never moves to another devotional' );
		$this->assertSame( array(), $this->mails );
	}

	/**
	 * What changed between the form and the submit.
	 *
	 * @return array[]
	 */
	public function changes_after_the_offer() {
		return array(
			'confirmation dropped'      => array( 'dropped', '' ),
			'replaced, new confirmed'   => array( 'replaced', '' ),
			'same address reconfirmed'  => array( 'reconfirmed', '' ),
			'title edited'              => array( 'title', '' ),
			'content edited'            => array( 'content', '' ),
			'replaced, not confirmed'   => array( 'unconfirmed', '' ),
			'back to draft'             => array( 'draft', '' ),
			'language changed'          => array( 'language', '' ),
			'campaign changed'          => array( 'campaign', '' ),
			'pastor is the contributor' => array( 'pastor', '' ),
		);
	}

	/**
	 * Only what is still true at send time is sent.
	 *
	 * @dataProvider changes_after_the_offer
	 * @param string $change Change.
	 * @param string $to     Contributor who should get it, or ''.
	 */
	public function test_a_change_after_the_offer( $change, $to ) {
		global $wpdb;
		$post = $this->posts['d001 en'];
		if ( 'reconfirmed' === $change ) { // Confirmed some time before the reader opens the form.
			$record = get_post_meta( $post, '_jlife_dev_contributor_confirmed', true );
			update_post_meta( $post, '_jlife_dev_contributor_confirmed', array( 'when' => '2026-01-01 00:00:00' ) + $record );
		}
		$fields = $this->tick( $this->form() );
		switch ( $change ) {
			case 'dropped':
				delete_post_meta( $post, '_jlife_dev_contributor_confirmed' );
				break;
			case 'replaced':
				$this->contributor( $post, self::OTHER );
				break;
			case 'unconfirmed':
				$this->contributor( $post, self::OTHER, false );
				break;
			case 'reconfirmed':
				delete_post_meta( $post, '_jlife_dev_contributor_confirmed' );
				$this->assertTrue( jlife_challenges_devotional_confirm_contributor( $this->u['organizer'], $post ) );
				break;
			case 'title':
				wp_update_post( array( 'ID' => $post, 'post_title' => 'Another title' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				break;
			case 'content':
				wp_update_post( array( 'ID' => $post, 'post_content' => '<p>Rewritten body</p>' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				break;
			case 'draft':
				wp_update_post( array( 'ID' => $post, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				break;
			case 'language':
				$this->contributor( $this->devotional( 'd001', 'vi' ), self::OTHER );
				update_user_meta( $this->u['a'], 'locale', 'vi' );
				break;
			case 'campaign':
				$this->set_now( '2026-12-26 18:00:00' );
				$second = $this->second_campaign();
				$wpdb->update( jlife_challenges_table( 'enrollments' ), array( 'status' => 'left' ), array( 'user_id' => $this->u['a'] ) );
				$wpdb->update( jlife_challenges_table( 'enrollments' ), array( 'campaign_id' => $second['campaign'] ), array( 'user_id' => $second['user'] ) );
				$this->assertIsInt( jlife_challenges_enroll_solo( $this->u['a'], $second['campaign'], 'adult' ) );
				$this->assertSame( $second['campaign'], (int) jlife_challenges_participant_campaign( $this->u['a'] )['campaign']['id'] );
				break;
			case 'pastor':
				update_option( JLIFE_QUESTIONS_PASTOR, array( 'email' => self::AUTHOR ) + get_option( JLIFE_QUESTIONS_PASTOR ), false );
				break;
		}
		$done = $this->post( $fields );
		$this->assertSame( 'sent', $done['result'], $change );
		$pastor = 'pastor' === $change ? self::AUTHOR : self::PASTOR;
		$this->assertSame( '' === $to ? array( $pastor ) : array( $pastor, $to ), $this->recipients() );
		$this->assertSame( '{"result":"' . ( '' === $to ? 'not_attempted' : 'accepted' ) . '"}', $this->audits()[0]['detail'] );
	}

	// -- The exact offer -------------------------------------------------------

	/**
	 * Values that are not the keyed hash of this offer.
	 *
	 * @return array[]
	 */
	public function bad_offer_values() {
		$names = array( 'missing', 'empty', 'array', 'number', 'tampered', 'another asker', 'another day' );
		return array_combine( $names, array_map( static fn( $n ) => array( $n ), $names ) );
	}

	/**
	 * With the plain values all correct, only the right keyed hash sends.
	 *
	 * @dataProvider bad_offer_values
	 * @param string $which Case.
	 */
	public function test_only_the_value_of_this_offer_sends( $which ) {
		$fields = $this->tick( $this->form() );
		$good   = $fields['jl_contrib_offer'];
		switch ( $which ) {
			case 'missing':
				unset( $fields['jl_contrib_offer'] );
				break;
			case 'empty':
				$fields['jl_contrib_offer'] = '';
				break;
			case 'array':
				$fields['jl_contrib_offer'] = array( $good );
				break;
			case 'number':
				$fields['jl_contrib_offer'] = 1;
				break;
			case 'tampered':
				$fields['jl_contrib_offer'] = substr( $good, 0, -1 ) . ( '0' === substr( $good, -1 ) ? '1' : '0' );
				break;
			case 'another asker':
				$fields['jl_contrib_offer'] = $this->tick( $this->form( 'b' ) )['jl_contrib_offer'];
				break;
			case 'another day':
				$this->contributor( $this->devotional( 'd002' ), self::AUTHOR );
				$this->set_now( '2026-12-26 18:00:00' ); // Day 2 has opened.
				$fields['jl_contrib_offer'] = $this->tick( $this->form( 'a', 'd002' ) )['jl_contrib_offer'];
				break;
		}
		if ( isset( $fields['jl_contrib_offer'] ) ) {
			$this->assertNotSame( $good, $fields['jl_contrib_offer'] );
		}
		$this->assertSame( 'sent', $this->post( $fields )['result'] );
		$this->assert_pastor_only( $which );
		$this->assertSame( '{"result":"not_attempted"}', $this->audits()[0]['detail'] );
	}

	/**
	 * After a change, a form shown again is unticked, and a fresh tick sends.
	 */
	public function test_a_fresh_tick_after_a_change() {
		$fields = $this->tick( $this->form() );
		$post   = $this->posts['d001 en'];
		$this->contributor( $post, self::OTHER );
		$done = $this->post( $fields, 'a', 'd001', 'short' );
		$this->assertSame( 'error', $done['result'] );
		$again = $this->form( 'a', 'd001', $done['values'] );
		$this->assertStringContainsString( 'name="jl_contrib"', $again );
		$this->assertDoesNotMatchRegularExpression( '/name="jl_contrib" value="1"[^>]* checked/', $again, 'the reader opts in afresh' );

		$this->post( $fields );
		$this->assert_pastor_only( 'stale' );

		$this->mails = array();
		$fresh       = $this->tick( $again );
		$this->assertNotSame( $fields['jl_contrib_offer'], $fresh['jl_contrib_offer'] );
		$this->post( $fresh, 'a', 'd001', self::Q . ' again' );
		$this->assertSame( array( self::PASTOR, self::OTHER ), $this->recipients() );
	}

	/**
	 * Edits made elsewhere, which this request's cache does not know about.
	 *
	 * @return array[]
	 */
	public function edits_behind_the_cache() {
		return array(
			'content'        => array( 'content' ),
			'back to draft'  => array( 'draft' ),
			'pastor changed' => array( 'pastor' ),
		);
	}

	/**
	 * The check after the pastor's notice reads the database, not the cache.
	 *
	 * @dataProvider edits_behind_the_cache
	 * @param string $which Case.
	 */
	public function test_the_send_check_reads_the_database( $which ) {
		global $wpdb;
		$fields = $this->tick( $this->form() );
		$post   = $this->posts['d001 en'];
		$edit   = function ( $pre ) use ( &$edit, $which, $post, $wpdb ) {
			remove_filter( 'pre_wp_mail', $edit, 5 ); // During the pastor's notice only.
			if ( 'content' === $which ) {
				$wpdb->update( $wpdb->posts, array( 'post_content' => 'Edited elsewhere' ), array( 'ID' => $post ) );
			} elseif ( 'draft' === $which ) {
				$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $post ) );
			} else {
				$record = array( 'email' => self::AUTHOR ) + get_option( JLIFE_QUESTIONS_PASTOR );
				$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $record ) ), array( 'option_name' => JLIFE_QUESTIONS_PASTOR ) );
			}
			return $pre;
		};
		add_filter( 'pre_wp_mail', $edit, 5 );
		$this->post( $fields );
		$this->assert_pastor_only( $which );
		$this->assertSame( '{"result":"not_attempted"}', $this->audits()[0]['detail'] );
	}

	/**
	 * The Pastor on Record changes while the first notice is being sent.
	 *
	 * @return array[]
	 */
	public function pastor_changes_during_the_first_notice() {
		$out = array();
		foreach ( array( 'old', 'new' ) as $which ) {
			foreach ( array( 'accept', 'refuse', 'throw' ) as $how ) {
				$out[ "contributor is the $which pastor, pastor mail $how" ] = array( $which, $how );
			}
		}
		return $out;
	}

	/**
	 * Neither the pastor just written to nor the new one gets a second notice.
	 *
	 * @dataProvider pastor_changes_during_the_first_notice
	 * @param string $which Which pastor the contributor is.
	 * @param string $how   Transport answer for the pastor's notice.
	 */
	public function test_no_second_notice_to_either_pastor( $which, $how ) {
		$mixed = 'AuthorMark@Example.TEST';
		$first = 'old' === $which ? $mixed : self::PASTOR;
		$next  = 'old' === $which ? 'next@example.test' : $mixed;
		update_option( JLIFE_QUESTIONS_PASTOR, array( 'email' => 'someone@example.test' ) + get_option( JLIFE_QUESTIONS_PASTOR ), false );
		$fields = $this->tick( $this->form() ); // Offered: the contributor is then nobody's pastor.
		update_option( JLIFE_QUESTIONS_PASTOR, array( 'email' => $first ) + get_option( JLIFE_QUESTIONS_PASTOR ), false );
		$this->transport = array( $first => $how );
		$change          = function ( $pre ) use ( &$change, $next ) {
			remove_filter( 'pre_wp_mail', $change, 5 );
			update_option( JLIFE_QUESTIONS_PASTOR, array( 'email' => $next ) + get_option( JLIFE_QUESTIONS_PASTOR ), false );
			return $pre;
		};
		add_filter( 'pre_wp_mail', $change, 5 );
		$this->assertSame( 'sent', $this->post( $fields )['result'] );
		$this->assertSame( array( $first ), $this->recipients() );
		$this->assertSame( '{"result":"not_attempted"}', $this->audits()[0]['detail'] );
	}

	/**
	 * Crafted posts. None chooses a recipient.
	 */
	public function test_crafted_posts_never_choose_a_recipient() {
		$good = $this->tick( $this->form() );
		$bad  = array(
			'no context'       => array( 'jl_contrib' => '1' ),
			'another campaign' => array( 'jl_contrib_campaign' => (string) ( $this->campaign + 1 ) ) + $good,
			'another post'     => array( 'jl_contrib_post' => (string) $this->devotional( 'd002' ) ) + $good,
			'another language' => array( 'jl_contrib_lang' => 'vi' ) + $good,
			'address as post'  => array( 'jl_contrib_post' => 'intruder@example.test' ) + $good,
			'url as language'  => array( 'jl_contrib_lang' => 'https://intruder.example.test/' ) + $good,
			'array context'    => array(
				'jl_contrib_campaign' => array( $good['jl_contrib_campaign'] ),
				'jl_contrib_post'     => array( $good['jl_contrib_post'] ),
				'jl_contrib_lang'     => array( 'en' ),
			) + $good,
			'array box'        => array( 'jl_contrib' => array( '1' ) ) + $good,
			'other box value'  => array( 'jl_contrib' => 'yes' ) + $good,
		);
		$n    = 0;
		foreach ( $bad as $name => $fields ) {
			$this->mails = array();
			$who         = array( 'a', 'b', 'c' )[ $n % 3 ];
			if ( isset( $fields['jl_contrib_offer'] ) ) { // The asker's own, so that only the crafted part is wrong.
				$fields['jl_contrib_offer'] = $this->tick( $this->form( $who ) )['jl_contrib_offer'];
			}
			$done = $this->post( $fields, $who, 'd001', self::Q . ' ' . ( ++$n ) );
			$this->assertSame( 'sent', $done['result'], $name );
			$this->assert_pastor_only( $name );
		}
		foreach ( $this->audits() as $audit ) {
			$this->assertSame( '{"result":"not_attempted"}', $audit['detail'] );
		}
		$this->mails = array();
		$user        = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertIsInt( jlife_challenges_enroll_solo( $user, $this->campaign, 'adult' ) );
		$this->u['d'] = $user;
		$this->post(
			$this->tick( $this->form( 'd' ) ) + array(
				'jl_contrib_email' => 'intruder@example.test',
				'jl_contrib_to'    => 'intruder@example.test',
				'jl_contrib_url'   => 'https://intruder.example.test/',
			),
			'd'
		);
		$this->assertSame( array( self::PASTOR, self::AUTHOR ), $this->recipients() );
		$this->assertStringNotContainsString( 'intruder', (string) wp_json_encode( $this->mails ) );
	}

	/**
	 * Two campaigns of one plan, and different contributors by day and language.
	 */
	public function test_the_right_contributor_for_campaign_day_and_language() {
		$this->contributor( $this->devotional( 'd002', 'en', 'Day two' ), 'day2@example.test' );
		$this->contributor( $this->devotional( 'd001', 'vi', 'Ngày một' ), 'vi1@example.test' );
		$this->set_now( '2026-12-26 18:00:00' );
		$second = $this->second_campaign();
		// Day 2 of the second round is Dec 26; the first round is on Day 7.
		$shown = $this->tick( $this->form( 'late', 'd002' ) );
		$this->assertSame( (string) $second['campaign'], $shown['jl_contrib_campaign'] );
		$this->post( $shown, 'late', 'd002' );
		$this->assertSame( array( self::PASTOR, 'day2@example.test' ), $this->recipients() );
		$this->assertSame( $second['campaign'], (int) $this->audits()[0]['campaign_id'] );

		$this->mails = array();
		$this->post( $this->tick( $this->form( 'a', 'd001' ) ) );
		$this->assertSame( array( self::PASTOR, self::AUTHOR ), $this->recipients() );

		$this->mails = array();
		update_user_meta( $this->u['b'], 'locale', 'vi' );
		$this->post( $this->tick( $this->form( 'b', 'd001' ) ), 'b' );
		$this->assertSame( array( self::PASTOR, 'vi1@example.test' ), $this->recipients() );

		// A day the second round has not reached is not offered there, whatever the first round has.
		$this->contributor( $this->devotional( 'd005', 'en', 'Day five' ), 'day5@example.test' );
		$this->assertNull( jlife_questions_contributor_offer( $second['user'], 'd005' ) );
		$this->assertNotNull( jlife_questions_contributor_offer( $this->u['a'], 'd005' ) );
	}

	/**
	 * The public page address is given only when that page belongs to this campaign and is published.
	 */
	public function test_the_page_address_only_for_the_public_campaign() {
		$this->set_now( '2026-12-26 18:00:00' );
		$this->second_campaign();
		$public = (int) jlife_challenges_devotional_public_campaign( self::PLAN )['id'];
		$mine   = $public === $this->campaign ? 'a' : 'late';
		$other  = 'a' === $mine ? 'late' : 'a';
		$url    = (string) get_permalink( jlife_studies_find_reading_day( self::PLAN, 'd001' ) );

		$this->post( $this->tick( $this->form( $other ) ), $other );
		$this->assertSame( $this->english( self::TITLE, '' ), $this->mails[1]['message'], "another campaign's page" );

		$this->mails = array();
		$this->post( $this->tick( $this->form( $mine ) ), $mine );
		$this->assertSame( $this->english( self::TITLE, $url ), $this->mails[1]['message'] );

		$this->mails = array();
		wp_update_post(
			array(
				'ID'          => jlife_studies_find_reading_day( self::PLAN, 'd001' )->ID,
				'post_status' => 'draft',
			)
		);
		$this->post( $this->tick( $this->form( $mine ) ), $mine, 'd001', self::Q . ' again' );
		$this->assertSame( $this->english( self::TITLE, '' ), $this->mails[1]['message'], 'an unpublished page' );
	}

	/**
	 * Every pastor outcome against every contributor outcome.
	 *
	 * @return array[]
	 */
	public function outcomes() {
		$out = array();
		foreach ( array( 'accept', 'refuse', 'throw' ) as $pastor ) {
			foreach ( array( 'accept', 'refuse', 'throw' ) as $author ) {
				$out[ "pastor $pastor, contributor $author" ] = array( $pastor, $author );
			}
		}
		return $out;
	}

	/**
	 * Neither notice disturbs the other, the question or the receipt.
	 *
	 * @dataProvider outcomes
	 * @param string $pastor Pastor's transport answer.
	 * @param string $author Contributor's transport answer.
	 */
	public function test_the_two_notices_are_independent( $pastor, $author ) {
		$this->transport = array(
			self::PASTOR => $pastor,
			self::AUTHOR => $author,
		);
		$fields          = $this->tick( $this->form() );
		ob_start();
		$done    = $this->post( $fields );
		$printed = ob_get_clean();
		$this->assertSame(
			array(
				'result' => 'sent',
				'values' => array(),
				'error'  => '',
			),
			$done
		);
		$this->assertSame( '', $printed );
		$this->assertCount( 1, $this->rows() );
		$this->assertSame( array( self::PASTOR, self::AUTHOR ), $this->recipients(), 'one attempt each, pastor first' );
		$result = static fn( $how ) => 'accept' === $how ? 'accepted' : 'not_accepted';
		$this->assertSame( '{"result":"' . $result( $pastor ) . '"}', $this->audits( 'question_notice' )[0]['detail'] );
		$this->assertSame( '{"result":"' . $result( $author ) . '"}', $this->audits()[0]['detail'] );
		$this->assertStringNotContainsString( 'THROWMARK', $this->logged() );
		$this->assertStringNotContainsString( 'authormark', $this->logged() );
	}

	/**
	 * A lookup that fails at send time sends nothing and loses nothing else.
	 */
	public function test_a_failing_lookup_at_send_time() {
		$fields = $this->tick( $this->form() );
		$break  = function ( $query ) {
			if ( JLIFE_DEVOTIONAL_CPT === $query->get( 'post_type' ) && $this->mails ) {
				throw new RuntimeException( 'THROWMARK' );
			}
		};
		add_action( 'pre_get_posts', $break );
		$done = $this->post( $fields );
		remove_action( 'pre_get_posts', $break );
		$this->assertSame( 'sent', $done['result'] );
		$this->assert_pastor_only( 'lookup' );
		$this->assertSame( '{"result":"not_attempted"}', $this->audits()[0]['detail'] );
		$this->assertStringNotContainsString( 'THROWMARK', $this->logged() );
	}

	/**
	 * Repeats, refusals and a failed insert send the contributor nothing.
	 */
	public function test_repeats_refusals_and_failures_send_nothing() {
		global $wpdb;
		$fields = $this->tick( $this->form() );
		$this->post();
		$this->assertSame( 'sent', $this->post( $fields )['result'], 'a repeat, box newly ticked' );
		$this->assert_pastor_only( 'repeat' );
		$this->assertSame( array(), $this->audits() );

		$this->post( $fields, 'a', 'd001', 'short' );
		$this->post( $fields, 'a', 'd001', str_repeat( 'x', 1001 ) );
		$table = jlife_challenges_table( 'bible_questions' );
		$break = static fn( $query ) => 0 === strpos( $query, 'INSERT INTO `' . $table . '`' ) ? 'SELECT * FROM jl_no_such_table' : $query;
		add_filter( 'query', $break );
		$quiet = $wpdb->suppress_errors( true );
		$this->assertSame( 'error', $this->post( $this->tick( $this->form( 'b' ) ), 'b' )['result'] );
		$wpdb->suppress_errors( $quiet );
		remove_filter( 'query', $break );
		$this->assert_pastor_only( 'refusals' );

		$this->post( array(), 'a', 'd001', 'Second question about the reading' );
		$this->post( array(), 'a', 'd001', 'Third question about the reading' );
		$this->mails = array();
		$this->assertSame( 'error', $this->post( $fields, 'a', 'd001', 'Fourth question about the reading' )['result'], 'rate limit' );
		$this->assertSame( array(), $this->mails );
		$this->assertSame( array(), $this->audits() );
	}

	// -- Privacy and language ------------------------------------------------

	/**
	 * Nothing about the reader reaches the contributor, and the contributor's
	 * address reaches nothing but its own envelope.
	 */
	public function test_privacy_in_both_directions() {
		global $wpdb;
		wp_update_user(
			array(
				'ID'           => $this->u['a'],
				'display_name' => 'NAMEMARK Person',
				'first_name'   => 'NAMEMARK',
				'user_email'   => 'askermark@example.test',
			)
		);
		$wpdb->update( jlife_challenges_table( 'groups' ), array( 'name' => 'GROUPMARK' ), array( 'id' => $this->g['g1'] ) );
		jlife_challenges_save_draft( $this->u['a'], $this->campaign, 'd001', $this->soap( 'JOURNALMARK' ) );
		$this->mails = array();
		$html        = $this->form();
		$done        = $this->post( $this->tick( $html ) );
		$this->assertSame( 'sent', $done['result'] );
		$mail = $this->mails[1];
		$this->assertSame( self::AUTHOR, $mail['to'] );
		$content = $mail['subject'] . "\n" . $mail['message'] . wp_json_encode( $mail['headers'] );
		$queue   = jlife_questions_admin_url( array( 'status' => 'new' ) );
		// The public page's own address names its day; nothing else may.
		$content = str_replace( (string) get_permalink( jlife_studies_find_reading_day( self::PLAN, 'd001' ) ), '', $content );
		$marks   = array( 'QUESTIONMARK', 'John 1:14', 'PASSAGEMARK', 'NAMEMARK', 'askermark', 'GROUPMARK', 'JOURNALMARK', 'PASTORMARK', 'pastormark', 'MINISTRYMARK', $queue, 'wp-admin', 'jlife-questions', 'Day 1', 'd001', 'Bible Marathon (test)', 'token' );
		foreach ( $marks as $mark ) {
			$this->assertStringNotContainsString( $mark, $content, $mark );
		}

		$id = (int) $this->rows()[0]['id'];
		wp_set_current_user( $this->u['organizer'] );
		$export = jlife_questions_apply(
			'POST',
			array(
				'op'    => 'export',
				'id'    => 0,
				'ids'   => array( $id ),
				'nonce' => wp_create_nonce( jlife_questions_nonce_action( 'export', 0 ) ),
			)
		);
		$list   = jlife_questions_admin_html( jlife_questions_admin_view( $this->u['organizer'], array() ) );
		$detail = jlife_questions_admin_html( jlife_questions_admin_view( $this->u['organizer'], array( 'q' => $id ) ) );
		$rest   = '';
		foreach ( array( '', '/' . $this->posts['d001 en'] ) as $route ) {
			$request = new WP_REST_Request( 'GET', '/wp/v2/' . JLIFE_DEVOTIONAL_REST_BASE . $route );
			$request->set_param( 'context', 'edit' );
			$rest .= wp_json_encode( rest_get_server()->response_to_data( rest_do_request( $request ), false ) );
		}
		$reminder = (string) wp_json_encode( jlife_challenges_reminder_devotional( $this->campaign_row(), 1, 'en' ) );
		$audit    = (string) wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( 'audit_log' ), ARRAY_A ) );
		$others   = array(
			'form'        => $html,
			'receipt'     => jlife_questions_receipt_html(),
			'pastor mail' => (string) wp_json_encode( $this->mails[0] ),
			'audit'       => $audit,
			'log'         => $this->logged(),
			'export'      => (string) $export['text'],
			'list'        => $list,
			'detail'      => $detail,
			'rest'        => $rest,
			'reminder'    => $reminder,
		);
		foreach ( $others as $where => $text ) {
			$this->assertStringNotContainsString( 'authormark', $text, $where );
		}
		foreach ( $this->audits() as $row ) {
			$this->assertSame( '{"result":"accepted"}', $row['detail'] );
		}
	}

	/**
	 * The notice is in the devotional's language, whatever the request and site use.
	 */
	public function test_the_notice_uses_the_devotional_language() {
		$this->contributor( $this->devotional( 'd001', 'vi', 'Lời Đã Trở Nên Xác Thịt' ), self::OTHER );
		foreach ( array(
			array( 'vi', 'en_US', 'en_US', self::OTHER ),
			array( 'en_US', 'vi', 'vi', self::AUTHOR ),
		) as $i => $case ) {
			list( $reader, $request, $site, $to ) = $case;
			update_user_meta( $this->u['a'], 'locale', $reader );
			$wplang  = static fn() => $site;
			$current = static fn() => $request;
			add_filter( 'pre_option_WPLANG', $wplang );
			add_filter( 'determine_locale', $current );
			unload_textdomain( 'jlife-challenges', true );
			$screen      = __( 'Bible Questions', 'jlife-challenges' );
			$controller  = WP_Translation_Controller::get_instance();
			$locale      = $controller->get_locale();
			$fields      = $this->tick( $this->form() );
			$this->mails = array();
			$this->post( $fields, 'a', 'd001', self::Q . " $i" );
			$after      = __( 'Bible Questions', 'jlife-challenges' );
			$restored   = $controller->get_locale();
			$determined = determine_locale();
			remove_filter( 'pre_option_WPLANG', $wplang );
			remove_filter( 'determine_locale', $current );
			unload_textdomain( 'jlife-challenges', true );

			$this->assertSame( $screen, $after );
			$this->assertSame( $locale, $restored );
			$this->assertSame( $request, $determined );
			$this->assertSame( $to, $this->mails[1]['to'] );
			$name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			$url  = (string) get_permalink( jlife_studies_find_reading_day( self::PLAN, 'd001' ) );
			if ( 'vi' === $reader ) {
				$this->assertSame( "$name: có người đọc hỏi về bài suy niệm của bạn", $this->mails[1]['subject'] );
				$this->assertSame(
					"$name\n\nMột người đọc đã gửi một câu hỏi Kinh Thánh về bài suy niệm của bạn:\nLời Đã Trở Nên Xác Thịt\nTrang bài suy niệm: $url\n\n"
					. "Thông báo này không kèm câu hỏi và không cho biết ai đã hỏi. Mục sư phụ trách chịu trách nhiệm về các câu hỏi trên trang này.\n"
					. "Bạn có thể liên hệ Mục sư phụ trách để cùng phối hợp.\n"
					. "Nếu không muốn nhận các thông báo này, xin báo cho mục vụ.\n\n"
					. 'Đây là thông báo tự động.',
					$this->mails[1]['message']
				);
			} else {
				$this->assertSame( "$name: a reader asked about your devotional", $this->mails[1]['subject'] );
				$this->assertSame( $this->english( self::TITLE, $url ), $this->mails[1]['message'] );
			}
		}
	}

	// -- The reviewer's screen ------------------------------------------------

	/**
	 * The list and detail say what happened to each notice, to reviewers only.
	 */
	public function test_the_admin_screen_shows_both_outcomes() {
		$this->post( array(), 'b' );
		$this->transport = array( self::AUTHOR => 'refuse' );
		$this->post( $this->tick( $this->form() ) );
		list( $plain, $ticked ) = array_map( 'intval', array_column( $this->rows(), 'id' ) );
		wp_set_current_user( $this->u['organizer'] );
		$screen = fn( $args ) => jlife_questions_admin_html( jlife_questions_admin_view( $this->u['organizer'], $args ) );
		$list   = $screen( array() );
		$this->assertSame( 1, substr_count( $list, 'Contributor: Not accepted' ) );
		$this->assertStringContainsString( '<td>Accepted for sending<br>Contributor: Not accepted</td>', $list );
		$this->assertStringContainsString( '<td>Accepted for sending</td>', $list );
		$detail = $screen( array( 'q' => $ticked ) );
		$this->assertStringContainsString( 'Contributor notice', $detail );
		$this->assertStringContainsString( 'contributor was not accepted for sending', $detail );
		$this->assertStringNotContainsString( 'Contributor notice', $screen( array( 'q' => $plain ) ) );
		$this->assertTrue( is_wp_error( jlife_questions_notices( $this->u['a'], array( $ticked ), 'question_contributor_notice' ) ) );
		$this->assertSame( array( $ticked => 'not_accepted' ), jlife_questions_notices( $this->u['organizer'], array( $plain, $ticked ), 'question_contributor_notice' ) );
		foreach ( array( 'accepted' => 'does not show that it was delivered', 'not_attempted' => 'no notice to the contributor was attempted' ) as $result => $words ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$this->assertStringContainsString( $words, jlife_questions_contributor_notice_sentence( $result ) );
		}
	}

	/**
	 * A contributor with an account gains no access to anything.
	 */
	public function test_a_contributor_account_gains_no_access() {
		$user = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_email' => self::AUTHOR,
			)
		);
		$this->post( $this->tick( $this->form() ) );
		$id = (int) $this->rows()[0]['id'];
		$this->assertFalse( jlife_questions_can_review( $user ) );
		$this->assertTrue( is_wp_error( jlife_questions_get( $user, $id ) ) );
		$this->assertTrue( is_wp_error( jlife_questions_list( $user ) ) );
	}

	/**
	 * Every new string reads in Vietnamese.
	 */
	public function test_the_strings_have_vietnamese_drafts() {
		$catalog = include dirname( __DIR__ ) . '/languages/jlife-challenges-vi.l10n.php';
		foreach ( array(
			'My question is about the devotional “%s”. Let its contributor know that a question came in.',
			'The contributor will not see your question, your name or anything about you. Leave this unticked if your question is personal or about something else.',
			'%s: a reader asked about your devotional',
			'A reader has asked a Bible question about your devotional:',
			'This notice does not include the question or say who asked. The Pastor on Record is responsible for questions on this site.',
			'You are welcome to contact the Pastor on Record to coordinate.',
			'If you do not want these notices, please tell the ministry.',
			'This is an automatic notice.',
			'Contributor notice',
			'Contributor: %s',
			'The notice to the devotional\'s contributor was accepted for sending. This does not show that it was delivered or read.',
			'The notice to the devotional\'s contributor was not accepted for sending. This does not affect the question.',
			'The asker chose to let the devotional\'s contributor know, but no notice to the contributor was attempted.',
		) as $english ) {
			$this->assertArrayHasKey( $english, $catalog['messages'], $english );
		}
	}
}
