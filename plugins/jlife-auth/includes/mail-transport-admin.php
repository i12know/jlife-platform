<?php
/**
 * Settings → J-Life email: choose the mail route and see whether it is ready.
 *
 * Connections, credentials and test emails stay in FluentSMTP's own screens;
 * this page only selects the route and shows a secret-free status.
 *
 * @package jlife-auth
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the page (site administrators only).
 *
 * @return void
 */
function jlife_mail_admin_menu() {
	add_options_page( __( 'J-Life email', 'jlife-auth' ), __( 'J-Life email', 'jlife-auth' ), 'manage_options', 'jlife-mail', 'jlife_mail_admin_page' );
}
add_action( 'admin_menu', 'jlife_mail_admin_menu' );

/**
 * Save the route selection (nonce- and capability-checked), then return to the page.
 *
 * @return void
 */
function jlife_mail_admin_post() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'jlife-auth' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'jlife_mail_transport' );
	$choice = isset( $_POST['jl_transport'] ) ? sanitize_key( wp_unslash( $_POST['jl_transport'] ) ) : '';
	$result = jlife_mail_save_selection( $choice, ! empty( $_POST['jl_live_verified'] ) );
	wp_safe_redirect( add_query_arg( 'jl_result', $result, admin_url( 'options-general.php?page=jlife-mail' ) ) );
	exit;
}
add_action( 'admin_post_jlife_mail_transport', 'jlife_mail_admin_post' );

/**
 * Plain-language status of the selected route.
 *
 * @return string
 */
function jlife_mail_status_text() {
	$verdict = jlife_mail_verdict();
	$reasons = jlife_mail_reasons();
	if ( 'legacy' === $verdict ) {
		return __( 'Using the existing route (legacy). Nothing has changed for this site.', 'jlife-auth' );
	}
	if ( 'ready' === $verdict ) {
		return __( 'Ready. Sign-in codes, invitations and reminders will be handed to FluentSMTP.', 'jlife-auth' );
	}
	if ( 'installer_managed' === $verdict ) {
		return __( 'This installation controls mail itself (blocked or capture mode); FluentSMTP is not used.', 'jlife-auth' );
	}
	return $reasons[ $verdict ] ?? '';
}

/**
 * The page.
 *
 * @return void
 */
function jlife_mail_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to see this page.', 'jlife-auth' ), '', array( 'response' => 403 ) );
	}
	$result  = isset( $_GET['jl_result'] ) ? sanitize_key( wp_unslash( $_GET['jl_result'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- display only.
	$notices = array(
		'saved'      => __( 'Saved.', 'jlife-auth' ),
		'locked'     => __( 'The route is fixed by JLIFE_MAIL_TRANSPORT in wp-config.php, so it cannot be changed here.', 'jlife-auth' ),
		'bad_choice' => __( 'That choice is not available.', 'jlife-auth' ),
	);
	$current = jlife_mail_transport();
	$locked  = defined( 'JLIFE_MAIL_TRANSPORT' );
	$ready   = 'ready' === jlife_mail_verdict();
	echo '<div class="wrap"><h1>' . esc_html__( 'J-Life email', 'jlife-auth' ) . '</h1>';
	if ( isset( $notices[ $result ] ) ) {
		echo '<div class="notice ' . ( 'saved' === $result ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $notices[ $result ] ) . '</p></div>';
	}
	echo '<p>' . esc_html( jlife_mail_status_text() ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'jlife_mail_transport' );
	echo '<input type="hidden" name="action" value="jlife_mail_transport">';
	echo '<fieldset' . ( $locked ? ' disabled' : '' ) . '><legend class="screen-reader-text">' . esc_html__( 'Email route', 'jlife-auth' ) . '</legend>';
	echo '<p><label><input type="radio" name="jl_transport" value="legacy"' . checked( 'fluentsmtp' !== $current, true, false ) . '> ' . esc_html__( 'Existing route (legacy). Nothing changes.', 'jlife-auth' ) . '</label></p>';
	echo '<p><label><input type="radio" name="jl_transport" value="fluentsmtp"' . checked( 'fluentsmtp', $current, false ) . '> ' . esc_html__( 'FluentSMTP. Brevo or any authenticated SMTP service you configure in FluentSMTP.', 'jlife-auth' ) . '</label></p>';
	echo '<p><label><input type="checkbox" name="jl_live_verified" value="1"' . ( jlife_mail_live_ready() && 'fluentsmtp' === $current ? ' checked' : '' ) . ( $ready ? '' : ' disabled' ) . '> ' . esc_html__( 'I sent a real test through this connection and confirmed it arrived and the unsubscribe link works. (Needed before reminders can go Live.)', 'jlife-auth' ) . '</label></p>';
	echo '</fieldset>';
	if ( ! $locked ) {
		submit_button( __( 'Save', 'jlife-auth' ) );
	}
	echo '</form>';
	echo '<p><a href="' . esc_url( admin_url( 'options-general.php?page=fluent-mail' ) ) . '">' . esc_html__( 'Open FluentSMTP to add the connection, then use its Email Test tab.', 'jlife-auth' ) . '</a></p>';
	echo '<h2>' . esc_html__( 'What FluentSMTP needs', 'jlife-auth' ) . '</h2><ul style="list-style:disc;margin-left:1.5em">';
	foreach (
		array(
			__( 'FluentSMTP version 2.5.0, active on this site only (not network-activated).', 'jlife-auth' ),
			__( 'In wp-config.php: FLUENTMAIL_LOG_OFF = true, plus FLUENTMAIL_ENCRYPT_KEY and FLUENTMAIL_ENCRYPT_SALT set before you save credentials.', 'jlife-auth' ),
			__( 'Exactly one connection: Brevo (API) or SMTP over SSL/TLS, with a valid sender address. No fallback connection and no per-address routing.', 'jlife-auth' ),
			__( 'No other mail plugin or J-Life mail setting turned on for this site.', 'jlife-auth' ),
		) as $line
	) {
		echo '<li>' . esc_html( $line ) . '</li>';
	}
	echo '</ul></div>';
}
