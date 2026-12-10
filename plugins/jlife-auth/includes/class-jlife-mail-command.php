<?php
/**
 * Operational mail checks that never display credentials or send a message.
 *
 * @package jlife-auth
 */

defined( 'ABSPATH' ) || exit;

/**
 * Inspect mail configuration and encrypted SMTP reachability.
 */
class Jlife_Mail_Command {
	/**
	 * Show configuration and the last operational outcome, without secrets.
	 *
	 * @return void
	 */
	public function status() {
		$status = array( 'transport' => jlife_mail_transport() );
		if ( 'fluentsmtp' === $status['transport'] ) {
			// FluentSMTP holds the connection and credentials; only whether J-Life will hand mail to it.
			$verdict         = jlife_mail_verdict();
			$status['ready'] = 'ready' === $verdict;
			$status['state'] = $verdict;
		} else {
			$status += array(
				'provider'                 => 'brevo',
				'enabled_here'             => jlife_mail_is_enabled(),
				'configured'               => jlife_mail_is_configured(),
				'private_config'           => defined( 'JLIFE_MAIL_CONFIG_LOADED' ) && JLIFE_MAIL_CONFIG_LOADED,
				// Legacy is selected but FluentSMTP still defines wp_mail(): either it still carries
				// mail, or the conflict guard blocks all delivery. Ownership is not delivery.
				'fluentsmtp_still_sending' => jlife_mail_legacy_overridden(),
				'delivery_blocked'         => jlife_mail_legacy_blocked(),
			);
		}
		// "accepted" means wp_mail() returned success, not that an inbox received the message.
		$status['last_attempt'] = get_option( 'jlife_mail_health', array() );
		WP_CLI::line( wp_json_encode( $status ) );
	}

	/**
	 * Test verified TLS to Brevo port 465. Does not authenticate or send email.
	 *
	 * @return void
	 */
	public function probe() {
		if ( 'fluentsmtp' === jlife_mail_transport() ) {
			WP_CLI::error( 'Not applicable: FluentSMTP is selected. Use the Email Test in FluentSMTP itself.' );
		}
		$context = stream_context_create(
			array(
				'ssl' => array(
					'verify_peer'       => true,
					'verify_peer_name'  => true,
					'allow_self_signed' => false,
					'peer_name'         => 'smtp-relay.brevo.com',
				),
			)
		);
		// CLI-only reachability check. Error text is intentionally never displayed.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_stream_socket_client, WordPress.PHP.NoSilencedErrors.Discouraged
		$socket = @stream_socket_client( 'ssl://smtp-relay.brevo.com:465', $errno, $error, 10, STREAM_CLIENT_CONNECT, $context );
		if ( false === $socket ) {
			WP_CLI::error( 'Brevo TLS connection failed. Check outbound port 465 and the host CA trust store. No message was sent.' );
		}
		stream_set_timeout( $socket, 10 );
		$banner = fgets( $socket, 512 );
		fwrite( $socket, "QUIT\r\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- SMTP socket, not a file.
		fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- SMTP socket.
		if ( ! is_string( $banner ) || 0 !== strpos( $banner, '220' ) ) {
			WP_CLI::error( 'TLS connected but the SMTP greeting was not ready. No message was sent.' );
		}
		WP_CLI::success( 'Brevo port 465 and certificate verification passed. Authentication and inbox delivery still need a real test.' );
	}
}
