<?php
/**
 * Local evidence (P1A): a native submit through the real REST route, with a
 * failure injected partway through its transaction, then what is stored, read
 * from a fresh database connection. Local development sites only.
 *
 * Usage:
 *
 *   wp eval-file .../overlap/abort.php <fixture.json> <participant> abort|readback
 *
 * abort:    when the write reaches its soap_revisions insert, the server's
 *           transaction is rolled back (as InnoDB does on a deadlock) and the
 *           statement reports an error. Everything after it must be stopped.
 * readback: the replay record's read-back SELECT fails; the write must roll
 *           back and say not_saved.
 *
 * @package jlife-mobile
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.SlowDBQuery,WordPress.WP.AlternativeFunctions -- a local evidence script.

if ( ! defined( 'WP_CLI' ) || 'local' !== wp_get_environment_type() || ! jlife_mobile_enabled() ) {
	fwrite( STDERR, "Refused: local WP-CLI with the API gate open only.\n" );
	exit( 1 );
}

global $wpdb;
$jlife_fx   = json_decode( (string) file_get_contents( $args[0] ), true );
$jlife_p    = $jlife_fx['participants'][ (int) $args[1] - 1 ];
$jlife_mode = (string) $args[2];
$jlife_uid  = (int) $jlife_p['user_id'];
$jlife_cid  = (int) $jlife_fx['campaign_id'];

$jlife_call = static function ( $method, $route, $body = null ) use ( $jlife_p ) {
	$req = new WP_REST_Request( $method, '/jlife-mobile/v1/' . $route );
	$req->set_header( 'authorization', 'Bearer ' . $jlife_p['bearer'] );
	if ( null !== $body ) {
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
	}
	$res = rest_do_request( $req );
	return array( $res->get_status(), $res->get_data() );
};

list( , $jlife_day ) = $jlife_call( 'GET', 'today' );

$jlife_fired  = array();
$jlife_inject = static function ( $query ) use ( $wpdb, $jlife_mode, &$jlife_fired ) {
	static $busy = false;
	if ( $busy ) {
		return $query;
	}
	$jlife_fired[] = substr( preg_replace( '/\s+/', ' ', $query ), 0, 60 );
	if ( 'abort' === $jlife_mode && 0 === stripos( ltrim( $query ), 'INSERT INTO `' . jlife_challenges_table( 'soap_revisions' ) ) ) {
		$busy = true;
		$wpdb->query( 'ROLLBACK' ); // The server's rollback ...
		$busy = false;
		return 'SELECT * FROM jlife_injected_abort'; // ... and the error it reports for the statement.
	}
	if ( 'readback' === $jlife_mode && false !== strpos( $query, "SELECT meta_value FROM {$wpdb->usermeta}" ) && false === strpos( $query, 'ORDER BY' ) ) {
		return 'SELECT meta_value FROM jlife_injected_readback';
	}
	return $query;
};
$wpdb->suppress_errors( true );
add_filter( 'query', $jlife_inject, 1 );
list( $jlife_status, $jlife_body ) = $jlife_call(
	'POST',
	'submit',
	array(
		'campaign_id' => $jlife_cid,
		'day_key'     => $jlife_day['day_key'],
		'version'     => $jlife_day['version'],
		'text'        => "S — Scripture\nJohn 1:14 (native {$jlife_mode})\n\nO — Observation\nx\n\nA — Application\nx\n\nP — Prayer\nx",
		'request_id'  => 'abort-' . $jlife_fx['run'] . '-' . $jlife_mode,
	)
);
remove_filter( 'query', $jlife_inject, 1 );

$jlife_db = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$jlife_e  = $jlife_db->get_row( $jlife_db->prepare( 'SELECT id, status FROM ' . jlife_challenges_table( 'soap_entries' ) . ' WHERE user_id = %d AND campaign_id = %d AND day_key = %s', $jlife_uid, $jlife_cid, $jlife_day['day_key'] ), ARRAY_A );
echo wp_json_encode(
	array(
		'mode'              => $jlife_mode,
		'http_status'       => $jlife_status,
		'code'              => $jlife_body['code'] ?? 'ok',
		'statements_issued' => count( $jlife_fired ),
		'after_fresh_conn'  => array(
			'entry'       => $jlife_e ? $jlife_e['status'] : null,
			'revisions'   => $jlife_e ? (int) $jlife_db->get_var( $jlife_db->prepare( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'soap_revisions' ) . ' WHERE entry_id = %d', (int) $jlife_e['id'] ) ) : 0,
			'ledger'      => (int) $jlife_db->get_var( $jlife_db->prepare( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'score_ledger' ) . ' WHERE user_id = %d AND campaign_id = %d', $jlife_uid, $jlife_cid ) ),
			'replay_rows' => (int) $jlife_db->get_var( $jlife_db->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s", $jlife_uid, $jlife_db->esc_like( $wpdb->get_blog_prefix() . JLIFE_MOBILE_REPLAY_PREFIX ) . '%' ) ),
		),
	)
) . "\n";
