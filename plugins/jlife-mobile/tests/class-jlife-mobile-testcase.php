<?php
/**
 * Shared fixture for the participant API: the engine's real campaign calendar
 * (Dec 20, 2026 – Apr 2, 2027, Pacific, 1 grace day), participants a and b in
 * Group One, c in Group Two, an outsider, an organizer, and the synthetic
 * 3-day reading plan fixture. Participants have current consent and
 * synthetic .test addresses. Requests go through the real REST server over
 * a simulated HTTPS connection.
 *
 * @package jlife-mobile
 */

/**
 * Base test case.
 */
abstract class Jlife_Mobile_TestCase extends Jlife_Challenges_TestCase {

	/**
	 * Fresh REST server with the API's routes; consent and addresses for the participants; the reading plan.
	 */
	public function set_up() {
		parent::set_up();
		$_SERVER['HTTPS'] = 'on';
		reset_phpmailer_instance();
		add_filter( 'wp_mail_from', static fn() => 'jlife@example.test' );
		foreach ( array( 'a', 'b', 'c', 'outsider' ) as $name ) {
			wp_update_user(
				array(
					'ID'         => $this->u[ $name ],
					'user_email' => 'mobile-' . $name . '@example.test',
				)
			);
			update_user_meta( $this->u[ $name ], 'jlife_consent_version', JLIFE_AUTH_CONSENT_VERSION );
		}
		reset_phpmailer_instance(); // Changing the addresses above sends WordPress's own notices; start with an empty mailbox.
		$raw = file_get_contents( dirname( __DIR__, 2 ) . '/jlife-studies/tests/fixtures/plan-primary.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertNotWPError( jlife_studies_import_reading_plan( json_decode( (string) $raw, true ) ) );
		$this->reset_server();
	}

	/**
	 * Restore the connection flag.
	 */
	public function tear_down() {
		unset( $_SERVER['HTTPS'] );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the next test builds its own server.
		parent::tear_down();
	}

	/**
	 * A new REST server, so route registration runs again (gate decisions included).
	 *
	 * @return WP_REST_Server
	 */
	protected function reset_server() {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- rebuilt below.
		return rest_get_server();
	}

	/**
	 * Call an API route.
	 *
	 * @param string      $method GET|POST.
	 * @param string      $route  Route after /jlife-mobile/v1/.
	 * @param array       $body   JSON body (POST) or query (GET).
	 * @param string|null $token  Bearer token.
	 * @return WP_REST_Response
	 */
	protected function api( $method, $route, $body = array(), $token = null ) {
		$request = new WP_REST_Request( $method, '/jlife-mobile/v1/' . $route );
		if ( null !== $token ) {
			$request->set_header( 'Authorization', 'Bearer ' . $token );
		}
		if ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Same, through the full serve path, so rest_post_dispatch filters (headers) apply.
	 *
	 * @param string      $method GET|POST.
	 * @param string      $route  Route.
	 * @param array       $body   Body or query.
	 * @param string|null $token  Bearer token.
	 * @return WP_REST_Response
	 */
	protected function api_served( $method, $route, $body = array(), $token = null ) {
		$request = new WP_REST_Request( $method, '/jlife-mobile/v1/' . $route );
		if ( null !== $token ) {
			$request->set_header( 'Authorization', 'Bearer ' . $token );
		}
		if ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		$server   = rest_get_server();
		$response = rest_ensure_response( $server->dispatch( $request ) );
		return apply_filters( 'rest_post_dispatch', $response, $server, $request );
	}

	/**
	 * Emails sent so far.
	 *
	 * @return array
	 */
	protected function sent() {
		return tests_retrieve_phpmailer_instance()->mock_sent;
	}

	/**
	 * The 6-digit code in the latest email.
	 *
	 * @return string
	 */
	protected function last_code() {
		$sent = $this->sent();
		$this->assertNotEmpty( $sent, 'an email was sent' );
		preg_match( '/\b(\d{6})\b/', end( $sent )['body'], $m );
		return $m[1] ?? '';
	}

	/**
	 * Sign a participant in through the API (app code by email) and return the token.
	 *
	 * @param string $who Participant name in $this->u.
	 * @return string
	 */
	protected function sign_in( $who ) {
		$email = 'mobile-' . $who . '@example.test';
		$this->assertSame( 200, $this->api( 'POST', 'request-code', array( 'email' => $email ) )->get_status() );
		$r = $this->api(
			'POST',
			'verify-code',
			array(
				'email' => $email,
				'code'  => $this->last_code(),
			)
		);
		$this->assertSame( 200, $r->get_status(), wp_json_encode( $r->get_data() ) );
		return $r->get_data()['token'];
	}

	/**
	 * Write through the API.
	 *
	 * @param string $route draft|submit|day/draft|day/submit.
	 * @param string $token Token.
	 * @param array  $day   Day payload the client holds (campaign_id, day_key, version).
	 * @param string $text  Text.
	 * @param array  $extra Extra body fields.
	 * @return WP_REST_Response
	 */
	protected function write( $route, $token, $day, $text, $extra = array() ) {
		return $this->api(
			'POST',
			$route,
			array_merge(
				array(
					'campaign_id' => $day['campaign_id'],
					'day_key'     => $day['day_key'],
					'version'     => $day['version'],
					'text'        => $text,
				),
				$extra
			),
			$token
		);
	}

	/**
	 * Rows in a challenges table for a user.
	 *
	 * @param string $table   Table suffix.
	 * @param int    $user_id User.
	 * @return int
	 */
	protected function rows( $table, $user_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( $table ) . ' WHERE user_id = %d', $user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Revision rows kept for an entry.
	 *
	 * @param int $entry_id Entry.
	 * @return int
	 */
	protected function revisions( $entry_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'soap_revisions' ) . ' WHERE entry_id = %d', $entry_id ) ); // phpcs:ignore WordPress.DB
	}
}
