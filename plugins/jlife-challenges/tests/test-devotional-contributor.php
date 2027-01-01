<?php
/**
 * Pastoral content responsibility and the optional contributor email (#461):
 * the Markdown field, private storage, reimport, the edit box, Mark Ready and
 * what never shows the address.
 *
 * Everything is made up: only .test addresses.
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- tests set request globals like a request and check the nonce paths themselves.

/**
 * Contributor and responsibility tests.
 */
class Test_Devotional_Contributor extends Jlife_Challenges_TestCase {

	const PLAN  = 'rpl-life-and-teachings-of-jesus-2026';
	const MARK  = 'zz-marker-contrib@example.test';
	const OTHER = 'zz-marker-second@example.test';

	/**
	 * Temporary files to remove.
	 *
	 * @var string[]
	 */
	private $temp = array();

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
	 * The plan imported, no pastor, a clean request.
	 */
	public function set_up() {
		parent::set_up();
		jlife_studies_register_reading_day();
		jlife_challenges_register_devotional();
		$plan = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/jlife-studies/tests/fixtures/plan-primary.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		jlife_studies_import_reading_plan( $plan );
		delete_option( JLIFE_QUESTIONS_PASTOR );
		wp_set_current_user( $this->u['organizer'] );
		$this->reset_request();
	}

	/**
	 * Remove temporary files and reset the request.
	 */
	public function tear_down() {
		foreach ( $this->temp as $path ) {
			wp_delete_file( $path );
		}
		$this->temp = array();
		$this->reset_request();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Reset request.
	 */
	private function reset_request() {
		$_FILES   = array();
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['REQUEST_METHOD'], $GLOBALS['wp_rest_server'] );
	}

	/**
	 * Pastor.
	 */
	private function pastor() {
		update_option(
			JLIFE_QUESTIONS_PASTOR,
			array(
				'name'     => 'Pastor Example',
				'email'    => 'zz-marker-pastor@example.test',
				'ministry' => 'Example Church',
				'site'     => jlife_questions_site_key(),
			),
			false
		);
	}

	/**
	 * Doc.
	 *
	 * @param string $field Field.
	 * @param string $body Body.
	 */
	private function doc( $field = '', $body = 'Body text.' ) {
		return "# A title\n\n" . ( '' !== $field ? $field . "\n\n" : '' ) . "## Luke 1:1-4\n\n" . $body . "\n\n### Reflection questions\n\n1. What will you do?\n";
	}

	/**
	 * Read.
	 *
	 * @param string $name Name.
	 * @param string $markdown Markdown.
	 */
	private function read( $name, $markdown ) {
		$path = wp_tempnam( 'jl-dev' );
		file_put_contents( $path, $markdown ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->temp[] = $path;
		return jlife_challenges_devotional_read_files(
			array(
				array(
					'name'     => $name,
					'tmp_name' => $path,
					'size'     => strlen( $markdown ),
					'error'    => UPLOAD_ERR_OK,
				),
			),
			self::PLAN
		);
	}

	/**
	 * Preview a file through the real handler.
	 *
	 * @param string $markdown Markdown.
	 * @param string $name File name.
	 * @return array { token: string, html: string }
	 */
	private function preview( $markdown, $name = 'D001-EN_A.md' ) {
		$path = wp_tempnam( 'jl-dev' );
		file_put_contents( $path, $markdown ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->temp[] = $path;
		$this->reset_request();
		$_FILES['jl_files']   = array(
			'name'     => array( $name ),
			'tmp_name' => array( $path ),
			'size'     => array( strlen( $markdown ) ),
			'error'    => array( UPLOAD_ERR_OK ),
		);
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'jlife_dev_preview' );
		$report               = jlife_challenges_devotionals_handle_preview( self::PLAN );
		$this->reset_request();
		return array(
			'token' => $report['token'],
			'html'  => jlife_challenges_devotionals_preview_html( $report ),
		);
	}

	/**
	 * Press Import for a preview's token.
	 *
	 * @param string $token Token.
	 * @param bool   $overwrite Overwrite edits.
	 * @return array[] Result items.
	 */
	private function press_import( $token, $overwrite = false ) {
		$_POST['jl_token'] = $token;
		if ( $overwrite ) {
			$_POST['jl_overwrite'] = '1';
		}
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'jlife_dev_import' );
		$report               = jlife_challenges_devotionals_handle_import( self::PLAN );
		$this->reset_request();
		$this->assertSame( 'import', $report['mode'] );
		return $report['items'];
	}

	/**
	 * Preview then import.
	 *
	 * @param string $markdown Markdown.
	 * @param string $name File name.
	 * @param bool   $overwrite Overwrite edits.
	 * @return array[] Result items.
	 */
	private function import_doc( $markdown, $name = 'D001-EN_A.md', $overwrite = false ) {
		return $this->press_import( $this->preview( $markdown, $name )['token'], $overwrite );
	}

	/**
	 * Post for.
	 *
	 * @param string $day Day.
	 * @param string $lang Lang.
	 */
	private function post_for( $day = 'd001', $lang = 'en' ) {
		return jlife_challenges_devotional_find( self::PLAN, $day, $lang );
	}

	/**
	 * Contributor.
	 *
	 * @param int $post_id Post id.
	 */
	private function contributor( $post_id ) {
		return jlife_challenges_devotional_contributor( $post_id );
	}

	/**
	 * Audit rows.
	 *
	 * @param string $action Action.
	 */
	private function audit_rows( $action ) {
		global $wpdb;
		$table = jlife_challenges_table( 'audit_log' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT actor_user_id, object_id, detail FROM {$table} WHERE action = %s ORDER BY id", $action ), ARRAY_A ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test.
	}

	/**
	 * Preview html.
	 *
	 * @param string $markdown Markdown.
	 * @param string $name Name.
	 */
	private function preview_html( $markdown, $name = 'D001-EN_A.md' ) {
		return jlife_challenges_devotionals_preview_html(
			array(
				'items' => jlife_challenges_devotional_preview( $this->read( $name, $markdown ), self::PLAN ),
				'token' => 'x',
			)
		);
	}

	// -- The field -----------------------------------------------------------

	/**
	 * Title, HTML, questions and hash of the three fixtures, taken from the code
	 * before #461: a file without the field converts exactly as before. The
	 * random part of the converter is only its placeholders, which are removed.
	 */
	public function test_files_without_the_field_convert_byte_for_byte_as_before() {
		$expected = array(
			'D001-EN_Before-Bethlehem.md' => '4de410ba1c05152358390374fea99784ec03d991dd7e3bbd1b22a45595356172',
			'D001-VI_Truoc-Bethlehem.md'  => '425b2b2dfb2725b99e562c72f72e7d34c6682f8686f953c6c0af4107ab23d8c0',
			'D038-EN_Unsafe-Markup.md'    => '184f9f71865b4e5fd998c087f8eab7abe7ec805dbaa57ab8dd9f51cec06cac48',
		);
		foreach ( $expected as $file => $hash ) {
			$c = jlife_challenges_devotional_convert( (string) file_get_contents( __DIR__ . '/fixtures/devotionals/' . $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$this->assertSame( $hash, hash( 'sha256', (string) wp_json_encode( array( $c['title'], $c['html'], $c['questions'], $c['warnings'] ) ) ), $file );
			$this->assertSame( '', $c['contributor_email'] );
		}
	}

	/**
	 * Every accepted export form is read, removed from the content and leaves the
	 * result exactly as if the line had never been there.
	 */
	public function test_accepted_forms_are_read_and_removed() {
		$m     = self::MARK;
		$plain = jlife_challenges_devotional_convert( $this->doc() );
		$lines = array(
			"Contributor-Email: $m",
			"CONTRIBUTOR-EMAIL:$m",
			"contributor-email:   $m   ",
			"Contributor\\-Email: $m",
			'Contributor-Email: zz\\-marker\\-contrib@example\\.test',
			"Contributor-Email: <$m>",
			"Contributor-Email: \\<$m\\>",
			"Contributor-Email: [$m](mailto:$m)",
			"Contributor-Email: **$m**",
			"**Contributor-Email:** $m",
			"**Contributor-Email**: $m",
			"__Contributor-Email:__ $m",
			"**Contributor-Email: $m**",
			"Contributor-Email: $m\\",
		);
		foreach ( $lines as $line ) {
			$c = jlife_challenges_devotional_convert( $this->doc( $line ) );
			$this->assertSame( self::MARK, $c['contributor_email'], $line );
			$this->assertSame( $plain['html'], $c['html'], $line );
			$this->assertSame( $plain['title'], $c['title'], $line );
			$this->assertSame( $plain['questions'], $c['questions'], $line );
			$this->assertSame( $plain['warnings'], $c['warnings'], $line );
		}
		$before = jlife_challenges_devotional_convert( "Contributor-Email: $m\n\n" . $this->doc() );
		$this->assertSame( self::MARK, $before['contributor_email'], 'before the title' );
		$this->assertSame( $plain['html'], $before['html'] );
		$crlf = jlife_challenges_devotional_convert( "\xEF\xBB\xBF" . str_replace( "\n", "\r\n", "Contributor-Email: $m\n" . $this->doc() ) );
		$this->assertSame( self::MARK, $crlf['contributor_email'], 'CRLF and BOM' );
		$this->assertSame( $plain['html'], $crlf['html'] );
		$item = $this->read( 'D001-EN_A.md', $this->doc( "Contributor-Email: $m" ) )[0];
		$this->assertSame( self::MARK, $item['contributor_email'] );
		$this->assertSame( $this->read( 'D001-EN_A.md', $this->doc() )[0]['src_hash'], $item['src_hash'] );
	}

	/**
	 * Invalid, double, repeated and misplaced lines are removed, store nothing and
	 * warn without repeating the value.
	 */
	public function test_bad_or_misplaced_lines_are_removed_and_never_published() {
		$m     = self::MARK;
		$o     = self::OTHER;
		$cases = array(
			'invalid'          => $this->doc( 'Contributor-Email: zz-marker-not-an-address' ),
			'empty'            => $this->doc( 'Contributor-Email:' ),
			'two addresses'    => $this->doc( "Contributor-Email: $m, $o" ),
			'mismatched link'  => $this->doc( "Contributor-Email: [$m](mailto:$o)" ),
			'name and address' => $this->doc( "Contributor-Email: Zz Marker <$m>" ),
			'repeated'         => $this->doc( "Contributor-Email: $m\nContributor-Email: $m" ),
			'header and body'  => $this->doc( "Contributor-Email: $m", "Contributor-Email: $o" ),
			'in the body'      => $this->doc( '', "Some words.\nContributor-Email: $m\nMore words." ),
			'after a heading'  => "# A title\n\n## Luke 1:1-4\n\nContributor-Email: $m\n\nBody.\n",
			'after text'       => "Intro.\n\nContributor-Email: $m\n\n# A title\n\nBody.\n",
			'in questions'     => $this->doc() . "Contributor-Email: $m\n2. Another?\n",
			'as a heading'     => $this->doc( "## Contributor-Email: $m" ),
			'as the title'     => "# Contributor-Email: $m\n\nBody.\n",
			'as a list item'   => $this->doc( "- Contributor-Email: $m" ),
			'as a quote'       => $this->doc( "> Contributor-Email: $m" ),
		);
		foreach ( $cases as $name => $markdown ) {
			$c = jlife_challenges_devotional_convert( $markdown );
			$this->assertSame( '', $c['contributor_email'], $name );
			$all = (string) wp_json_encode( array( $c['title'], $c['html'], $c['questions'], $c['warnings'] ) );
			$this->assertStringNotContainsString( 'zz-marker', $all, $name );
			$this->assertStringNotContainsStringIgnoringCase( 'contributor-email', (string) wp_json_encode( array( $c['title'], $c['html'], $c['questions'] ) ), $name );
			$this->assertContains( 'contributor_email_ignored', array_column( $c['warnings'], 'code' ), $name );
		}
		$this->import_doc( $cases['in questions'] );
		$id = $this->post_for()->ID;
		$this->assertStringNotContainsString( 'zz-marker', (string) get_post_meta( $id, '_jlife_dev_questions', true ) );
		$this->assertSame( '', $this->contributor( $id )['email'] );
	}

	/**
	 * A mistyped label never publishes the address: the line is removed, nothing
	 * is stored and the preview warns.
	 */
	public function test_near_spellings_are_removed_and_never_stored() {
		$m      = self::MARK;
		$labels = array(
			'Contributor Email:',
			'ContributorEmail:',
			'contributor_email:',
			'Contributor\_Email:',
			"Contributor\u{2011}Email:",
			"Contributor\u{2010}Email:",
			"Contributor\u{2013}Email:",
			"Contributor\u{2014}Email:",
			"Contributor\u{2212}Email:",
			"Contributor\u{00AD}Email:",
			"Contributor\u{00A0}Email:",
			'Contributor - Email:',
			'Contributor-E-mail:',
			'Contributor e mail:',
			"Contributor-Email\u{FF1A}",
			'CONTRIBUTOR E-MAIL :',
			'**Contributor Email:**',
			'- Contributor Email:',
			'## Contributor Email:',
		);
		foreach ( $labels as $label ) {
			$line  = "$label $m";
			$cases = array(
				'header'    => $this->doc( $line ),
				'body'      => $this->doc( '', "Some words.\n$line\nMore words." ),
				'questions' => $this->doc() . "$line\n2. Another?\n",
			);
			foreach ( $cases as $where => $markdown ) {
				$this->assert_removed_and_warned( $markdown, "$label ($where)" );
			}
		}
		$c = jlife_challenges_devotional_convert( $this->doc( "Contributor-Email: $m\nContributor Email: " . self::OTHER ) );
		$this->assertSame( '', $c['contributor_email'], 'a near spelling counts towards exactly one' );
		$this->import_doc( $this->doc( "Contributor Email: $m" ) );
		$this->assertSame( '', $this->contributor( $this->post_for()->ID )['email'] );
	}

	/**
	 * A label with no value takes an address-only next line with it.
	 */
	public function test_an_address_on_the_line_after_the_label_is_removed() {
		$m     = self::MARK;
		$pairs = array(
			"Contributor-Email:\n$m",
			"Contributor Email:\n\n\n$m",
			"Contributor-Email:\\\n<$m>",
			"**Contributor-Email:**\n[$m](mailto:$m)",
			"**Contributor-Email:\n$m**",
			"Contributor-Email:\n**$m**",
			'Contributor-Email:' . "\n" . 'zz\-marker\-contrib@example\.test',
		);
		foreach ( $pairs as $pair ) {
			$this->assert_removed_and_warned( $this->doc( $pair ), $pair );
			$this->assert_removed_and_warned( $this->doc( '', "Some words.\n\n$pair\n\nMore words." ), $pair );
			$this->assert_removed_and_warned( $this->doc() . "$pair\n", $pair );
		}
		$c = jlife_challenges_devotional_convert( $this->doc( "Contributor-Email:\nOrdinary words stay." ) );
		$this->assertStringContainsString( 'Ordinary words stay.', $c['html'] );
		$c = jlife_challenges_devotional_convert( $this->doc( "Contributor-Email:\nWrite to $m today." ) );
		$this->assertStringContainsString( "Write to $m today.", $c['html'] );
	}

	/**
	 * Ordinary prose survives.
	 */
	public function test_prose_about_contributors_is_left_alone() {
		$lines = array(
			'Our contributor emailed us: ' . self::MARK,
			'Contributor emailed: ' . self::MARK,
			'Contributors: ' . self::MARK,
			'Contributor emails: ' . self::MARK,
			'Contributor Email ' . self::MARK,
			'The contributor email: ' . self::MARK,
			'Write to [our contributor](mailto:' . self::MARK . ').',
		);
		foreach ( $lines as $line ) {
			$c = jlife_challenges_devotional_convert( $this->doc( '', $line ) );
			$this->assertStringContainsString( self::MARK, $c['html'], $line );
			$this->assertNotContains( 'contributor_email_ignored', array_column( $c['warnings'], 'code' ), $line );
		}
	}

	/**
	 * Converting gives no address, no trace of it or of the label, and a warning.
	 *
	 * @param string $markdown Document.
	 * @param string $message  Which case.
	 */
	private function assert_removed_and_warned( $markdown, $message ) {
		$c    = jlife_challenges_devotional_convert( $markdown );
		$text = (string) wp_json_encode( array( $c['title'], $c['html'], $c['questions'] ) );
		$this->assertSame( '', $c['contributor_email'], $message );
		$this->assertDoesNotMatchRegularExpression( '/zz.{0,3}marker|mail/i', $text, $message );
		$this->assertContains( 'contributor_email_ignored', array_column( $c['warnings'], 'code' ), $message );
		$this->assertStringNotContainsString( 'marker', (string) wp_json_encode( $c['warnings'] ), $message );
	}

	/**
	 * Addresses in prose and links are left alone and never picked up.
	 */
	public function test_addresses_elsewhere_are_left_alone() {
		$c = jlife_challenges_devotional_convert( $this->doc( '', 'Write to ' . self::MARK . ' or [us](mailto:' . self::OTHER . '). The Contributor-Email: line is optional.' ) );
		$this->assertSame( '', $c['contributor_email'] );
		$this->assertStringContainsString( self::MARK, $c['html'] );
		$this->assertStringContainsString( 'mailto:' . self::OTHER, $c['html'] );
		$this->assertStringContainsString( 'Contributor-Email:', $c['html'] );
		$this->assertNotContains( 'contributor_email_ignored', array_column( $c['warnings'], 'code' ) );
	}

	// -- Storage and reimport ------------------------------------------------

	/**
	 * A new devotional stores it unconfirmed and private.
	 */
	public function test_a_new_devotional_stores_it_unconfirmed_and_private() {
		$preview = $this->preview_html( $this->doc( 'Contributor-Email: ' . self::MARK ) );
		$this->assertStringContainsString( self::MARK, $preview );
		$this->assertStringContainsString( 'not confirmed', $preview );
		$out = $this->import_doc( $this->doc( 'Contributor-Email: ' . self::MARK ) );
		$id  = $this->post_for()->ID;
		$this->assertSame( self::MARK, $this->contributor( $id )['email'] );
		$this->assertFalse( $this->contributor( $id )['confirmed'] );
		$this->assertSame( (int) $this->u['organizer'], (int) $this->post_for()->post_author );
		$table = jlife_challenges_devotionals_items_table( $out, 'result' );
		$this->assertStringNotContainsString( 'zz-marker', $table );
		$this->assertStringContainsString( 'Contributor email saved, not confirmed.', $table );
		$rows = $this->audit_rows( 'devotional_contributor' );
		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $id, $rows[0]['object_id'] );
		$this->assertSame( array( 'change' => 'set' ), json_decode( $rows[0]['detail'], true ) );
		$this->assertArrayNotHasKey( '_jlife_dev_contributor_email', get_registered_meta_keys( 'post', JLIFE_DEVOTIONAL_CPT ) );
	}

	/**
	 * No field and the same address keep the confirmation.
	 */
	public function test_no_field_and_the_same_address_keep_the_confirmation() {
		$with = $this->doc( 'Contributor-Email: ' . self::MARK );
		$this->import_doc( $with );
		$id = $this->post_for()->ID;
		$this->assertTrue( jlife_challenges_devotional_confirm_contributor( $this->u['organizer'], $id ) );
		$record = get_post_meta( $id, '_jlife_dev_contributor_confirmed', true );

		$this->assertStringContainsString( 'The saved contributor email stays (confirmed).', $this->preview_html( $this->doc( '', 'New words.' ) ) );
		$this->import_doc( $this->doc( '', 'New words.' ) );
		$this->assertStringContainsString( 'New words.', $this->post_for()->post_content );
		$this->assertTrue( $this->contributor( $id )['confirmed'] );

		$this->assertStringContainsString( 'nothing changes', $this->preview_html( $with ) );
		$this->import_doc( $with );
		$this->assertSame( $record, get_post_meta( $id, '_jlife_dev_contributor_confirmed', true ) );

		$this->import_doc( $this->doc( 'Contributor-Email: nope' ) );
		$this->assertSame( self::MARK, $this->contributor( $id )['email'], 'an invalid field keeps the stored one' );
		$this->assertTrue( $this->contributor( $id )['confirmed'] );
	}

	/**
	 * A different address replaces it unconfirmed and says so.
	 */
	public function test_a_different_address_replaces_it_unconfirmed_and_says_so() {
		$this->import_doc( $this->doc( 'Contributor-Email: ' . self::MARK ) );
		$id   = $this->post_for()->ID;
		$next = $this->doc( 'Contributor-Email: ' . self::OTHER );
		$this->assertStringContainsString( 'replaces the current one, which was not confirmed', $this->preview_html( $next ) );
		jlife_challenges_devotional_confirm_contributor( $this->u['organizer'], $id );
		$this->assertStringContainsString( 'replaces the current one, which was confirmed', $this->preview_html( $next ) );
		$this->assertSame( self::MARK, $this->contributor( $id )['email'], 'a preview writes nothing' );
		$out   = $this->import_doc( $next );
		$table = jlife_challenges_devotionals_items_table( $out, 'result' );
		$this->assertStringContainsString( 'Contributor email replaced. The new one is not confirmed.', $table );
		$this->assertStringNotContainsString( 'zz-marker', $table );
		$this->assertSame( self::OTHER, $this->contributor( $id )['email'] );
		$this->assertFalse( $this->contributor( $id )['confirmed'] );
		$this->import_doc( $this->doc( 'Contributor-Email: ' . self::MARK ) );
		$this->assertFalse( $this->contributor( $id )['confirmed'], 'going back does not revive the old confirmation' );
	}

	/**
	 * A metadata only change leaves the post alone.
	 */
	public function test_a_metadata_only_change_leaves_the_post_alone() {
		$this->import_doc( $this->doc() );
		$id = $this->post_for()->ID;
		jlife_challenges_devotional_set_ready( $this->u['organizer'], $id, true );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2020-01-01 00:00:00' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB -- test.
		clean_post_cache( $id );
		$revisions = count( wp_get_post_revisions( $id ) );
		$with      = $this->doc( 'Contributor-Email: ' . self::MARK );
		$html      = $this->preview_html( $with );
		$this->assertStringContainsString( 'Only the contributor email will be saved', $html );
		$this->assertStringContainsString( 'name="jl_dev_action" value="import"', $html, 'the Import button is offered' );
		$out = $this->import_doc( $with );
		$this->assertSame( 'unchanged', $out[0]['result'] );
		$this->assertSame( self::MARK, $this->contributor( $id )['email'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( '2020-01-01 00:00:00', get_post( $id )->post_modified_gmt );
		$this->assertCount( $revisions, wp_get_post_revisions( $id ) );
		$this->assertStringContainsString( 'There is nothing to import.', $this->preview_html( $with ) );
	}

	/**
	 * Skipped items change nothing about the contributor.
	 */
	public function test_skipped_items_change_nothing_about_the_contributor() {
		$this->import_doc( $this->doc( 'Contributor-Email: ' . self::MARK ) );
		$id = $this->post_for()->ID;
		jlife_challenges_devotional_confirm_contributor( $this->u['organizer'], $id );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<p>My edit</p>',
			)
		);
		$next = $this->doc( 'Contributor-Email: ' . self::OTHER );
		$this->assertStringContainsString( 'only if you tick Overwrite my edits', $this->preview_html( $next ) );
		$out = $this->import_doc( $next );
		$this->assertSame( 'skipped_edited', $out[0]['result'] );
		$this->assertStringNotContainsString( 'Contributor email', jlife_challenges_devotionals_items_table( $out, 'result' ) );
		$this->assertSame( self::MARK, $this->contributor( $id )['email'] );
		$this->assertTrue( $this->contributor( $id )['confirmed'] );

		$this->import_doc( $next, 'D001-EN_A.md', true );
		$this->assertSame( self::OTHER, $this->contributor( $id )['email'], 'overwrite applies it' );

		wp_trash_post( $id );
		$out = $this->import_doc( $this->doc( 'Contributor-Email: ' . self::MARK ), 'D001-EN_A.md', true );
		$this->assertSame( 'skipped_trash', $out[0]['result'] );
		$this->assertSame( self::OTHER, $this->contributor( $id )['email'] );
		$this->assertStringNotContainsString( self::MARK, $this->preview_html( $this->doc( 'Contributor-Email: ' . self::MARK ) ) );
	}

	/**
	 * Languages and days are independent.
	 */
	public function test_languages_and_days_are_independent() {
		$this->import_doc( $this->doc( 'Contributor-Email: ' . self::MARK ) );
		$this->import_doc( $this->doc( 'Contributor-Email: ' . self::OTHER ), 'D001-VI_A.md' );
		$this->import_doc( $this->doc(), 'D038-EN_A.md' );
		$this->assertSame( self::MARK, $this->contributor( $this->post_for()->ID )['email'] );
		$this->assertSame( self::OTHER, $this->contributor( $this->post_for( 'd001', 'vi' )->ID )['email'] );
		$this->assertSame( '', $this->contributor( $this->post_for( 'd038' )->ID )['email'] );
		jlife_challenges_devotional_confirm_contributor( $this->u['organizer'], $this->post_for()->ID );
		$this->assertFalse( $this->contributor( $this->post_for( 'd001', 'vi' )->ID )['confirmed'] );
	}

	/**
	 * Only administrators change or confirm.
	 */
	public function test_only_administrators_change_or_confirm() {
		$this->import_doc( $this->doc() );
		$id = $this->post_for()->ID;
		$this->assertFalse( jlife_challenges_devotional_set_contributor( $this->u['a'], $id, self::MARK ) );
		jlife_challenges_devotional_set_contributor( $this->u['organizer'], $id, self::MARK );
		$this->assertFalse( jlife_challenges_devotional_confirm_contributor( $this->u['a'], $id ) );
		$this->assertFalse( $this->contributor( $id )['confirmed'] );
	}

	// -- A preview that is out of date ----------------------------------------

	/**
	 * The result for a stale item: a note, no address, the content as usual.
	 *
	 * @param array[] $out Result items.
	 */
	private function assert_stale_result( array $out ) {
		$table = jlife_challenges_devotionals_items_table( $out, 'result' );
		$this->assertStringContainsString( 'changed after the preview', $table );
		$this->assertStringNotContainsString( 'zz-marker', $table );
		$this->assertStringNotContainsString( 'Contributor email saved', $table );
		$this->assertStringNotContainsString( 'Contributor email replaced', $table );
	}

	/**
	 * Another administrator sets and confirms an address after the preview.
	 */
	public function test_import_keeps_an_address_set_after_the_preview() {
		$id      = $this->fresh_post();
		$preview = $this->preview( $this->doc( 'Contributor-Email: ' . self::MARK, 'New words.' ) );
		$this->other_admin( $id, self::OTHER, true );
		$out = $this->press_import( $preview['token'] );
		$this->assert_saved( $id, self::OTHER, true, array( 'set', 'confirmed' ) );
		$this->assertSame( 'updated', $out[0]['result'] );
		$this->assertStringContainsString( 'New words.', get_post( $id )->post_content );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assert_stale_result( $out );

		$next = $this->preview( $this->doc( 'Contributor-Email: ' . self::MARK, 'New words.' ) );
		$this->assertStringContainsString( 'which was confirmed', $next['html'] );
		$this->press_import( $next['token'] );
		$this->assert_saved( $id, self::MARK, false, array( 'set', 'confirmed', 'replaced' ) );
	}

	/**
	 * The shown address is confirmed after the preview.
	 */
	public function test_import_keeps_a_confirmation_made_after_the_preview() {
		$id = $this->fresh_post();
		$this->other_admin( $id, self::MARK );
		$preview = $this->preview( $this->doc( 'Contributor-Email: ' . self::OTHER ) );
		$this->other_admin( $id, self::MARK, true );
		$out = $this->press_import( $preview['token'] );
		$this->assert_saved( $id, self::MARK, true, array( 'set', 'confirmed' ) );
		$this->assertSame( 'unchanged', $out[0]['result'] );
		$this->assert_stale_result( $out );
	}

	/**
	 * Removed after the preview: not put back or replaced.
	 */
	public function test_import_respects_a_removal_after_the_preview() {
		$id = $this->fresh_post();
		$this->other_admin( $id, self::MARK );
		foreach ( array( self::MARK, self::OTHER ) as $file ) {
			$this->other_admin( $id, self::MARK );
			$preview = $this->preview( $this->doc( 'Contributor-Email: ' . $file ) );
			$this->other_admin( $id, '' );
			$out = $this->press_import( $preview['token'] );
			$this->assertSame( '', $this->contributor( $id )['email'], $file );
			$this->assert_stale_result( $out );
		}
		$this->assert_saved( $id, '', false, array( 'set', 'removed', 'set', 'removed' ) );
	}

	/**
	 * Added after the preview to a devotional that had none.
	 */
	public function test_import_keeps_an_address_added_after_the_preview() {
		$id      = $this->fresh_post();
		$preview = $this->preview( $this->doc( 'Contributor-Email: ' . self::MARK ) );
		$this->other_admin( $id, self::OTHER );
		$out = $this->press_import( $preview['token'] );
		$this->assert_saved( $id, self::OTHER, false, array( 'set' ) );
		$this->assert_stale_result( $out );
	}

	/**
	 * The devotional itself was created after the preview.
	 */
	public function test_import_keeps_the_address_of_a_post_created_after_the_preview() {
		$preview = $this->preview( $this->doc( 'Contributor-Email: ' . self::MARK ) );
		$id      = $this->fresh_post();
		$this->other_admin( $id, self::OTHER, true );
		$out = $this->press_import( $preview['token'] );
		$this->assert_saved( $id, self::OTHER, true, array( 'set', 'confirmed' ) );
		$this->assert_stale_result( $out );
	}

	/**
	 * In the Trash at preview, so no contributor note; restored before Import.
	 */
	public function test_import_keeps_the_address_of_a_post_restored_after_the_preview() {
		$id = $this->fresh_post();
		$this->other_admin( $id, self::OTHER, true );
		wp_trash_post( $id );
		$preview = $this->preview( $this->doc( 'Contributor-Email: ' . self::MARK ) . "\nMore.\n" );
		// A trashed item alone has nothing to import, but the token exists.
		wp_untrash_post( $id );
		$out = $this->press_import( $preview['token'] );
		$this->assert_saved( $id, self::OTHER, true, array( 'set', 'confirmed' ) );
		$this->assert_stale_result( $out );
	}

	/**
	 * Overwrite ticked does not override a stale contributor state.
	 */
	public function test_overwrite_does_not_replace_a_newer_address() {
		$id = $this->fresh_post();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<p>My edit</p>',
			)
		);
		$preview = $this->preview( $this->doc( 'Contributor-Email: ' . self::MARK, 'New words.' ) );
		$this->other_admin( $id, self::OTHER, true );
		$out = $this->press_import( $preview['token'], true );
		$this->assert_saved( $id, self::OTHER, true, array( 'set', 'confirmed' ) );
		$this->assertStringContainsString( 'New words.', get_post( $id )->post_content );
		$this->assert_stale_result( $out );
	}

	/**
	 * The saved address already being the file's is quiet.
	 */
	public function test_the_same_address_saved_meanwhile_is_quiet() {
		$id      = $this->fresh_post();
		$preview = $this->preview( $this->doc( 'Contributor-Email: ' . self::MARK, 'New words.' ) );
		$this->other_admin( $id, self::MARK, true );
		$out = $this->press_import( $preview['token'] );
		$this->assert_saved( $id, self::MARK, true, array( 'set', 'confirmed' ) );
		$this->assertStringNotContainsString( 'contributor email', strtolower( jlife_challenges_devotionals_items_table( $out, 'result' ) ) );
	}

	/**
	 * A preview stored without the state never replaces a saved address, and may
	 * still save a first one.
	 */
	public function test_an_item_without_a_stored_state_fails_closed() {
		$id = $this->fresh_post();
		$this->other_admin( $id, self::OTHER, true );
		$old = jlife_challenges_devotional_preview_store( $this->u['organizer'], $this->read( 'D001-EN_A.md', $this->doc( 'Contributor-Email: ' . self::MARK ) ) );
		$out = $this->press_import( $old );
		$this->assert_saved( $id, self::OTHER, true, array( 'set', 'confirmed' ) );
		$this->assert_stale_result( $out );
		$first = jlife_challenges_devotional_preview_store( $this->u['organizer'], $this->read( 'D001-VI_A.md', $this->doc( 'Contributor-Email: ' . self::MARK ) ) );
		$this->press_import( $first );
		$this->assert_saved( $this->post_for( 'd001', 'vi' )->ID, self::MARK, false, array( 'set' ) );
	}

	// -- The edit box --------------------------------------------------------

	/**
	 * Box.
	 *
	 * @param int $id Id.
	 */
	private function box( $id ) {
		ob_start();
		jlife_challenges_devotional_contributor_meta_box( get_post( $id ) );
		return (string) ob_get_clean();
	}

	/**
	 * What a freshly loaded edit screen holds.
	 *
	 * @param int $id Devotional.
	 * @return array { shown: string, state: string }
	 */
	private function load( $id ) {
		$html = $this->box( $id );
		preg_match( '/name="jl_contributor_email_shown" value="([^"]*)"/', $html, $shown );
		preg_match( '/name="jl_contributor_state_shown" value="([^"]*)"/', $html, $state );
		return array(
			'shown' => html_entity_decode( $shown[1] ?? '' ),
			'state' => $state[1] ?? '',
		);
	}

	/**
	 * Save from a page loaded earlier.
	 *
	 * @param int    $id Devotional.
	 * @param array  $page From load().
	 * @param string $email What the field holds.
	 * @param bool   $confirm The box is ticked.
	 * @param bool   $nonce A valid nonce.
	 */
	private function submit( $id, array $page, $email, $confirm = false, $nonce = true ) {
		$_POST = array(
			'_jlife_devotional_contributor' => $nonce ? wp_create_nonce( 'jlife_devotional_contributor_' . $id ) : 'bad',
			'jl_contributor_email'          => $email,
			'jl_contributor_email_shown'    => $page['shown'],
		);
		if ( null !== $page['state'] ) {
			$_POST['jl_contributor_state_shown'] = $page['state'];
		}
		if ( $confirm ) {
			$_POST['jl_contributor_confirm'] = '1';
		}
		jlife_challenges_devotional_save_contributor_box( $id, get_post( $id ) );
		$_POST = array();
	}

	/**
	 * Fresh post.
	 */
	private function fresh_post() {
		$this->import_doc( $this->doc() );
		return $this->post_for()->ID;
	}

	/**
	 * The box is registered and saves on save post.
	 */
	public function test_the_box_is_registered_and_saves_on_save_post() {
		$id = $this->fresh_post();
		$this->assertNotFalse( has_action( 'save_post_' . JLIFE_DEVOTIONAL_CPT, 'jlife_challenges_devotional_save_contributor_box' ) );
		$this->assertNotFalse( has_action( 'add_meta_boxes_' . JLIFE_DEVOTIONAL_CPT, 'jlife_challenges_devotional_add_contributor_box' ) );
		$html = $this->box( $id );
		$this->assertStringContainsString( 'name="jl_contributor_email_shown" value=""', $html );
		$this->assertStringNotContainsString( 'name="jl_contributor_confirm"', $html, 'nothing to confirm yet' );
		$this->assertStringContainsString( 'a confirmed contributor may be sent a short notice that a question came in', $html );
	}

	/**
	 * Change clear confirm.
	 */
	public function test_change_clear_confirm() {
		$id   = $this->fresh_post();
		$page = $this->load( $id );
		$this->submit( $id, $page, self::MARK, true );
		$this->assert_saved( $id, self::MARK, false, array( 'set' ) );
		$this->submit( $id, $page, self::MARK, true );
		$this->assert_saved( $id, self::MARK, false, array( 'set' ) );
		$this->assertStringNotContainsString( 'role="alert"', $this->box( $id ), 'a repeated post of your own save is quiet' );
		$this->assertStringContainsString( 'name="jl_contributor_confirm" value="1">', $this->box( $id ), 'unticked' );
		$page = $this->load( $id );
		$this->submit( $id, $page, self::MARK, true );
		$this->assert_saved( $id, self::MARK, true, array( 'set', 'confirmed' ) );
		$this->assertSame( (int) $this->u['organizer'], $this->contributor( $id )['confirmed_by'] );
		$this->assertStringContainsString( 'Confirmed by ', $this->box( $id ) );
		$this->submit( $id, $page, self::MARK, true );
		$this->assert_saved( $id, self::MARK, true, array( 'set', 'confirmed' ) );
		$this->assertStringNotContainsString( 'role="alert"', $this->box( $id ) );
		$this->submit( $id, $this->load( $id ), self::OTHER, true );
		$this->assert_saved( $id, self::OTHER, false, array( 'set', 'confirmed', 'replaced' ) );
		$this->submit( $id, $this->load( $id ), 'not an address' );
		$this->assert_saved( $id, self::OTHER, false, array( 'set', 'confirmed', 'replaced' ) );
		$this->assertStringContainsString( 'was not valid', $this->box( $id ) );
		$this->assertStringNotContainsString( 'was not valid', $this->box( $id ), 'shown once' );
		$this->submit( $id, $this->load( $id ), '<' . self::MARK . '>' );
		$this->assert_saved( $id, self::OTHER, false, array( 'set', 'confirmed', 'replaced' ) );
		$page = $this->load( $id );
		$this->submit( $id, $page, '  ' );
		$this->assert_saved( $id, '', false, array( 'set', 'confirmed', 'replaced', 'removed' ) );
		$this->assertSame( '', get_post_meta( $id, '_jlife_dev_contributor_confirmed', true ) );
		delete_transient( 'jlife_dev_contrib_bad_' . $this->u['organizer'] . '_' . $id );
		$this->submit( $id, $page, '' );
		$this->assertStringNotContainsString( 'role="alert"', $this->box( $id ), 'a repeated removal is quiet' );
		foreach ( $this->audit_rows( 'devotional_contributor' ) as $row ) {
			$this->assertStringNotContainsString( '@', $row['detail'] );
		}
	}

	/**
	 * Address, confirmation and audit changes of a devotional.
	 *
	 * @param int      $id Devotional.
	 * @param string   $email Address.
	 * @param bool     $confirmed Confirmed.
	 * @param string[] $changes Audit changes in order.
	 */
	private function assert_saved( $id, $email, $confirmed, $changes ) {
		$this->assertSame( $email, $this->contributor( $id )['email'] );
		$this->assertSame( $confirmed, $this->contributor( $id )['confirmed'] );
		$found = array();
		foreach ( $this->audit_rows( 'devotional_contributor' ) as $row ) {
			if ( (int) $row['object_id'] === $id ) {
				$found[] = json_decode( $row['detail'], true )['change'];
			}
		}
		$this->assertSame( $changes, $found );
	}

	/**
	 * The box shows the out-of-date notice once.
	 *
	 * @param int $id Devotional.
	 */
	private function assert_stale_notice( $id ) {
		$this->assertStringContainsString( 'changed after this page was loaded', $this->box( $id ) );
		$this->assertStringNotContainsString( 'changed after this page was loaded', $this->box( $id ), 'shown once' );
	}

	/**
	 * Another administrator sets an address, and may confirm it.
	 *
	 * @param int    $id Devotional.
	 * @param string $email Address.
	 * @param bool   $confirm Confirm it too.
	 */
	private function other_admin( $id, $email, $confirm = false ) {
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $other );
		}
		jlife_challenges_devotional_set_contributor( $other, $id, $email );
		if ( $confirm ) {
			jlife_challenges_devotional_confirm_contributor( $other, $id );
		}
	}

	/**
	 * A change typed on an old page does not overwrite a newer address.
	 */
	public function test_a_stale_change_is_refused() {
		$id   = $this->fresh_post();
		$page = $this->load( $id );
		$this->other_admin( $id, self::OTHER, true );
		$this->submit( $id, $page, self::MARK );
		$this->assert_saved( $id, self::OTHER, true, array( 'set', 'confirmed' ) );
		$this->assert_stale_notice( $id );
		$this->submit( $id, $this->load( $id ), self::MARK );
		$this->assert_saved( $id, self::MARK, false, array( 'set', 'confirmed', 'replaced' ) );
	}

	/**
	 * A removal typed on an old page does not remove a newer address.
	 */
	public function test_a_stale_removal_is_refused() {
		$id = $this->fresh_post();
		$this->other_admin( $id, self::MARK );
		$page = $this->load( $id );
		$this->other_admin( $id, self::OTHER, true );
		$this->submit( $id, $page, '' );
		$this->assert_saved( $id, self::OTHER, true, array( 'set', 'replaced', 'confirmed' ) );
		$this->assert_stale_notice( $id );
	}

	/**
	 * The same address confirmed since the page loaded counts as changed.
	 */
	public function test_a_confirmation_since_the_page_loaded_is_kept() {
		$id = $this->fresh_post();
		$this->other_admin( $id, self::MARK );
		$page = $this->load( $id );
		$this->other_admin( $id, self::MARK, true );
		$this->submit( $id, $page, self::OTHER );
		$this->assert_saved( $id, self::MARK, true, array( 'set', 'confirmed' ) );
		$this->assert_stale_notice( $id );
		$this->submit( $id, $page, '' );
		$this->assert_saved( $id, self::MARK, true, array( 'set', 'confirmed' ) );
		$this->assert_stale_notice( $id );
	}

	/**
	 * A tick for an address that is no longer saved confirms nothing and says so.
	 */
	public function test_a_stale_confirm_tick_says_so() {
		$id = $this->fresh_post();
		$this->other_admin( $id, self::MARK );
		$page = $this->load( $id );
		$this->other_admin( $id, self::OTHER );
		$this->submit( $id, $page, self::MARK, true );
		$this->assert_saved( $id, self::OTHER, false, array( 'set', 'replaced' ) );
		$this->assert_stale_notice( $id );
	}

	/**
	 * An untouched box says and does nothing on an unrelated save.
	 */
	public function test_an_untouched_box_is_quiet() {
		$id = $this->fresh_post();
		$this->other_admin( $id, self::MARK );
		$page = $this->load( $id );
		$this->other_admin( $id, self::OTHER, true );
		$this->submit( $id, $page, self::MARK );
		$this->assert_saved( $id, self::OTHER, true, array( 'set', 'replaced', 'confirmed' ) );
		$this->assertStringNotContainsString( 'role="alert"', $this->box( $id ) );
	}

	/**
	 * A missing or malformed state field counts as out of date.
	 */
	public function test_a_missing_or_malformed_state_counts_as_stale() {
		$id = $this->fresh_post();
		$this->other_admin( $id, self::MARK );
		foreach ( array( null, '', 'zz', str_repeat( '0', 64 ) ) as $state ) {
			$page = array_merge( $this->load( $id ), array( 'state' => $state ) );
			$this->submit( $id, $page, self::OTHER );
			$this->assert_saved( $id, self::MARK, false, array( 'set' ) );
			$this->assert_stale_notice( $id );
		}
		foreach ( array( null, 'zz' ) as $state ) {
			$this->submit( $id, array_merge( $this->load( $id ), array( 'state' => $state ) ), self::MARK, true );
			$this->assert_saved( $id, self::MARK, false, array( 'set' ) );
			$this->assert_stale_notice( $id );
		}
	}

	/**
	 * The box needs a nonce permission and not an autosave.
	 */
	public function test_the_box_needs_a_nonce_permission_and_not_an_autosave() {
		$id   = $this->fresh_post();
		$page = $this->load( $id );
		$this->submit( $id, $page, self::MARK, false, false );
		$this->assertSame( '', $this->contributor( $id )['email'], 'bad nonce' );
		wp_set_current_user( $this->u['a'] );
		$this->submit( $id, $page, self::MARK );
		$this->assertSame( '', $this->contributor( $id )['email'], 'participant' );
		wp_set_current_user( $this->u['organizer'] );
		$revision = wp_save_post_revision( $id );
		if ( ! $revision ) {
			$revision = _wp_put_post_revision( get_post( $id ) );
		}
		$this->submit( (int) $revision, $page, self::MARK );
		$this->assertSame( '', $this->contributor( $id )['email'], 'revision' );
		if ( ! defined( 'DOING_AUTOSAVE' ) ) {
			// A constant cannot be unset, so the autosave guard is read from the source.
			$this->assertStringContainsString( 'DOING_AUTOSAVE', (string) file_get_contents( dirname( __DIR__ ) . '/includes/devotional-contributor.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * Another site address drops the confirmation.
	 */
	public function test_another_site_address_drops_the_confirmation() {
		$id = $this->fresh_post();
		jlife_challenges_devotional_set_contributor( $this->u['organizer'], $id, self::MARK );
		jlife_challenges_devotional_confirm_contributor( $this->u['organizer'], $id );
		$this->assertTrue( $this->contributor( $id )['confirmed'] );
		$home = static function () {
			return 'https://copied-site.example.test';
		};
		add_filter( 'pre_option_home', $home );
		$this->assertFalse( $this->contributor( $id )['confirmed'] );
		$this->assertStringContainsString( 'Not confirmed.', $this->box( $id ) );
		remove_filter( 'pre_option_home', $home );
	}

	// -- Responsibility and Mark Ready ---------------------------------------

	/**
	 * The responsible pastor is shown without an email.
	 */
	public function test_the_responsible_pastor_is_shown_without_an_email() {
		$id = $this->fresh_post();
		ob_start();
		jlife_challenges_devotionals_admin_page();
		$page = (string) ob_get_clean();
		foreach ( array( $page, $this->box( $id ), $this->preview_html( $this->doc() ) ) as $html ) {
			$this->assertStringContainsString( 'No Pastor on Record is saved', $html );
			$this->assertStringContainsString( 'page=jlife-questions', $html );
		}
		$this->assertStringContainsString( 'will not record any pastoral authorization', $page );
		$this->assertStringNotContainsString( 'jl_dev_affirm_shown', $page );
		$this->pastor();
		ob_start();
		jlife_challenges_devotionals_admin_page();
		$page = (string) ob_get_clean();
		foreach ( array( $page, $this->box( $id ), $this->preview_html( $this->doc() ) ) as $html ) {
			$this->assertStringContainsString( 'Responsible for content: Pastor Example, Example Church', $html );
			$this->assertStringNotContainsString( 'zz-marker-pastor', $html );
		}
		$this->assertStringContainsString( 'has authorized it', $page );
		$this->assertStringContainsString( 'name="jl_dev_affirm_shown"', $page );
	}

	/**
	 * Last detail.
	 *
	 * @param int $id Id.
	 */
	private function last_detail( $id ) {
		$rows = array_values(
			array_filter(
				$this->audit_rows( 'devotional_status' ),
				static fn( $r ) => (int) $r['object_id'] === $id
			)
		);
		return $rows ? json_decode( end( $rows )['detail'], true ) : null;
	}

	/**
	 * Press.
	 *
	 * @param string $action Action.
	 * @param int    $id Id.
	 * @param bool   $marker Marker.
	 */
	private function press( $action, $id, $marker ) {
		$_POST    = array(
			'jl_post'       => (string) $id,
			'jl_dev_action' => $action,
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'jlife_dev_status_' . $id ) );
		if ( $marker ) {
			$_POST['jl_dev_affirm_shown'] = '1';
		}
		$this->assertTrue( jlife_challenges_devotionals_handle_status() );
		$this->reset_request();
	}

	/**
	 * Press bulk.
	 *
	 * @param array $ids Ids.
	 * @param bool  $marker Marker.
	 */
	private function press_bulk( array $ids, $marker ) {
		$_POST    = array(
			'jl_dev_action' => 'bulk',
			'jl_bulk_ids'   => $ids,
			'jl_bulk_pos'   => 'top',
			'jl_bulk_top'   => 'ready',
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'jlife_dev_bulk' ) );
		if ( $marker ) {
			$_POST['jl_dev_affirm_shown'] = '1';
		}
		jlife_challenges_devotionals_handle_bulk( self::PLAN );
		$this->reset_request();
	}

	/**
	 * Single ready records the affirmation only when all hold.
	 */
	public function test_single_ready_records_the_affirmation_only_when_all_hold() {
		$id = $this->fresh_post();
		$this->press( 'ready', $id, true );
		$this->assertSame( array( 'ready' => 1 ), $this->last_detail( $id ), 'no pastor' );
		$this->pastor();
		$this->press( 'ready', $id, true );
		$this->assertSame( array( 'ready' => 1 ), $this->last_detail( $id ), 'already Ready' );
		$this->press( 'draft', $id, true );
		$this->assertSame( array( 'ready' => 0 ), $this->last_detail( $id ) );
		$this->press( 'ready', $id, false );
		$this->assertSame( array( 'ready' => 1 ), $this->last_detail( $id ), 'no marker' );
		$this->press( 'draft', $id, false );
		$this->press( 'ready', $id, true );
		$this->assertSame(
			array(
				'ready'             => 1,
				'pastor_authorized' => 1,
			),
			$this->last_detail( $id )
		);
		$this->assertStringContainsString( 'confirming pastoral authorization', $this->box( $id ) );
		$this->press( 'draft', $id, true );
		$this->assertStringContainsString( 'Put back to Draft by ', $this->box( $id ) );
		jlife_challenges_devotional_set_ready( $this->u['organizer'], $id, true );
		$this->assertSame( array( 'ready' => 1 ), $this->last_detail( $id ), 'other callers affirm nothing' );
		$this->assertStringContainsString( 'No pastoral authorization was recorded', $this->box( $id ) );
		$this->assertStringNotContainsString( 'Pastor Example', (string) wp_json_encode( $this->audit_rows( 'devotional_status' ) ) );
		$this->assertStringNotContainsString( 'zz-marker', (string) wp_json_encode( $this->audit_rows( 'devotional_status' ) ) );
	}

	/**
	 * Bulk ready records it per newly ready devotional.
	 */
	public function test_bulk_ready_records_it_per_newly_ready_devotional() {
		$this->pastor();
		$a = $this->fresh_post();
		$this->import_doc( $this->doc(), 'D001-VI_A.md' );
		$b = $this->post_for( 'd001', 'vi' )->ID;
		jlife_challenges_devotional_set_ready( $this->u['organizer'], $b, true );
		$this->press_bulk( array( $a, $b ), true );
		$this->assertSame( 1, $this->last_detail( $a )['pastor_authorized'] );
		$this->assertArrayNotHasKey( 'pastor_authorized', $this->last_detail( $b ) );
		delete_option( JLIFE_QUESTIONS_PASTOR );
		jlife_challenges_devotional_set_ready( $this->u['organizer'], $a, false );
		$this->press_bulk( array( $a ), true );
		$this->assertSame( 'publish', get_post_status( $a ), 'no gate without a pastor' );
		$this->assertArrayNotHasKey( 'pastor_authorized', $this->last_detail( $a ) );
		jlife_challenges_devotional_set_ready( $this->u['organizer'], $a, false );
		$this->pastor();
		$this->press_bulk( array( $a ), false );
		$this->assertArrayNotHasKey( 'pastor_authorized', $this->last_detail( $a ), 'no marker' );
	}

	/**
	 * Legacy ready devotionals are untouched and read none recorded.
	 */
	public function test_legacy_ready_devotionals_are_untouched_and_read_none_recorded() {
		$id = wp_insert_post(
			array(
				'post_type'    => JLIFE_DEVOTIONAL_CPT,
				'post_status'  => 'publish',
				'post_title'   => 'Old',
				'post_content' => '<p>Old</p>',
			)
		);
		$this->pastor();
		$before = get_post( $id )->post_modified_gmt;
		$this->assertStringContainsString( 'No pastoral authorization is recorded for this devotional.', $this->box( $id ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( $before, get_post( $id )->post_modified_gmt );
		$this->assertNull( $this->last_detail( $id ) );
	}

	// -- Privacy -------------------------------------------------------------

	/**
	 * The address is nowhere a reader or a log can see it.
	 */
	public function test_the_address_is_nowhere_a_reader_or_a_log_can_see_it() {
		$this->pastor();
		$log          = wp_tempnam( 'jl-log' );
		$old          = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->temp[] = $log;
		$campaign     = jlife_challenges_get_campaign(
			jlife_challenges_create_campaign(
				$this->u['organizer'],
				array(
					'campaign_key' => 'pilot-' . wp_generate_password( 6, false ),
					'plan_id'      => self::PLAN,
					'title'        => 'Pilot (test)',
					'start_date'   => '2020-01-01',
					'end_date'     => '2030-12-31',
					'status'       => 'active',
				)
			)
		);
		$this->import_doc( $this->doc( 'Contributor-Email: ' . self::MARK ) );
		$id = $this->post_for()->ID;
		jlife_challenges_devotional_confirm_contributor( $this->u['organizer'], $id );
		$this->press( 'ready', $id, true );

		$out   = array();
		$out[] = jlife_challenges_devotionals_grid_html( self::PLAN );
		$out[] = jlife_challenges_render_devotional(
			array(
				'campaign' => $campaign,
				'day_key'  => 'd001',
			)
		);
		$this->assertStringContainsString( 'Body text.', end( $out ), 'the devotional is really shown' );
		$public = array(
			'public'   => true,
			'language' => 'en',
			'day_key'  => 'd001',
			'reading'  => array( 'plan' => array( 'plan_id' => self::PLAN ) ),
		);
		$out[]  = jlife_challenges_render_devotional( $public );
		$this->assertStringContainsString( 'Body text.', end( $out ) );
		$out[] = jlife_challenges_render_devotional( $public, true );
		$out[] = wp_json_encode( jlife_challenges_guidance_sources( $campaign, 'd001', 'en' ) );
		$out[] = wp_json_encode( jlife_challenges_reminder_devotional( $campaign, 1, 'en' ) );
		$out[] = wp_json_encode( $this->audit_rows( 'devotional_contributor' ) );
		$out[] = wp_json_encode( $this->audit_rows( 'devotional_status' ) );
		$out[] = wp_json_encode( $this->audit_rows( 'devotionals_imported' ) );
		foreach ( array( 0, $this->u['a'], $this->u['organizer'] ) as $user ) {
			wp_set_current_user( $user );
			unset( $GLOBALS['wp_rest_server'] );
			foreach ( array( '/wp/v2/' . JLIFE_DEVOTIONAL_REST_BASE, '/wp/v2/' . JLIFE_DEVOTIONAL_REST_BASE . '/' . $id, '/wp/v2/search' ) as $route ) {
				$request = new WP_REST_Request( 'GET', $route );
				$request->set_param( 'context', $user === $this->u['organizer'] && '/wp/v2/search' !== $route ? 'edit' : 'view' );
				$response = rest_do_request( $request );
				$out[]    = wp_json_encode( rest_get_server()->response_to_data( $response, true ) );
			}
		}
		ini_set( 'error_log', (string) $old ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$out[] = (string) file_get_contents( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		foreach ( $out as $i => $text ) {
			$this->assertStringNotContainsString( 'zz-marker', (string) $text, 'output ' . $i );
		}
	}

	/**
	 * Every string of the new code has a Vietnamese entry.
	 */
	public function test_every_new_string_has_a_vietnamese_entry() {
		$catalog = require dirname( __DIR__ ) . '/languages/jlife-challenges-vi.l10n.php';
		foreach ( array( 'devotional-contributor.php', 'devotional-admin-page.php' ) as $file ) {
			preg_match_all( "/(?:__|esc_html__|esc_attr__)\(\s*'((?:[^'\\\\]|\\\\.)*)',\s*'jlife-challenges'/", (string) file_get_contents( dirname( __DIR__ ) . '/includes/' . $file ), $m ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$this->assertNotEmpty( $m[1] );
			foreach ( $m[1] as $string ) {
				$this->assertArrayHasKey( stripslashes( $string ), $catalog['messages'], $file );
			}
		}
	}
}
