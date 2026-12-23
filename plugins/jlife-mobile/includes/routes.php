<?php
/**
 * Routes under /wp-json/jlife-mobile/v1/ (contract 0.2-proposed; not a supported API).
 *
 * Contract: `0.2-proposed`, the version the pinned native client (RPers
 * ddc44d3) checks at discovery. Everything this server adds to 0.2 is
 * additive and optional for that client: `version` as a write precondition
 * (which 0.2 already sends), `request_id`, signed `receipt`, `receipt-verify`,
 * `capability_versions`. A breaking change needs a new contract string that
 * both sides agree on (RPsportsApp#2).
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
 * Optional (contract 0.3-draft.1), each registered and advertised only when
 * its own constant is exactly true:
 * GET  history                 My Marathon grid (JLIFE_MOBILE_HISTORY_ENABLED).
 * POST session/refresh         Rotate a refresh token (no access token) (JLIFE_MOBILE_REFRESH_ENABLED).
 * GET  session/devices         The participant's device sessions.
 * POST session/devices/revoke  Sign out one of them.
 *
 * Every response, errors included, is `Cache-Control: private, no-store`.
 * The client never names a user or group; identity comes from the token only.
 * Nothing here is logged.
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_MOBILE_CONTRACT     = '0.2-proposed';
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
const JLIFE_MOBILE_PUBLIC       = array( 'meta', 'request-code', 'verify-code', 'session/refresh', 'public-reading' );

/** Public reading requires its own operator opt-in in addition to the site gate. */
function jlife_mobile_public_reading_enabled() {
	return defined( 'JLIFE_MOBILE_PUBLIC_READING_ENABLED' ) && true === JLIFE_MOBILE_PUBLIC_READING_ENABLED;
}

/**
 * Capabilities offered: 0.2's, plus each optional one switched on.
 *
 * @param bool|null $history History on (null: this site's constant).
 * @param bool|null $refresh Refresh on (null: this site's constant).
 * @return array<string,int>
 */
function jlife_mobile_capabilities( $history = null, $refresh = null ) {
	$caps = JLIFE_MOBILE_CAPABILITIES;
	if ( null === $history ? jlife_mobile_history_enabled() : $history ) {
		$caps['history'] = 1;
	}
	if ( null === $refresh ? jlife_mobile_refresh_enabled() : $refresh ) {
		$caps['session_refresh'] = 1;
	}
	if ( jlife_mobile_public_reading_enabled() ) {
		$caps['public_reading'] = 1;
	}
	if ( jlife_huddles_app_session_can( 'group_read' ) ) {
		$caps['group_read'] = 1;
	}
	return $caps;
}

/**
 * The `unavailable` list: never offered here, minus each optional capability switched on.
 *
 * @param bool|null $history History on (null: this site's constant).
 * @param bool|null $refresh Refresh on (null: this site's constant).
 * @return string[]
 */
function jlife_mobile_unavailable_list( $history = null, $refresh = null ) {
	$off = array( 'groups', 'group_feed', 'share', 'session_renewal', 'enrollment', 'progress_history' );
	if ( null === $history ? jlife_mobile_history_enabled() : $history ) {
		$off = array_diff( $off, array( 'progress_history' ) );
	}
	if ( null === $refresh ? jlife_mobile_refresh_enabled() : $refresh ) {
		$off = array_diff( $off, array( 'session_renewal' ) );
	}
	if ( jlife_huddles_app_session_can( 'group_read' ) ) {
		$off = array_diff( $off, array( 'group_feed' ) );
	}
	return array_values( $off );
}

/**
 * Routes registered: 0.2's, plus those of each optional capability switched on.
 *
 * @param bool|null $history History on (null: this site's constant).
 * @param bool|null $refresh Refresh on (null: this site's constant).
 * @return array<string,string>
 */
function jlife_mobile_routes( $history = null, $refresh = null ) {
	$routes = JLIFE_MOBILE_ROUTES;
	if ( null === $history ? jlife_mobile_history_enabled() : $history ) {
		$routes['history'] = 'GET';
	}
	if ( null === $refresh ? jlife_mobile_refresh_enabled() : $refresh ) {
		$routes['session/refresh']        = 'POST';
		$routes['session/devices']        = 'GET';
		$routes['session/devices/revoke'] = 'POST';
	}
	if ( jlife_mobile_public_reading_enabled() ) {
		$routes['public-reading'] = 'GET';
	}
	if ( jlife_huddles_app_session_can( 'group_read' ) ) {
		$routes['my-group'] = 'GET';
	}
	return $routes;
}

add_action( 'rest_api_init', 'jlife_mobile_register_routes' );

/**
 * Register the routes, only when the gate is open on this site.
 */
function jlife_mobile_register_routes() {
	if ( ! jlife_mobile_enabled() ) {
		return;
	}
	foreach ( jlife_mobile_routes() as $route => $method ) {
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
 * Project only what the published reading page exposes. Never load a member
 * or pass through reading/plan metadata, Bible text, or participant state.
 *
 * @param WP_REST_Request $request Public plan, day key and language.
 * @return array|WP_Error
 */
function jlife_mobile_public_reading( $request ) {
	$plan = $request->get_param( 'plan' );
	$key  = $request->get_param( 'day_key' );
	$lang = $request->get_param( 'lang' );
	if ( ! is_string( $plan ) || ! preg_match( '/^[a-z0-9][a-z0-9-]{0,119}$/D', $plan )
		|| ! is_string( $key ) || ! preg_match( '/^d(?!000)[0-9]{3}$/D', $key ) || ! in_array( $lang, array( 'en', 'vi' ), true ) ) {
		return jlife_mobile_error( 'invalid_day', __( 'Choose a valid reading day.', 'jlife-mobile' ), 400 );
	}
	$post = jlife_studies_find_reading_day( $plan, $key );
	$view = $post && JLIFE_READING_DAY_CPT === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password
		? jlife_challenges_public_reading_view( $post, $lang ) : null;
	if ( ! $view || $view['day_key'] !== $key || $view['reading']['plan']['plan_id'] !== $plan ) {
		return jlife_mobile_error( 'day_unavailable', __( 'Choose a valid reading day.', 'jlife-mobile' ), 404 );
	}
	$html = jlife_auth_in_locale(
		'vi' === $lang ? 'vi' : 'en_US',
		static function () use ( $view ) {
			return jlife_challenges_render_devotional( $view, true );
		}
	);
	return array(
		'day_key'           => $key,
		'date'              => $view['date'],
		'language'          => $lang,
		'title'             => $view['reading']['day']['title'],
		'references'        => array_column( $view['reading']['day']['passages'], 'display' ),
		'reading_url'       => add_query_arg( 'lang', $lang, get_permalink( $post ) ),
		'source'            => (string) ( $view['reading']['plan']['source_attribution'] ?? '' ),
		'devotional_html'   => $html,
		'devotional_credit' => '' === $html ? '' : "Bumble's gleaning",
	);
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
		'capabilities'        => array_keys( jlife_mobile_capabilities() ),
		'capability_versions' => jlife_mobile_capabilities(),
		// Not offered on this site, whatever a client build contains.
		'unavailable'         => jlife_mobile_unavailable_list(),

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
	if ( 'public-reading' === $route ) {
		if ( ! jlife_mobile_public_reading_enabled() ) {
			return jlife_mobile_error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'jlife-mobile' ), 404 );
		}
		return jlife_mobile_public_reading( $request );
	}
	$data = (array) $request->get_json_params();
	if ( in_array( $route, array( 'request-code', 'verify-code' ), true ) ) {
		return jlife_mobile_auth( $route, $data );
	}
	if ( 'session/refresh' === $route ) {
		return jlife_mobile_refresh( $data );
	}
	$user = jlife_mobile_identity( $request );
	if ( ! $user ) {
		return jlife_mobile_error( 'signed_out', __( 'Please sign in again.', 'jlife-mobile' ), 401 );
	}
	if ( 'sign-out' === $route ) {
		return jlife_mobile_sign_out( $request );
	}
	// Managing one's own sign-ins needs no finished setup and reads no participant data.
	if ( 'session/devices' === $route ) {
		return jlife_mobile_devices( $user, jlife_mobile_session_device( $request ) );
	}
	if ( 'session/devices/revoke' === $route ) {
		return jlife_mobile_devices_revoke( $user, $data );
	}
	if ( jlife_auth_needs_consent( $user ) || jlife_auth_pending_join( $user ) ) {
		return in_array( $route, array( 'today', 'day', 'history' ), true )
			? array( 'state' => 'setup_required' )
			: jlife_mobile_error( 'setup_required', __( 'Finish account setup on the website first.', 'jlife-mobile' ), 403 );
	}
	if ( 'my-group' === $route ) {
		if ( ! jlife_huddles_app_session_can( 'group_read' ) ) {
			return jlife_mobile_error( 'group_denied', __( 'This group is not available.', 'jlife-mobile' ), 403 );
		}
		$id = $request->get_param( 'group_id' );
		if ( null !== $id && ( ! is_scalar( $id ) || ! ctype_digit( (string) $id ) || (int) $id < 1 ) ) {
			return jlife_mobile_error( 'group_denied', __( 'This group is not available.', 'jlife-mobile' ), 400 );
		}
		$view = jlife_challenges_group_view( $user, (int) $id, true );
		if ( 'ok' !== $view['state'] ) {
			return array( 'state' => $view['state'] );
		}
		return array(
			'state'    => 'ok',
			'groups'   => array_map( static fn( $g ) => array_intersect_key( $g, array_flip( array( 'id', 'name', 'role', 'selected' ) ) ), $view['groups'] ),
			'group_id' => $view['group_id'],
			'posts'    => array_map( static fn( $p ) => array_intersect_key( $p, array_flip( array( 'id', 'day_key', 'author', 'body', 'mine', 'edited' ) ) ), $view['posts'] ),
		);
	}
	// S5 first: an app session reaches only its participant's own entry and score, checked before any participant data is read.
	if ( ! jlife_huddles_app_session_can( 'own_entry' ) || ! jlife_huddles_app_session_can( 'own_score' ) ) {
		return jlife_mobile_error( 'entry_denied', __( 'This reflection is not available.', 'jlife-mobile' ), 403 );
	}
	return jlife_auth_in_locale(
		(string) get_user_meta( $user, 'locale', true ),
		static function () use ( $route, $user, $data, $request ) {
			switch ( $route ) {
				case 'receipt-verify':
					return jlife_mobile_verify_receipt( $user, $data );
				case 'history':
					return jlife_mobile_history( $user );
				case 'today':
					return jlife_mobile_day( $user, jlife_mobile_view( $user ) );
				case 'day':
					return jlife_mobile_selected_day( $user, $request->get_param( 'day_key' ) );
				case 'draft':
				case 'submit':
					return jlife_mobile_write( $route, $user, $data, true );
				default: // day/draft, day/submit.
					return jlife_mobile_write( substr( $route, 4 ), $user, $data, false );
			}
		}
	);
}

/**
 * A selected day (read). JLife resolves the participant's campaign and
 * day-access rules (opening, read-ahead); the server never falls back to today.
 *
 * @param int   $user Participant.
 * @param mixed $key  Requested day key.
 * @return array|WP_Error
 */
function jlife_mobile_selected_day( $user, $key ) {
	if ( ! is_string( $key ) || ! preg_match( '/^d(?!000)[0-9]{3}$/D', $key ) ) {
		return jlife_mobile_error( 'invalid_day', __( 'Choose a valid reading day.', 'jlife-mobile' ), 400 );
	}
	$view = jlife_mobile_view( $user, $key );
	if ( 'not_enrolled' === $view['state'] ) {
		return array( 'state' => 'not_enrolled' );
	}
	$unavailable = jlife_mobile_unavailable( $view, $key );
	return $unavailable ? $unavailable : jlife_mobile_day( $user, $view );
}
