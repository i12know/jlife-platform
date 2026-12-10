<?php
/**
 * Site-scoped roster preferences and persistent group participation (#394).
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * Normalize the legacy explicit agreement and the current preference record.
 *
 * @param mixed $raw Stored user meta.
 * @return array{site:string,groups:array<int,string>,participated:array<int,bool>}
 */
function jlife_challenges_roster_preferences( $raw ) {
	return array(
		'site'         => is_array( $raw ) ? (string) ( $raw['site'] ?? '' ) : (string) $raw,
		'groups'       => is_array( $raw ) ? (array) ( $raw['groups'] ?? array() ) : array(),
		'participated' => is_array( $raw ) ? (array) ( $raw['participated'] ?? array() ) : array(),
	);
}

/**
 * Get the option using the current blog prefix only.
 *
 * @return string
 */
function jlife_challenges_roster_option_key() {
	global $wpdb;
	return $wpdb->get_blog_prefix() . 'jlife_roster_agreement';
}

/**
 * Serialize roster preference writes, including the first write to usermeta.
 *
 * @param int      $user_id Participant.
 * @param callable $change Update to apply to the latest record.
 * @return bool
 */
function jlife_challenges_update_roster_preferences( $user_id, callable $change ) {
	global $wpdb;
	$key  = jlife_challenges_roster_option_key();
	$lock = hash( 'sha256', (string) constant( 'DB_NAME' ) . ':' . $wpdb->usermeta . ':' . $key . ':' . $user_id );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- serialize this preference record across requests on the database server.
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) ) ) {
		return false;
	}
	try {
		// A request may have cached an absent or older record before obtaining the lock.
		wp_cache_delete( $user_id, 'user_meta' );
		$raw  = get_user_meta( $user_id, $key, true );
		$old  = jlife_challenges_roster_preferences( $raw );
		$next = $change( $old );
		if ( $next === $old ) {
			return true;
		}
		return (bool) ( metadata_exists( 'user', $user_id, $key )
			? update_user_meta( $user_id, $key, $next, $raw )
			: add_user_meta( $user_id, $key, $next, true ) );
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- release the lock on the same database connection.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

/**
 * Save an authorized explicit action for the selected group or site.
 *
 * @param int    $user_id Participant.
 * @param int    $group_id Current group.
 * @param string $choice Selected action.
 * @param string $version Agreement wording shown by the form.
 * @return bool
 */
function jlife_challenges_set_roster_choice( $user_id, $group_id, $choice, $version ) {
	$choices = array( 'agree_group', 'agree_site', 'remove_group', 'remove_site' );
	if ( ! in_array( $choice, $choices, true ) || ( str_starts_with( $choice, 'agree_' ) && JLIFE_CHALLENGES_ROSTER_VERSION !== $version ) ) {
		return false;
	}
	$value = str_starts_with( $choice, 'agree_' ) ? JLIFE_CHALLENGES_ROSTER_VERSION : 'withdraw';
	return jlife_challenges_update_roster_preferences(
		$user_id,
		static function ( $prefs ) use ( $group_id, $choice, $value ) {
			if ( str_ends_with( $choice, '_site' ) ) {
				$prefs['site']   = $value;
				$prefs['groups'] = array();
			} else {
				$prefs['groups'][ $group_id ] = $value;
			}
			return $prefs;
		}
	);
}

/**
 * Remember a named contribution without changing any explicit choice.
 *
 * @param int $user_id Author.
 * @param int $group_id Group in which the contribution became visible.
 * @return bool
 */
function jlife_challenges_record_roster_participation( $user_id, $group_id ) {
	$name = trim( (string) get_user_meta( $user_id, 'first_name', true ) );
	if ( '' === $name || preg_match( '/[@\d]|https?:|www\./iu', $name ) ) {
		return true;
	}
	return jlife_challenges_update_roster_preferences(
		$user_id,
		static function ( $prefs ) use ( $group_id ) {
			$prefs['participated'][ $group_id ] = true;
			return $prefs;
		}
	);
}

/**
 * Resolve the same Practice group's recorded successor, if applicable.
 *
 * @param int $campaign_id Current campaign.
 * @param int $group_id Current group.
 * @return int Source group ID or zero.
 */
function jlife_challenges_roster_source_group( $campaign_id, $group_id ) {
	$key = array_search( $group_id, jlife_challenges_rollover_groups_map( $campaign_id ), true );
	if ( false === $key || ! preg_match( '/^g([1-9]\d*)$/', (string) $key, $match ) ) {
		return 0;
	}
	$source = jlife_challenges_get_group( (int) $match[1] );
	$pilot  = $source ? jlife_challenges_get_campaign( (int) $source['campaign_id'] ) : null;
	return $pilot && (int) $pilot['id'] !== $campaign_id && jlife_challenges_is_pilot_campaign( $pilot ) ? (int) $match[1] : 0;
}

/**
 * Find active destination members whose enrollment was joined to this exact
 * group by rollover. The audit records survive later source-group changes.
 *
 * @param int $campaign_id Destination campaign.
 * @param int $group_id Destination group.
 * @return int[]|WP_Error Carried participant IDs, or a failed lookup.
 */
function jlife_challenges_roster_carried_users( $campaign_id, $group_id ) {
	global $wpdb;
	$a = jlife_challenges_table( 'audit_log' );
	$m = jlife_challenges_table( 'group_members' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- site-local tables; destination identifiers are prepared.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.user_id, a.detail FROM {$m} m JOIN {$a} a ON a.object_id = m.enrollment_id AND a.campaign_id = m.campaign_id AND a.object_type = 'enrollment' AND a.action = 'group_joined' WHERE m.campaign_id = %d AND m.group_id = %d AND m.status = 'active'", $campaign_id, $group_id ), ARRAY_A );
	if ( '' !== $wpdb->last_error ) {
		return jlife_challenges_denied();
	}
	$users = array();
	foreach ( (array) $rows as $row ) {
		$detail = json_decode( (string) $row['detail'], true );
		if ( 'rollover' === ( $detail['source'] ?? '' ) && (int) ( $detail['group_id'] ?? 0 ) === $group_id ) {
			$users[] = (int) $row['user_id'];
		}
	}
	return $users;
}

/**
 * Determine roster eligibility after the caller verifies active group membership.
 *
 * @param int $user_id Participant.
 * @param int $group_id Current group.
 * @param int $source_group Practice group for a verified carried member, or zero.
 * @return string 'explicit', 'participation', or '' when names are withheld.
 */
function jlife_challenges_roster_eligible( $user_id, $group_id, $source_group ) {
	$prefs  = jlife_challenges_roster_preferences( get_user_meta( $user_id, jlife_challenges_roster_option_key(), true ) );
	$group  = $prefs['groups'][ $group_id ] ?? '';
	$choice = '' !== $group ? $group : ( $prefs['groups'][ $source_group ] ?? $prefs['site'] );
	if ( 'withdraw' === $choice || JLIFE_CHALLENGES_ROSTER_VERSION === $choice ) {
		return 'withdraw' === $choice ? '' : 'explicit';
	}
	return ! empty( $prefs['participated'][ $group_id ] ) || ! empty( $prefs['participated'][ $source_group ] ) ? 'participation' : '';
}

/**
 * Import the authors of released shares and visible replies for a single group.
 *
 * @param int $group_id Group.
 * @return bool Whether all eligible authors were saved.
 */
function jlife_challenges_seed_roster_participation( $group_id ) {
	global $wpdb;
	$members = array_map( 'intval', array_column( jlife_challenges_active_group_members( $group_id, false ), 'user_id' ) );
	if ( '' !== $wpdb->last_error ) {
		return false;
	}
	$shares  = jlife_challenges_table( 'group_shares' );
	$replies = jlife_challenges_table( 'share_replies' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- site-local tables; both group selectors are prepared.
	$matched = $wpdb->query( $wpdb->prepare( "SELECT user_id FROM {$shares} WHERE group_id = %d AND status = 'shared' UNION SELECT r.user_id FROM {$replies} r JOIN {$shares} s ON s.id = r.share_id AND s.incarnation = r.incarnation AND s.group_id = r.group_id AND s.campaign_id = r.campaign_id WHERE r.group_id = %d AND %d = 1 AND r.status = 'visible' AND s.status = 'shared'", $group_id, $group_id, (int) jlife_challenges_replies_enabled() ) );
	if ( false === $matched ) {
		return false;
	}
	$authors = $wpdb->get_col(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- reads the result of the prepared query above without a second query.
	foreach ( array_intersect( $members, array_map( 'intval', $authors ) ) as $user_id ) {
		if ( ! jlife_challenges_record_roster_participation( $user_id, $group_id ) ) {
			return false;
		}
	}
	return true;
}
