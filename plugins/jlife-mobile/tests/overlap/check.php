<?php
/**
 * Local overlap evidence (P1A): read what is stored, from a fresh database
 * connection (not the request's), as JSON. Local development sites only.
 *
 * Usage:
 *
 *   wp eval-file .../overlap/check.php <campaign_id> <user_id>[,<user_id>...]
 *   wp eval-file .../overlap/check.php cap <user_id> <live_rows>
 *
 * The second form sets up the replay-limit run: it deletes the participant's
 * replay rows and inserts <live_rows> synthetic live ones (no text), then
 * prints the count.
 *
 * @package jlife-mobile
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.SlowDBQuery -- reads and test rows on a local site.

if ( ! defined( 'WP_CLI' ) || 'local' !== wp_get_environment_type() ) {
	fwrite( STDERR, "Refused: local WP-CLI only.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit( 1 );
}

$jlife_db  = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$jlife_key = $GLOBALS['wpdb']->get_blog_prefix() . JLIFE_MOBILE_REPLAY_PREFIX;
$jlife_um  = $GLOBALS['wpdb']->usermeta;

if ( 'cap' === ( $args[0] ?? '' ) ) {
	$jlife_uid = (int) $args[1];
	$jlife_db->query( $jlife_db->prepare( "DELETE FROM {$jlife_um} WHERE user_id = %d AND meta_key LIKE %s", $jlife_uid, $jlife_db->esc_like( $jlife_key ) . '%' ) );
	$jlife_live = maybe_serialize(
		array(
			'f' => 'synthetic',
			'e' => time() + HOUR_IN_SECONDS,
			'r' => array(),
		)
	);
	for ( $jlife_i = 0; $jlife_i < (int) $args[2]; $jlife_i++ ) {
		$jlife_db->insert(
			$jlife_um,
			array(
				'user_id'    => $jlife_uid,
				'meta_key'   => $jlife_key . 'fill' . $jlife_i,
				'meta_value' => $jlife_live,
			)
		);
	}
	echo wp_json_encode( array( 'replay_rows' => (int) $jlife_db->get_var( $jlife_db->prepare( "SELECT COUNT(*) FROM {$jlife_um} WHERE user_id = %d AND meta_key LIKE %s", $jlife_uid, $jlife_db->esc_like( $jlife_key ) . '%' ) ) ) ) . "\n";
	return;
}

$jlife_cid = (int) $args[0];
$jlife_out = array( 'group_tables' => array() );
foreach ( array( 'group_shares', 'group_members', 'share_encouragements', 'share_replies', 'audit_log' ) as $jlife_t ) {
	$jlife_out['group_tables'][ $jlife_t ] = (int) $jlife_db->get_var( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( $jlife_t ) );
}
$jlife_out['users']                   = array();
foreach ( array_map( 'intval', explode( ',', (string) $args[1] ) ) as $jlife_uid ) {
	$jlife_rows = array();
	foreach ( (array) $jlife_db->get_results( $jlife_db->prepare( 'SELECT id, day_key, status, revision, body FROM ' . jlife_challenges_table( 'soap_entries' ) . ' WHERE user_id = %d AND campaign_id = %d ORDER BY day_key', $jlife_uid, $jlife_cid ), ARRAY_A ) as $jlife_e ) {
		$jlife_rows[ $jlife_e['day_key'] ] = array(
			'status'    => $jlife_e['status'],
			'revision'  => (int) $jlife_e['revision'],
			'marker'    => preg_match( '/\((web|native)[^)]*\)/', (string) $jlife_e['body'], $jlife_m ) ? $jlife_m[0] : '',
			'revisions' => (int) $jlife_db->get_var( $jlife_db->prepare( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'soap_revisions' ) . ' WHERE entry_id = %d', (int) $jlife_e['id'] ) ),
		);
	}
	$jlife_out['users'][ $jlife_uid ] = array(
		'entries'     => $jlife_rows,
		'ledger'      => (array) $jlife_db->get_results( $jlife_db->prepare( 'SELECT day_key, status, points FROM ' . jlife_challenges_table( 'score_ledger' ) . ' WHERE user_id = %d AND campaign_id = %d ORDER BY day_key', $jlife_uid, $jlife_cid ), ARRAY_A ),
		'replay_rows' => (int) $jlife_db->get_var( $jlife_db->prepare( "SELECT COUNT(*) FROM {$jlife_um} WHERE user_id = %d AND meta_key LIKE %s", $jlife_uid, $jlife_db->esc_like( $jlife_key ) . '%' ) ),
	);
}
echo wp_json_encode( $jlife_out ) . "\n";
