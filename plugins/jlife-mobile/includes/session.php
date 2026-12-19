<?php
/**
 * App sign-in and the one-hour session.
 *
 * - `request-code` issues a JLife Auth code with the `app_signin` purpose: same
 *   answer for unknown addresses, staff get a notice and no code, JLife Auth's
 *   network and email limits apply, and the email carries no website link.
 * - `verify-code` accepts only an `app_signin` code. A website code (or a code
 *   requested on the website after this one) is refused without being spent.
 * - The session is a 256-bit random bearer token. Only its keyed hash is stored,
 *   scoped to this site, for one hour, and it never renews itself. Where the
 *   site enables `session_refresh` (refresh.php) and the client asks, sign-in
 *   also returns a rotating refresh token bound to a device session; a token
 *   issued that way ends when its device session does. `sign-out` deletes the
 *   token and, for a device session, its refresh tokens too.
 * - Every request re-checks that the account exists and may use email codes
 *   (no staff, no super admins): a promotion or deletion ends the session.
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_MOBILE_SESSION_TTL = HOUR_IN_SECONDS;

/**
 * Transient key for a session token (site-scoped keyed hash; the token itself is never stored).
 *
 * @param string $token 64 hex.
 * @return string
 */
function jlife_mobile_session_key( $token ) {
	return 'jl_mobile_' . substr( jlife_auth_hash( 'mobile|' . get_current_blog_id() . '|' . $token ), 0, 40 );
}

/**
 * The bearer token from the Authorization header, or ''.
 *
 * @param WP_REST_Request $request Request.
 * @return string
 */
function jlife_mobile_bearer( $request ) {
	return preg_match( '/^Bearer ([a-f0-9]{64})$/D', (string) $request->get_header( 'authorization' ), $match ) ? $match[1] : '';
}

/**
 * The signed-in participant for this request, or 0.
 *
 * @param WP_REST_Request $request Request.
 * @return int
 */
function jlife_mobile_identity( $request ) {
	$token = jlife_mobile_bearer( $request );
	if ( '' === $token ) {
		return 0;
	}
	$session = get_transient( jlife_mobile_session_key( $token ) );
	if ( ! is_array( $session ) || (int) ( $session['blog'] ?? 0 ) !== get_current_blog_id() || (int) ( $session['expires'] ?? 0 ) <= time() ) {
		return 0;
	}
	$user = (int) ( $session['user'] ?? 0 );
	// A token issued to a device session dies with it (revoked, expired or replaced).
	$device = (string) ( $session['device'] ?? '' );
	if ( '' !== $device ) {
		$record = jlife_mobile_device( $device );
		if ( ! $record || (int) $record['user'] !== $user ) {
			return 0;
		}
	}
	// Still a participant here: the account exists, is not staff, and (multisite) still belongs to this site.
	return $user > 0 && jlife_auth_email_code_allowed( $user ) && ( ! is_multisite() || is_user_member_of_blog( $user ) ) ? $user : 0;
}

/**
 * The device session id behind the request's token, or ''.
 *
 * @param WP_REST_Request $request Request.
 * @return string
 */
function jlife_mobile_session_device( $request ) {
	$session = get_transient( jlife_mobile_session_key( jlife_mobile_bearer( $request ) ) );
	return is_array( $session ) ? (string) ( $session['device'] ?? '' ) : '';
}

/**
 * Start a session for a verified participant.
 *
 * @param int    $user_id Participant.
 * @param string $device  Device session id when issued through a refresh pair ('' for a 0.2 session).
 * @return array|WP_Error { token, expires_in }
 */
function jlife_mobile_start_session( $user_id, $device = '' ) {
	$token = bin2hex( random_bytes( 32 ) );
	$saved = set_transient(
		jlife_mobile_session_key( $token ),
		array(
			'user'    => (int) $user_id,
			'blog'    => get_current_blog_id(),
			'expires' => time() + JLIFE_MOBILE_SESSION_TTL,
			'device'  => (string) $device,
		),
		JLIFE_MOBILE_SESSION_TTL
	);
	if ( ! $saved ) {
		return jlife_mobile_error( 'session_unavailable', __( 'Could not start a session. Request a new code.', 'jlife-mobile' ), 503 );
	}
	return array(
		'token'      => $token,
		'expires_in' => JLIFE_MOBILE_SESSION_TTL,
	);
}

/**
 * End the session named by the request's token.
 *
 * @param WP_REST_Request $request Request.
 * @return array|WP_Error
 */
function jlife_mobile_sign_out( $request ) {
	$key    = jlife_mobile_session_key( jlife_mobile_bearer( $request ) );
	$device = jlife_mobile_session_device( $request );
	if ( '' !== $device ) {
		// Signing out a device also ends its refresh tokens.
		$user = jlife_mobile_identity( $request );
		$done = jlife_mobile_with_lock(
			'device|' . $device,
			static function () use ( $user, $device ) {
				return jlife_mobile_revoke_device( $user, $device );
			}
		);
		if ( true !== $done ) {
			return jlife_mobile_error( 'sign_out_failed', __( 'Could not sign out. Try again.', 'jlife-mobile' ), 503 );
		}
	}
	if ( ! delete_transient( $key ) && false !== get_transient( $key ) ) {
		return jlife_mobile_error( 'sign_out_failed', __( 'Could not sign out. Try again.', 'jlife-mobile' ), 503 );
	}
	return array( 'ok' => true );
}

/**
 * Run an app code request or check for one address under a database named
 * lock, so app requests and checks for the same address never interleave:
 * a check cannot claim a code an app request is replacing, and parallel wrong
 * guesses are counted one after another. This covers the app path whatever the
 * transient storage (options table or a persistent object cache). The
 * website's own sign-in is unchanged (see README, residual risks).
 *
 * @param string   $email Normalized address.
 * @param callable $run   The request or check.
 * @return mixed|WP_Error WP_Error busy (409) when another one did not finish in time.
 */
function jlife_mobile_with_address_lock( $email, callable $run ) {
	global $wpdb;
	$name = 'jlife_m_' . substr( jlife_auth_hash( 'address-lock|' . $wpdb->prefix . '|' . $email ), 0, 40 );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a named lock has no WordPress API.
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) ) ) {
		return jlife_mobile_error( 'busy', __( 'Another sign-in for this address is in progress. Please try again.', 'jlife-mobile' ), 409 );
	}
	try {
		return $run();
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- releases the lock taken above.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}
}

/**
 * Does this sign-in get a refresh pair? Only when the site switched refresh on and the client asked with exactly true.
 *
 * @param bool  $enabled jlife_mobile_refresh_enabled().
 * @param array $data    verify-code body.
 * @return bool
 */
function jlife_mobile_wants_refresh( $enabled, $data ) {
	return true === $enabled && true === ( $data['want_refresh'] ?? null );
}

/**
 * `request-code` and `verify-code`.
 *
 * @param string $route request-code|verify-code.
 * @param array  $data  JSON body.
 * @return array|WP_Error
 */
function jlife_mobile_auth( $route, $data ) {
	$email = isset( $data['email'] ) && is_string( $data['email'] ) && strlen( $data['email'] ) <= 254 ? jlife_auth_normalize_email( $data['email'] ) : '';
	if ( '' === $email ) {
		return jlife_mobile_error( 'invalid_email', __( 'Enter a valid email address.', 'jlife-mobile' ), 400 );
	}
	if ( 'request-code' === $route ) {
		$result = jlife_mobile_with_address_lock(
			$email,
			static function () use ( $email ) {
				return jlife_auth_request_code( $email, 'app_signin', array(), jlife_auth_ip() );
			}
		);
		if ( is_wp_error( $result ) && 'busy' === $result->get_error_code() ) {
			return $result;
		}
		if ( ! is_wp_error( $result ) ) {
			return array( 'ok' => true );
		}
		switch ( $result->get_error_code() ) {
			case 'jlife_auth_slow_down':
				return jlife_mobile_error( 'slow_down', $result->get_error_message(), 429 );
			case 'jlife_auth_email':
				return jlife_mobile_error( 'invalid_email', $result->get_error_message(), 400 );
			default:
				return jlife_mobile_error( 'session_unavailable', __( 'Sign-in is unavailable.', 'jlife-mobile' ), 503 );
		}
	}
	$invalid = jlife_mobile_error( 'invalid_code', __( 'That code is invalid or expired. Request a new one if needed.', 'jlife-mobile' ), 400 );
	if ( ! isset( $data['code'] ) || ! is_string( $data['code'] ) || ! preg_match( '/^[0-9]{6}$/D', $data['code'] ) ) {
		return $invalid;
	}
	if ( ! jlife_auth_rate_ok( 'mobile-verify|' . jlife_auth_ip(), 40, 5 * MINUTE_IN_SECONDS ) ) {
		return jlife_mobile_error( 'slow_down', __( 'Too many attempts. Try again in a few minutes.', 'jlife-mobile' ), 429 );
	}
	// The app verifier: only an app_signin code, checked and claimed on the same record. Never the enrollment path.
	$code    = $data['code'];
	$checked = jlife_mobile_with_address_lock(
		$email,
		static function () use ( $email, $code ) {
			return jlife_auth_check_app_signin_code( $email, $code );
		}
	);
	if ( is_wp_error( $checked ) && 'busy' === $checked->get_error_code() ) {
		return $checked;
	}
	$user = get_user_by( 'email', $email );
	if ( is_wp_error( $checked ) || 'app_signin' !== ( $checked['purpose'] ?? '' ) || ! $user || ! jlife_auth_email_code_allowed( $user->ID ) ) {
		return $invalid;
	}
	if ( jlife_mobile_wants_refresh( jlife_mobile_refresh_enabled(), $data ) ) {
		return jlife_mobile_start_device( (int) $user->ID, $data['device_name'] ?? '' );
	}
	return jlife_mobile_start_session( (int) $user->ID );
}
