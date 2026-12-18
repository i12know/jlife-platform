<?php
/**
 * No silent stale overwrite on the website (P1A). With the entry guard on (the
 * participant API is open on the site), the SOAP form and its autosave carry
 * the saved version the page last saw; an older or missing one writes nothing
 * once the day has an entry, all under the day's lock. With the guard off (the
 * default, and every site where the API is not open) the website behaves
 * exactly as before.
 *
 * @package jlife-challenges
 */

/**
 * Entry version and lock tests.
 */
class Test_Entry_Lock extends Jlife_Challenges_TestCase {

	/**
	 * Turn the entry guard on, as jlife-mobile does where its API is open.
	 */
	private function guard_on() {
		add_filter( 'jlife_challenges_entry_guard', '__return_true' );
	}

	/**
	 * Autosave as soap.js sends it.
	 *
	 * @param string      $text Text.
	 * @param string|null $base Version, or null for none.
	 * @return WP_REST_Response
	 */
	private function autosave( $text, $base ) {
		wp_set_current_user( $this->u['a'] );
		$request = new WP_REST_Request( 'POST', '/jlife/v1/soap/draft' );
		$params  = array(
			'campaign_id' => $this->campaign,
			'day_key'     => 'd001',
			'text'        => $text,
		);
		if ( null !== $base ) {
			$params['base'] = $base;
		}
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	/**
	 * Form POST as an open page sends it.
	 *
	 * @param string      $action draft|submit.
	 * @param string      $text   Text.
	 * @param string|null $base   The page's jl_base, or null for none.
	 * @return array Page state.
	 */
	private function form( $action, $text, $base ) {
		wp_set_current_user( $this->u['a'] );
		$_POST = array(
			'jl_action'   => $action,
			'jl_text'     => $text,
			'jl_day'      => 'd001',
			'jl_campaign' => (string) $this->campaign,
			'_jlife_soap' => wp_create_nonce( 'jlife_soap_' . $this->campaign . '_d001' ),
		);
		if ( null !== $base ) {
			$_POST['jl_base'] = $base;
		}
		$state = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_screen_day_view( $this->u['a'], 'd001' ), 'today' );
		$_POST = array();
		return $state;
	}

	/**
	 * The version follows revision, status and body, and is opaque.
	 */
	public function test_version_tracks_the_saved_entry() {
		$empty = jlife_challenges_entry_version( null );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $empty );
		$this->assertSame( $empty, jlife_challenges_entry_version( array() ), 'no entry is an empty draft' );
		$v1 = $this->autosave( 'One.', $empty )->get_data()['version'];
		$this->assertNotSame( $empty, $v1 );
		$this->assertSame( $v1, jlife_challenges_entry_version( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' ) ) );
		$this->assertTrue( jlife_challenges_entry_version_is_current( $this->u['a'], $this->campaign, 'd001', $v1 ) );
		$this->assertFalse( jlife_challenges_entry_version_is_current( $this->u['a'], $this->campaign, 'd001', $empty ) );
	}

	/**
	 * An autosave from a page that has not seen a newer save writes nothing.
	 */
	public function test_stale_autosave_is_refused() {
		$this->guard_on();
		$empty = jlife_challenges_entry_version( null );
		$this->assertSame( 200, $this->autosave( 'From another device.', $empty )->get_status() );
		$stale = $this->autosave( 'From the old page.', $empty );
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( 'jlife_entry_changed', $stale->get_data()['code'] );
		$this->assertSame( 'From another device.', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );
	}

	/**
	 * A Submit from a page that has not seen a newer save writes nothing and scores nothing.
	 */
	public function test_stale_form_submit_is_refused() {
		$this->guard_on();
		$empty = jlife_challenges_entry_version( null );
		$this->autosave( 'From another device.', $empty );
		$state = $this->form( 'submit', $this->soap( 'old page' ), $empty );
		$this->assertStringContainsString( 'stale=1', (string) $state['redirect'] );
		$entry = jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' );
		$this->assertSame( 'From another device.', $entry['body'] );
		$this->assertSame( 'draft', $entry['status'] );
		$this->assertSame( 0, (int) ( jlife_challenges_ledger_row( $this->campaign, $this->u['a'], 'd001' )['points'] ?? 0 ) );
	}

	/**
	 * Guard on: a current version saves; a page with no version saves only while the day has no entry, then is refreshed.
	 */
	public function test_guard_on_current_saves_and_unversioned_is_refreshed() {
		$this->guard_on();
		$v = $this->autosave( 'One.', null )->get_data()['version'];
		$this->assertSame( 200, $this->autosave( 'Two.', $v )->get_status() );
		$this->assertSame( 'jlife_entry_changed', $this->autosave( 'Three.', null )->get_data()['code'] );
		$this->assertStringContainsString( 'stale=1', (string) $this->form( 'submit', $this->soap( 'old' ), null )['redirect'] );
		$now   = jlife_challenges_entry_version( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' ) );
		$state = $this->form( 'submit', $this->soap(), $now );
		$this->assertSame( '', $state['error'] );
		$this->assertSame( 'submitted', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['status'] );
	}

	/**
	 * Guard off (the default): exactly as before this change. Versions are ignored, no lock is taken, and the
	 * #436 device-copy rule works as it did.
	 */
	public function test_guard_off_is_the_previous_behaviour() {
		$this->assertFalse( jlife_challenges_entry_guard_on() );
		$empty = jlife_challenges_entry_version( null );
		$this->assertSame( 200, $this->autosave( 'One.', $empty )->get_status() );
		$this->assertSame( 200, $this->autosave( 'Two, from an older page.', $empty )->get_status(), 'last write wins, as before' );
		$this->assertSame( 200, $this->autosave( 'Three.', null )->get_status() );
		$this->assertSame( '', $this->form( 'submit', $this->soap(), $empty )['error'] );
		$this->assertSame( 'submitted', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['status'] );

		// No lock: another connection holding the day's lock does not block the website.
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name  = jlife_challenges_entry_lock_name( $this->u['a'], $this->campaign, 'd001' );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ); // phpcs:ignore WordPress.DB
		try {
			$this->assertSame( '', $this->form( 'submit', $this->soap( 'edit' ), null )['error'] );
		} finally {
			$other->close();
		}

		// #436 unchanged: a fresh device copy never replaces a saved record.
		wp_set_current_user( $this->u['a'] );
		$request = new WP_REST_Request( 'POST', '/jlife/v1/soap/draft' );
		$request->set_body_params(
			array(
				'campaign_id' => $this->campaign,
				'day_key'     => 'd001',
				'text'        => 'Device.',
				'fresh'       => true,
			)
		);
		$this->assertSame( 'jlife_device_copy_stale', rest_do_request( $request )->get_data()['code'] );
	}

	/**
	 * The atomic helper: a WP_Error undoes every write; success keeps them.
	 */
	public function test_atomic_undoes_on_error() {
		$table = jlife_challenges_table( 'soap_entries' );
		$out   = jlife_challenges_atomic(
			function () {
				jlife_challenges_save_draft( $this->u['a'], $this->campaign, 'd001', 'Undone.' );
				return new WP_Error( 'x', 'x' );
			}
		);
		$this->assertWPError( $out );
		$this->assertNull( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' ), $table );
		$this->assertSame(
			'kept',
			jlife_challenges_atomic(
				function () {
					jlife_challenges_save_draft( $this->u['a'], $this->campaign, 'd001', 'Kept.' );
					return 'kept';
				}
			)
		);
		$this->assertSame( 'Kept.', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );
	}

	/**
	 * The form carries the saved version.
	 */
	public function test_form_carries_the_version() {
		wp_set_current_user( $this->u['a'] );
		$this->autosave( 'One.', null );
		$view  = jlife_challenges_screen_day_view( $this->u['a'], 'd001' );
		$parts = jlife_challenges_render_soap_panel_parts( $view );
		$this->assertStringContainsString( 'name="jl_base" value="' . jlife_challenges_entry_version( $view['entry'] ) . '"', $parts['writing'] );
	}

	/**
	 * While another request holds the day's lock, writes wait and then refuse, writing nothing.
	 */
	public function test_busy_lock_refuses() {
		$this->guard_on();
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name  = jlife_challenges_entry_lock_name( $this->u['a'], $this->campaign, 'd001' );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ); // phpcs:ignore WordPress.DB
		try {
			$r = $this->autosave( 'Blocked.', null );
			$this->assertSame( 409, $r->get_status() );
			$this->assertSame( 'jlife_entry_busy', $r->get_data()['code'] );
			$state = $this->form( 'draft', 'Blocked.', null );
			$this->assertNotSame( '', $state['error'] );
			$this->assertSame( 'Blocked.', $state['text'], 'the typed text stays on the page' );
			$this->assertNull( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' ) );
		} finally {
			$other->close();
		}
	}
}
