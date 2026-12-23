<?php
/**
 * Renewable device sessions (contract 0.3-draft.1 §2, capability `session_refresh` v1).
 *
 * Off unless JLIFE_MOBILE_REFRESH_ENABLED is exactly true. With it off,
 * `verify-code` ignores `want_refresh`, the routes below are not registered,
 * and 0.2's one-hour sessions are unchanged.
 *
 * - Access tokens stay one hour (session.php). A refresh token only buys a new
 *   access token and a new refresh token.
 * - A refresh token is `<device_session_id>.<64 hex>`. Only a keyed hash of the
 *   secret part is stored, in one per-site option per device session. The id
 *   locates the record; it is not a secret.
 * - Each refresh token is good for one rotation. Presenting the token that was
 *   just rotated away, within 30 seconds, returns the same new pair (two
 *   requests racing on one device). Later, it revokes the whole device
 *   session (possible theft). The replayed pair is stored only encrypted under
 *   a key derived from the old token, so the database alone cannot read it.
 * - A token that matches neither the current nor the previous hash is refused
 *   without revoking anything, so guessing cannot sign someone out.
 * - A device session lasts 180 days from sign-in, the same as a website sign-in
 *   (jlife-auth JLIFE_AUTH_SESSION_DAYS), with no shorter inactivity limit. At
 *   most 5 per participant per site (a 6th sign-in drops the least recently used).
 * - Every refresh re-checks the account as an access check does: deleted,
 *   staff or (multisite) no longer a member means refused and revoked.
 * - Revoking a device session also ends its live access tokens (identity
 *   checks the device record on every request).
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

// Owner decision (Dec 19, 2026): an app sign-in lasts as long as a website one, 180 days from sign-in,
// with no shorter inactivity limit. Both follow jlife-auth's JLIFE_AUTH_SESSION_DAYS.
const JLIFE_MOBILE_REFRESH_ABSOLUTE = JLIFE_AUTH_SESSION_DAYS * DAY_IN_SECONDS;
const JLIFE_MOBILE_REFRESH_IDLE     = JLIFE_MOBILE_REFRESH_ABSOLUTE;
const JLIFE_MOBILE_REFRESH_GRACE    = 30;
const JLIFE_MOBILE_DEVICE_LIMIT     = 5;

/**
 * Is the refresh capability switched on for this site?
 *
 * @return bool
 */
function jlife_mobile_refresh_enabled() {
	return jlife_mobile_flag_on( defined( 'JLIFE_MOBILE_REFRESH_ENABLED' ) ? JLIFE_MOBILE_REFRESH_ENABLED : null );
}

/**
 * Option name for a device session record.
 *
 * @param string $id Device session id.
 * @return string
 */
function jlife_mobile_device_option( $id ) {
	return 'jlife_mobile_device_' . $id;
}

/**
 * Keyed hash of a refresh secret, scoped to this site.
 *
 * @param string $secret 64 hex.
 * @return string
 */
function jlife_mobile_refresh_hash( $secret ) {
	return jlife_auth_hash( 'mobile-refresh|' . get_current_blog_id() . '|' . $secret );
}

/**
 * Split a refresh token into [ id, secret ], or null if malformed.
 *
 * @param mixed $token Refresh token from the request.
 * @return array|null
 */
function jlife_mobile_refresh_parse( $token ) {
	return is_string( $token ) && preg_match( '/^(ds_[a-f0-9]{16})\.([a-f0-9]{64})$/D', $token, $m ) ? array( $m[1], $m[2] ) : null;
}

/**
 * A live device session record, or null.
 *
 * @param string $id Device session id.
 * @return array|null
 */
function jlife_mobile_device( $id ) {
	$record = get_option( jlife_mobile_device_option( $id ) );
	if ( ! is_array( $record ) || (int) ( $record['blog'] ?? 0 ) !== get_current_blog_id() ) {
		return null;
	}
	if ( time() >= jlife_mobile_device_end( $record ) ) {
		return null;
	}
	return $record;
}

/**
 * When a device session ends: 180 days (JLIFE_MOBILE_REFRESH_ABSOLUTE) after its
 * sign-in, computed from `created` on every check, so a record stored with an
 * earlier version's shorter deadlines gets today's lifetime too.
 *
 * @param array $record Device session record.
 * @return int Unix time.
 */
function jlife_mobile_device_end( $record ) {
	return (int) ( $record['created'] ?? 0 ) + JLIFE_MOBILE_REFRESH_ABSOLUTE;
}

/**
 * Run under a named database lock. WP_Error busy (409) if not free in 5 s.
 *
 * @param string   $scope Lock scope.
 * @param callable $run   Work.
 * @return mixed|WP_Error
 */
function jlife_mobile_with_lock( $scope, callable $run ) {
	global $wpdb;
	$name = 'jlife_m_' . substr( jlife_auth_hash( $scope . '|' . $wpdb->prefix ), 0, 40 );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a named lock has no WordPress API.
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) ) ) {
		return jlife_mobile_error( 'busy', __( 'Another request is in progress. Please try again.', 'jlife-mobile' ), 409 );
	}
	try {
		return $run();
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- releases the lock taken above.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}
}

/**
 * The participant's device session ids on this site (index; records may have expired).
 *
 * @param int $user_id Participant.
 * @return string[]
 */
function jlife_mobile_device_ids( $user_id ) {
	$ids = get_user_option( 'jlife_mobile_devices', $user_id );
	return is_array( $ids ) ? array_values( array_filter( $ids, 'is_string' ) ) : array();
}

/**
 * Is the device record still in the database? Read directly: after a failed
 * delete the option cache cannot be trusted to say.
 *
 * @param string $id Device session id.
 * @return bool True unless the database says it is gone (a failed read counts as present).
 */
function jlife_mobile_device_row_exists( $id ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- must bypass the option cache.
	$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", jlife_mobile_device_option( $id ) ) );
	return '0' !== (string) $count;
}

/**
 * Revoke one device session (delete its record and drop it from the index).
 *
 * @param int    $user_id Participant.
 * @param string $id      Device session id.
 * @return bool True when no record remains.
 */
function jlife_mobile_revoke_device( $user_id, $id ) {
	// The record is the authority: once it is gone, its refresh and access tokens are dead.
	$gone = delete_option( jlife_mobile_device_option( $id ) ) || ! jlife_mobile_device_row_exists( $id );
	if ( $gone ) {
		// The index only feeds the device list and the cap; it is changed under the same lock as sign-in.
		jlife_mobile_with_lock(
			'devices|' . $user_id,
			static function () use ( $user_id, $id ) {
				update_user_option( $user_id, 'jlife_mobile_devices', array_values( array_diff( jlife_mobile_device_ids( $user_id ), array( $id ) ) ) );
			}
		);
	}
	return $gone;
}

/**
 * A new token pair for a device record (mutates and saves the record).
 *
 * @param array       $record     Device record.
 * @param string|null $old_secret The secret being rotated away (null at sign-in).
 * @return array|WP_Error Response fields.
 */
function jlife_mobile_issue_pair( array $record, $old_secret ) {
	$access = jlife_mobile_start_session( (int) $record['user'], $record['id'] );
	if ( is_wp_error( $access ) ) {
		return $access;
	}
	$secret              = bin2hex( random_bytes( 32 ) );
	$now                 = time();
	$pair                = array(
		'token'              => $access['token'],
		'expires_in'         => $access['expires_in'],
		'refresh_token'      => $record['id'] . '.' . $secret,
		'refresh_expires_in' => max( 0, jlife_mobile_device_end( $record ) - $now ),
		'device_session_id'  => $record['id'],
	);
	$record['prev']      = null === $old_secret ? '' : $record['hash'];
	$record['hash']      = jlife_mobile_refresh_hash( $secret );
	$record['rotated']   = $now;
	$record['last_used'] = $now;
	$record['absolute']  = jlife_mobile_device_end( $record ); // Stored for reference; checks use jlife_mobile_device_end().
	$record['idle']      = $record['absolute'];
	$record['grace']     = null === $old_secret ? '' : jlife_mobile_grace_seal( $pair, $old_secret );
	if ( ! update_option( jlife_mobile_device_option( $record['id'] ), $record, false ) ) {
		return jlife_mobile_error( 'session_unavailable', __( 'Could not start a session. Request a new code.', 'jlife-mobile' ), 503 );
	}
	return $pair;
}

/**
 * Encrypt the issued pair under a key only the old token's holder can derive.
 *
 * @param array  $pair       Response fields.
 * @param string $old_secret Old refresh secret.
 * @return string base64(nonce . ciphertext)
 */
function jlife_mobile_grace_seal( array $pair, $old_secret ) {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return base64_encode( $nonce . sodium_crypto_secretbox( (string) wp_json_encode( $pair ), $nonce, jlife_mobile_grace_key( $old_secret ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext in an option.
}

/**
 * Decrypt a sealed pair, or null.
 *
 * @param string $sealed     From jlife_mobile_grace_seal().
 * @param string $old_secret Old refresh secret.
 * @return array|null
 */
function jlife_mobile_grace_open( $sealed, $old_secret ) {
	$raw = base64_decode( (string) $sealed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see jlife_mobile_grace_seal().
	if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
		return null;
	}
	$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), jlife_mobile_grace_key( $old_secret ) );
	$pair  = false === $plain ? null : json_decode( $plain, true );
	return is_array( $pair ) ? $pair : null;
}

/**
 * Grace key: 32 bytes from the old secret and this site's salt.
 *
 * @param string $old_secret Old refresh secret.
 * @return string
 */
function jlife_mobile_grace_key( $old_secret ) {
	return hash_hmac( 'sha256', 'mobile-grace|' . get_current_blog_id() . '|' . $old_secret, wp_salt( 'auth' ), true );
}

/**
 * Create a device session at sign-in and return the full pair.
 *
 * @param int   $user_id Participant (verified).
 * @param mixed $name    Optional display name from the client.
 * @return array|WP_Error
 */
function jlife_mobile_start_device( $user_id, $name ) {
	$name = is_string( $name ) ? trim( preg_replace( '/[\x00-\x1F\x7F]/u', '', wp_strip_all_tags( $name ) ) ) : '';
	$name = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 40 ) : substr( $name, 0, 40 );
	return jlife_mobile_with_lock(
		'devices|' . $user_id,
		static function () use ( $user_id, $name ) {
			$now  = time();
			$live = array();
			foreach ( jlife_mobile_device_ids( $user_id ) as $id ) {
				$record = jlife_mobile_device( $id );
				if ( $record && (int) $record['user'] === (int) $user_id ) {
					$live[ $id ] = (int) $record['last_used'];
				} elseif ( ! $record ) {
					delete_option( jlife_mobile_device_option( $id ) ); // Expired: tidy up.
				}
			}
			asort( $live );
			$excess = count( $live ) - JLIFE_MOBILE_DEVICE_LIMIT + 1;
			foreach ( array_slice( array_keys( $live ), 0, max( 0, $excess ) ) as $old ) {
				delete_option( jlife_mobile_device_option( (string) $old ) );
				unset( $live[ $old ] );
			}
			$id     = 'ds_' . bin2hex( random_bytes( 8 ) );
			$record = array(
				'id'        => $id,
				'user'      => (int) $user_id,
				'blog'      => get_current_blog_id(),
				'name'      => $name,
				'created'   => $now,
				'last_used' => $now,
				'absolute'  => $now + JLIFE_MOBILE_REFRESH_ABSOLUTE,
				'idle'      => $now + JLIFE_MOBILE_REFRESH_IDLE,
				'hash'      => '',
				'prev'      => '',
				'rotated'   => 0,
				'grace'     => '',
			);
			update_user_option( $user_id, 'jlife_mobile_devices', array_merge( array_keys( $live ), array( $id ) ) );
			return jlife_mobile_issue_pair( $record, null );
		}
	);
}

/**
 * `session/refresh`: rotate a refresh token.
 *
 * @param array $data JSON body { refresh_token }.
 * @return array|WP_Error
 */
function jlife_mobile_refresh( $data ) {
	$invalid = jlife_mobile_error( 'refresh_invalid', __( 'Your sign-in has ended. Request a new code.', 'jlife-mobile' ), 401 );
	$parsed  = jlife_mobile_refresh_parse( $data['refresh_token'] ?? null );
	if ( ! jlife_auth_rate_ok( 'mobile-refresh|' . jlife_auth_ip(), 60, 5 * MINUTE_IN_SECONDS ) ) {
		return jlife_mobile_error( 'slow_down', __( 'Too many attempts. Try again in a few minutes.', 'jlife-mobile' ), 429 );
	}
	if ( ! $parsed ) {
		return $invalid;
	}
	list( $id, $secret ) = $parsed;
	if ( ! jlife_auth_rate_ok( 'mobile-refresh-device|' . $id, 20, 5 * MINUTE_IN_SECONDS ) ) {
		return jlife_mobile_error( 'slow_down', __( 'Too many attempts. Try again in a few minutes.', 'jlife-mobile' ), 429 );
	}
	return jlife_mobile_with_lock(
		'device|' . $id,
		static function () use ( $id, $secret, $invalid ) {
			$record = jlife_mobile_device( $id );
			if ( ! $record ) {
				return $invalid;
			}
			$user = (int) $record['user'];
			// The account must still be a participant here, as for any access check.
			if ( ! jlife_auth_email_code_allowed( $user ) || ( is_multisite() && ! is_user_member_of_blog( $user ) ) ) {
				// Refused either way; identity re-checks the account on every access too.
				jlife_mobile_revoke_device( $user, $id );
				return $invalid;
			}
			$hash = jlife_mobile_refresh_hash( $secret );
			if ( '' !== $record['hash'] && hash_equals( $record['hash'], $hash ) ) {
				return jlife_mobile_issue_pair( $record, $secret );
			}
			if ( '' !== $record['prev'] && hash_equals( $record['prev'], $hash ) ) {
				if ( time() - (int) $record['rotated'] <= JLIFE_MOBILE_REFRESH_GRACE ) {
					$pair = jlife_mobile_grace_open( $record['grace'], $secret );
					if ( $pair ) {
						return $pair;
					}
				}
				if ( ! jlife_mobile_revoke_device( $user, $id ) ) {
					// Never claim a sign-out that did not happen: the client retries, and the reuse is detected again.
					return jlife_mobile_error( 'session_unavailable', __( 'Sign-in is unavailable.', 'jlife-mobile' ), 503 );
				}
				return jlife_mobile_error( 'refresh_reused', __( 'For your security you were signed out. Request a new code.', 'jlife-mobile' ), 401 );
			}
			return $invalid;
		}
	);
}

/**
 * `session/devices`: the participant's live device sessions.
 *
 * @param int    $user_id Participant.
 * @param string $current Device id of the calling session ('' if none).
 * @return array|WP_Error
 */
function jlife_mobile_devices( $user_id, $current ) {
	if ( ! jlife_huddles_app_session_can( 'own_devices' ) ) {
		return jlife_mobile_error( 'jlife_denied', __( 'Not allowed.', 'jlife-mobile' ), 403 );
	}
	$out = array();
	foreach ( jlife_mobile_device_ids( $user_id ) as $id ) {
		$record = jlife_mobile_device( $id );
		if ( $record && (int) $record['user'] === (int) $user_id ) {
			$out[] = array(
				'id'           => $id,
				'device_name'  => (string) $record['name'],
				'created_at'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) $record['created'] ),
				'last_used_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) $record['last_used'] ),
				'current'      => $id === $current,
			);
		}
	}
	return array( 'devices' => $out );
}

/**
 * `session/devices/revoke`: sign out one of the participant's own devices.
 *
 * @param int   $user_id Participant.
 * @param array $data    JSON body { device_session_id }.
 * @return array|WP_Error
 */
function jlife_mobile_devices_revoke( $user_id, $data ) {
	if ( ! jlife_huddles_app_session_can( 'own_devices' ) ) {
		return jlife_mobile_error( 'jlife_denied', __( 'Not allowed.', 'jlife-mobile' ), 403 );
	}
	$id = $data['device_session_id'] ?? '';
	if ( ! is_string( $id ) || ! preg_match( '/^ds_[a-f0-9]{16}$/D', $id ) ) {
		return array( 'ok' => true );
	}
	$done = jlife_mobile_with_lock(
		'device|' . $id,
		static function () use ( $user_id, $id ) {
			// Ownership comes from the record itself, not the index. Someone else's id or an expired one gets the same answer.
			$record = get_option( jlife_mobile_device_option( $id ) );
			if ( ! is_array( $record ) || (int) ( $record['user'] ?? 0 ) !== (int) $user_id || (int) ( $record['blog'] ?? 0 ) !== get_current_blog_id() ) {
				return true;
			}
			return jlife_mobile_revoke_device( $user_id, $id );
		}
	);
	if ( is_wp_error( $done ) ) {
		return $done;
	}
	return $done ? array( 'ok' => true ) : jlife_mobile_error( 'sign_out_failed', __( 'Could not sign out. Try again.', 'jlife-mobile' ), 503 );
}

/**
 * Operator: revoke every device session on this site. Returns how many.
 *
 * @return int
 */
function jlife_mobile_revoke_all_devices() {
	global $wpdb;
	$like  = $wpdb->esc_like( 'jlife_mobile_device_' ) . '%';
	$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off operator sweep of this plugin's options.
	foreach ( $names as $name ) {
		delete_option( $name );
	}
	return count( $names );
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command(
		'jlife-mobile revoke-devices',
		static function () {
			WP_CLI::success( sprintf( 'Revoked %d device session(s) on this site.', jlife_mobile_revoke_all_devices() ) );
		}
	);
}
