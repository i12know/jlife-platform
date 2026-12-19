<?php
/**
 * No silent stale overwrite, on both paths: the website form and autosave
 * (jlife-challenges, jl_base / base) and the participant API (version), all
 * under one per-day database lock. Deliberate edits keep revision history and
 * never change the initial score.
 *
 * @package jlife-mobile
 */

/**
 * Concurrency tests.
 */
class Test_Mobile_Concurrency extends Jlife_Mobile_TestCase {

	/**
	 * A second database connection, standing in for another PHP request.
	 *
	 * @var wpdb|null
	 */
	private $other = null;

	/**
	 * Close the second connection (releases any lock it holds).
	 */
	public function tear_down() {
		if ( $this->other ) {
			$this->other->close();
			$this->other = null;
		}
		parent::tear_down();
	}

	/**
	 * The website autosave, as soap.js sends it.
	 *
	 * @param int         $user_id Author.
	 * @param string      $text    Text.
	 * @param string|null $base    Version the page last saw.
	 * @return WP_REST_Response
	 */
	private function web_autosave( $user_id, $text, $base ) {
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( 'POST', '/jlife/v1/soap/draft' );
		$request->set_header( 'Content-Type', 'application/json' );
		$body = array(
			'campaign_id' => $this->campaign,
			'day_key'     => 'd001',
			'text'        => $text,
		);
		if ( null !== $base ) {
			$body['base'] = $base;
		}
		$request->set_body( (string) wp_json_encode( $body ) );
		$response = rest_get_server()->dispatch( $request );
		wp_set_current_user( 0 );
		return $response;
	}

	/**
	 * The website form POST (Save draft / Submit), as a page rendered earlier sends it.
	 *
	 * @param int         $user_id Author.
	 * @param string      $action  draft|submit.
	 * @param string      $text    Text.
	 * @param string|null $base    The page's jl_base, or null for a page from before jl_base.
	 * @return array Page state, or { recovery: the copy-only page } when the form was refused as stale.
	 */
	private function web_form( $user_id, $action, $text, $base ) {
		wp_set_current_user( $user_id );
		$view  = jlife_challenges_day_view( $user_id, 'd001' );
		$_POST = array(
			'jl_action'   => $action,
			'jl_campaign' => (string) $this->campaign,
			'jl_day'      => 'd001',
			'_jlife_soap' => wp_create_nonce( 'jlife_soap_' . $this->campaign . '_d001' ),
			'jl_text'     => $text,
		);
		if ( null !== $base ) {
			$_POST['jl_base'] = $base;
		}
		try {
			$state = jlife_challenges_process_soap_request( $user_id, $view, 'soap' );
		} catch ( WPDieException $e ) {
			$state = array(
				'recovery' => $e->getMessage(),
				'redirect' => '',
				'error'    => '',
			);
		} finally {
			$_POST = array();
			wp_set_current_user( 0 );
		}
		return $state;
	}

	/**
	 * The jl_base a freshly rendered page carries.
	 *
	 * @param int $user_id Author.
	 * @return string
	 */
	private function page_base( $user_id ) {
		wp_set_current_user( $user_id );
		$html = jlife_challenges_render_soap_panel_parts( jlife_challenges_day_view( $user_id, 'd001' ) );
		wp_set_current_user( 0 );
		$html = is_array( $html ) ? implode( '', $html ) : (string) $html;
		$this->assertSame( 1, preg_match( '/name="jl_base" value="([a-f0-9]{64})"/', $html, $m ), 'the form carries the saved version' );
		return $m[1];
	}

	/**
	 * Native writes while a browser page is open: the page's stale autosave and Submit write nothing.
	 */
	public function test_stale_browser_page_is_refused_after_native_write() {
		$base = $this->page_base( $this->u['a'] );
		$a    = $this->sign_in( 'a' );
		$day  = $this->api( 'GET', 'today', array(), $a )->get_data();
		$this->assertSame( $base, $day['version'], 'web and native agree on the version' );
		$this->assertSame( 200, $this->write( 'submit', $a, $day, $this->soap( 'native' ) )->get_status() );

		$auto = $this->web_autosave( $this->u['a'], 'Old browser words.', $base );
		$this->assertSame( 409, $auto->get_status() );
		$this->assertSame( 'jlife_entry_changed', $auto->get_data()['code'] );

		$form = $this->web_form( $this->u['a'], 'submit', $this->soap( 'old browser' ), $base );
		$this->assertStringContainsString( '(old browser)', $form['recovery'], 'the refused text is shown back to copy' );

		$entry = jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' );
		$this->assertStringContainsString( '(native)', $entry['body'], 'the native save is what remains' );
		$this->assertSame( 1, (int) $entry['revision'] );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );
	}

	/**
	 * The website saves while the app holds an older version: the app is refused and gets the web text to reconcile.
	 */
	public function test_stale_native_write_is_refused_after_web_save() {
		$a    = $this->sign_in( 'a' );
		$day  = $this->api( 'GET', 'today', array(), $a )->get_data();
		$auto = $this->web_autosave( $this->u['a'], 'Web draft words.', $this->page_base( $this->u['a'] ) );
		$this->assertSame( 200, $auto->get_status() );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $auto->get_data()['version'], 'the autosave returns the new version for the page' );

		$w = $this->write( 'submit', $a, $day, $this->soap( 'app' ) );
		$this->assertSame( 409, $w->get_status() );
		$this->assertSame( 'entry_changed', $w->get_data()['code'] );
		$this->assertSame( 'Web draft words.', $w->get_data()['data']['day']['reflection'], 'both versions are available to the participant' );
		$this->assertSame( 'Web draft words.', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );
		$this->assertSame( 0, $this->rows( 'score_ledger', $this->u['a'] ) );
		// With the current version the app's deliberate choice is saved.
		$this->assertSame( 200, $this->write( 'submit', $a, $w->get_data()['data']['day'], $this->soap( 'app' ) )->get_status() );
	}

	/**
	 * A page's own autosaves move its base forward, so its own Submit is not refused.
	 */
	public function test_own_autosave_then_submit_succeeds() {
		$base = $this->page_base( $this->u['a'] );
		$one  = $this->web_autosave( $this->u['a'], 'First words.', $base );
		$two  = $this->web_autosave( $this->u['a'], 'More words.', $one->get_data()['version'] );
		$this->assertSame( 200, $two->get_status() );
		$form = $this->web_form( $this->u['a'], 'submit', $this->soap( 'web' ), $two->get_data()['version'] );
		$this->assertStringNotContainsString( 'stale=1', (string) $form['redirect'] );
		$this->assertSame( '', $form['error'] );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );
	}

	/**
	 * While the API is open, a page with no saved version (markup or script from before jl_base) may only start the
	 * day: before the day has a record it saves; once it has one it writes nothing, and the form shows its text back.
	 */
	public function test_unversioned_page_is_refused_once_a_record_exists() {
		$this->assertTrue( jlife_challenges_entry_guard_on( $this->campaign ), 'the API is open in this test site' );
		$first = $this->web_autosave( $this->u['a'], 'Words.', null );
		$this->assertSame( 200, $first->get_status(), 'no entry yet: nothing to overwrite' );
		$auto = $this->web_autosave( $this->u['a'], 'Old page words.', null );
		$this->assertSame( 409, $auto->get_status() );
		$this->assertSame( 'jlife_entry_changed', $auto->get_data()['code'] );
		$form = $this->web_form( $this->u['a'], 'submit', $this->soap( 'old page' ), null );
		$this->assertStringContainsString( '(old page)', $form['recovery'], 'the refused text is shown back to copy' );
		$entry = jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' );
		$this->assertSame( 'Words.', $entry['body'] );
		$this->assertSame( 0, $this->rows( 'score_ledger', $this->u['a'] ) );
		// A reloaded page carries the version and saves normally.
		$this->assertSame( '', $this->web_form( $this->u['a'], 'submit', $this->soap(), jlife_challenges_entry_version( $entry ) )['error'] );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );
	}

	/**
	 * The #436 device-copy rule is decided under the lock: while another writer holds the day, a "fresh" page waits,
	 * and once that writer has created the record, the fresh page writes nothing.
	 */
	public function test_device_copy_rule_is_decided_under_the_lock() {
		$this->other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name        = jlife_challenges_entry_lock_name( $this->u['a'], $this->campaign, 'd001' );
		$this->assertSame( '1', (string) $this->other->get_var( $this->other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ); // phpcs:ignore WordPress.DB
		wp_set_current_user( $this->u['a'] );
		$request = new WP_REST_Request( 'POST', '/jlife/v1/soap/draft' );
		$request->set_body_params(
			array(
				'campaign_id' => $this->campaign,
				'day_key'     => 'd001',
				'text'        => 'Device words.',
				'fresh'       => true,
			)
		);
		$this->assertSame( 'jlife_entry_busy', rest_do_request( $request )->get_data()['code'], 'the rule is not decided outside the lock' );
		$this->other->query( $this->other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB
		$a = $this->sign_in( 'a' );
		$this->write( 'draft', $a, $this->api( 'GET', 'today', array(), $a )->get_data(), 'Saved by the app.' );
		wp_set_current_user( $this->u['a'] );
		$late = rest_do_request( $request );
		$this->assertSame( 409, $late->get_status() );
		$this->assertSame( 'jlife_device_copy_stale', $late->get_data()['code'] );
		$this->assertSame( 'Saved by the app.', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );
	}

	/**
	 * Simultaneous writers: while another request holds the day's lock, both paths wait, then refuse; nothing is written.
	 */
	public function test_simultaneous_writers_are_serialized() {
		$a   = $this->sign_in( 'a' );
		$day = $this->api( 'GET', 'today', array(), $a )->get_data();

		$this->other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name        = jlife_challenges_entry_lock_name( $this->u['a'], $this->campaign, 'd001' );
		$this->assertSame( '1', (string) $this->other->get_var( $this->other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ); // phpcs:ignore WordPress.DB

		$native = $this->write( 'submit', $a, $day, $this->soap() );
		$this->assertSame( 409, $native->get_status() );
		$this->assertSame( 'busy', $native->get_data()['code'] );
		$web = $this->web_autosave( $this->u['a'], 'Web words.', $day['version'] );
		$this->assertSame( 409, $web->get_status() );
		$this->assertSame( 'jlife_entry_busy', $web->get_data()['code'] );
		$this->assertNull( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' ) );

		$this->other->query( $this->other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 200, $this->write( 'submit', $a, $day, $this->soap() )->get_status(), 'once free, the first writer with the current version wins' );
		$this->assertSame( 409, $this->web_autosave( $this->u['a'], 'Web words.', $day['version'] )->get_status(), 'and the other, now stale, is refused' );
		$this->assertSame( 1, $this->rows( 'score_ledger', $this->u['a'] ) );
	}

	/**
	 * Another participant's day uses another lock: no cross-account blocking.
	 */
	public function test_locks_are_per_participant_day() {
		$this->assertNotSame(
			jlife_challenges_entry_lock_name( $this->u['a'], $this->campaign, 'd001' ),
			jlife_challenges_entry_lock_name( $this->u['b'], $this->campaign, 'd001' )
		);
		$this->assertNotSame(
			jlife_challenges_entry_lock_name( $this->u['a'], $this->campaign, 'd001' ),
			jlife_challenges_entry_lock_name( $this->u['a'], $this->campaign, 'd002' )
		);
		$this->assertLessThanOrEqual( 64, strlen( jlife_challenges_entry_lock_name( $this->u['a'], $this->campaign, 'd001' ) ) );
	}
}
