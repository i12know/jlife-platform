<?php
/**
 * J-Life → Scripture (#141): this month's API.Bible usage for site admins, so
 * the team notices before the Starter plan's 5,000 calls a month run out.
 * Counts only. jlife-scripture adds its Bible Brain settings below (#289). Lives under the J-Life menu the Reminders page adds.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin page slug.
 */
const JLIFE_CHALLENGES_SCRIPTURE_PAGE = 'jlife-scripture';

add_action( 'admin_menu', 'jlife_challenges_scripture_admin_menu', 11 );
add_filter( 'jlife_scripture_audio_people', 'jlife_challenges_scripture_people' );
add_filter( 'jlife_scripture_audio_eligible', 'jlife_challenges_scripture_audio_eligible', 10, 3 );

/**
 * Add J-Life → Scripture (site admins only), after J-Life → Reminders.
 */
function jlife_challenges_scripture_admin_menu() {
	add_submenu_page( JLIFE_CHALLENGES_REMINDERS_PAGE, __( 'Scripture sources', 'jlife-challenges' ), __( 'Scripture', 'jlife-challenges' ), 'manage_options', JLIFE_CHALLENGES_SCRIPTURE_PAGE, 'jlife_challenges_scripture_admin_page' );
}

/**
 * The page body. Escapes everything.
 *
 * @param array $usage jlife_challenges_apibible_usage().
 * @param bool  $keyed Whether a key is set on this host (never the key itself).
 * @return string HTML.
 */
function jlife_challenges_scripture_admin_html( array $usage, $keyed ) {
	$calls = (int) $usage['calls'];
	$state = jlife_challenges_apibible_usage_state( $calls );
	$html  = '<div class="wrap"><h1>' . esc_html__( 'Scripture sources', 'jlife-challenges' ) . '</h1>';
	if ( 'over' === $state ) {
		$html .= '<div class="notice notice-error"><p>' . esc_html__( 'This month\'s API.Bible calls are used up. Readers see the Bible Gateway link until next month.', 'jlife-challenges' ) . '</p></div>';
	} elseif ( 'near' === $state ) {
		/* translators: %d: the monthly call limit. */
		$html .= '<div class="notice notice-warning"><p>' . esc_html( sprintf( __( 'API.Bible calls this month are close to the plan\'s limit of %d. Check that passages are being cached.', 'jlife-challenges' ), JLIFE_CHALLENGES_APIBIBLE_MONTHLY_LIMIT ) ) . '</p></div>';
	}
	if ( ! $keyed ) {
		$html .= '<div class="notice notice-info"><p>' . esc_html__( 'No API.Bible key is set on this server, so API.Bible versions show as links.', 'jlife-challenges' ) . '</p></div>';
	}
	$rows = array(
		array( __( 'Month (UTC)', 'jlife-challenges' ), (string) $usage['month'] ),
		/* translators: 1: calls made this month, 2: the monthly limit. */
		array( __( 'API.Bible calls this month', 'jlife-challenges' ), sprintf( __( '%1$d of %2$d', 'jlife-challenges' ), $calls, JLIFE_CHALLENGES_APIBIBLE_MONTHLY_LIMIT ) ),
		array( __( 'Usage reports sent (FUMS)', 'jlife-challenges' ), (string) (int) $usage['fums'] ),
	);
	$html .= '<table class="widefat striped" style="max-width:640px"><tbody>';
	foreach ( $rows as $row ) {
		$html .= '<tr><th scope="row">' . esc_html( $row[0] ) . '</th><td>' . esc_html( $row[1] ) . '</td></tr>';
	}
	/**
	 * Filters further sections of the page (escaped HTML), from jlife-scripture.
	 *
	 * @param string $sections HTML.
	 */
	return $html . '</tbody></table>' . apply_filters( 'jlife_challenges_scripture_sections', '' ) . '</div>';
}

/**
 * Everyone with an active enrollment on this site, for choosing audio testers
 * (#289). Organizers only; display names, never an email address.
 *
 * @return array User ID => name, by name.
 */
function jlife_challenges_scripture_people() {
	if ( ! jlife_challenges_is_organizer( get_current_user_id() ) ) {
		return array();
	}
	global $wpdb;
	$e   = jlife_challenges_table( 'enrollments' );
	$out = array();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name from $wpdb->prefix.
	$ids = array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT user_id FROM {$e} WHERE status = 'active' AND user_id > 0" ) );
	cache_users( $ids );
	foreach ( $ids as $id ) {
		$out[ $id ] = jlife_challenges_admin_person_name( $id );
	}
	uasort( $out, 'strcasecmp' );
	return $out;
}

/**
 * May this person hear Scripture audio for this campaign's reading when it is
 * on for all enrolled participants (#289 beta)? Their active enrollment in
 * that campaign, on this site, and the campaign upcoming, running or past its
 * last day: not a draft and not closed. Asked when the reader is shown and
 * again by the endpoint.
 *
 * @param bool $eligible    Answer so far.
 * @param int  $user_id     User.
 * @param int  $campaign_id The reading's campaign.
 * @return bool
 */
function jlife_challenges_scripture_audio_eligible( $eligible, $user_id, $campaign_id = 0 ) {
	if ( true === $eligible ) {
		return true;
	}
	$campaign = (int) $campaign_id > 0 ? jlife_challenges_get_campaign( (int) $campaign_id ) : null;
	return $campaign && null !== jlife_challenges_active_enrollment( (int) $campaign_id, (int) $user_id )
		&& in_array( jlife_challenges_campaign_phase( $campaign ), array( 'upcoming', 'running', 'ended' ), true );
}

/**
 * The J-Life → Scripture page.
 */
function jlife_challenges_scripture_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to see this page.', 'jlife-challenges' ), '', array( 'response' => 403 ) );
	}
	echo jlife_challenges_scripture_admin_html( jlife_challenges_apibible_usage(), '' !== jlife_challenges_apibible_key() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped.
}
