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
 * The guard is OFF unless something turns on `jlife_challenges_entry_guard`
 * (the participant API does, only on a site where it is open). Off, the
 * website's form and autosave behave exactly as before: no lock, no version
 * check, and the #436 device-copy rule as it was. On, every web draft and
 * submit takes the lock, the #436 rule is decided inside it, and a page that
 * sends no version (markup or script from before this change) is treated as
 * having seen no saved writing: once the day has an entry it writes nothing
 * and the page is refreshed, so an old page can never replace newer text.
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

/**
 * Is the entry guard on for this site? Off by default.
 *
 * @return bool
 */
function jlife_challenges_entry_guard_on() {
	return true === apply_filters( 'jlife_challenges_entry_guard', false );
}

/**
 * Run a web draft or submit: under the day's lock when the guard is on,
 * directly (as before) when it is off.
 *
 * @param int      $user_id     Author.
 * @param int      $campaign_id Campaign.
 * @param string   $day_key     Day key.
 * @param callable $write       Does the checks and the write.
 * @return mixed|WP_Error
 */
function jlife_challenges_with_entry_guard( $user_id, $campaign_id, $day_key, callable $write ) {
	return jlife_challenges_entry_guard_on() ? jlife_challenges_with_entry_lock( $user_id, $campaign_id, $day_key, $write ) : $write();
}

/**
 * May a web page write this day now? Called inside jlife_challenges_with_entry_guard().
 *
 * @param int         $user_id     Author.
 * @param int         $campaign_id Campaign.
 * @param string      $day_key     Day key.
 * @param string|null $base        The version the page sent, or null when it sent none.
 * @param bool        $fresh       The page put device writing in the box without sight of the saved record (#436).
 * @return true|WP_Error jlife_device_copy_stale or jlife_entry_changed: write nothing and show what is saved.
 */
function jlife_challenges_web_write_allowed( $user_id, $campaign_id, $day_key, $base, $fresh ) {
	$entry = jlife_challenges_find_entry( $user_id, $campaign_id, $day_key );
	if ( $fresh && $entry ) {
		return new WP_Error( 'jlife_device_copy_stale', __( 'This reflection was not saved', 'jlife-challenges' ), array( 'status' => 409 ) );
	}
	if ( ! jlife_challenges_entry_guard_on() ) {
		return true; // As before this change.
	}
	if ( null === $base || '' === $base ) {
		$base = jlife_challenges_entry_version( null ); // An unversioned page has seen no saved writing.
	}
	return hash_equals( jlife_challenges_entry_version( $entry ), $base )
		? true
		: new WP_Error( 'jlife_entry_changed', __( 'This reflection was not saved', 'jlife-challenges' ), array( 'status' => 409 ) );
}

/**
 * Run $write so that its database changes are kept together or not at all.
 * $write returns a WP_Error (or throws) to undo everything it wrote.
 *
 * Opens a transaction, or, when one is already open (autocommit off), a
 * savepoint inside it. Needs transactional tables (InnoDB).
 *
 * @param callable $write Does the writes and checks them.
 * @return mixed|WP_Error
 * @throws Throwable Whatever $write throws, after undoing its writes.
 */
function jlife_challenges_atomic( callable $write ) {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- transaction control has no WordPress API; fixed statements only.
	$nested = '0' === (string) $wpdb->get_var( 'SELECT @@autocommit' );
	$sql    = $nested
		? array(
			'begin'  => 'SAVEPOINT jlife_atomic',
			'undo'   => 'ROLLBACK TO SAVEPOINT jlife_atomic',
			'commit' => 'RELEASE SAVEPOINT jlife_atomic',
		)
		: array(
			'begin'  => 'START TRANSACTION',
			'undo'   => 'ROLLBACK',
			'commit' => 'COMMIT',
		);
	$wpdb->query( $sql['begin'] );
	$undo = static function () use ( $wpdb, $sql ) {
		$wpdb->query( $sql['undo'] );
	};
	try {
		$out = $write();
	} catch ( Throwable $e ) {
		$undo();
		throw $e;
	}
	if ( is_wp_error( $out ) ) {
		$undo();
		return $out;
	}
	if ( false === $wpdb->query( $sql['commit'] ) ) {
		$undo();
		return new WP_Error( 'jlife_db', __( 'This reflection was not saved', 'jlife-challenges' ) );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
	return $out;
}
