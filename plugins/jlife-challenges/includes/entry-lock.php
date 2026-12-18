<?php
/**
 * Concurrency for a participant's day entry (P1A, RPsportsApp#2 §3).
 *
 * - jlife_challenges_entry_version(): an opaque version of the saved writing
 *   (revision, status and text). Creating an empty row, attaching a photo or
 *   ticking a carried draft's boxes does not change it.
 * - jlife_challenges_with_entry_lock(): runs a check-then-write for one
 *   person's day under a database named lock, so a version check and the write
 *   it protects cannot interleave with another writer of the same day (the
 *   website form, the website autosave, or the participant API).
 *
 * A writer that holds an older version is refused and writes nothing: what is
 * saved wins (#436). Scoring is unchanged; the ledger's UNIQUE key still allows
 * one row per person per day.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_CHALLENGES_ENTRY_LOCK_WAIT = 5; // Seconds to wait for another save of the same day.

/**
 * Opaque version of an entry's saved writing.
 *
 * @param array|null $entry Entry row, or null when the day has none.
 * @return string 64 hex.
 */
function jlife_challenges_entry_version( $entry ) {
	$parts = array(
		(int) ( $entry['revision'] ?? 0 ),
		(string) ( $entry['status'] ?? 'draft' ),
		(string) ( $entry['body'] ?? '' ),
	);
	return hash_hmac( 'sha256', 'entry-version|' . wp_json_encode( $parts ), wp_salt( 'auth' ) );
}

/**
 * The named lock for one person's day on this site.
 *
 * @param int    $user_id     Author.
 * @param int    $campaign_id Campaign.
 * @param string $day_key     Day key.
 * @return string At most 64 characters.
 */
function jlife_challenges_entry_lock_name( $user_id, $campaign_id, $day_key ) {
	global $wpdb;
	return 'jlife_e_' . substr( hash( 'sha256', $wpdb->prefix . '|' . (int) $user_id . '|' . (int) $campaign_id . '|' . (string) $day_key ), 0, 40 );
}

/**
 * Run $write while holding the day's lock. The lock is always released.
 *
 * @param int      $user_id     Author.
 * @param int      $campaign_id Campaign.
 * @param string   $day_key     Day key.
 * @param callable $write       Does the check and the write; its return value is returned.
 * @return mixed|WP_Error WP_Error jlife_entry_busy when another save of this day did not finish in time.
 */
function jlife_challenges_with_entry_lock( $user_id, $campaign_id, $day_key, callable $write ) {
	global $wpdb;
	$name = jlife_challenges_entry_lock_name( $user_id, $campaign_id, $day_key );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a named lock has no WordPress API.
	$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, JLIFE_CHALLENGES_ENTRY_LOCK_WAIT ) );
	if ( '1' !== (string) $got ) {
		return new WP_Error( 'jlife_entry_busy', __( 'Another save of this reflection is still in progress. Please try again.', 'jlife-challenges' ) );
	}
	try {
		return $write();
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- releases the lock taken above.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}
}

/**
 * Is a version a client held still the saved one? Read inside the lock.
 *
 * @param int    $user_id     Author.
 * @param int    $campaign_id Campaign.
 * @param string $day_key     Day key.
 * @param string $base        The version the writer last saw.
 * @return bool
 */
function jlife_challenges_entry_version_is_current( $user_id, $campaign_id, $day_key, $base ) {
	return hash_equals( jlife_challenges_entry_version( jlife_challenges_find_entry( $user_id, $campaign_id, $day_key ) ), $base );
}
