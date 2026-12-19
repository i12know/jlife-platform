<?php
/**
 * My Marathon history (contract 0.3-draft.1 §1, capability `history` v1).
 *
 * The signed-in participant's own grid for their current campaign, exactly as
 * the website's My Marathon page builds it (jlife_challenges_marathon_view):
 * the same cell states and the same read-ahead rule. Read-only. It carries no
 * reflection text, nothing about another participant and no group content.
 * Like 0.2's day view, the grid asks the read-ahead eligibility check (#209),
 * which looks at the caller's own group membership and their group's active
 * member count; only the resulting yes/no shows, as each cell's `ahead`, the
 * same answer 0.2's `day` route already gives.
 *
 * Off unless JLIFE_MOBILE_HISTORY_ENABLED is exactly true (see
 * jlife_mobile_capabilities()). The S5 gate must allow `own_history`.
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
	$grid = jlife_challenges_marathon_view( $user_id );
	if ( ! $grid ) {
		// The same answer the today and day routes give.
		return array( 'state' => 'not_enrolled' );
	}
	$campaign = $grid['campaign'];
	$today    = (int) $grid['today'];
	if ( $today > 0 ) {
		$state = 'active';
	} else {
		$state = jlife_challenges_local_date( $campaign, jlife_challenges_now() ) < $campaign['start_date'] ? 'before' : 'closed';
	}
	$cells = array();
	foreach ( $grid['cells'] as $cell ) {
		$cells[] = array(
			'index'   => (int) $cell['index'],
			'day_key' => (string) $cell['day_key'],
			'date'    => (string) $cell['date'],
			'state'   => (string) $cell['state'],
			'ahead'   => (bool) $cell['ahead'],
			'photo'   => (bool) $cell['photo'],
		);
	}
	return array(
		'campaign_id' => (int) $campaign['id'],
		'state'       => $state,
		'points'      => (int) $grid['points'],
		'day_count'   => (int) $grid['day_count'],
		'today'       => $today,
		'practice'    => jlife_challenges_is_pilot_campaign( $campaign ),
		'cells'       => $cells,
	);
}
