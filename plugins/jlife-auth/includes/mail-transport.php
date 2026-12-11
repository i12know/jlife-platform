<?php
/**
 * Optional FluentSMTP route for wp_mail() (#200). Deliberately small.
 *
 * J-Life keeps calling wp_mail(). FluentSMTP owns everything about delivery:
 * connections, credential validation and encryption, provider communication,
 * Reply-To, unsubscribe and plain-text handling, its Email Test. This file only
 * (1) respects which route an administrator selected, (2) refuses to send when
 * that route would silently go somewhere else, and (3) records the real
 * result of each send. It reads no credential, message, recipient or provider
 * response.
 *
 * Existing installations keep the legacy route unless an administrator selects
 * FluentSMTP (Settings, J-Life email).
 *
 * @package jlife-auth
 */

defined( 'ABSPATH' ) || exit;

/**
 * The site that owns the mail configuration, even while another site is switched in.
 *
 * @return int
 */
function jlife_mail_origin_blog_id() {
	global $_wp_switched_stack;
	if ( is_multisite() && ms_is_switched() && ! empty( $_wp_switched_stack ) ) {
		return (int) reset( $_wp_switched_stack );
	}
	return get_current_blog_id();
}

/**
 * Read an option from the site that owns the mail configuration.
 *
 * @param string $name     Option name.
 * @param mixed  $fallback Value when unset.
 * @return mixed
 */
function jlife_mail_origin_option( $name, $fallback = false ) {
	$origin = jlife_mail_origin_blog_id();
	return is_multisite() && get_current_blog_id() !== $origin ? get_blog_option( $origin, $name, $fallback ) : get_option( $name, $fallback );
}

/**
 * The selected route: 'fluentsmtp', or 'legacy' (the default and anything else).
 *
 * @return string
 */
function jlife_mail_transport() {
	return 'fluentsmtp' === jlife_mail_origin_option( 'jlife_mail_transport', '' ) ? 'fluentsmtp' : 'legacy';
}

/**
 * Installer-managed mail mode, when the installer's runtime policy is loaded.
 *
 * 'delegated' (#412) hands the installer's validated message to FluentSMTP. It
 * is neither installer-managed nor a competing transport: delivery then needs
 * the explicitly selected FluentSMTP route and its usual readiness checks.
 *
 * @return string '' when absent, else blocked|capture|smtp|delegated.
 */
function jlife_mail_installer_mode() {
	if ( ! function_exists( 'latoc_operator_mail_policy' ) ) {
		return '';
	}
	$policy = latoc_operator_mail_policy();
	$mode   = is_array( $policy ) && isset( $policy['mode'] ) && is_string( $policy['mode'] ) ? $policy['mode'] : 'blocked';
	return in_array( $mode, array( 'blocked', 'capture', 'smtp', 'delegated' ), true ) ? $mode : 'blocked';
}

/**
 * Whether FluentSMTP is the plugin that actually defines wp_mail().
 *
 * If anything else owns wp_mail(), FluentSMTP never runs and WordPress would
 * fall back to the host's PHP mail. If FluentSMTP owns it, any other J-Life
 * transport that re-enters wp_mail() would be carried by FluentSMTP instead.
 *
 * @return bool
 */
function jlife_mail_fluentsmtp_owns_wp_mail() {
	if ( ! function_exists( 'wp_mail' ) || ! defined( 'FLUENTMAIL_PLUGIN_FILE' ) ) {
		return false;
	}
	try {
		$file = ( new ReflectionFunction( 'wp_mail' ) )->getFileName();
	} catch ( ReflectionException $error ) {
		return false;
	}
	return is_string( $file ) && wp_normalize_path( $file ) === wp_normalize_path( (string) FLUENTMAIL_PLUGIN_FILE );
}

/**
 * Other transports that could carry or alter the same message.
 *
 * @return string[] legacy_brevo|installer_smtp|wp_mail_smtp.
 */
function jlife_mail_competing_transports() {
	$found = array();
	if ( jlife_mail_is_enabled() ) {
		$found[] = 'legacy_brevo';
	}
	if ( 'smtp' === jlife_mail_installer_mode() ) {
		$found[] = 'installer_smtp';
	}
	if ( class_exists( 'WPMailSMTP\\Core', false ) || function_exists( 'wp_mail_smtp' ) ) {
		$found[] = 'wp_mail_smtp';
	}
	return $found;
}

/**
 * Gather the facts the decision needs. FluentSMTP's stored settings are read
 * as stored; nothing is decrypted.
 *
 * @return array
 */
function jlife_mail_fluentsmtp_facts() {
	return array(
		'active'       => defined( 'FLUENTMAIL_PLUGIN_VERSION' ) && function_exists( 'fluentMailSend' ),
		'owns_wp_mail' => jlife_mail_fluentsmtp_owns_wp_mail(),
		'competing'    => jlife_mail_competing_transports(),
		'log_off'      => defined( 'FLUENTMAIL_LOG_OFF' ) && true === FLUENTMAIL_LOG_OFF,
		'settings'     => jlife_mail_origin_option( 'fluentmail-settings', false ),
	);
}

/**
 * Would FluentSMTP's stored settings send somewhere other than the one chosen connection?
 *
 * Only routing is checked. Whether the connection's credentials are valid, and
 * whether it can send, is FluentSMTP's own business (use its Email Test).
 *
 * @param mixed $settings The raw fluentmail-settings option.
 * @return string '' when acceptable, otherwise a reason code.
 */
function jlife_mail_fluentsmtp_connection_problem( $settings ) {
	if ( ! is_array( $settings ) || empty( $settings['connections'] ) || ! is_array( $settings['connections'] ) ) {
		return 'not_configured';
	}
	$connections = $settings['connections'];
	$misc        = isset( $settings['misc'] ) && is_array( $settings['misc'] ) ? $settings['misc'] : array();
	if ( count( $connections ) > 1 || ! empty( $misc['fallback_connection'] ) ) {
		return 'multiple_connections';
	}
	$key = (string) array_key_first( $connections );
	foreach ( isset( $settings['mappings'] ) && is_array( $settings['mappings'] ) ? $settings['mappings'] : array() as $mapped ) {
		if ( (string) $mapped !== $key ) {
			return 'multiple_connections';
		}
	}
	// FluentSMTP simulates when either the stored setting or the constant says so.
	if ( ( isset( $misc['simulate_emails'] ) && 'yes' === $misc['simulate_emails'] ) || ( defined( 'FLUENTMAIL_SIMULATE_EMAILS' ) && FLUENTMAIL_SIMULATE_EMAILS ) ) {
		return 'simulated';
	}
	// No provider means FluentSMTP has no driver and WordPress would fall back to host PHP mail.
	$provider = $connections[ $key ]['provider_settings']['provider'] ?? '';
	if ( ! is_string( $provider ) || '' === $provider ) {
		return 'not_configured';
	}
	return 'default' === $provider ? 'php_mail' : '';
}

/**
 * Decide whether FluentSMTP may carry mail. Pure: every input is passed in.
 *
 * @param array $facts From jlife_mail_fluentsmtp_facts().
 * @return string 'ready' or the first blocking reason code.
 */
function jlife_mail_fluentsmtp_assess( array $facts ) {
	if ( empty( $facts['active'] ) ) {
		return 'plugin_inactive';
	}
	if ( empty( $facts['owns_wp_mail'] ) ) {
		return 'wp_mail_not_owned';
	}
	if ( ! empty( $facts['competing'] ) ) {
		return 'conflicting_transport';
	}
	if ( empty( $facts['log_off'] ) ) {
		return 'log_not_off';
	}
	$problem = jlife_mail_fluentsmtp_connection_problem( $facts['settings'] ?? false );
	return '' === $problem ? 'ready' : $problem;
}

/**
 * Legacy is selected, but FluentSMTP still defines wp_mail() and nothing refuses, so it still carries mail.
 *
 * This is left alone (an installation may rely on an independently configured
 * mail plugin); it is only reported accurately. Deactivate FluentSMTP to roll back.
 *
 * @return bool
 */
function jlife_mail_legacy_overridden() {
	return 'legacy' === jlife_mail_transport() && jlife_mail_fluentsmtp_owns_wp_mail() && 'legacy' === jlife_mail_verdict();
}

/**
 * Legacy is selected, FluentSMTP still defines wp_mail(), and a legacy transport is enabled:
 * ownership of wp_mail() is not delivery, because the conflict guard refuses every message.
 *
 * @return bool
 */
function jlife_mail_legacy_blocked() {
	return 'legacy' === jlife_mail_transport() && 'conflicting_transport' === jlife_mail_verdict();
}

/**
 * What should happen to a message right now.
 *
 * @return string legacy | ready | installer_managed | a blocking reason code.
 */
function jlife_mail_verdict() {
	if ( 'legacy' === jlife_mail_transport() ) {
		// The legacy route re-enters wp_mail(); if FluentSMTP owns it, FluentSMTP
		// would silently carry the message instead of the route that was chosen.
		$legacy = array_intersect( jlife_mail_competing_transports(), array( 'legacy_brevo', 'installer_smtp' ) );
		return $legacy && jlife_mail_fluentsmtp_owns_wp_mail() ? 'conflicting_transport' : 'legacy';
	}
	if ( is_multisite() && ms_is_switched() ) {
		return 'switched_context';
	}
	if ( in_array( jlife_mail_installer_mode(), array( 'blocked', 'capture' ), true ) ) {
		return 'installer_managed';
	}
	return jlife_mail_fluentsmtp_assess( jlife_mail_fluentsmtp_facts() );
}

/**
 * Whether a verdict stops the message here.
 *
 * @param string $verdict From jlife_mail_verdict().
 * @return bool
 */
function jlife_mail_verdict_blocks( $verdict ) {
	return ! in_array( $verdict, array( 'legacy', 'ready', 'installer_managed' ), true );
}

/**
 * Refuse to send when the chosen route cannot be honoured (earliest hook).
 *
 * @param null|bool $pre Earlier short-circuit result.
 * @return null|bool
 */
function jlife_mail_guard_early( $pre ) {
	$verdict = jlife_mail_verdict();
	if ( ! jlife_mail_verdict_blocks( $verdict ) ) {
		return $pre;
	}
	jlife_mail_record_result( 'blocked', $verdict );
	return false;
}
add_filter( 'pre_wp_mail', 'jlife_mail_guard_early', 0, 1 );

/**
 * Last word, after every other pre_wp_mail callback.
 *
 * A later callback cannot clear a refusal or let an installer-managed message
 * fall through. Otherwise the message proceeds untouched: WordPress sends it
 * once, with these guards still registered. The send result is recorded where
 * J-Life calls wp_mail() (jlife_mail_note_send()), because FluentSMTP fires
 * wp_mail_succeeded even when the provider call did not succeed.
 *
 * @param null|bool $pre Result so far.
 * @return null|bool
 */
function jlife_mail_guard_final( $pre ) {
	$verdict = jlife_mail_verdict();
	if ( jlife_mail_verdict_blocks( $verdict ) || ( 'installer_managed' === $verdict && null === $pre ) ) {
		return false;
	}
	return $pre;
}
add_filter( 'pre_wp_mail', 'jlife_mail_guard_final', PHP_INT_MAX, 1 );

/**
 * Record the real result of a J-Life wp_mail() call when the FluentSMTP route carried it.
 *
 * Called by the J-Life code that sends mail, with wp_mail()'s own return value.
 * Refusals are already recorded by the guard, and the legacy route records
 * its own results, so nothing is stored for them here.
 *
 * @param mixed $sent Return value of wp_mail().
 * @return void
 */
function jlife_mail_note_send( $sent ) {
	if ( 'fluentsmtp' === jlife_mail_transport() && 'ready' === jlife_mail_verdict() ) {
		jlife_mail_record_result( true === $sent ? 'accepted' : 'send_failed' );
	}
}

/**
 * Whether mail can go out on the selected route (what reminders and sign-in rely on).
 *
 * @return bool
 */
function jlife_mail_delivery_ready() {
	return 'fluentsmtp' === jlife_mail_transport() ? 'ready' === jlife_mail_verdict() : jlife_mail_is_enabled();
}

/**
 * Whether FluentSMTP is selected but cannot send.
 *
 * @return bool
 */
function jlife_mail_transport_unready() {
	return 'fluentsmtp' === jlife_mail_transport() && 'ready' !== jlife_mail_verdict();
}

/**
 * Plain-language reason labels. Keys are the only values ever stored.
 *
 * @return array<string,string>
 */
function jlife_mail_reasons() {
	return array(
		'switched_context'      => __( 'Mail was requested while another site was switched in, so it was refused.', 'jlife-auth' ),
		'plugin_inactive'       => __( 'FluentSMTP is not active on this site.', 'jlife-auth' ),
		'wp_mail_not_owned'     => __( 'Another plugin or WordPress itself is handling wp_mail(), not FluentSMTP.', 'jlife-auth' ),
		'conflicting_transport' => __( 'Another mail transport is enabled for this site. Turn it off so only one route is used.', 'jlife-auth' ),
		'log_not_off'           => __( 'FLUENTMAIL_LOG_OFF must be set to true in wp-config.php.', 'jlife-auth' ),
		'not_configured'        => __( 'FluentSMTP has no connection yet.', 'jlife-auth' ),
		'multiple_connections'  => __( 'Use exactly one FluentSMTP connection, with no fallback or per-address routing.', 'jlife-auth' ),
		'simulated'             => __( 'FluentSMTP is set to simulate emails, so nothing would be delivered.', 'jlife-auth' ),
		'php_mail'              => __( 'The FluentSMTP connection is the host PHP mail option. Choose Brevo or SMTP.', 'jlife-auth' ),
	);
}

/**
 * Store the route choice.
 *
 * @param string $choice legacy|fluentsmtp.
 * @return string saved|saved_fluentsmtp_active|saved_blocked|bad_choice
 */
function jlife_mail_save_selection( $choice ) {
	if ( 'fluentsmtp' === $choice ) {
		update_option( 'jlife_mail_transport', 'fluentsmtp', false );
		return 'saved';
	}
	if ( 'legacy' === $choice ) {
		delete_option( 'jlife_mail_transport' );
		if ( jlife_mail_legacy_blocked() ) {
			return 'saved_blocked';
		}
		return jlife_mail_legacy_overridden() ? 'saved_fluentsmtp_active' : 'saved';
	}
	return 'bad_choice';
}
