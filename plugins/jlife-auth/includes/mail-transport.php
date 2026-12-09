<?php
/**
 * Provider-neutral mail transport selection and fail-closed readiness (#200).
 *
 * J-Life keeps calling wp_mail(). This file only decides whether the legacy
 * jlife-auth Brevo transport (mail.php) or an external FluentSMTP plugin
 * carries a message, and refuses to send when the chosen route is not ready.
 * Credentials stay in FluentSMTP's own encrypted settings; nothing here reads,
 * copies, stores or logs a credential, recipient, message body or provider
 * response.
 *
 * Existing installations keep the legacy route unless an administrator selects
 * FluentSMTP (admin page) or the site defines JLIFE_MAIL_TRANSPORT.
 *
 * @package jlife-auth
 */

defined( 'ABSPATH' ) || exit;

/** The only FluentSMTP release this integration was reviewed against. */
const JLIFE_MAIL_FLUENTSMTP_VERSION = '2.5.0';

/** FluentSMTP connection types this integration accepts: Brevo API and authenticated SMTP. */
const JLIFE_MAIL_FLUENTSMTP_PROVIDERS = array( 'sendinblue', 'smtp' );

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
 * @param string $name    Option name.
 * @param mixed  $fallback Value when unset.
 * @return mixed
 */
function jlife_mail_origin_option( $name, $fallback = false ) {
	$origin = jlife_mail_origin_blog_id();
	return is_multisite() && get_current_blog_id() !== $origin ? get_blog_option( $origin, $name, $fallback ) : get_option( $name, $fallback );
}

/**
 * The selected route: 'legacy', 'fluentsmtp', or 'invalid' (never guessed).
 *
 * JLIFE_MAIL_TRANSPORT, when defined, locks the choice. Otherwise an
 * administrator's saved choice applies; nothing saved means the legacy route.
 *
 * @return string
 */
function jlife_mail_transport() {
	$value = defined( 'JLIFE_MAIL_TRANSPORT' ) ? JLIFE_MAIL_TRANSPORT : jlife_mail_origin_option( 'jlife_mail_transport', '' );
	if ( '' === $value || false === $value || 'legacy' === $value ) {
		return 'legacy';
	}
	return 'fluentsmtp' === $value ? 'fluentsmtp' : 'invalid';
}

/**
 * Value proving the FluentSMTP choice was made on this installation and site.
 *
 * A cloned database carries the saved choice but not this value, because it is
 * keyed to this installation's address, site IDs and secret salt.
 *
 * @param string $purpose Distinct purpose label.
 * @return string
 */
function jlife_mail_binding_value( $purpose = 'transport' ) {
	$origin = jlife_mail_origin_blog_id();
	return hash_hmac( 'sha256', $purpose . '|' . untrailingslashit( (string) get_home_url( $origin ) ) . '|' . $origin . '|' . get_current_network_id(), wp_salt( 'auth' ) );
}

/**
 * Installer-managed mail mode, when the installer's runtime policy is loaded.
 *
 * @return string '' when absent, else blocked|capture|smtp|other.
 */
function jlife_mail_installer_mode() {
	if ( ! function_exists( 'latoc_operator_mail_policy' ) ) {
		return '';
	}
	$policy = latoc_operator_mail_policy();
	$mode   = is_array( $policy ) && isset( $policy['mode'] ) && is_string( $policy['mode'] ) ? $policy['mode'] : 'blocked';
	return in_array( $mode, array( 'blocked', 'capture', 'smtp' ), true ) ? $mode : 'blocked';
}

/**
 * Whether FluentSMTP is the plugin that actually defines wp_mail().
 *
 * If anything else owns wp_mail(), FluentSMTP never runs and WordPress would
 * fall back to the host's PHP mail.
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
 * Names of other transports that could carry or alter the same message.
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
 * Gather the facts the readiness decision needs. Reads FluentSMTP's stored
 * settings without decrypting anything.
 *
 * @return array
 */
function jlife_mail_fluentsmtp_facts() {
	$stored   = jlife_mail_origin_option( 'jlife_mail_transport_binding', '' );
	$sitewide = (array) get_site_option( 'active_sitewide_plugins', array() );
	return array(
		'active'       => defined( 'FLUENTMAIL_PLUGIN_VERSION' ) && function_exists( 'fluentMailSend' ),
		'version'      => defined( 'FLUENTMAIL_PLUGIN_VERSION' ) ? (string) FLUENTMAIL_PLUGIN_VERSION : '',
		'owns_wp_mail' => jlife_mail_fluentsmtp_owns_wp_mail(),
		'network'      => defined( 'FLUENTMAIL_PLUGIN_FILE' ) && isset( $sitewide[ plugin_basename( (string) FLUENTMAIL_PLUGIN_FILE ) ] ),
		'competing'    => jlife_mail_competing_transports(),
		'log_off'      => defined( 'FLUENTMAIL_LOG_OFF' ) && true === FLUENTMAIL_LOG_OFF,
		'own_keys'     => defined( 'FLUENTMAIL_ENCRYPT_KEY' ) && is_string( FLUENTMAIL_ENCRYPT_KEY ) && '' !== FLUENTMAIL_ENCRYPT_KEY
			&& defined( 'FLUENTMAIL_ENCRYPT_SALT' ) && is_string( FLUENTMAIL_ENCRYPT_SALT ) && '' !== FLUENTMAIL_ENCRYPT_SALT,
		'approved'     => is_string( $stored ) && '' !== $stored && hash_equals( jlife_mail_binding_value(), $stored ),
		'settings'     => jlife_mail_origin_option( 'fluentmail-settings', false ),
	);
}

/**
 * Check FluentSMTP's stored connection against the supported shape.
 *
 * Exactly one connection, Brevo API or authenticated TLS SMTP, a valid sender,
 * encrypted database-stored credentials, and no fallback or simulation.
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
	if ( isset( $misc['simulate_emails'] ) && 'yes' === $misc['simulate_emails'] ) {
		return 'simulated';
	}
	$ps       = isset( $connections[ $key ]['provider_settings'] ) && is_array( $connections[ $key ]['provider_settings'] ) ? $connections[ $key ]['provider_settings'] : array();
	$provider = isset( $ps['provider'] ) && is_string( $ps['provider'] ) ? $ps['provider'] : '';
	if ( ! in_array( $provider, JLIFE_MAIL_FLUENTSMTP_PROVIDERS, true ) ) {
		return 'provider_unsupported';
	}
	$sender = isset( $ps['sender_email'] ) && is_string( $ps['sender_email'] ) ? $ps['sender_email'] : '';
	if ( false === is_email( $sender ) || ( isset( $ps['force_from_email'] ) && 'no' === $ps['force_from_email'] ) ) {
		return 'sender_invalid';
	}
	if ( empty( $settings['use_encrypt'] ) || ( isset( $ps['disable_encryption'] ) && 'yes' === $ps['disable_encryption'] ) || ( isset( $ps['key_store'] ) && 'db' !== $ps['key_store'] ) ) {
		return 'credentials_unprotected';
	}
	if ( 'sendinblue' === $provider ) {
		return empty( $ps['api_key'] ) ? 'credentials_missing' : '';
	}
	foreach ( array( 'host', 'port', 'username', 'password' ) as $field ) {
		if ( empty( $ps[ $field ] ) ) {
			return 'credentials_missing';
		}
	}
	if ( isset( $ps['auth'] ) && 'no' === $ps['auth'] ) {
		return 'credentials_missing';
	}
	return isset( $ps['encryption'] ) && in_array( $ps['encryption'], array( 'ssl', 'tls' ), true ) ? '' : 'insecure_smtp';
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
	if ( JLIFE_MAIL_FLUENTSMTP_VERSION !== ( $facts['version'] ?? '' ) ) {
		return 'version_mismatch';
	}
	if ( empty( $facts['owns_wp_mail'] ) ) {
		return 'wp_mail_not_owned';
	}
	if ( ! empty( $facts['network'] ) ) {
		return 'network_active';
	}
	if ( ! empty( $facts['competing'] ) ) {
		return 'conflicting_transport';
	}
	if ( empty( $facts['log_off'] ) ) {
		return 'log_not_off';
	}
	if ( empty( $facts['own_keys'] ) ) {
		return 'keys_missing';
	}
	if ( empty( $facts['approved'] ) ) {
		return 'not_approved';
	}
	$problem = jlife_mail_fluentsmtp_connection_problem( $facts['settings'] ?? false );
	return '' === $problem ? 'ready' : $problem;
}

/**
 * What should happen to a message right now.
 *
 * @return string legacy | ready | installer_managed | a blocking reason code
 *                (transport_invalid, switched_context, or a readiness reason).
 */
function jlife_mail_verdict() {
	$transport = jlife_mail_transport();
	if ( 'legacy' === $transport ) {
		return 'legacy';
	}
	if ( 'invalid' === $transport ) {
		return 'transport_invalid';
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
 * Refuse to send when the selected route is not ready (earliest hook).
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
 * Reassert the decision after every other pre_wp_mail callback ran, so a later
 * callback cannot clear the refusal or let an installer-managed message fall
 * through to FluentSMTP.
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
 * Record that FluentSMTP accepted a message (status only; no message data).
 *
 * @return void
 */
function jlife_mail_fluentsmtp_succeeded() {
	if ( 'ready' === jlife_mail_verdict() ) {
		jlife_mail_record_result( 'accepted' );
	}
}
add_action( 'wp_mail_succeeded', 'jlife_mail_fluentsmtp_succeeded' );

/**
 * Record a FluentSMTP failure. The error object is ignored on purpose: provider
 * errors can contain recipients, message fragments or credentials.
 *
 * @return void
 */
function jlife_mail_fluentsmtp_failed() {
	if ( 'ready' === jlife_mail_verdict() ) {
		jlife_mail_record_result( 'send_failed' );
	}
}
add_action( 'wp_mail_failed', 'jlife_mail_fluentsmtp_failed' );

/**
 * Fingerprint of the connection an administrator verified for reminders.
 *
 * Built from non-secret fields only, so changing provider or sender invalidates it.
 *
 * @return string '' when FluentSMTP is not the ready route.
 */
function jlife_mail_live_fingerprint() {
	if ( 'ready' !== jlife_mail_verdict() ) {
		return '';
	}
	$settings = jlife_mail_origin_option( 'fluentmail-settings', array() );
	$ps       = (array) reset( $settings['connections'] );
	$ps       = isset( $ps['provider_settings'] ) ? (array) $ps['provider_settings'] : array();
	return hash_hmac( 'sha256', ( $ps['provider'] ?? '' ) . '|' . ( $ps['sender_email'] ?? '' ) . '|' . jlife_mail_binding_value( 'live' ), wp_salt( 'auth' ) );
}

/**
 * Whether reminders may go Live on the selected route. Separate from sign-in
 * readiness: sign-in needs only 'ready'; Live also needs an administrator's
 * confirmation of a real end-to-end test (inbox receipt, one-click unsubscribe).
 *
 * @return bool
 */
function jlife_mail_live_ready() {
	$transport = jlife_mail_transport();
	if ( 'legacy' === $transport ) {
		return jlife_mail_is_enabled();
	}
	$expected = jlife_mail_live_fingerprint();
	$stored   = jlife_mail_origin_option( 'jlife_mail_live_verified', '' );
	return 'fluentsmtp' === $transport && '' !== $expected && is_string( $stored ) && hash_equals( $expected, $stored );
}

/**
 * Whether the selected route is blocked for a configuration reason.
 *
 * @return bool True only when FluentSMTP is selected but not ready.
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
		'transport_invalid'       => __( 'JLIFE_MAIL_TRANSPORT has an unknown value. Use "legacy" or "fluentsmtp".', 'jlife-auth' ),
		'switched_context'        => __( 'Mail was requested while another site was switched in, so it was refused.', 'jlife-auth' ),
		'plugin_inactive'         => __( 'FluentSMTP is not active on this site.', 'jlife-auth' ),
		'version_mismatch'        => __( 'This FluentSMTP version has not been reviewed. Install the pinned version.', 'jlife-auth' ),
		'wp_mail_not_owned'       => __( 'Another plugin or WordPress itself is handling wp_mail(), not FluentSMTP.', 'jlife-auth' ),
		'network_active'          => __( 'FluentSMTP is network-activated. Activate it on this site only.', 'jlife-auth' ),
		'conflicting_transport'   => __( 'Another mail transport is enabled for this site. Turn it off so only one route is used.', 'jlife-auth' ),
		'log_not_off'             => __( 'FLUENTMAIL_LOG_OFF must be set to true in wp-config.php.', 'jlife-auth' ),
		'keys_missing'            => __( 'FLUENTMAIL_ENCRYPT_KEY and FLUENTMAIL_ENCRYPT_SALT must be set in wp-config.php before saving credentials.', 'jlife-auth' ),
		'not_approved'            => __( 'FluentSMTP has not been approved for this installation. Save the selection on this page.', 'jlife-auth' ),
		'not_configured'          => __( 'FluentSMTP has no connection yet.', 'jlife-auth' ),
		'multiple_connections'    => __( 'Use exactly one FluentSMTP connection, with no fallback or per-address routing.', 'jlife-auth' ),
		'simulated'               => __( 'FluentSMTP is set to simulate emails, so nothing would be delivered.', 'jlife-auth' ),
		'provider_unsupported'    => __( 'The FluentSMTP connection must be Brevo (API) or generic SMTP.', 'jlife-auth' ),
		'sender_invalid'          => __( 'The FluentSMTP sender email is missing or invalid, or forced sender is turned off.', 'jlife-auth' ),
		'credentials_unprotected' => __( 'FluentSMTP credentials must be stored in the database with encryption on.', 'jlife-auth' ),
		'credentials_missing'     => __( 'The FluentSMTP connection is missing credentials.', 'jlife-auth' ),
		'insecure_smtp'           => __( 'SMTP must use SSL or TLS.', 'jlife-auth' ),
	);
}

/**
 * Handle the transport selection form: store the choice and its binding.
 *
 * Selecting FluentSMTP is the approval for this installation; selecting the
 * legacy route removes the approval and any reminder confirmation.
 *
 * @param string $choice  legacy|fluentsmtp.
 * @param bool   $confirm Reminder end-to-end test confirmed.
 * @return string saved|locked|bad_choice
 */
function jlife_mail_save_selection( $choice, $confirm ) {
	if ( defined( 'JLIFE_MAIL_TRANSPORT' ) ) {
		return 'locked';
	}
	if ( ! in_array( $choice, array( 'legacy', 'fluentsmtp' ), true ) ) {
		return 'bad_choice';
	}
	if ( 'legacy' === $choice ) {
		delete_option( 'jlife_mail_transport' );
		delete_option( 'jlife_mail_transport_binding' );
		delete_option( 'jlife_mail_live_verified' );
		return 'saved';
	}
	update_option( 'jlife_mail_transport', 'fluentsmtp', false );
	update_option( 'jlife_mail_transport_binding', jlife_mail_binding_value(), false );
	$fingerprint = $confirm ? jlife_mail_live_fingerprint() : '';
	if ( '' !== $fingerprint ) {
		update_option( 'jlife_mail_live_verified', $fingerprint, false );
	} else {
		delete_option( 'jlife_mail_live_verified' );
	}
	return 'saved';
}
