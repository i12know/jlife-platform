<?php
/**
 * Settings → J-Life email: choose the mail route and see its state.
 *
 * Connections, credentials and test emails stay in FluentSMTP's own screens.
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
	wp_safe_redirect( add_query_arg( 'jl_result', jlife_mail_save_selection( $choice ), admin_url( 'options-general.php?page=jlife-mail' ) ) );
	exit;
}
add_action( 'admin_post_jlife_mail_transport', 'jlife_mail_admin_post' );

/**
 * Plain-language state of the selected route.
 *
 * @return string
 */
function jlife_mail_status_text() {
	$verdict = jlife_mail_verdict();
	if ( jlife_mail_legacy_blocked() ) {
		return __( 'The existing route (legacy) is selected, but FluentSMTP is still active, so sending is blocked and no mail is going out. Deactivate FluentSMTP to restore the existing route.', 'jlife-auth' );
	}
	if ( jlife_mail_legacy_overridden() ) {
		return __( 'The existing route (legacy) is selected, but FluentSMTP is still active and is still sending this site\'s mail. Deactivate FluentSMTP to return to the existing route.', 'jlife-auth' );
	}
	if ( 'legacy' === $verdict ) {
		return __( 'Using the existing route (legacy). Nothing has changed for this site.', 'jlife-auth' );
	}
	if ( 'ready' === $verdict ) {
		return __( 'Ready. Sign-in codes, invitations and reminders are handed to FluentSMTP.', 'jlife-auth' );
	}
	if ( 'installer_managed' === $verdict ) {
		return __( 'This installation controls mail itself (blocked or capture mode); FluentSMTP is not used.', 'jlife-auth' );
	}
	return jlife_mail_reasons()[ $verdict ] ?? '';
}

/**
 * The last send attempt, worded so "accepted" is never read as "delivered".
 *
 * @return string
 */
function jlife_mail_last_attempt_text() {
	$health = get_option( 'jlife_mail_health', array() );
	$at     = isset( $health['at'] ) ? (string) $health['at'] : '';
	switch ( $health['result'] ?? '' ) {
		case 'accepted':
			/* translators: %s: date and time. */
			return sprintf( __( 'Last attempt: the email service accepted a message (%s). That is not proof it reached the inbox.', 'jlife-auth' ), $at );
		case 'send_failed':
			/* translators: %s: date and time. */
			return sprintf( __( 'Last attempt: sending failed (%s).', 'jlife-auth' ), $at );
		case 'blocked':
			/* translators: %s: date and time. */
			return sprintf( __( 'Last attempt: a message was refused (%s).', 'jlife-auth' ), $at );
	}
	return '';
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
	$current = jlife_mail_transport();
	echo '<div class="wrap"><h1>' . esc_html__( 'J-Life email', 'jlife-auth' ) . '</h1>';
	if ( 'saved' === $result ) {
		echo '<div class="notice notice-success"><p>' . esc_html__( 'Saved.', 'jlife-auth' ) . '</p></div>';
	}
	if ( 'saved_blocked' === $result ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Saved, but sending is blocked: FluentSMTP is still active alongside the existing route, so no mail goes out until FluentSMTP is deactivated.', 'jlife-auth' ) . '</p></div>';
	}
	if ( 'saved_fluentsmtp_active' === $result ) {
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Saved, but FluentSMTP is still active and still sends this site\'s mail until it is deactivated.', 'jlife-auth' ) . '</p></div>';
	}
	echo '<p>' . esc_html( jlife_mail_status_text() ) . '</p>';
	$last = jlife_mail_last_attempt_text();
	if ( '' !== $last ) {
		echo '<p>' . esc_html( $last ) . '</p>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'jlife_mail_transport' );
	echo '<input type="hidden" name="action" value="jlife_mail_transport">';
	echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Email route', 'jlife-auth' ) . '</legend>';
	echo '<p><label><input type="radio" name="jl_transport" value="legacy"' . checked( 'legacy', $current, false ) . '> ' . esc_html__( 'Existing route (legacy). Nothing changes.', 'jlife-auth' ) . '</label></p>';
	echo '<p><label><input type="radio" name="jl_transport" value="fluentsmtp"' . checked( 'fluentsmtp', $current, false ) . '> ' . esc_html__( 'FluentSMTP. Brevo or any authenticated SMTP service you configure in FluentSMTP.', 'jlife-auth' ) . '</label></p>';
	echo '</fieldset>';
	submit_button( __( 'Save', 'jlife-auth' ) );
	echo '</form>';
	echo '<p><a href="' . esc_url( admin_url( 'options-general.php?page=fluent-mail' ) ) . '">' . esc_html__( 'Open FluentSMTP to add the connection and send its Email Test.', 'jlife-auth' ) . '</a></p>';
	echo '<h2>' . esc_html__( 'What J-Life needs from FluentSMTP', 'jlife-auth' ) . '</h2><ul style="list-style:disc;margin-left:1.5em">';
	foreach (
		array(
			__( 'In wp-config.php: FLUENTMAIL_LOG_OFF = true, so message content is not logged.', 'jlife-auth' ),
			__( 'Exactly one connection (Brevo or SMTP), with no fallback connection and no per-address routing.', 'jlife-auth' ),
			__( 'No other mail plugin or J-Life mail setting turned on for this site.', 'jlife-auth' ),
		) as $line
	) {
		echo '<li>' . esc_html( $line ) . '</li>';
	}
	echo '</ul></div>';
}
