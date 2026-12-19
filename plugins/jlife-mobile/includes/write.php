<?php
/**
 * Writes: private draft and explicit submit, for today or a selected opened day.
 *
 * Order (P1A review):
 * 1. Authorization, before anything else: an enrolled participant, the S5
 *    app-session surface `own_entry`, and the challenges author gate for the
 *    campaign the request names.
 * 2. Input checks.
 * 3. Under the day's entry lock (shared with the website when the API is
 *    open), keyed by participant, campaign and day:
 *    a. Request-ID replay. A request ID is unique per participant, campaign
 *       and day, the same scope as the lock. A retry with the same body
 *       returns the first confirmed outcome (`replayed: true`) for an hour,
 *       even if the day has since closed, moved on, or the participant's
 *       current campaign has changed, as long as they can still write to the
 *       request's campaign. With a different body it is refused.
 *    b. The day rules (the participant's current campaign, today, opened, not
 *       closed) and the version check, read inside the lock. A stale version
 *       gets 409 entry_changed plus the current saved day; nothing is written.
 *    c. One transaction (jlife_challenges_atomic(), which fails closed):
 *       JLife's own save or scorer, then a read-back of the entry, its
 *       revision history, the official ledger row and the replay record. Any
 *       mismatch undoes everything (503 not_saved). If the database cannot say
 *       whether the transaction was stored, the answer is 503 save_uncertain:
 *       reload, or retry with the same request ID, which returns the stored
 *       outcome if there is one.
 * - The ledger's UNIQUE key gives one point per person per day; nothing here
 *   awards points. No route calls group-sharing code.
 * - Each replay record is its own database row (a per-site user option per
 *   request scope), so writers of different days never rewrite each other's
 *   records. It keeps no reflection text: a keyed fingerprint of the request,
 *   the outcome and the signed receipt. A record is honoured for one hour and
 *   never removed before then. Expired rows are deleted after the
 *   participant's next confirmed write that carries a request ID. A
 *   participant may have at most JLIFE_MOBILE_REPLAY_MAX live records; past
 *   that, a new request ID is refused (429 slow_down) rather than dropping a
 *   live record. The limit is per participant on this site, so a write with a
 *   request ID also holds that participant's replay lock (taken after the
 *   day's lock, always in that order) from the count through the commit:
 *   writers of two different days cannot both take the last place.
 * - A replay lookup or count that fails is not treated as "none": the write
 *   stops with 503 not_saved and nothing is written.
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_MOBILE_REPLAY_TTL    = HOUR_IN_SECONDS;
const JLIFE_MOBILE_REPLAY_MAX    = 200;
const JLIFE_MOBILE_REPLAY_PREFIX = 'jlife_mobile_replay_'; // Per-site user option name prefix; the scope's slot follows.

/**
 * The replay slot for a request ID: participant, campaign and day (the lock's scope).
 *
 * @param int    $cid        Campaign.
 * @param string $key        Day key.
 * @param string $request_id Client request ID.
 * @return string 32 hex.
 */
function jlife_mobile_replay_slot( $cid, $key, $request_id ) {
	return substr( jlife_auth_hash( 'replay|' . (int) $cid . '|' . $key . '|' . $request_id ), 0, 32 );
}

/**
 * The full user-meta key of a replay record on this site.
 *
 * @param string $slot jlife_mobile_replay_slot().
 * @return string
 */
function jlife_mobile_replay_key( $slot ) {
	global $wpdb;
	return $wpdb->get_blog_prefix() . JLIFE_MOBILE_REPLAY_PREFIX . $slot;
}

/**
 * Run $run holding this participant's replay lock on this site. Taken only inside a day's entry lock.
 *
 * @param int      $user Participant.
 * @param callable $run  What to run.
 * @return mixed|WP_Error WP_Error jlife_entry_busy when another write did not finish in time.
 */
function jlife_mobile_with_replay_lock( $user, callable $run ) {
	global $wpdb;
	$name = 'jlife_r_' . substr( hash( 'sha256', $wpdb->prefix . '|replay|' . (int) $user ), 0, 40 );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a named lock has no WordPress API.
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, JLIFE_CHALLENGES_ENTRY_LOCK_WAIT ) ) ) {
		return new WP_Error( 'jlife_entry_busy', __( 'Another save of this reflection is still in progress. Please try again.', 'jlife-challenges' ) );
	}
	try {
		return $run();
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- releases the lock taken above.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}
}

/**
 * The answer when the replay storage cannot be read: nothing is written.
 *
 * @return WP_Error
 */
function jlife_mobile_replay_unreadable() {
	return jlife_mobile_error( 'not_saved', __( 'Your reflection was not saved. Please try again.', 'jlife-mobile' ), 503 );
}

/**
 * Read a live replay record straight from the database (never a cache). Call under the day's lock.
 *
 * @param int    $user Participant.
 * @param string $slot jlife_mobile_replay_slot().
 * @return array|null|WP_Error { f, e, r }; null when there is none; WP_Error when the read failed.
 */
function jlife_mobile_replay_read( $user, $slot ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- authoritative read under the lock.
	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id DESC LIMIT 1", (int) $user, jlife_mobile_replay_key( $slot ) ) );
	if ( '' !== (string) $wpdb->last_error ) {
		return jlife_mobile_replay_unreadable();
	}
	$rec = null === $raw ? null : maybe_unserialize( $raw );
	return is_array( $rec ) && (int) ( $rec['e'] ?? 0 ) > time() ? $rec : null;
}

/**
 * This participant's replay rows on this site.
 *
 * @param int $user Participant.
 * @return array[]|WP_Error { umeta_id, meta_value }; WP_Error when the read failed.
 */
function jlife_mobile_replay_rows( $user ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- this participant's own rows.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT umeta_id, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s", (int) $user, $wpdb->esc_like( $wpdb->get_blog_prefix() . JLIFE_MOBILE_REPLAY_PREFIX ) . '%' ), ARRAY_A );
	return ! is_array( $rows ) || '' !== (string) $wpdb->last_error ? jlife_mobile_replay_unreadable() : $rows;
}

/**
 * How many live replay records this participant has on this site.
 *
 * @param int $user Participant.
 * @return int|WP_Error WP_Error when the read failed.
 */
function jlife_mobile_replay_live_count( $user ) {
	$rows = jlife_mobile_replay_rows( $user );
	if ( is_wp_error( $rows ) ) {
		return $rows;
	}
	$now = time();
	$n   = 0;
	foreach ( $rows as $row ) {
		$rec = maybe_unserialize( $row['meta_value'] );
		$n  += is_array( $rec ) && (int) ( $rec['e'] ?? 0 ) > $now ? 1 : 0;
	}
	return $n;
}

/**
 * Store a replay record inside the write's transaction and read it back.
 *
 * @param int    $user   Participant.
 * @param string $slot   jlife_mobile_replay_slot().
 * @param array  $record { f, e, r }.
 * @return bool Stored exactly.
 */
function jlife_mobile_replay_store( $user, $slot, $record ) {
	global $wpdb;
	$key   = jlife_mobile_replay_key( $slot );
	$value = maybe_serialize( $record );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one scope's own row, inside the write's transaction.
	if ( false === $wpdb->delete(
		$wpdb->usermeta,
		array(
			'user_id'  => (int) $user,
			'meta_key' => $key,
		)
	) || 1 !== $wpdb->insert(
		$wpdb->usermeta,
		array(
			'user_id'    => (int) $user,
			'meta_key'   => $key,
			'meta_value' => $value,
		)
	) ) {
		return false;
	}
	$back = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", (int) $user, $key ) );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	return $value === $back;
}

/**
 * Delete this participant's expired replay rows. Housekeeping after a confirmed write; never touches a live record.
 *
 * @param int $user Participant.
 */
function jlife_mobile_replay_prune( $user ) {
	global $wpdb;
	$now  = time();
	$rows = jlife_mobile_replay_rows( $user );
	foreach ( is_wp_error( $rows ) ? array() : $rows as $row ) {
		$rec = maybe_unserialize( $row['meta_value'] );
		if ( ! is_array( $rec ) || (int) ( $rec['e'] ?? 0 ) <= $now ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an expired row of this participant's own.
			$wpdb->delete( $wpdb->usermeta, array( 'umeta_id' => (int) $row['umeta_id'] ), array( '%d' ) );
		}
	}
	wp_cache_delete( (int) $user, 'user_meta' );
}

/**
 * The tables an API write may change, for jlife_challenges_atomic().
 *
 * @return string[]
 */
function jlife_mobile_write_tables() {
	global $wpdb;
	return array( jlife_challenges_table( 'soap_entries' ), jlife_challenges_table( 'soap_revisions' ), jlife_challenges_table( 'score_ledger' ), $wpdb->usermeta );
}

/**
 * The day view the participant API uses: private and read-only (no group content, no share release).
 *
 * @param int         $user Participant.
 * @param string|null $key  Day key, or null for today.
 * @return array
 */
function jlife_mobile_view( $user, $key = null ) {
	return jlife_challenges_day_view( $user, $key, array( 'group' => false ) );
}

/**
 * Why a requested day cannot be used, or null when it can.
 *
 * @param array  $view jlife_mobile_view() for the key.
 * @param string $key  Requested day key.
 * @return WP_Error|null
 */
function jlife_mobile_unavailable( $view, $key ) {
	if ( 'not_enrolled' === $view['state'] ) {
		return jlife_mobile_error( 'not_enrolled', __( 'Enroll on the website first.', 'jlife-mobile' ), 403 );
	}
	if ( 'active' === $view['state'] && ( $view['day_key'] ?? null ) === $key && ! empty( $view['reading']['day'] ) ) {
		return null;
	}
	$index  = isset( $view['campaign'] ) ? jlife_challenges_day_index( $view['campaign'], $key ) : 0;
	$reason = ( $index < 1 || $index > (int) ( $view['day_count'] ?? 0 ) ) ? 'outside_campaign' : ( 'active' === $view['state'] ? 'no_reading' : 'not_open' );
	return new WP_Error(
		'day_unavailable',
		__( 'That reading is unavailable.', 'jlife-mobile' ),
		array(
			'status' => 409,
			'reason' => $reason,
		)
	);
}

/**
 * Draft or submit.
 *
 * @param string $action draft|submit.
 * @param int    $user   Participant.
 * @param array  $data   JSON body { campaign_id, day_key, version, text, request_id? }.
 * @param bool   $today  The `today` route: the named day must be today.
 * @return array|WP_Error
 */
function jlife_mobile_write( $action, $user, $data, $today ) {
	$changed = static function () {
		return jlife_mobile_error( 'day_changed', __( 'This day is not open for editing. Reload the reading you selected.', 'jlife-mobile' ), 409 );
	};
	// 1. Authorization, for the campaign the request names.
	$pc = jlife_challenges_participant_campaign( $user );
	if ( ! $pc ) {
		return jlife_mobile_error( 'not_enrolled', __( 'Enroll on the website first.', 'jlife-mobile' ), 403 );
	}
	$current_cid = (int) $pc['campaign']['id'];
	$cid         = is_int( $data['campaign_id'] ?? null ) ? $data['campaign_id'] : 0;
	if ( ! jlife_huddles_app_session_can( 'own_entry' ) ) {
		return jlife_mobile_error( 'jlife_denied', __( 'This reflection is not available.', 'jlife-mobile' ), 403 );
	}
	if ( $cid < 1 || ! jlife_challenges_can_write_entry( $user, $cid ) ) {
		return $cid !== $current_cid ? $changed() : jlife_mobile_error( 'jlife_denied', __( 'This reflection is not available.', 'jlife-mobile' ), 403 );
	}
	// 2. Input.
	$key = $data['day_key'] ?? null;
	if ( ! is_string( $key ) || ! preg_match( '/^d(?!000)[0-9]{3}$/D', $key ) ) {
		return jlife_mobile_error( 'invalid_day', __( 'Choose a valid reading day.', 'jlife-mobile' ), 400 );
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
	$text        = $data['text'];
	$fingerprint = jlife_auth_hash( 'body|' . wp_json_encode( array( $action, $cid, $key, $data['version'], $text, $today ) ) );
	$slot        = null === $request_id ? null : jlife_mobile_replay_slot( $cid, $key, $request_id );

	// 3. Under the day's lock. A failed statement here can hold reflection text, and wpdb's default error path
	// logs or prints the failed SQL: keep it quiet and record only a generic diagnostic.
	$quiet = jlife_mobile_quiet_db_begin();
	try {
		$out = jlife_mobile_write_under_lock( $action, $user, $cid, $current_cid, $key, $text, $data, $request_id, $slot, $fingerprint, $today, $changed );
	} finally {
		jlife_mobile_quiet_db_end( $quiet );
	}
	if ( is_wp_error( $out ) && 'jlife_entry_busy' === $out->get_error_code() ) {
		return jlife_mobile_error( 'busy', $out->get_error_message(), 409 );
	}
	return $out;
}

/**
 * Start a scope where database errors are neither logged with their SQL nor printed.
 *
 * @return array State for jlife_mobile_quiet_db_end().
 */
function jlife_mobile_quiet_db_begin() {
	global $wpdb, $EZSQL_ERROR; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- wpdb's global.
	return array(
		'suppress' => $wpdb->suppress_errors( true ),
		'count'    => is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
	);
}

/**
 * End the quiet scope: restore wpdb's setting, drop the in-memory copies of failed SQL it kept, and log only a
 * count.
 *
 * @param array $state jlife_mobile_quiet_db_begin().
 */
function jlife_mobile_quiet_db_end( $state ) {
	global $wpdb, $EZSQL_ERROR; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- wpdb's global.
	$wpdb->suppress_errors( $state['suppress'] );
	$errors = is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) - $state['count'] : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
	if ( $errors > 0 ) {
		array_splice( $EZSQL_ERROR, $state['count'] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		error_log( sprintf( 'jlife-mobile: %d database error(s) during an API write; SQL withheld (may hold participant text).', $errors ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational signal, no personal data.
	}
}

/**
 * The write under the day's lock (and, with a request ID, the participant's replay lock).
 *
 * @param string      $action      draft|submit.
 * @param int         $user        Participant.
 * @param int         $cid         The request's campaign.
 * @param int         $current_cid The participant's current campaign.
 * @param string      $key         Day key.
 * @param string      $text        Text.
 * @param array       $data        JSON body.
 * @param string|null $request_id  Client request ID.
 * @param string|null $slot        Replay slot.
 * @param string      $fingerprint Request fingerprint.
 * @param bool        $today       The `today` route.
 * @param callable    $changed     Builds the day_changed error.
 * @return array|WP_Error
 */
function jlife_mobile_write_under_lock( $action, $user, $cid, $current_cid, $key, $text, $data, $request_id, $slot, $fingerprint, $today, $changed ) {
	return jlife_challenges_with_entry_lock(
		$user,
		$cid,
		$key,
		static function () use ( $action, $user, $cid, $current_cid, $key, $text, $data, $request_id, $slot, $fingerprint, $today, $changed ) {
			if ( null === $slot ) {
				return jlife_mobile_write_locked( $action, $user, $cid, $current_cid, $key, $text, $data, null, null, $fingerprint, $today, $changed );
			}
			// A request ID: the replay lookup, the limit and the write, under this participant's replay lock too.
			return jlife_mobile_with_replay_lock(
				$user,
				static function () use ( $action, $user, $cid, $current_cid, $key, $text, $data, $request_id, $slot, $fingerprint, $today, $changed ) {
					$seen = jlife_mobile_replay_read( $user, $slot );
					if ( is_wp_error( $seen ) ) {
						return $seen;
					}
					if ( $seen ) {
						if ( ! hash_equals( (string) $seen['f'], $fingerprint ) ) {
							return jlife_mobile_error( 'request_id_reused', __( 'This request was already used for different writing.', 'jlife-mobile' ), 409 );
						}
						return jlife_mobile_replayed( $user, $cid, $key, $seen['r'] );
					}
					$live = jlife_mobile_replay_live_count( $user );
					if ( is_wp_error( $live ) ) {
						return $live;
					}
					if ( $live >= JLIFE_MOBILE_REPLAY_MAX ) {
						return jlife_mobile_error( 'slow_down', __( 'Too many attempts. Try again in a few minutes.', 'jlife-mobile' ), 429 );
					}
					return jlife_mobile_write_locked( $action, $user, $cid, $current_cid, $key, $text, $data, $request_id, $slot, $fingerprint, $today, $changed );
				}
			);
		}
	);
}

/**
 * The day rules, the version check and the transaction, under the day's lock (and, with a request ID, the
 * participant's replay lock).
 *
 * @param string      $action      draft|submit.
 * @param int         $user        Participant.
 * @param int         $cid         The request's campaign.
 * @param int         $current_cid The participant's current campaign.
 * @param string      $key         Day key.
 * @param string      $text        Text.
 * @param array       $data        JSON body.
 * @param string|null $request_id  Client request ID.
 * @param string|null $slot        Replay slot.
 * @param string      $fingerprint Request fingerprint.
 * @param bool        $today       The `today` route.
 * @param callable    $changed     Builds the day_changed error.
 * @return array|WP_Error
 */
function jlife_mobile_write_locked( $action, $user, $cid, $current_cid, $key, $text, $data, $request_id, $slot, $fingerprint, $today, $changed ) {
			// The day rules, read now, inside the lock.
	if ( $cid !== $current_cid ) {
		return $changed();
	}
			$view = jlife_mobile_view( $user, $key );
	if ( ! empty( $view['closed'] ) ) {
		return jlife_mobile_error( 'jlife_campaign_closed', __( 'Submissions are closed for this Marathon.', 'jlife-mobile' ), 409 );
	}
			$unavailable = jlife_mobile_unavailable( $view, $key );
	if ( $unavailable ) {
		return $unavailable;
	}
	if ( (int) $view['campaign']['id'] !== $cid || ( $today && ( jlife_mobile_view( $user )['day_key'] ?? null ) !== $key ) ) {
		return $changed();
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
			$saved = jlife_challenges_atomic(
				static function () use ( $action, $user, $cid, $key, $text, $request_id, $slot, $fingerprint ) {
					// Do not invoke group-sharing code. Website shares are explicit snapshots.
					$result = 'draft' === $action
						? jlife_challenges_save_draft( $user, $cid, $key, $text )
						: jlife_challenges_submit( $user, $cid, $key, $text );
					if ( is_wp_error( $result ) ) {
						return jlife_mobile_error( $result->get_error_code(), $result->get_error_message(), 'jlife_denied' === $result->get_error_code() ? 403 : 409 );
					}
					return jlife_mobile_confirm( $action, $user, $cid, $key, $text, $result, $request_id, $slot, $fingerprint );
				},
				jlife_mobile_write_tables()
			);
			wp_cache_delete( $user, 'user_meta' ); // The replay row was written directly: drop any cached copy either way.
	if ( is_wp_error( $saved ) && 'jlife_db' === $saved->get_error_code() ) {
		$data = (array) $saved->get_error_data();
		return 'unknown' === ( $data['outcome'] ?? '' )
			? jlife_mobile_error( 'save_uncertain', __( 'We could not confirm whether your reflection was saved. Reload this day before trying again.', 'jlife-mobile' ), 503 )
			: jlife_mobile_error( 'not_saved', __( 'Your reflection was not saved. Please try again.', 'jlife-mobile' ), 503 );
	}
	if ( ! is_wp_error( $saved ) && null !== $slot ) {
		jlife_mobile_replay_prune( $user );
	}
			return $saved;
}

/**
 * A replayed outcome. The original outcome and receipt exactly as first
 * confirmed (a historical record), plus:
 * - `current`: whether that receipt's writing and official score still hold
 *   (see jlife_mobile_receipt_freshness()), so a later edit, moderation or
 *   correction is visible;
 * - `day`: the day as it is now, or null when the request's campaign is no
 *   longer the participant's current campaign.
 *
 * @param int    $user   Participant.
 * @param int    $cid    The request's campaign.
 * @param string $key    Day key.
 * @param array  $stored { passes, reasons, result?, receipt }.
 * @return array|WP_Error
 */
function jlife_mobile_replayed( $user, $cid, $key, $stored ) {
	$pc  = jlife_challenges_participant_campaign( $user );
	$day = null;
	if ( $pc && (int) $pc['campaign']['id'] === (int) $cid ) {
		$day = jlife_mobile_day( $user, jlife_mobile_view( $user, $key ) );
		if ( is_wp_error( $day ) ) {
			return $day;
		}
	}
	return array_merge(
		array( 'day' => $day ),
		$stored,
		array(
			'current'  => jlife_mobile_receipt_freshness( $user, (array) $stored['receipt'] ),
			'replayed' => true,
		)
	);
}

/**
 * Inside the write's transaction: read everything back, check it, build the
 * confirmed response and receipt, and store the replay record. Any mismatch
 * returns a WP_Error, which undoes the whole write.
 *
 * @param string      $action      draft|submit.
 * @param int         $user        Participant.
 * @param int         $cid         Campaign.
 * @param string      $key         Day key.
 * @param string      $text        Text sent.
 * @param mixed       $result      Save or submit result.
 * @param string|null $request_id  Client request ID.
 * @param string|null $slot        Replay slot, when there is a request ID.
 * @param string      $fingerprint Request body fingerprint.
 * @return array|WP_Error
 */
function jlife_mobile_confirm( $action, $user, $cid, $key, $text, $result, $request_id, $slot, $fingerprint ) {
	global $wpdb;
	$not_saved = jlife_mobile_error( 'not_saved', __( 'Your reflection was not saved. Please try again.', 'jlife-mobile' ), 503 );
	$entry     = jlife_challenges_find_entry( $user, $cid, $key );
	if ( ! is_array( $entry ) || jlife_challenges_clean_text( $text ) !== (string) $entry['body'] ) {
		return $not_saved;
	}
	if ( 'submit' === $action ) {
		if ( (int) $entry['revision'] !== (int) $result['revision'] || ( $result['passes'] && 'submitted' !== $entry['status'] ) ) {
			return $not_saved;
		}
		// The revision history row for this revision, with this text.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- custom table; name from $wpdb->prefix.
		$history = $wpdb->get_var( $wpdb->prepare( 'SELECT body FROM ' . jlife_challenges_table( 'soap_revisions' ) . ' WHERE entry_id = %d AND revision = %d ORDER BY id DESC LIMIT 1', (int) $entry['id'], (int) $entry['revision'] ) );
		if ( null === $history || (string) $history !== (string) $entry['body'] ) {
			return $not_saved;
		}
	}
	$day = jlife_mobile_day( $user, jlife_mobile_view( $user, $key ) );
	if ( is_wp_error( $day ) ) {
		return $day;
	}
	$stored = array(
		'passes'  => 'submit' === $action ? (bool) $result['passes'] : null,
		'reasons' => 'submit' === $action ? array_values( (array) $result['reasons'] ) : array(),
	);
	$first  = false;
	if ( 'submit' === $action ) {
		if ( $result['passes'] && ( ! in_array( $result['status'], array( 'earned', 'late_no_point', 'removed_by_review' ), true )
			|| $result['status'] !== $day['day_result']['status'] || (int) $result['points'] !== $day['day_result']['points'] ) ) {
			return $not_saved;
		}
		// The official scorer's outcome. first_submission distinguishes a new award from an edit.
		$first            = (bool) $result['first_submission'];
		$stored['result'] = array(
			'first_submission' => $first,
			'status'           => (string) $result['status'],
			'points'           => (int) $result['points'],
		);
	}
	$stored['receipt'] = jlife_mobile_build_receipt( $user, $action, $day, $entry, $first, $request_id );
	if ( null !== $slot ) {
		$record = array(
			'f' => $fingerprint,
			'e' => time() + JLIFE_MOBILE_REPLAY_TTL,
			'r' => $stored, // No reflection text: the outcome and the signed receipt only.
		);
		if ( ! jlife_mobile_replay_store( $user, $slot, $record ) ) {
			return $not_saved;
		}
	}
	return array_merge( array( 'day' => $day ), $stored, array( 'replayed' => false ) );
}
