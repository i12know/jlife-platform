<?php
/**
 * No silent stale overwrite on the website (P1A): the SOAP form and its
 * autosave carry the saved version the page last saw, and an older one writes
 * nothing. Pages without the field behave as before.
 *
 * @package jlife-challenges
 */

/**
 * Entry version and lock tests.
 */
class Test_Entry_Lock extends Jlife_Challenges_TestCase {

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
	 * With a current version, and with no version at all (older pages), saving works as before.
	 */
	public function test_current_or_absent_version_saves() {
		$v = $this->autosave( 'One.', jlife_challenges_entry_version( null ) )->get_data()['version'];
		$this->assertSame( 200, $this->autosave( 'Two.', $v )->get_status() );
		$this->assertSame( 200, $this->autosave( 'Three.', null )->get_status() );
		$now   = jlife_challenges_entry_version( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' ) );
		$state = $this->form( 'submit', $this->soap(), $now );
		$this->assertSame( '', $state['error'] );
		$this->assertSame( 'submitted', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['status'] );
		$state = $this->form( 'submit', $this->soap( 'edit' ), null );
		$this->assertSame( '', $state['error'] );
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
