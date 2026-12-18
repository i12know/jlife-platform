<?php
/**
 * Writes: private draft and explicit submit, for today or a selected opened day.
 *
 * - The version check, the write and the read-back happen under the day's
 *   entry lock (jlife_challenges_with_entry_lock), shared with the website's
 *   form and autosave. A stale version is refused with 409 entry_changed and
 *   the current saved day; nothing is written.
 * - Draft and submit call JLife's own save and scorer. The ledger's UNIQUE key
 *   gives one point per person per day; nothing here awards points.
 * - No route calls group-sharing code. A submit never creates a group post.
 * - An optional `request_id` makes a retry safe: the same request ID with the
 *   same body replays the first confirmed response (marked `replayed`); with a
 *   different body it is refused. Stored per participant for one hour.
 * - Success is returned only after the write is read back and matches; the
 *   response carries a signed receipt of what was stored and scored.
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_MOBILE_REPLAY_TTL = HOUR_IN_SECONDS;

/**
 * Transient key for a participant's request ID.
 *
 * @param int    $user_id    Participant.
 * @param string $request_id Client request ID.
 * @return string
 */
function jlife_mobile_replay_key( $user_id, $request_id ) {
	return 'jl_mobile_rq_' . substr( jlife_auth_hash( 'replay|' . get_current_blog_id() . '|' . (int) $user_id . '|' . $request_id ), 0, 40 );
}

/**
 * Draft or submit.
 *
 * @param string $action draft|submit.
 * @param int    $user   Participant.
 * @param array  $view   Day view resolved for the request (today or the selected day).
 * @param array  $data   JSON body { campaign_id, day_key, version, text, request_id? }.
 * @return array|WP_Error
 */
function jlife_mobile_write( $action, $user, $view, $data ) {
	if ( 'not_enrolled' === $view['state'] ) {
		return jlife_mobile_error( 'not_enrolled', __( 'Enroll on the website first.', 'jlife-mobile' ), 403 );
	}
	if ( ! empty( $view['closed'] ) ) {
		return jlife_mobile_error( 'jlife_campaign_closed', __( 'Submissions are closed for this Marathon.', 'jlife-mobile' ), 409 );
	}
	$cid = (int) ( $view['campaign']['id'] ?? 0 );
	if ( 'active' !== $view['state'] || empty( $view['reading']['day'] ) || ( $data['campaign_id'] ?? null ) !== $cid || ( $data['day_key'] ?? null ) !== $view['day_key'] ) {
		return jlife_mobile_error( 'day_changed', __( 'This day is not open for editing. Reload the reading you selected.', 'jlife-mobile' ), 409 );
	}
	// S5 gate (app-session actor) and the challenges author/enrollment gate.
	if ( ! jlife_huddles_app_session_can( 'own_entry' ) || ! jlife_challenges_can_write_entry( $user, $cid ) ) {
		return jlife_mobile_error( 'jlife_denied', __( 'This reflection is not available.', 'jlife-mobile' ), 403 );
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
	$key         = $view['day_key'];
	$text        = $data['text'];
	$fingerprint = jlife_auth_hash( 'body|' . wp_json_encode( array( $action, $cid, $key, $data['version'], $text ) ) );

	$out = jlife_challenges_with_entry_lock(
		$user,
		$cid,
		$key,
		static function () use ( $action, $user, $cid, $key, $text, $data, $request_id, $fingerprint ) {
			if ( null !== $request_id ) {
				$seen = get_transient( jlife_mobile_replay_key( $user, $request_id ) );
				if ( is_array( $seen ) ) {
					if ( ! hash_equals( (string) $seen['fingerprint'], $fingerprint ) ) {
						return jlife_mobile_error( 'request_id_reused', __( 'This request was already used for different writing.', 'jlife-mobile' ), 409 );
					}
					return array_merge( $seen['response'], array( 'replayed' => true ) );
				}
			}
			// Re-read inside the lock: the decision uses what is saved now, not what was read before waiting.
			$view = jlife_challenges_day_view( $user, $key );
			if ( ! empty( $view['closed'] ) ) {
				return jlife_mobile_error( 'jlife_campaign_closed', __( 'Submissions are closed for this Marathon.', 'jlife-mobile' ), 409 );
			}
			if ( 'active' !== $view['state'] || ( $view['day_key'] ?? null ) !== $key || (int) ( $view['campaign']['id'] ?? 0 ) !== $cid ) {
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
	if ( is_wp_error( $out ) && 'jlife_entry_busy' === $out->get_error_code() ) {
		return jlife_mobile_error( 'busy', $out->get_error_message(), 409 );
	}
	return $out;
}

/**
 * Read the write back, check it, and build the confirmed response and receipt.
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
	$unconfirmed = jlife_mobile_error( 'save_unconfirmed', __( 'Your save could not be confirmed. Reload to check your reflection.', 'jlife-mobile' ), 409 );
	$updated     = jlife_challenges_day_view( $user, $key );
	$entry       = $updated['entry'] ?? null;
	if ( 'active' !== $updated['state'] || ( $updated['day_key'] ?? null ) !== $key || (int) ( $updated['campaign']['id'] ?? 0 ) !== $cid
		|| ! is_array( $entry ) || jlife_challenges_clean_text( $text ) !== (string) $entry['body'] ) {
		return $unconfirmed;
	}
	if ( 'submit' === $action && ( (int) $entry['revision'] !== (int) $result['revision'] || ( $result['passes'] && 'submitted' !== $entry['status'] ) ) ) {
		return $unconfirmed;
	}
	$day = jlife_mobile_day( $user, $updated );
	if ( is_wp_error( $day ) ) {
		return $day;
	}
	$response = array(
		'day'     => $day,
		'passes'  => 'submit' === $action ? (bool) $result['passes'] : null,
		'reasons' => 'submit' === $action ? array_values( (array) $result['reasons'] ) : array(),
	);
	$first    = false;
	if ( 'submit' === $action ) {
		if ( $result['passes'] && ( ! in_array( $result['status'], array( 'earned', 'late_no_point', 'removed_by_review' ), true )
			|| $result['status'] !== $day['day_result']['status'] || (int) $result['points'] !== $day['day_result']['points'] ) ) {
			return $unconfirmed;
		}
		// The official scorer's outcome. first_submission distinguishes a new award from an edit.
		$first              = (bool) $result['first_submission'];
		$response['result'] = array(
			'first_submission' => $first,
			'status'           => (string) $result['status'],
			'points'           => (int) $result['points'],
		);
	}
	$response['receipt']  = jlife_mobile_build_receipt( $user, $action, $day, $entry, $first, $request_id );
	$response['replayed'] = false;
	if ( null !== $request_id ) {
		set_transient(
			jlife_mobile_replay_key( $user, $request_id ),
			array(
				'fingerprint' => $fingerprint,
				'response'    => $response,
			),
			JLIFE_MOBILE_REPLAY_TTL
		);
	}
	return $response;
}
