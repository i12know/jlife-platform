<?php
/**
 * Writes: private draft and explicit submit, for today or a selected opened day.
 *
 * Order (P1A review):
 * 1. Authorization, before anything else: an enrolled participant, the S5
 *    app-session surface `own_entry`, and the challenges author gate.
 * 2. Input checks.
 * 3. Under the day's entry lock (shared with the website when the API is
 *    open), keyed by participant, campaign and day:
 *    a. Request-ID replay. A request ID is unique per participant, campaign
 *       and day, the same scope as the lock. A retry with the same body
 *       returns the first confirmed outcome (`replayed: true`) for an hour,
 *       even if the day has since closed or moved on. With a different body
 *       it is refused.
 *    b. The day rules (today, opened, not closed) and the version check,
 *       read inside the lock. A stale version gets 409 entry_changed plus
 *       the current saved day, and nothing is written.
 *    c. One transaction: JLife's own save or scorer, then a read-back of the
 *       entry, its revision history, the official ledger row, and the
 *       replay record. If any of these is missing or different, everything
 *       is undone and nothing is saved (503 not_saved). So a success
 *       receipt always means all of them are stored together.
 * - The ledger's UNIQUE key gives one point per person per day; nothing here
 *   awards points. No route calls group-sharing code.
 * - The replay record keeps no reflection text: only a keyed fingerprint of
 *   the request, the outcome and the signed receipt. It is stored with the
 *   participant's account on this site, in the database, and pruned after
 *   an hour.
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_MOBILE_REPLAY_TTL  = HOUR_IN_SECONDS;
const JLIFE_MOBILE_REPLAY_KEEP = 50;
const JLIFE_MOBILE_REPLAY_META = 'jlife_mobile_replay'; // A per-site user option.

/**
 * The replay slot for a request ID: participant, campaign and day (the lock's scope).
 *
 * @param int    $cid        Campaign.
 * @param string $key        Day key.
 * @param string $request_id Client request ID.
 * @return string
 */
function jlife_mobile_replay_slot( $cid, $key, $request_id ) {
	return substr( jlife_auth_hash( 'replay|' . (int) $cid . '|' . $key . '|' . $request_id ), 0, 32 );
}

/**
 * Unexpired replay records for this participant on this site.
 *
 * @param int $user Participant.
 * @return array slot => { f, e, r }
 */
function jlife_mobile_replay_records( $user ) {
	$all = get_user_option( JLIFE_MOBILE_REPLAY_META, $user );
	$now = time();
	return array_filter(
		is_array( $all ) ? $all : array(),
		static function ( $r ) use ( $now ) {
			return is_array( $r ) && (int) ( $r['e'] ?? 0 ) > $now;
		}
	);
}

/**
 * The day view the participant API uses: private and read-only (no group content, no share release).
 *
 * @param int         $user Participant.
 * @param string|null $key  Day key, or null for today.
 * @return array
 */
function jlife_mobile_view( $user, $key = null ) {
	return jlife_challenges_day_view( $user, $key, array( 'group' => false ) );
}

/**
 * Why a requested day cannot be used, or null when it can.
 *
 * @param array  $view jlife_mobile_view() for the key.
 * @param string $key  Requested day key.
 * @return WP_Error|null
 */
function jlife_mobile_unavailable( $view, $key ) {
	if ( 'not_enrolled' === $view['state'] ) {
		return jlife_mobile_error( 'not_enrolled', __( 'Enroll on the website first.', 'jlife-mobile' ), 403 );
	}
	if ( 'active' === $view['state'] && ( $view['day_key'] ?? null ) === $key && ! empty( $view['reading']['day'] ) ) {
		return null;
	}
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

/**
 * Draft or submit.
 *
 * @param string $action draft|submit.
 * @param int    $user   Participant.
 * @param array  $data   JSON body { campaign_id, day_key, version, text, request_id? }.
 * @param bool   $today  The `today` route: the named day must be today.
 * @return array|WP_Error
 */
function jlife_mobile_write( $action, $user, $data, $today ) {
	// 1. Authorization.
	$pc = jlife_challenges_participant_campaign( $user );
	if ( ! $pc ) {
		return jlife_mobile_error( 'not_enrolled', __( 'Enroll on the website first.', 'jlife-mobile' ), 403 );
	}
	$cid = (int) $pc['campaign']['id'];
	if ( $cid < 1 || ! jlife_huddles_app_session_can( 'own_entry' ) || ! jlife_challenges_can_write_entry( $user, $cid ) ) {
		return jlife_mobile_error( 'jlife_denied', __( 'This reflection is not available.', 'jlife-mobile' ), 403 );
	}
	// 2. Input.
	$key = $data['day_key'] ?? null;
	if ( ! is_string( $key ) || ! preg_match( '/^d(?!000)[0-9]{3}$/D', $key ) ) {
		return jlife_mobile_error( 'invalid_day', __( 'Choose a valid reading day.', 'jlife-mobile' ), 400 );
	}
	if ( ( $data['campaign_id'] ?? null ) !== $cid ) {
		return jlife_mobile_error( 'day_changed', __( 'This day is not open for editing. Reload the reading you selected.', 'jlife-mobile' ), 409 );
	}
	if ( ! isset( $data['text'] ) || ! is_string( $data['text'] ) || mb_strlen( $data['text'] ) > JLIFE_CHALLENGES_BODY_MAX || ( 'submit' === $action && '' === trim( $data['text'] ) ) ) {
		return jlife_mobile_error( 'invalid_text', __( 'Enter a reflection within the allowed length.', 'jlife-mobile' ), 400 );
	}
	if ( ! isset( $data['version'] ) || ! is_string( $data['version'] ) ) {
		return jlife_mobile_error( 'invalid_version', __( 'Reload the reading before saving.', 'jlife-mobile' ), 400 );
	}
	$request_id = null;
	if ( isset( $data['request_id'] ) ) {
		if ( ! is_string( $data['request_id'] ) || ! preg_match( '/^[A-Za-z0-9-]{16,64}$/D', $data['request_id'] ) ) {
			return jlife_mobile_error( 'invalid_request_id', __( 'This request could not be read.', 'jlife-mobile' ), 400 );
		}
		$request_id = $data['request_id'];
	}
	$text        = $data['text'];
	$fingerprint = jlife_auth_hash( 'body|' . wp_json_encode( array( $action, $cid, $key, $data['version'], $text, $today ) ) );

	// 3. Under the day's lock.
	$out = jlife_challenges_with_entry_lock(
		$user,
		$cid,
		$key,
		static function () use ( $action, $user, $cid, $key, $text, $data, $request_id, $fingerprint, $today ) {
			if ( null !== $request_id ) {
				$seen = jlife_mobile_replay_records( $user )[ jlife_mobile_replay_slot( $cid, $key, $request_id ) ] ?? null;
				if ( is_array( $seen ) ) {
					if ( ! hash_equals( (string) $seen['f'], $fingerprint ) ) {
						return jlife_mobile_error( 'request_id_reused', __( 'This request was already used for different writing.', 'jlife-mobile' ), 409 );
					}
					return jlife_mobile_replayed( $user, $key, $seen['r'] );
				}
			}
			// The day rules, read now, inside the lock.
			$view = jlife_mobile_view( $user, $key );
			if ( ! empty( $view['closed'] ) ) {
				return jlife_mobile_error( 'jlife_campaign_closed', __( 'Submissions are closed for this Marathon.', 'jlife-mobile' ), 409 );
			}
			$unavailable = jlife_mobile_unavailable( $view, $key );
			if ( $unavailable ) {
				return $unavailable;
			}
			if ( (int) $view['campaign']['id'] !== $cid || ( $today && ( jlife_mobile_view( $user )['day_key'] ?? null ) !== $key ) ) {
				return jlife_mobile_error( 'day_changed', __( 'This day is not open for editing. Reload the reading you selected.', 'jlife-mobile' ), 409 );
			}
			if ( ! hash_equals( jlife_challenges_entry_version( $view['entry'] ), $data['version'] ) ) {
				$current = jlife_mobile_day( $user, $view );
				return is_wp_error( $current ) ? $current : new WP_Error(
					'entry_changed',
					__( 'This reflection was changed elsewhere. Reload before saving.', 'jlife-mobile' ),
					array(
						'status' => 409,
						'day'    => $current,
					)
				);
			}
			$saved = jlife_challenges_atomic(
				static function () use ( $action, $user, $cid, $key, $text, $request_id, $fingerprint ) {
					// Do not invoke group-sharing code. Website shares are explicit snapshots.
					$result = 'draft' === $action
						? jlife_challenges_save_draft( $user, $cid, $key, $text )
						: jlife_challenges_submit( $user, $cid, $key, $text );
					if ( is_wp_error( $result ) ) {
						return jlife_mobile_error( $result->get_error_code(), $result->get_error_message(), 'jlife_denied' === $result->get_error_code() ? 403 : 409 );
					}
					return jlife_mobile_confirm( $action, $user, $cid, $key, $text, $result, $request_id, $fingerprint );
				}
			);
			if ( is_wp_error( $saved ) ) {
				wp_cache_delete( $user, 'user_meta' ); // Undone in the database: drop any cached copy of the replay record.
			}
			return $saved;
		}
	);
	if ( is_wp_error( $out ) && 'jlife_entry_busy' === $out->get_error_code() ) {
		return jlife_mobile_error( 'busy', $out->get_error_message(), 409 );
	}
	return $out;
}

/**
 * A replayed outcome: the stored outcome and receipt, with the day as it is now.
 *
 * @param int    $user   Participant.
 * @param string $key    Day key.
 * @param array  $stored { passes, reasons, result?, receipt }.
 * @return array|WP_Error
 */
function jlife_mobile_replayed( $user, $key, $stored ) {
	$day = jlife_mobile_day( $user, jlife_mobile_view( $user, $key ) );
	if ( is_wp_error( $day ) ) {
		return $day;
	}
	return array_merge(
		array( 'day' => $day ),
		$stored,
		array( 'replayed' => true )
	);
}

/**
 * Inside the write's transaction: read everything back, check it, build the
 * confirmed response and receipt, and store the replay record. Any mismatch
 * returns a WP_Error, which undoes the whole write.
 *
 * @param string      $action      draft|submit.
 * @param int         $user        Participant.
 * @param int         $cid         Campaign.
 * @param string      $key         Day key.
 * @param string      $text        Text sent.
 * @param mixed       $result      Save or submit result.
 * @param string|null $request_id  Client request ID.
 * @param string      $fingerprint Request body fingerprint.
 * @return array|WP_Error
 */
function jlife_mobile_confirm( $action, $user, $cid, $key, $text, $result, $request_id, $fingerprint ) {
	global $wpdb;
	$not_saved = jlife_mobile_error( 'not_saved', __( 'Your reflection was not saved. Please try again.', 'jlife-mobile' ), 503 );
	$entry     = jlife_challenges_find_entry( $user, $cid, $key );
	if ( ! is_array( $entry ) || jlife_challenges_clean_text( $text ) !== (string) $entry['body'] ) {
		return $not_saved;
	}
	if ( 'submit' === $action ) {
		if ( (int) $entry['revision'] !== (int) $result['revision'] || ( $result['passes'] && 'submitted' !== $entry['status'] ) ) {
			return $not_saved;
		}
		// The revision history row for this revision, with this text.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- custom table; name from $wpdb->prefix.
		$history = $wpdb->get_var( $wpdb->prepare( 'SELECT body FROM ' . jlife_challenges_table( 'soap_revisions' ) . ' WHERE entry_id = %d AND revision = %d ORDER BY id DESC LIMIT 1', (int) $entry['id'], (int) $entry['revision'] ) );
		if ( null === $history || (string) $history !== (string) $entry['body'] ) {
			return $not_saved;
		}
	}
	$day = jlife_mobile_day( $user, jlife_mobile_view( $user, $key ) );
	if ( is_wp_error( $day ) ) {
		return $day;
	}
	$stored = array(
		'passes'  => 'submit' === $action ? (bool) $result['passes'] : null,
		'reasons' => 'submit' === $action ? array_values( (array) $result['reasons'] ) : array(),
	);
	$first  = false;
	if ( 'submit' === $action ) {
		if ( $result['passes'] && ( ! in_array( $result['status'], array( 'earned', 'late_no_point', 'removed_by_review' ), true )
			|| $result['status'] !== $day['day_result']['status'] || (int) $result['points'] !== $day['day_result']['points'] ) ) {
			return $not_saved;
		}
		// The official scorer's outcome. first_submission distinguishes a new award from an edit.
		$first            = (bool) $result['first_submission'];
		$stored['result'] = array(
			'first_submission' => $first,
			'status'           => (string) $result['status'],
			'points'           => (int) $result['points'],
		);
	}
	$stored['receipt'] = jlife_mobile_build_receipt( $user, $action, $day, $entry, $first, $request_id );
	if ( null !== $request_id ) {
		$records = jlife_mobile_replay_records( $user );
		$records[ jlife_mobile_replay_slot( $cid, $key, $request_id ) ] = array(
			'f' => $fingerprint,
			'e' => time() + JLIFE_MOBILE_REPLAY_TTL,
			'r' => $stored, // No reflection text: the outcome and the signed receipt only.
		);
		uasort(
			$records,
			static function ( $a, $b ) {
				return (int) $b['e'] <=> (int) $a['e'];
			}
		);
		if ( false === update_user_option( $user, JLIFE_MOBILE_REPLAY_META, array_slice( $records, 0, JLIFE_MOBILE_REPLAY_KEEP, true ) ) ) {
			return $not_saved;
		}
	}
	return array_merge( array( 'day' => $day ), $stored, array( 'replayed' => false ) );
}
