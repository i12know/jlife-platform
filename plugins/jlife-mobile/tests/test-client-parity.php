<?php
/**
 * Contract parity with the pinned native client (RPers ddc44d3,
 * MarathonNativeAPI.swift): discovery, sign-in, selected-day read and
 * selected-day draft/submit, checked the way that client decodes and
 * validates them. Responses go through JSON, as on the wire. The client is
 * not changed; this encodes its checks as fixtures.
 *
 * @package jlife-mobile
 */

/**
 * Client parity tests.
 */
class Test_Mobile_Client_Parity extends Jlife_Mobile_TestCase {

	/**
	 * A response as the client receives it.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array
	 */
	private static function wire( $response ) {
		return json_decode( (string) wp_json_encode( $response->get_data() ), true );
	}

	/**
	 * MarathonDay.validate(selection): active, same key/date/practice, and the required fields present.
	 *
	 * @param array  $day      Day.
	 * @param string $key      Selected key.
	 * @param string $date     Selected date.
	 * @param bool   $practice Selected practice flag.
	 */
	private function assert_valid_day( $day, $key, $date, $practice ) {
		$this->assertSame( 'active', $day['state'] );
		$this->assertSame( array( $key, $date, $practice ), array( $day['day_key'], $day['date'], $day['practice'] ) );
		$this->assertIsInt( $day['campaign_id'] );
		$this->assertIsString( $day['version'] );
		$this->assertIsString( $day['reflection'] );
		$this->assertIsString( $day['day_result']['status'] );
		$this->assertIsInt( $day['day_result']['points'] );
		$this->assertIsInt( $day['campaign_total']['points'] );
		$this->assertIsBool( $day['can_write'] );
		$this->assertIsBool( $day['can_save_draft'] );
	}

	/**
	 * MarathonSelection.matchesSaved: lossless formatting only.
	 *
	 * @param string $text  Sent.
	 * @param string $saved Saved.
	 * @return bool
	 */
	private static function matches_saved( $text, $saved ) {
		$canonical = static function ( $s ) {
			return trim( str_replace( array( "\r\n", "\r" ), "\n", $s ), " \t\n\r\0\x0B" );
		};
		return '' !== $canonical( $text ) && $canonical( $text ) === $canonical( $saved );
	}

	/**
	 * Discovery through a selected-day submit, as the pinned client runs it.
	 */
	public function test_pinned_client_flow() {
		// check(): api, contract and selected_day.
		$meta = self::wire( $this->api( 'GET', 'meta' ) );
		$this->assertSame( 'jlife-mobile', $meta['api'] );
		$this->assertSame( '0.2-proposed', $meta['contract'] );
		$this->assertIsList( $meta['capabilities'] );
		$this->assertContainsOnly( 'string', $meta['capabilities'] );
		$this->assertContains( 'selected_day', $meta['capabilities'] );

		// request-code → OK { ok: Bool }; verify-code → Auth { token, expires_in }.
		$ok = self::wire( $this->api( 'POST', 'request-code', array( 'email' => 'mobile-a@example.test' ) ) );
		$this->assertTrue( $ok['ok'] );
		$auth = self::wire(
			$this->api(
				'POST',
				'verify-code',
				array(
					'email' => 'mobile-a@example.test',
					'code'  => $this->last_code(),
				)
			)
		);
		$this->assertMatchesRegularExpression( '/^[0-9a-fA-F]{64}$/', $auth['token'] );
		$this->assertIsInt( $auth['expires_in'] );
		$this->assertGreaterThan( 0, $auth['expires_in'] );
		$token = $auth['token'];

		// day(selection).
		$day = self::wire( $this->api( 'GET', 'day', array( 'day_key' => 'd001' ), $token ) );
		$this->assert_valid_day( $day, 'd001', '2026-12-20', $day['practice'] );
		$this->assertTrue( $day['can_write'] );
		$this->assertTrue( $day['can_save_draft'] );

		// write(.draft): exactly the client's body.
		$draft = self::wire(
			$this->api(
				'POST',
				'day/draft',
				array(
					'campaign_id' => $day['campaign_id'],
					'day_key'     => 'd001',
					'version'     => $day['version'],
					'text'        => "Draft from the phone.\r\n",
				),
				$token
			)
		);
		$this->assert_valid_day( $draft['day'], 'd001', '2026-12-20', $day['practice'] );
		$this->assertIsList( $draft['reasons'], 'MarathonReceipt.reasons is not optional' );
		$this->assertTrue( self::matches_saved( "Draft from the phone.\r\n", $draft['day']['reflection'] ) );

		// write(.submit).
		$text   = $this->soap( 'phone' );
		$submit = self::wire(
			$this->api(
				'POST',
				'day/submit',
				array(
					'campaign_id' => $day['campaign_id'],
					'day_key'     => 'd001',
					'version'     => $draft['day']['version'],
					'text'        => $text,
				),
				$token
			)
		);
		$this->assert_valid_day( $submit['day'], 'd001', '2026-12-20', $day['practice'] );
		$this->assertIsList( $submit['reasons'] );
		$this->assertIsBool( $submit['passes'] );
		$this->assertIsString( $submit['result']['status'] );
		$this->assertIsInt( $submit['result']['points'] );
		$this->assertIsBool( $submit['result']['first_submission'] );
		$this->assertTrue( self::matches_saved( $text, $submit['day']['reflection'] ) );
		$this->assertTrue( $submit['passes'] );
		$this->assertSame( array( $submit['day']['day_result']['status'], $submit['day']['day_result']['points'] ), array( $submit['result']['status'], $submit['result']['points'] ), "the client's save_unconfirmed check" );
		$this->assertSame( array( true, 'earned', 1 ), array( $submit['result']['first_submission'], $submit['result']['status'], $submit['result']['points'] ) ); // messageKey: earned.

		// A stale write: non-2xx with code entry_changed, which the client catches and refetches.
		$stale = $this->api(
			'POST',
			'day/submit',
			array(
				'campaign_id' => $day['campaign_id'],
				'day_key'     => 'd001',
				'version'     => $day['version'],
				'text'        => $text,
			),
			$token
		);
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( 'entry_changed', self::wire( $stale )['code'] );

		// sign-out → OK.
		$this->assertTrue( self::wire( $this->api( 'POST', 'sign-out', array(), $token ) )['ok'] );
		$this->assertSame( 401, $this->api( 'GET', 'day', array( 'day_key' => 'd001' ), $token )->get_status(), 'the client maps 401 to signed_out' );
	}
}
