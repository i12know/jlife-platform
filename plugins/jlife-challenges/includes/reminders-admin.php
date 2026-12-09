<?php
/**
 * Reminders admin page (#131, #63 Phase B): the sending mode switch and a status
 * panel in the site dashboard, so going live is a deliberate click by a site
 * admin. Sending stays off by default; nothing here changes how mail is sent.
 *
 * - J-Life → Reminders, and a "Settings" link on the Plugins screen. The mode is a
 *   per-site option, so the page lives in the site admin (also reachable from the
 *   network Plugins screen when the plugin is network-activated).
 * - The status panel is counts only. The "Who gets reminders" section (#268) lists IDs, display names, language, dates and statuses, never an email address.
 * - Changes go through admin-post.php: POST only, nonce, manage_options, then a
 *   redirect, and through jlife_challenges_reminders_set_mode() so each is audited.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin page slug, form action and nonce action.
 */
const JLIFE_CHALLENGES_REMINDERS_PAGE   = 'jlife-reminders';
const JLIFE_CHALLENGES_REMINDERS_ACTION = 'jlife_reminders_mode';

/**
 * The "Who gets reminders" email search: its nonce action, and rows per section per page.
 */
const JLIFE_CHALLENGES_REMINDERS_WHO_ACTION   = 'jlife_reminders_who';
const JLIFE_CHALLENGES_REMINDERS_WHO_PER_PAGE = 50;

/**
 * Default daily cap, matching Brevo's free plan. It applies only to the legacy Brevo route;
 * see jlife_challenges_reminders_daily_limit().
 */
const JLIFE_CHALLENGES_REMINDER_DAILY_LIMIT = 300;

/**
 * The tick runs every 5 minutes; warn when its last due run was over 15 minutes ago.
 */
const JLIFE_CHALLENGES_REMINDER_TICK_SECONDS  = 300;
const JLIFE_CHALLENGES_REMINDER_STALE_SECONDS = 900;

add_action( 'admin_menu', 'jlife_challenges_reminders_admin_menu' );
add_action( 'admin_post_' . JLIFE_CHALLENGES_REMINDERS_ACTION, 'jlife_challenges_reminders_admin_post' );
add_filter( 'plugin_action_links_' . plugin_basename( dirname( __DIR__ ) . '/jlife-challenges.php' ), 'jlife_challenges_reminders_action_links' );
add_filter( 'network_admin_plugin_action_links_' . plugin_basename( dirname( __DIR__ ) . '/jlife-challenges.php' ), 'jlife_challenges_reminders_action_links' );

/**
 * The page's address in the site dashboard.
 *
 * @return string
 */
function jlife_challenges_reminders_admin_url() {
	return get_admin_url( get_current_blog_id(), 'admin.php?page=' . JLIFE_CHALLENGES_REMINDERS_PAGE );
}

/**
 * Emails a day this site is expected to send. 0 means no limit is assumed.
 *
 * The Brevo free-plan figure applies only to the legacy Brevo route. With FluentSMTP
 * the provider's own quota is unknown, so no limit is assumed unless the site defines
 * JLIFE_REMINDER_DAILY_LIMIT.
 *
 * @return int
 */
function jlife_challenges_reminders_daily_limit() {
	if ( defined( 'JLIFE_REMINDER_DAILY_LIMIT' ) ) {
		$limit = (int) JLIFE_REMINDER_DAILY_LIMIT;
	} else {
		$limit = function_exists( 'jlife_mail_transport' ) && 'fluentsmtp' === jlife_mail_transport() ? 0 : JLIFE_CHALLENGES_REMINDER_DAILY_LIMIT;
	}
	return max( 0, (int) apply_filters( 'jlife_challenges_reminder_daily_limit', $limit ) );
}

/**
 * Whether the mail route has been verified for reminders going Live: the legacy Brevo
 * route (it keeps the one-click List-Unsubscribe header intact, #129), or FluentSMTP
 * once an administrator confirmed a real end-to-end test. The name is historical.
 *
 * @return bool
 */
function jlife_challenges_reminders_brevo_enabled() {
	$on = function_exists( 'jlife_mail_live_ready' ) ? jlife_mail_live_ready() : ( function_exists( 'jlife_mail_is_enabled' ) && jlife_mail_is_enabled() );
	return (bool) apply_filters( 'jlife_challenges_reminder_brevo_enabled', $on );
}

/**
 * Add J-Life → Reminders (site admins only).
 */
function jlife_challenges_reminders_admin_menu() {
	add_menu_page( 'J-Life', 'J-Life', 'manage_options', JLIFE_CHALLENGES_REMINDERS_PAGE, 'jlife_challenges_reminders_admin_page', 'dashicons-book-alt', 58 );
	// The first submenu item replaces the top-level label, so the menu reads J-Life → Reminders.
	add_submenu_page( JLIFE_CHALLENGES_REMINDERS_PAGE, __( 'Daily reading reminders', 'jlife-challenges' ), __( 'Reminders', 'jlife-challenges' ), 'manage_options', JLIFE_CHALLENGES_REMINDERS_PAGE, 'jlife_challenges_reminders_admin_page' );
}

/**
 * A "Settings" link next to Deactivate on the Plugins screen (site and network).
 *
 * @param string[] $links Action links.
 * @return string[]
 */
function jlife_challenges_reminders_action_links( $links ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return $links;
	}
	$link = '<a href="' . esc_url( jlife_challenges_reminders_admin_url() ) . '">' . esc_html__( 'Settings', 'jlife-challenges' ) . '</a>';
	return array_merge( array( 'jlife-reminders-settings' => $link ), (array) $links );
}

/**
 * Problems an admin should know about before (or while) sending. Pure: every
 * input is passed in.
 *
 * @param array $in Inputs: mode, next_run (0 = not scheduled), now (Unix time), mail_state, brevo_enabled (bool), test_addresses (count), recipients (opted in, all active campaigns), optional daily_limit (0 = none).
 * @return string[] Codes: cron_unscheduled, cron_stale, mail_unconfigured, brevo_disabled, test_no_addresses, over_daily_limit.
 */
function jlife_challenges_reminders_health( array $in ) {
	$out  = array();
	$next = (int) $in['next_run'];
	if ( $next < 1 ) {
		$out[] = 'cron_unscheduled';
	} elseif ( (int) $in['now'] - ( $next - JLIFE_CHALLENGES_REMINDER_TICK_SECONDS ) > JLIFE_CHALLENGES_REMINDER_STALE_SECONDS ) {
		$out[] = 'cron_stale';
	}
	if ( 'ok' !== $in['mail_state'] ) {
		$out[] = 'mail_unconfigured';
	}
	if ( empty( $in['brevo_enabled'] ) ) {
		$out[] = 'brevo_disabled';
	}
	if ( 'test' === $in['mode'] && (int) $in['test_addresses'] < 1 ) {
		$out[] = 'test_no_addresses';
	}
	$limit = isset( $in['daily_limit'] ) ? (int) $in['daily_limit'] : JLIFE_CHALLENGES_REMINDER_DAILY_LIMIT;
	if ( $limit > 0 && (int) $in['recipients'] > $limit ) {
		$out[] = 'over_daily_limit';
	}
	return $out;
}

/**
 * Everything the page shows, gathered once. Counts only.
 *
 * @return array { mode, statuses[], campaigns[], recipients, mail_state, brevo_enabled, test_addresses, next_run, warnings[] }
 */
function jlife_challenges_reminders_admin_overview() {
	$campaigns  = jlife_challenges_reminders_active_campaigns();
	$statuses   = array_map( 'jlife_challenges_reminders_status', $campaigns );
	$recipients = (int) array_sum( wp_list_pluck( $statuses, 'recipients' ) );
	$mode       = jlife_challenges_reminders_mode();
	$overview   = array(
		'mode'           => $mode,
		'campaigns'      => $campaigns,
		'statuses'       => $statuses,
		'recipients'     => $recipients,
		'mail_state'     => jlife_challenges_reminder_mail_state(),
		'brevo_enabled'  => jlife_challenges_reminders_brevo_enabled(),
		'daily_limit'    => jlife_challenges_reminders_daily_limit(),
		'test_addresses' => count( jlife_challenges_reminder_test_recipients() ),
		'next_run'       => (int) wp_next_scheduled( JLIFE_CHALLENGES_REMINDERS_HOOK ),
	);
	return $overview + array( 'warnings' => jlife_challenges_reminders_health( $overview + array( 'now' => time() ) ) );
}

/**
 * Apply a mode change from the page. No output and no redirect, so it can be
 * tested; the admin-post handler turns the result into a response.
 *
 * @param string $method 'GET' or 'POST' (only POST changes anything).
 * @param array  $fields { nonce: string, mode: string, confirm_live: bool }.
 * @return string forbidden|bad_method|bad_nonce|bad_mode|mail_not_ok|brevo_off|confirm_needed|saved
 */
function jlife_challenges_reminders_admin_apply( $method, array $fields ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return 'forbidden';
	}
	if ( 'POST' !== strtoupper( (string) $method ) ) {
		return 'bad_method';
	}
	if ( ! wp_verify_nonce( (string) ( $fields['nonce'] ?? '' ), JLIFE_CHALLENGES_REMINDERS_ACTION ) ) {
		return 'bad_nonce';
	}
	$mode = (string) ( $fields['mode'] ?? '' );
	if ( ! in_array( $mode, JLIFE_CHALLENGES_REMINDER_MODES, true ) ) {
		return 'bad_mode';
	}
	if ( 'live' === $mode ) {
		if ( 'ok' !== jlife_challenges_reminder_mail_state() ) {
			return 'mail_not_ok';
		}
		if ( ! jlife_challenges_reminders_brevo_enabled() ) {
			return 'brevo_off';
		}
		if ( empty( $fields['confirm_live'] ) ) {
			return 'confirm_needed';
		}
	}
	return is_wp_error( jlife_challenges_reminders_set_mode( $mode, get_current_user_id() ) ) ? 'bad_mode' : 'saved';
}

/**
 * The admin-post.php handler: read the form, apply it, redirect back to the page.
 */
function jlife_challenges_reminders_admin_post() {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	// phpcs:disable WordPress.Security.NonceVerification -- verified inside jlife_challenges_reminders_admin_apply().
	$code = jlife_challenges_reminders_admin_apply(
		$method,
		array(
			'nonce'        => isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '',
			'mode'         => isset( $_POST['jl_mode'] ) ? sanitize_key( wp_unslash( $_POST['jl_mode'] ) ) : '',
			'confirm_live' => ! empty( $_POST['jl_confirm_live'] ),
		)
	);
	// phpcs:enable
	if ( in_array( $code, array( 'forbidden', 'bad_method', 'bad_nonce' ), true ) ) {
		wp_die( esc_html__( 'You are not allowed to change the reminder mode.', 'jlife-challenges' ), '', array( 'response' => 403 ) );
	}
	wp_safe_redirect( add_query_arg( 'jl_result', $code, jlife_challenges_reminders_admin_url() ) );
	exit;
}

/**
 * Label for a mode.
 *
 * @param string $mode off|dry_run|test|live.
 * @return string
 */
function jlife_challenges_reminders_mode_label( $mode ) {
	$labels = array(
		'off'     => __( 'Off', 'jlife-challenges' ),
		'dry_run' => __( 'Dry run', 'jlife-challenges' ),
		'test'    => __( 'Test', 'jlife-challenges' ),
		'live'    => __( 'Live', 'jlife-challenges' ),
	);
	return $labels[ $mode ] ?? $labels['off'];
}

/**
 * The sentence for a warning code.
 *
 * @param string $code From jlife_challenges_reminders_health().
 * @param array  $o    Overview.
 * @return string
 */
function jlife_challenges_reminders_warning_text( $code, array $o ) {
	switch ( $code ) {
		case 'cron_unscheduled':
			return __( 'The reminder check is not scheduled, so nothing will be sent. Deactivating and reactivating the plugin schedules it again.', 'jlife-challenges' );
		case 'cron_stale':
			return __( 'The reminder check has not run for more than 15 minutes. Make sure the server cron job that runs WP-Cron every 5 minutes is working.', 'jlife-challenges' );
		case 'mail_unconfigured':
			return __( 'The email route is not ready (its settings are incomplete or blocked), so reminders cannot be sent. See Settings, J-Life email.', 'jlife-challenges' );
		case 'brevo_disabled':
			return __( 'Email delivery has not been verified for reminders. Use Brevo through the existing route, or select FluentSMTP and confirm a real test on Settings, J-Life email, so the one-click unsubscribe is known to work. Do not go live yet.', 'jlife-challenges' );
		case 'test_no_addresses':
			return __( 'Test mode is selected but no test addresses are set up (JLIFE_REMINDER_TEST_RECIPIENTS is empty), so nobody will be emailed.', 'jlife-challenges' );
		case 'over_daily_limit':
			/* translators: 1: number of recipients, 2: this site's daily email limit. */
			return sprintf( __( '%1$d people have asked for reminders, more than the %2$d emails a day this site is set to send. Some emails would not be sent.', 'jlife-challenges' ), (int) $o['recipients'], jlife_challenges_reminders_daily_limit() );
	}
	return '';
}

/**
 * A moment in a campaign's timezone.
 *
 * @param int    $timestamp Unix time.
 * @param string $timezone  IANA timezone.
 * @return string
 */
function jlife_challenges_reminders_admin_when( $timestamp, $timezone ) {
	if ( $timestamp < 1 ) {
		return __( 'Not scheduled', 'jlife-challenges' );
	}
	return wp_date( 'Y-m-d H:i T', $timestamp, new DateTimeZone( '' !== $timezone ? $timezone : 'UTC' ) );
}

/**
 * What the "Who gets reminders" section was asked for (#268). Pure apart from the
 * capability and nonce checks: the caller passes the request in. An email search
 * is a POST with a nonce, so the address never reaches a URL or a log; a GET
 * email is never read. A name search or a page number may be a GET.
 *
 * @param string $method 'GET' or 'POST'.
 * @param array  $in     { nonce: string, email: string, name: string, page: int }.
 * @return array { state: forbidden|all|name|bad_name|bad_nonce|email_found|email_unknown, user_id: int, name: string, page: int }
 */
function jlife_challenges_reminders_who_query( $method, array $in ) {
	$out = array(
		'state'   => 'all',
		'user_id' => 0,
		'name'    => '',
		'page'    => max( 1, (int) ( $in['page'] ?? 1 ) ),
	);
	if ( ! current_user_can( 'manage_options' ) ) {
		$out['state'] = 'forbidden';
		return $out;
	}
	$email = trim( (string) ( $in['email'] ?? '' ) );
	if ( 'POST' === strtoupper( (string) $method ) && '' !== $email ) {
		if ( ! wp_verify_nonce( (string) ( $in['nonce'] ?? '' ), JLIFE_CHALLENGES_REMINDERS_WHO_ACTION ) ) {
			$out['state'] = 'bad_nonce';
			return $out;
		}
		$out['user_id'] = jlife_challenges_reminder_recipients_user_id( $email );
		$out['state']   = $out['user_id'] > 0 ? 'email_found' : 'email_unknown';
		$out['page']    = 1;
		return $out;
	}
	$name = trim( (string) ( $in['name'] ?? '' ) );
	if ( '' !== $name ) {
		if ( false !== strpos( $name, '@' ) ) {
			$out['state'] = 'bad_name';
			return $out;
		}
		$out['state'] = 'name';
		$out['name']  = $name;
	}
	return $out;
}

/**
 * The words for a send status from the report ("failed (send_failed)", "none yet").
 *
 * @param string $today The report's `today` text.
 * @return string
 */
function jlife_challenges_reminders_who_status_text( $today ) {
	$labels = array(
		'queued'    => __( 'Queued', 'jlife-challenges' ),
		'accepted'  => __( 'Accepted', 'jlife-challenges' ),
		'failed'    => __( 'Failed', 'jlife-challenges' ),
		'skipped'   => __( 'Skipped', 'jlife-challenges' ),
		'cancelled' => __( 'Cancelled', 'jlife-challenges' ),
		'none yet'  => __( 'None yet', 'jlife-challenges' ),
	);
	$word   = (string) strtok( (string) $today, ' ' );
	$rest   = (string) substr( (string) $today, strlen( $word ) );
	if ( 'none' === $word ) {
		return $labels['none yet'];
	}
	return isset( $labels[ $word ] ) ? $labels[ $word ] . $rest : (string) $today;
}

/**
 * One section's "reason" cell.
 *
 * @param string $reason The report's reason text.
 * @return string
 */
function jlife_challenges_reminders_who_reason_text( $reason ) {
	if ( 'enrollment not active' === $reason ) {
		return __( 'Enrollment is not active', 'jlife-challenges' );
	}
	if ( 'consent not accepted' === $reason ) {
		return __( 'Consent not accepted', 'jlife-challenges' );
	}
	return (string) $reason;
}

/**
 * A stored UTC time in the campaign's timezone, or a dash.
 *
 * @param string $utc      'Y-m-d H:i:s' in UTC.
 * @param string $timezone IANA timezone.
 * @return string
 */
function jlife_challenges_reminders_who_time( $utc, $timezone ) {
	$stamp = '' !== (string) $utc ? strtotime( $utc . ' UTC' ) : false;
	return $stamp ? jlife_challenges_reminders_admin_when( (int) $stamp, $timezone ) : '—';
}

/**
 * The search forms and, for each active campaign, the three lists (#268). Shows
 * IDs, display names, language, dates and statuses only: no email address (a
 * display name that looks like one is already replaced), reflection text, group
 * name or score. Read-only. Everything printed is escaped.
 *
 * @param array $campaigns Active campaign rows.
 * @param array $query     jlife_challenges_reminders_who_query() result.
 * @return string Escaped HTML, or '' when the viewer may not see it.
 */
function jlife_challenges_reminders_who_html( array $campaigns, array $query ) {
	if ( ! current_user_can( 'manage_options' ) || 'forbidden' === $query['state'] ) {
		return '';
	}
	$page_url = jlife_challenges_reminders_admin_url();
	$html     = '<h2>' . esc_html__( 'Who gets reminders', 'jlife-challenges' ) . '</h2>'
		. '<p>' . esc_html__( 'To check one complaint, search by email or by name. Email addresses are never shown in the lists.', 'jlife-challenges' ) . '</p>'
		. '<form method="post" action="' . esc_url( $page_url ) . '"><p>'
		. wp_nonce_field( JLIFE_CHALLENGES_REMINDERS_WHO_ACTION, 'jl_who_nonce', false, false )
		. '<label for="jl-who-email">' . esc_html__( 'Search by email address', 'jlife-challenges' ) . '</label> '
		. '<input type="email" id="jl-who-email" name="jl_email" value="" autocomplete="off"> '
		. '<button type="submit" class="button">' . esc_html__( 'Search', 'jlife-challenges' ) . '</button></p></form>'
		. '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><p>'
		. '<input type="hidden" name="page" value="' . esc_attr( JLIFE_CHALLENGES_REMINDERS_PAGE ) . '">'
		. '<label for="jl-who-name">' . esc_html__( 'Search by name', 'jlife-challenges' ) . '</label> '
		. '<input type="text" id="jl-who-name" name="jl_name" value="' . esc_attr( $query['name'] ) . '"> '
		. '<button type="submit" class="button">' . esc_html__( 'Search', 'jlife-challenges' ) . '</button></p></form>';

	if ( 'bad_nonce' === $query['state'] ) {
		return $html . '<div class="notice notice-error inline"><p>' . esc_html__( 'The search could not be checked. Reload the page and try again.', 'jlife-challenges' ) . '</p></div>';
	}
	if ( 'bad_name' === $query['state'] ) {
		return $html . '<div class="notice notice-warning inline"><p>' . esc_html__( 'Use the email box to search by email address.', 'jlife-challenges' ) . '</p></div>';
	}
	if ( 'email_unknown' === $query['state'] ) {
		return $html . '<div class="notice notice-warning inline"><p>' . esc_html__( 'No account has the address you entered.', 'jlife-challenges' ) . '</p></div>';
	}
	if ( 'email_found' === $query['state'] ) {
		$html .= '<p><strong>' . esc_html__( 'Results for the address you entered.', 'jlife-challenges' ) . '</strong> <a href="' . esc_url( $page_url ) . '">' . esc_html__( 'Show everyone', 'jlife-challenges' ) . '</a></p>';
	}
	if ( ! $campaigns ) {
		return $html . '<p>' . esc_html__( 'There is no active campaign.', 'jlife-challenges' ) . '</p>';
	}
	foreach ( $campaigns as $campaign ) {
		$html .= jlife_challenges_reminders_who_campaign_html( $campaign, $query );
	}
	return $html;
}

/**
 * One campaign's three lists.
 *
 * @param array $campaign Campaign row.
 * @param array $query    jlife_challenges_reminders_who_query() result.
 * @return string Escaped HTML.
 */
function jlife_challenges_reminders_who_campaign_html( array $campaign, array $query ) {
	$tz     = (string) $campaign['timezone'];
	$report = jlife_challenges_reminder_recipients_report(
		$campaign,
		(int) $query['user_id'],
		array(
			'name'     => $query['name'],
			'per_page' => JLIFE_CHALLENGES_REMINDERS_WHO_PER_PAGE,
			'page'     => $query['page'],
		)
	);
	$titles = array(
		'will_be_emailed'      => __( 'Will be emailed (the next 06:00 send)', 'jlife-challenges' ),
		'opted_in_not_emailed' => __( 'Opted in but not emailed', 'jlife-challenges' ),
		'unsubscribed'         => __( 'Unsubscribed', 'jlife-challenges' ),
	);
	$langs  = array(
		'en_US' => __( 'English', 'jlife-challenges' ),
		'vi'    => __( 'Vietnamese', 'jlife-challenges' ),
	);
	$html   = '<h3>' . esc_html( $report['title'] ) . '</h3>';
	foreach ( $report['sections'] as $section ) {
		$title = $titles[ $section['key'] ] ?? $section['title'];
		$last  = 'unsubscribed' === $section['key'] ? __( 'Opted out', 'jlife-challenges' ) : ( 'will_be_emailed' === $section['key'] ? __( 'Today', 'jlife-challenges' ) : __( 'Reason', 'jlife-challenges' ) );
		$date  = 'unsubscribed' === $section['key'] ? __( 'Opted out', 'jlife-challenges' ) : __( 'Opted in', 'jlife-challenges' );
		$html .= '<h4>' . esc_html( $title ) . '</h4>';
		/* translators: 1: section name, 2: number of people. */
		$html .= '<p>' . esc_html( sprintf( __( 'Total, %1$s: %2$d', 'jlife-challenges' ), $title, (int) $section['count'] ) ) . '</p>';
		if ( ! $section['rows'] ) {
			continue;
		}
		$html .= '<table class="widefat striped" style="max-width:900px"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'User', 'jlife-challenges' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Name', 'jlife-challenges' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Language', 'jlife-challenges' ) . '</th>'
			. '<th scope="col">' . esc_html( $date ) . '</th>';
		if ( 'unsubscribed' !== $section['key'] ) {
			$html .= '<th scope="col">' . esc_html( $last ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $section['rows'] as $row ) {
			$uid   = (int) $row['user_id'];
			$stamp = 'unsubscribed' === $section['key'] ? $row['opted_out_utc'] : $row['opted_in_utc'];
			$html .= '<tr><td><a href="' . esc_url( get_admin_url( get_current_blog_id(), 'user-edit.php?user_id=' . $uid ) ) . '">' . esc_html( (string) $uid ) . '</a></td>'
				. '<td>' . esc_html( jlife_challenges_reminders_who_name_text( (string) $row['display_name'] ) ) . '</td>'
				. '<td>' . esc_html( $langs[ $row['language'] ] ?? (string) $row['language'] ) . '</td>'
				. '<td>' . esc_html( jlife_challenges_reminders_who_time( (string) $stamp, $tz ) ) . '</td>';
			if ( 'will_be_emailed' === $section['key'] ) {
				$html .= '<td>' . esc_html( jlife_challenges_reminders_who_status_text( (string) $row['today'] ) ) . '</td>';
			} elseif ( 'opted_in_not_emailed' === $section['key'] ) {
				$html .= '<td>' . esc_html( jlife_challenges_reminders_who_reason_text( (string) $row['reason'] ) ) . '</td>';
			}
			$html .= '</tr>';
		}
		$html .= '</tbody></table>' . jlife_challenges_reminders_who_pager( $section, $query );
	}
	return $html;
}

/**
 * The report's placeholder names, translated.
 *
 * @param string $name The report's display name.
 * @return string
 */
function jlife_challenges_reminders_who_name_text( $name ) {
	if ( '(no account)' === $name ) {
		return __( '(no account)', 'jlife-challenges' );
	}
	if ( '(no name)' === $name ) {
		return __( '(no name)', 'jlife-challenges' );
	}
	if ( '(name hidden: looks like an email address)' === $name ) {
		return __( '(name hidden: looks like an email address)', 'jlife-challenges' );
	}
	return $name;
}

/**
 * Previous and next links for one section (page number and name search only).
 *
 * @param array $section Report section (page, pages).
 * @param array $query   jlife_challenges_reminders_who_query() result.
 * @return string Escaped HTML, or ''.
 */
function jlife_challenges_reminders_who_pager( array $section, array $query ) {
	if ( (int) $section['pages'] < 2 ) {
		return '';
	}
	$page = (int) $section['page'];
	$base = jlife_challenges_reminders_admin_url();
	if ( '' !== $query['name'] ) {
		$base = add_query_arg( 'jl_name', $query['name'], $base );
	}
	/* translators: 1: current page, 2: number of pages. */
	$html = '<p>' . esc_html( sprintf( __( 'Page %1$d of %2$d', 'jlife-challenges' ), $page, (int) $section['pages'] ) ) . ' ';
	if ( $page > 1 ) {
		$html .= '<a class="button" href="' . esc_url( add_query_arg( 'jl_page', $page - 1, $base ) ) . '">' . esc_html__( 'Previous', 'jlife-challenges' ) . '</a> ';
	}
	if ( $page < (int) $section['pages'] ) {
		$html .= '<a class="button" href="' . esc_url( add_query_arg( 'jl_page', $page + 1, $base ) ) . '">' . esc_html__( 'Next', 'jlife-challenges' ) . '</a>';
	}
	return $html . '</p>';
}

/**
 * The notice shown after a change.
 *
 * @param string $code The jl_result code.
 * @return string Escaped HTML, or ''.
 */
function jlife_challenges_reminders_admin_notice( $code ) {
	if ( 'saved' === $code ) {
		/* translators: %s: the mode now in use. */
		return '<div class="notice notice-success"><p>' . esc_html( sprintf( __( 'Saved. Reminder mode is now: %s.', 'jlife-challenges' ), jlife_challenges_reminders_mode_label( jlife_challenges_reminders_mode() ) ) ) . '</p></div>';
	}
	$errors = array(
		'bad_mode'       => __( 'That mode is not available.', 'jlife-challenges' ),
		'mail_not_ok'    => __( 'Live was not turned on: the mail settings are not ready. Fix the warning on this page first.', 'jlife-challenges' ),
		'brevo_off'      => __( 'Live was not turned on: email delivery has not been verified for reminders.', 'jlife-challenges' ),
		'confirm_needed' => __( 'Live was not turned on: tick the box to confirm first.', 'jlife-challenges' ),
	);
	return isset( $errors[ $code ] ) ? '<div class="notice notice-error"><p>' . esc_html( $errors[ $code ] ) . '</p></div>' : '';
}

/**
 * The page body. Counts only; escapes everything.
 *
 * @param array  $o      jlife_challenges_reminders_admin_overview().
 * @param string $result The jl_result code from the redirect, or ''.
 * @param string $who    The "Who gets reminders" section (already escaped), or ''.
 * @return string Escaped HTML.
 */
function jlife_challenges_reminders_admin_html( array $o, $result = '', $who = '' ) {
	$html  = '<div class="wrap"><h1>' . esc_html__( 'Daily reading reminders', 'jlife-challenges' ) . '</h1>';
	$html .= jlife_challenges_reminders_admin_notice( $result );

	foreach ( $o['warnings'] as $code ) {
		$html .= '<div class="notice notice-warning"><p>' . esc_html( jlife_challenges_reminders_warning_text( $code, $o ) ) . '</p></div>';
	}
	if ( ! $o['warnings'] ) {
		$html .= '<div class="notice notice-info"><p>' . esc_html__( 'No problems found with the reminder check, the mail settings or the recipient count.', 'jlife-challenges' ) . '</p></div>';
	}

	$html .= '<h2>' . esc_html__( 'Status', 'jlife-challenges' ) . '</h2>';
	$html .= '<p>' . esc_html__( 'Current mode:', 'jlife-challenges' ) . ' <strong>' . esc_html( jlife_challenges_reminders_mode_label( $o['mode'] ) ) . '</strong>';
	if ( 'test' === $o['mode'] ) {
		/* translators: %d: number of test addresses. */
		$html .= ' &mdash; ' . esc_html( sprintf( __( 'Test addresses set up: %d', 'jlife-challenges' ), (int) $o['test_addresses'] ) );
	}
	$html .= '</p>';

	if ( ! $o['statuses'] ) {
		$html .= '<p>' . esc_html__( 'There is no active campaign.', 'jlife-challenges' ) . '</p>';
	}
	foreach ( $o['statuses'] as $i => $s ) {
		$tz    = (string) $o['campaigns'][ $i ]['timezone'];
		$html .= '<h3>' . esc_html( $s['title'] ) . '</h3><table class="widefat striped" style="max-width:640px"><tbody>';
		$rows  = array(
			array( __( 'Mode', 'jlife-challenges' ), jlife_challenges_reminders_mode_label( $s['mode'] ) ),
			array( __( 'Recipients who opted in', 'jlife-challenges' ), (string) (int) $s['recipients'] ),
			array( __( 'Campaign day', 'jlife-challenges' ), $s['day'] ? (string) (int) $s['day'] : __( 'Outside the campaign dates', 'jlife-challenges' ) ),
			array( __( 'Queued today', 'jlife-challenges' ), (string) (int) $s['counts']['queued'] ),
			array( __( 'Accepted today', 'jlife-challenges' ), (string) (int) $s['counts']['accepted'] ),
			array( __( 'Failed today', 'jlife-challenges' ), (string) (int) $s['counts']['failed'] ),
			array( __( 'Skipped today', 'jlife-challenges' ), (string) (int) $s['counts']['skipped'] ),
			array( __( 'Send window open now (06:00 to before 12:00 campaign time)', 'jlife-challenges' ), $s['window_open'] ? __( 'Yes', 'jlife-challenges' ) : __( 'No', 'jlife-challenges' ) ),
			array( __( 'Next scheduled check', 'jlife-challenges' ), jlife_challenges_reminders_admin_when( (int) $s['next_run'], $tz ) ),
		);
		foreach ( $rows as $row ) {
			$html .= '<tr><th scope="row">' . esc_html( $row[0] ) . '</th><td>' . esc_html( $row[1] ) . '</td></tr>';
		}
		$html .= '</tbody></table>';
	}

	$html .= '<h2>' . esc_html__( 'Change the mode', 'jlife-challenges' ) . '</h2>'
		. '<p>' . esc_html__( 'Off sends nothing. Dry run builds every message and sends nothing. Test sends only to the test addresses. Live emails everyone who opted in.', 'jlife-challenges' ) . '</p>'
		. '<p>' . esc_html__( 'A dry run or test run uses up that day\'s row for each person. If you switch to Live the same morning, people who were already skipped will not be emailed until tomorrow.', 'jlife-challenges' ) . '</p>'
		. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
		. '<input type="hidden" name="action" value="' . esc_attr( JLIFE_CHALLENGES_REMINDERS_ACTION ) . '">'
		. wp_nonce_field( JLIFE_CHALLENGES_REMINDERS_ACTION, '_wpnonce', true, false )
		. '<p><button type="submit" name="jl_mode" value="off" class="button button-primary">' . esc_html__( 'Turn off', 'jlife-challenges' ) . '</button> '
		. '<button type="submit" name="jl_mode" value="dry_run" class="button">' . esc_html__( 'Dry run', 'jlife-challenges' ) . '</button> '
		. '<button type="submit" name="jl_mode" value="test" class="button">' . esc_html__( 'Test', 'jlife-challenges' ) . '</button></p>';

	$zones = array();
	foreach ( $o['campaigns'] as $campaign ) {
		$zones[ (string) $campaign['timezone'] ] = true;
	}
	$people  = (int) $o['recipients'];
	$confirm = sprintf(
		/* translators: 1: number of people, 2: time zone name(s). */
		_n(
			"Yes, email %1\$d person every morning at 06:00 campaign time (%2\$s). If the send window is already open, today's emails start within a few minutes.",
			"Yes, email %1\$d people every morning at 06:00 campaign time (%2\$s). If the send window is already open, today's emails start within a few minutes.",
			$people,
			'jlife-challenges'
		),
		$people,
		implode( ', ', array_keys( $zones ) )
	);
	$ready = 'ok' === $o['mail_state'] && ! empty( $o['brevo_enabled'] );
	$html .= '<fieldset style="border:1px solid #c3c4c7;padding:8px 16px;max-width:640px"><legend><strong>' . esc_html__( 'Go live', 'jlife-challenges' ) . '</strong></legend>'
		. '<p><label><input type="checkbox" name="jl_confirm_live" value="1"' . ( $ready ? '' : ' disabled' ) . '> ' . esc_html( $confirm ) . '</label></p>'
		. ( $ready ? '' : '<p>' . esc_html__( 'Live is unavailable until the mail settings are ready.', 'jlife-challenges' ) . '</p>' )
		. '<p><button type="submit" name="jl_mode" value="live" class="button"' . ( $ready ? '' : ' disabled' ) . '>' . esc_html__( 'Switch to Live', 'jlife-challenges' ) . '</button></p></fieldset></form>' . $who . '</div>';
	return $html;
}

/**
 * The J-Life → Reminders page.
 */
function jlife_challenges_reminders_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to see this page.', 'jlife-challenges' ), '', array( 'response' => 403 ) );
	}
	$result = isset( $_GET['jl_result'] ) ? sanitize_key( wp_unslash( $_GET['jl_result'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- display only; changes nothing.
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

	// phpcs:disable WordPress.Security.NonceVerification -- the email search is verified inside jlife_challenges_reminders_who_query(); a GET name search or page number only filters a read-only list.
	$query = jlife_challenges_reminders_who_query(
		$method,
		array(
			'nonce' => isset( $_POST['jl_who_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['jl_who_nonce'] ) ) : '',
			'email' => isset( $_POST['jl_email'] ) ? sanitize_text_field( wp_unslash( $_POST['jl_email'] ) ) : '',
			'name'  => isset( $_GET['jl_name'] ) ? sanitize_text_field( wp_unslash( $_GET['jl_name'] ) ) : '',
			'page'  => isset( $_GET['jl_page'] ) ? absint( $_GET['jl_page'] ) : 1,
		)
	);
	// phpcs:enable
	$overview = jlife_challenges_reminders_admin_overview();
	$who      = jlife_challenges_reminders_who_html( $overview['campaigns'], $query );
	echo jlife_challenges_reminders_admin_html( $overview, $result, $who ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped.
}
