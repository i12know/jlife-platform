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
 * for a campaign (the participant API does, only on a site where it is open,
 * and never for the personal campaign 0, which it cannot write). The caller
 * decides once per request and passes that decision on. Off, the website's
 * form and autosave behave exactly as before: no lock, no version field, no
 * version in the autosave response, and the #436 device-copy rule as it was.
 * On, every web draft and submit takes the lock, the #436 rule is decided
 * inside it, and a page that sends no version (markup or script from before
 * the guard was on) may write only while the day has no record at all. Once
 * any record exists, even a blank or photo-only draft, it writes nothing, and
 * the form shows the refused text back so it can be copied.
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
 * Is the entry guard on for this campaign on this site? Off by default, and
 * always off for the personal campaign (0). Evaluate it once per request and
 * pass the answer on, so the lock and the checks agree.
 *
 * @param int $campaign_id Campaign.
 * @return bool
 */
function jlife_challenges_entry_guard_on( $campaign_id ) {
	return (int) $campaign_id > 0 && true === apply_filters( 'jlife_challenges_entry_guard', false, (int) $campaign_id );
}

/**
 * Run a web draft or submit: under the day's lock when the guard is on,
 * directly (as before) when it is off.
 *
 * @param bool     $guard       jlife_challenges_entry_guard_on() for this request.
 * @param int      $user_id     Author.
 * @param int      $campaign_id Campaign.
 * @param string   $day_key     Day key.
 * @param callable $write       Does the checks and the write.
 * @return mixed|WP_Error
 */
function jlife_challenges_with_entry_guard( $guard, $user_id, $campaign_id, $day_key, callable $write ) {
	return $guard ? jlife_challenges_with_entry_lock( $user_id, $campaign_id, $day_key, $write ) : $write();
}

/**
 * May a web page write this day now? Called inside jlife_challenges_with_entry_guard().
 *
 * @param bool        $guard       The same decision the caller locked with.
 * @param int         $user_id     Author.
 * @param int         $campaign_id Campaign.
 * @param string      $day_key     Day key.
 * @param string|null $base        The version the page sent, or null when it sent none.
 * @param bool        $fresh       The page put device writing in the box without sight of the saved record (#436).
 * @return true|WP_Error jlife_device_copy_stale or jlife_entry_changed: write nothing and show what is saved.
 */
function jlife_challenges_web_write_allowed( $guard, $user_id, $campaign_id, $day_key, $base, $fresh ) {
	if ( ! $guard ) {
		// Exactly as before this change: only the #436 rule, with the same single read.
		return $fresh && jlife_challenges_find_entry( $user_id, $campaign_id, $day_key )
			? new WP_Error( 'jlife_device_copy_stale', __( 'This reflection was not saved', 'jlife-challenges' ), array( 'status' => 409 ) )
			: true;
	}
	$entry = jlife_challenges_find_entry( $user_id, $campaign_id, $day_key );
	if ( $fresh && $entry ) {
		return new WP_Error( 'jlife_device_copy_stale', __( 'This reflection was not saved', 'jlife-challenges' ), array( 'status' => 409 ) );
	}
	if ( null === $base || '' === $base ) {
		// A page with no version has seen no record: it may only start the day. Any record, even a blank
		// revision-0 or photo-only draft (whose version equals "no entry"), is never replaced by it.
		return $entry
			? new WP_Error( 'jlife_entry_changed', __( 'This reflection was not saved', 'jlife-challenges' ), array( 'status' => 409 ) )
			: true;
	}
	return hash_equals( jlife_challenges_entry_version( $entry ), $base )
		? true
		: new WP_Error( 'jlife_entry_changed', __( 'This reflection was not saved', 'jlife-challenges' ), array( 'status' => 409 ) );
}

/**
 * Are these tables transactional (InnoDB)? Read from each table's definition,
 * which also works for temporary tables.
 *
 * @param string[] $tables Full table names.
 * @return bool
 */
function jlife_challenges_tables_transactional( array $tables ) {
	global $wpdb;
	foreach ( $tables as $table ) {
		if ( ! preg_match( '/\A[A-Za-z0-9_]+\z/', (string) $table ) ) {
			return false;
		}
		$errors = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a checked identifier; SHOW takes no placeholders.
		$row = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N );
		$wpdb->suppress_errors( $errors );
		if ( ! is_array( $row ) || ! preg_match( '/\bENGINE=InnoDB\b/i', (string) ( $row[1] ?? '' ) ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Is a transaction open on this connection now?
 *
 * Asked without a failing statement when none is open, so a normal write
 * logs no database error on MariaDB or MySQL.
 *
 * @return bool|null Null when it cannot be told.
 */
function jlife_challenges_in_transaction() {
	global $wpdb;
	$errors = $wpdb->suppress_errors( true );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- transaction state has no WordPress API.
	$row  = $wpdb->get_row( "SHOW SESSION VARIABLES LIKE 'in_transaction'", ARRAY_N ); // MariaDB has it; MySQL gives no row.
	$flag = null;
	if ( is_array( $row ) ) {
		$flag = (string) ( $row[1] ?? '' );
	} elseif ( '' === (string) $wpdb->last_error ) {
		// MySQL (verified on 5.7.44). SET TRANSACTION, for the next transaction only, is refused while one is open
		// (error 1568); otherwise it sets the default READ WRITE and changes nothing else. Any other failure tells
		// nothing.
		if ( false !== $wpdb->query( 'SET TRANSACTION READ WRITE' ) ) {
			$flag = '0';
		} elseif ( $wpdb->dbh instanceof mysqli && 1568 === mysqli_errno( $wpdb->dbh ) ) { // phpcs:ignore WordPress.DB.RestrictedFunctions -- wpdb keeps no error number.
			$flag = '1';
		}
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery
	$wpdb->suppress_errors( $errors );
	return '1' === $flag ? true : ( '0' === $flag ? false : null );
}

/**
 * Run $write so that its database changes are kept together or not at all.
 * $write returns a WP_Error (or throws) to undo everything it wrote.
 *
 * It fails closed. Before $write runs, the connection must have no open
 * transaction, every table in $tables must be InnoDB, and START TRANSACTION
 * must succeed; otherwise $write never runs. Success is returned only after
 * COMMIT succeeds.
 *
 * While $write runs, the first database statement that fails stops it: every
 * later statement on this connection is replaced by one that changes nothing
 * (code that ignores a failed result can no longer write, so nothing can be
 * stored on its own after the server ended the transaction). The write then
 * counts as failed whatever $write returns.
 *
 * On any failure the transaction must still be open before it is rolled back.
 * "Still open" is a savepoint made right after START TRANSACTION: it exists
 * only while that same transaction does (a server rollback, an implicit
 * commit or a lost connection removes it).
 * Every failure is a WP_Error `jlife_db` whose `data.outcome` says what is
 * known:
 * - `not_started`: nothing was written;
 * - `rolled_back`: the transaction was still open and ROLLBACK succeeded;
 * - `unknown`: the transaction had already ended, or ROLLBACK or COMMIT
 *   failed, so changes may or may not be stored. Read the data again before
 *   anything else.
 * A WP_Error from $write is returned as it is when the rollback is known to
 * have happened.
 *
 * Tests run inside a transaction the test framework opens (autocommit off).
 * Only where the `jlife_challenges_atomic_nested` filter allows it does this
 * use a savepoint inside that transaction instead, which is not durable until
 * the outer transaction commits. Otherwise an autocommit-off connection is
 * refused like an open transaction.
 *
 * @param callable $write  Does the writes and checks them.
 * @param string[] $tables Every table $write may change.
 * @return mixed|WP_Error
 * @throws Throwable Whatever $write throws, after undoing its writes.
 */
function jlife_challenges_atomic( callable $write, array $tables ) {
	global $wpdb;
	$fail = static function ( $outcome ) {
		return new WP_Error( 'jlife_db', __( 'This reflection was not saved', 'jlife-challenges' ), array( 'outcome' => $outcome ) );
	};
	// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- transaction control has no WordPress API; fixed statements only.
	$autocommit = $wpdb->get_var( 'SELECT @@autocommit' );
	$nested     = '0' === (string) $autocommit;
	if ( null === $autocommit || ( $nested && true !== apply_filters( 'jlife_challenges_atomic_nested', false ) ) || ( ! $nested && false !== jlife_challenges_in_transaction() ) ) {
		return $fail( 'not_started' );
	}
	if ( ! $tables || ! jlife_challenges_tables_transactional( $tables ) ) {
		return $fail( 'not_started' );
	}
	$sql = $nested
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
	// The connection that holds the transaction and the caller's named locks. If it is lost ("server has gone
	// away"), wpdb reconnects and re-runs the statement on a new connection with no transaction and no locks, where
	// it would be stored on its own. From before START to after COMMIT, a reconnect makes the new session read-only,
	// so that re-run fails, and the outcome is unknown. wpdb runs that hook only when the session has an sql_mode,
	// so without one, or without a connection ID, nothing is written.
	$thread      = (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
	$modes       = (string) $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
	$reconnected = false;
	$fence       = static function ( $modes ) use ( $wpdb, &$reconnected ) {
		$reconnected = true;
		if ( $wpdb->dbh instanceof mysqli ) {
			mysqli_query( $wpdb->dbh, 'SET SESSION TRANSACTION READ ONLY' ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- runs inside wpdb's own reconnect, before its retry.
		}
		return $modes;
	};
	$lost        = static function () use ( $wpdb, &$reconnected, $thread, $fence ) {
		remove_filter( 'incompatible_sql_modes', $fence, PHP_INT_MAX );
		if ( $reconnected ) {
			$wpdb->query( 'SET SESSION TRANSACTION READ WRITE' );
			return true;
		}
		return (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' ) !== $thread;
	};
	if ( '' === $thread || '' === $modes ) {
		return $fail( 'not_started' );
	}
	add_filter( 'incompatible_sql_modes', $fence, PHP_INT_MAX );
	if ( false === $wpdb->query( $sql['begin'] ) ) {
		remove_filter( 'incompatible_sql_modes', $fence, PHP_INT_MAX );
		return $fail( 'not_started' );
	}
	if ( ! $nested && false === $wpdb->query( 'SAVEPOINT jlife_open' ) ) {
		$wpdb->query( $sql['undo'] ); // Nothing has been written yet.
		$lost();
		return $fail( 'not_started' );
	}
	// Is this write's own transaction still open? Asked once per outcome; it releases the marker savepoint, which
	// fails only when the transaction has already ended.
	$open = static function () use ( $wpdb, $nested ) {
		return $nested || false !== $wpdb->query( 'RELEASE SAVEPOINT jlife_open' );
	};
	$undo = static function () use ( $wpdb, $sql, $open ) {
		if ( ! $open() ) {
			return false; // Nothing open to roll back: what was written may already be stored.
		}
		return false !== $wpdb->query( $sql['undo'] );
	};
	// Stop at the first failed statement. A filter runs before each statement, while $wpdb->last_error still
	// describes the one before it.
	$failed  = false;
	$barrier = static function ( $query ) use ( $wpdb, &$failed ) {
		if ( ! $failed && '' !== (string) $wpdb->last_error ) {
			$failed = true;
		}
		return $failed ? 'SELECT 0 FROM DUAL WHERE 1 = 0' : $query;
	};
	add_filter( 'query', $barrier, PHP_INT_MAX );
	$threw = false;
	try {
		$out = $write();
	} catch ( Throwable $e ) {
		$threw = true; // Not passed on: the caller gets an outcome, and the message may hold participant text.
		$out   = null;
	}
	remove_filter( 'query', $barrier, PHP_INT_MAX );
	$failed = $failed || '' !== (string) $wpdb->last_error;
	if ( $reconnected ) {
		$lost();
		return $fail( 'unknown' ); // The connection that held the transaction and the locks is gone.
	}
	if ( $threw || $failed || is_wp_error( $out ) ) {
		$undone = $undo();
		if ( $lost() || ! $undone ) {
			return $fail( 'unknown' );
		}
		return is_wp_error( $out ) ? $out : $fail( 'rolled_back' ); // After a throw, $out is null.
	}
	if ( ! $open() ) {
		// The server ended the transaction early (a deadlock or lock timeout rolls it back), or the connection was
		// replaced, so later statements may have been stored one by one. Nothing can be confirmed.
		$lost();
		return $fail( 'unknown' );
	}
	$committed = false !== $wpdb->query( $sql['commit'] );
	if ( $lost() ) {
		return $fail( 'unknown' ); // COMMIT ran on a replacement connection: the changes went with the old one.
	}
	if ( ! $committed ) {
		$wpdb->query( $sql['undo'] ); // The marker is already released; ROLLBACK is harmless if nothing is open.
		return $fail( 'unknown' ); // A failed COMMIT does not say whether the changes were stored.
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
	return $out;
}
