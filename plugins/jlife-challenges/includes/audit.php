<?php
/**
 * Audit log. Records who did what to which object. Never stores SOAP text.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * Write an audit entry.
 *
 * @param int    $actor_user_id Acting user (0 = system).
 * @param string $action        e.g. 'member_moved'.
 * @param string $object_type   e.g. 'enrollment'.
 * @param int    $object_id     Object ID.
 * @param int    $campaign_id   Campaign ID (0 if none).
 * @param array  $detail        Small, non-sensitive details (IDs, statuses). Never SOAP text.
 * @return bool Whether the audit row was inserted.
 */
function jlife_challenges_audit( $actor_user_id, $action, $object_type, $object_id, $campaign_id = 0, $detail = array() ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; no WP API exists.
	return 1 === $wpdb->insert(
		jlife_challenges_table( 'audit_log' ),
		array(
			'actor_user_id' => (int) $actor_user_id,
			'action'        => (string) $action,
			'object_type'   => (string) $object_type,
			'object_id'     => (int) $object_id,
			'campaign_id'   => (int) $campaign_id,
			'detail'        => (string) wp_json_encode( $detail ),
			'created'       => current_time( 'mysql', true ),
		),
		array( '%d', '%s', '%s', '%d', '%d', '%s', '%s' )
	);
}

/**
 * Check for previously recorded provenance when resuming a pending rollover join.
 *
 * @param int $enrollment_id Destination enrollment.
 * @param int $campaign_id   Destination campaign.
 * @param int $group_id      Destination group.
 * @return bool|null True if recorded, false if absent, null if the read failed.
 */
function jlife_challenges_rollover_join_recorded( $enrollment_id, $campaign_id, $group_id ) {
	global $wpdb;
	$audit = jlife_challenges_table( 'audit_log' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- site-local table with prepared enrollment and campaign IDs.
	$events = $wpdb->get_col( $wpdb->prepare( "SELECT detail FROM {$audit} WHERE action = 'group_joined' AND object_type = 'enrollment' AND object_id = %d AND campaign_id = %d", $enrollment_id, $campaign_id ) );
	if ( '' !== $wpdb->last_error ) {
		return null;
	}
	foreach ( $events as $event ) {
		$detail = json_decode( (string) $event, true );
		if ( 'rollover' === ( $detail['source'] ?? '' ) && (int) ( $detail['group_id'] ?? 0 ) === $group_id ) {
			return true;
		}
	}
	return false;
}
