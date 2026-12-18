<?php
/**
 * Signed write receipts.
 *
 * A receipt states what the server stored and scored, read back from the
 * database after the write: entry revision and version, the day's official
 * ledger status and points, the campaign total, whether this was the first
 * passing submission, and when it was issued. The signature is an HMAC with a
 * server-only key, so a receipt cannot be forged or edited on a device. The
 * client shows it; it never adds `points` to a local total. `receipt-verify`
 * lets the signed-in owner confirm a receipt is genuine and still current.
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_MOBILE_RECEIPT_VERSION = 1;
const JLIFE_MOBILE_RECEIPT_FIELDS  = array( 'v', 'site', 'subject', 'action', 'campaign_id', 'day_key', 'revision', 'version', 'entry_status', 'day_status', 'day_points', 'first_submission', 'campaign_points', 'issued_at', 'request_id' );

/**
 * A stable, non-reversible subject for the participant (never the user ID).
 *
 * @param int $user_id User.
 * @return string
 */
function jlife_mobile_receipt_subject( $user_id ) {
	return substr( jlife_auth_hash( 'receipt-subject|' . get_current_blog_id() . '|' . (int) $user_id ), 0, 24 );
}

/**
 * The signature over a receipt's fields, in their fixed order.
 *
 * @param array $fields Receipt fields (without signature).
 * @return string
 */
function jlife_mobile_receipt_signature( $fields ) {
	$ordered = array();
	foreach ( JLIFE_MOBILE_RECEIPT_FIELDS as $name ) {
		$ordered[ $name ] = $fields[ $name ] ?? null;
	}
	return jlife_auth_hash( 'receipt|' . wp_json_encode( $ordered ) );
}

/**
 * Build a signed receipt from a confirmed day payload.
 *
 * @param int         $user_id    Participant.
 * @param string      $action     draft|submit.
 * @param array       $day        jlife_mobile_day() payload, read back after the write.
 * @param array       $entry      The entry row read back after the write.
 * @param bool        $first      First passing submission (submit only).
 * @param string|null $request_id Client request ID, if one was sent.
 * @return array
 */
function jlife_mobile_build_receipt( $user_id, $action, $day, $entry, $first, $request_id ) {
	$fields              = array(
		'v'                => JLIFE_MOBILE_RECEIPT_VERSION,
		'site'             => get_current_blog_id(),
		'subject'          => jlife_mobile_receipt_subject( $user_id ),
		'action'           => $action,
		'campaign_id'      => (int) $day['campaign_id'],
		'day_key'          => (string) $day['day_key'],
		'revision'         => (int) ( $entry['revision'] ?? 0 ),
		'version'          => (string) $day['version'],
		'entry_status'     => (string) ( $entry['status'] ?? 'draft' ),
		'day_status'       => (string) $day['day_result']['status'],
		'day_points'       => (int) $day['day_result']['points'],
		'first_submission' => (bool) $first,
		'campaign_points'  => (int) $day['campaign_total']['points'],
		'issued_at'        => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'request_id'       => $request_id,
	);
	$fields['signature'] = jlife_mobile_receipt_signature( $fields );
	return $fields;
}

/**
 * `receipt-verify`: is this receipt genuine, the caller's own, and still the saved version?
 *
 * @param int   $user_id Participant.
 * @param array $data    { receipt }.
 * @return array|WP_Error { valid, current }
 */
function jlife_mobile_verify_receipt( $user_id, $data ) {
	$receipt = isset( $data['receipt'] ) && is_array( $data['receipt'] ) ? $data['receipt'] : null;
	if ( ! $receipt || ! isset( $receipt['signature'] ) || ! is_string( $receipt['signature'] ) ) {
		return jlife_mobile_error( 'invalid_receipt', __( 'That receipt could not be read.', 'jlife-mobile' ), 400 );
	}
	$valid   = hash_equals( jlife_mobile_receipt_signature( $receipt ), $receipt['signature'] )
		&& (int) ( $receipt['site'] ?? 0 ) === get_current_blog_id()
		&& hash_equals( jlife_mobile_receipt_subject( $user_id ), (string) ( $receipt['subject'] ?? '' ) );
	$current = false;
	if ( $valid ) {
		$entry   = jlife_challenges_find_entry( $user_id, (int) $receipt['campaign_id'], (string) $receipt['day_key'] );
		$current = jlife_challenges_entry_version( $entry ) === (string) $receipt['version'];
	}
	return array(
		'valid'   => $valid,
		'current' => $current,
	);
}
