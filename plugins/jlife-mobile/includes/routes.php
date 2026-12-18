<?php
/**
 * Routes under /wp-json/jlife-mobile/v1/ (contract 0.3-proposed; not a supported API).
 *
 * GET  meta                  Capability discovery (no token).
 * POST request-code          App sign-in code (no token).
 * POST verify-code           Exchange an app code for a one-hour token (no token).
 * POST sign-out              Revoke this token.
 * GET  today                 The server's current day.
 * POST draft | submit        Write to the server's current day.
 * GET  day?day_key=d###      A selected day the participant may open.
 * POST day/draft | day/submit  Write to that selected day.
 * POST receipt-verify        Check a receipt is genuine, the caller's, and current.
 *
 * Every response, errors included, is `Cache-Control: private, no-store`.
 * The client never names a user or group; identity comes from the token only.
 * Nothing here is logged.
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_MOBILE_CONTRACT     = '0.3-proposed';
const JLIFE_MOBILE_CAPABILITIES = array(
	'session'      => 1,
	'today'        => 1,
	'draft'        => 1,
	'submit'       => 1,
	'selected_day' => 1,
	'request_id'   => 1,
	'receipt'      => 1,
);
const JLIFE_MOBILE_ROUTES       = array(
	'meta'           => 'GET',
	'request-code'   => 'POST',
	'verify-code'    => 'POST',
	'sign-out'       => 'POST',
	'today'          => 'GET',
	'draft'          => 'POST',
	'submit'         => 'POST',
	'day'            => 'GET',
	'day/draft'      => 'POST',
	'day/submit'     => 'POST',
	'receipt-verify' => 'POST',
);
const JLIFE_MOBILE_PUBLIC       = array( 'meta', 'request-code', 'verify-code' );

add_action( 'rest_api_init', 'jlife_mobile_register_routes' );

/**
 * Register the routes, only when the gate is open on this site.
 */
function jlife_mobile_register_routes() {
	if ( ! jlife_mobile_enabled() ) {
		return;
	}
	foreach ( JLIFE_MOBILE_ROUTES as $route => $method ) {
		register_rest_route(
			'jlife-mobile/v1',
			'/' . $route,
			array(
				'methods'             => $method,
				'permission_callback' => static function ( WP_REST_Request $request ) use ( $route ) {
					return jlife_mobile_permission( $route, $request );
				},
				'callback'            => static function ( WP_REST_Request $request ) use ( $route ) {
					return jlife_mobile_dispatch( $route, $request );
				},
			)
		);
	}
}

add_filter( 'rest_post_dispatch', 'jlife_mobile_no_store', 10, 3 );

/**
 * No caching of any participant API response, errors included.
 *
 * @param WP_HTTP_Response $response Response.
 * @param WP_REST_Server   $server   Server.
 * @param WP_REST_Request  $request  Request.
 * @return WP_HTTP_Response
 */
function jlife_mobile_no_store( $response, $server, $request ) {
	if ( 0 === strpos( (string) $request->get_route(), '/jlife-mobile/v1/' ) ) {
		$response->header( 'Cache-Control', 'private, no-store' );
	}
	return $response;
}

/**
 * An API error in the WordPress shape.
 *
 * @param string $code    Code.
 * @param string $message Localized message.
 * @param int    $status  HTTP status.
 * @return WP_Error
 */
function jlife_mobile_error( $code, $message, $status ) {
	return new WP_Error( $code, $message, array( 'status' => $status ) );
}

/**
 * Transport and session checks.
 *
 * @param string          $route   Route.
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function jlife_mobile_permission( $route, $request ) {
	if ( ! jlife_mobile_transport_ok() ) {
		return jlife_mobile_error( 'https_required', __( 'A secure connection is required.', 'jlife-mobile' ), 403 );
	}
	if ( in_array( $route, JLIFE_MOBILE_PUBLIC, true ) || jlife_mobile_identity( $request ) ) {
		return true;
	}
	return jlife_mobile_error( 'signed_out', __( 'Please sign in again.', 'jlife-mobile' ), 401 );
}

/**
 * Capability discovery.
 *
 * @return array
 */
function jlife_mobile_meta() {
	return array(
		'api'                 => 'jlife-mobile',
		'contract'            => JLIFE_MOBILE_CONTRACT,
		'capabilities'        => array_keys( JLIFE_MOBILE_CAPABILITIES ),
		'capability_versions' => JLIFE_MOBILE_CAPABILITIES,
		// Never offered in this pilot, whatever a client build contains.
		'unavailable'         => array( 'groups', 'group_feed', 'share', 'session_renewal', 'enrollment', 'progress_history' ),
		'campaign_timezone'   => 'America/Los_Angeles',
		'session_ttl_seconds' => JLIFE_MOBILE_SESSION_TTL,
	);
}

/**
 * Route dispatch.
 *
 * @param string          $route   Route.
 * @param WP_REST_Request $request Request.
 * @return mixed
 */
function jlife_mobile_dispatch( $route, $request ) {
	if ( 'meta' === $route ) {
		return jlife_mobile_meta();
	}
	$data = (array) $request->get_json_params();
	if ( in_array( $route, array( 'request-code', 'verify-code' ), true ) ) {
		return jlife_mobile_auth( $route, $data );
	}
	$user = jlife_mobile_identity( $request );
	if ( ! $user ) {
		return jlife_mobile_error( 'signed_out', __( 'Please sign in again.', 'jlife-mobile' ), 401 );
	}
	if ( 'sign-out' === $route ) {
		return jlife_mobile_sign_out( $request );
	}
	if ( jlife_auth_needs_consent( $user ) || jlife_auth_pending_join( $user ) ) {
		return in_array( $route, array( 'today', 'day' ), true )
			? array( 'state' => 'setup_required' )
			: jlife_mobile_error( 'setup_required', __( 'Finish account setup on the website first.', 'jlife-mobile' ), 403 );
	}
	if ( 'receipt-verify' === $route ) {
		return jlife_mobile_verify_receipt( $user, $data );
	}
	return jlife_auth_in_locale(
		(string) get_user_meta( $user, 'locale', true ),
		static function () use ( $route, $user, $data, $request ) {
			if ( in_array( $route, array( 'day', 'day/draft', 'day/submit' ), true ) ) {
				return jlife_mobile_selected_day( $route, $user, $data, $request );
			}
			$view = jlife_challenges_day_view( $user );
			return 'today' === $route ? jlife_mobile_day( $user, $view ) : jlife_mobile_write( $route, $user, $view, $data );
		}
	);
}

/**
 * A selected day: read or write. JLife resolves the participant's campaign and
 * day-access rules (opening, read-ahead); the server never falls back to today.
 *
 * @param string          $route   day|day/draft|day/submit.
 * @param int             $user    Participant.
 * @param array           $data    JSON body.
 * @param WP_REST_Request $request Request.
 * @return mixed
 */
function jlife_mobile_selected_day( $route, $user, $data, $request ) {
	$read = 'day' === $route;
	$key  = $read ? $request->get_param( 'day_key' ) : ( $data['day_key'] ?? null );
	if ( ! is_string( $key ) || ! preg_match( '/^d(?!000)[0-9]{3}$/D', $key ) ) {
		return jlife_mobile_error( 'invalid_day', __( 'Choose a valid reading day.', 'jlife-mobile' ), 400 );
	}
	$view = jlife_challenges_day_view( $user, $key );
	if ( 'not_enrolled' === $view['state'] ) {
		return $read ? array( 'state' => 'not_enrolled' ) : jlife_mobile_error( 'not_enrolled', __( 'Enroll on the website first.', 'jlife-mobile' ), 403 );
	}
	if ( 'active' !== $view['state'] || ( $view['day_key'] ?? null ) !== $key || empty( $view['reading']['day'] ) ) {
		$index  = isset( $view['campaign'] ) ? jlife_challenges_day_index( $view['campaign'], $key ) : 0;
		$reason = ( $index < 1 || $index > (int) ( $view['day_count'] ?? 0 ) ) ? 'outside_campaign' : ( 'active' === $view['state'] ? 'no_reading' : 'not_open' );
		return new WP_Error(
			'day_unavailable',
			__( 'That reading is unavailable.', 'jlife-mobile' ),
			array(
				'status' => 409,
				'reason' => $reason,
			)
		);
	}
	return $read ? jlife_mobile_day( $user, $view ) : jlife_mobile_write( substr( $route, 4 ), $user, $view, $data );
}
