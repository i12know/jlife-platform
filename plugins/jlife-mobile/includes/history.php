<?php
/**
 * My Marathon history (contract 0.3-draft.1 §1, capability `history` v1).
 *
 * The signed-in participant's own grid for their current campaign, with the
 * website's My Marathon cell states and rules (jlife_challenges_marathon_view),
 * built from the participant's own enrollment, ledger rows and entries only.
 * Read-only. No reflection text, nothing about another participant, and no
 * group read of any kind: unlike the website grid, it does not ask the
 * read-ahead eligibility check (which looks at group membership), so `ahead`
 * is always false here. A client learns read-ahead per day from 0.2's `day`
 * route. A day that has not opened shows `draft` when the participant has an
 * entry for it (written under read-ahead), otherwise `future`.
 *
 * Off unless JLIFE_MOBILE_HISTORY_ENABLED is exactly true. The S5 gate must
 * allow `own_history`.
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

/**
 * Is the history capability switched on for this site?
 *
 * @return bool
 */
function jlife_mobile_history_enabled() {
	return jlife_mobile_flag_on( defined( 'JLIFE_MOBILE_HISTORY_ENABLED' ) ? JLIFE_MOBILE_HISTORY_ENABLED : null );
}

/**
 * The pure switch decision for an optional capability: on only for exactly true.
 *
 * @param mixed $value The constant's value (null when undefined).
 * @return bool
 */
function jlife_mobile_flag_on( $value ) {
	return true === $value;
}

/**
 * The participant's own history payload.
 *
 * @param int $user_id Participant (from the session; never from the request).
 * @return array|WP_Error
 */
function jlife_mobile_history( $user_id ) {
	if ( ! jlife_huddles_app_session_can( 'own_history' ) ) {
		return jlife_mobile_error( 'entry_denied', __( 'This reflection is not available.', 'jlife-mobile' ), 403 );
	}
	$pc = jlife_challenges_participant_campaign( $user_id );
	if ( ! $pc ) {
		// The same answer the today and day routes give.
		return array( 'state' => 'not_enrolled' );
	}
	$campaign = $pc['campaign'];
	$progress = jlife_challenges_progress( $user_id, $user_id, (int) $campaign['id'] );
	if ( is_wp_error( $progress ) ) {
		return jlife_mobile_error( 'entry_denied', __( 'This reflection is not available.', 'jlife-mobile' ), 403 );
	}
	$today   = (int) jlife_challenges_current_day( $campaign );
	$started = jlife_challenges_local_date( $campaign, jlife_challenges_now() ) >= $campaign['start_date'];
	$count   = (int) jlife_challenges_day_count( $campaign );
	$last    = $today ? $today : ( $started ? $count : 0 );
	$state   = $today > 0 ? 'active' : ( $started ? 'closed' : 'before' );
	$cells   = array();
	for ( $i = 1; $i <= $count; $i++ ) {
		$key    = jlife_challenges_day_key( $i );
		$ledger = $progress['days'][ $key ] ?? '';
		if ( 'earned' === $ledger ) {
			$cell = 'earned';
		} elseif ( $ledger ) {
			$cell = 'late';
		} elseif ( $i > $last ) {
			// A day that has not opened is always `future`, even with a read-ahead draft: telling the two
			// apart needs the read-ahead eligibility check, which reads group data. The `day` route shows the draft.
			$cell = 'future';
		} elseif ( $i === $today ) {
			$cell = 'today';
		} elseif ( jlife_challenges_find_entry( $user_id, (int) $campaign['id'], $key ) ) {
			$cell = 'draft';
		} else {
			$cell = jlife_challenges_is_on_time( $campaign, $i ) ? 'open' : 'not_done';
		}
		$cells[] = array(
			'index'   => $i,
			'day_key' => $key,
			'date'    => jlife_challenges_day_date( $campaign, $i ),
			'state'   => $cell,
			'ahead'   => false,
			'photo'   => 'earned' === $cell && 'photo' === ( $progress['types'][ $key ] ?? '' ),
		);
	}
	return array(
		'campaign_id' => (int) $campaign['id'],
		'state'       => $state,
		'points'      => (int) $progress['points'],
		'day_count'   => $count,
		'today'       => $today,
		'practice'    => jlife_challenges_is_pilot_campaign( $campaign ),
		'cells'       => $cells,
	);
}
