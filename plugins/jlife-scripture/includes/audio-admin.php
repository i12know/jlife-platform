<?php
/**
 * Scripture audio access on J-Life → Scripture (#289): Off, Selected testers or
 * All enrolled participants (beta), and the testers. The Bible Brain key has
 * its own form since #402 (includes/credentials.php).
 *
 * - Who: super admins on multisite, administrators on a single site. POST only,
 *   with a nonce. Other site admins see the status.
 * - Storage: one option, not autoloaded, encrypted as provider keys are. It
 *   still carries a copy of the Bible Brain key, kept in step by the key's
 *   form, so the version before #402 keeps working after a rollback. Copied to
 *   another site or database, or after the salts change, it cannot be read:
 *   audio is off until saved again.
 * - JLIFE_SCRIPTURE_AUDIO_USERS, when defined, wins (testers from the server
 *   configuration).
 *
 * @package jlife-scripture
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_SCRIPTURE_AUDIO_OPTION = 'jlife_scripture_audio_settings';
const JLIFE_SCRIPTURE_AUDIO_ACTION = 'jlife_scripture_audio';

add_filter( 'jlife_challenges_scripture_sections', 'jlife_scripture_audio_admin_section' );
add_action( 'admin_post_' . JLIFE_SCRIPTURE_AUDIO_ACTION, 'jlife_scripture_audio_admin_post' );

/**
 * Clean a key. Kept for callers from before #402.
 *
 * @param mixed $text Key as given.
 * @return string
 */
function jlife_scripture_audio_real_key( $text ) {
	return jlife_scripture_credential_clean( $text );
}

/**
 * The encryption key for saved settings. Kept for callers from before #402.
 *
 * @return string
 */
function jlife_scripture_audio_seal_key() {
	return jlife_scripture_credential_seal_key();
}

/**
 * What the saved settings belong to: this address, site and database.
 *
 * @return string
 */
function jlife_scripture_audio_seal_site() {
	return jlife_scripture_credential_seal_site( 'jlife-scripture-audio' );
}

/**
 * The audio settings saved on the page.
 *
 * @return array { state: none|unreadable|ok, key: string (the rollback copy), on: bool, mode: off|testers|all, users: int[] }
 */
function jlife_scripture_audio_saved() {
	$out   = array(
		'state' => 'none',
		'key'   => '',
		'on'    => false,
		'mode'  => 'off',
		'users' => array(),
	);
	$value = get_option( JLIFE_SCRIPTURE_AUDIO_OPTION, '' );
	if ( '' === $value ) {
		return $out;
	}
	$out['state'] = 'unreadable';
	$json         = jlife_scripture_credential_open( $value, 'jlife-scripture-audio' );
	$data         = is_string( $json ) ? json_decode( $json, true ) : null;
	if ( ! is_array( $data ) ) {
		return $out;
	}
	// Saved before there were modes: on meant the testers.
	$mode = $data['mode'] ?? ( true === ( $data['on'] ?? false ) ? 'testers' : 'off' );
	$mode = in_array( $mode, array( 'testers', 'all' ), true ) ? $mode : 'off';
	return array(
		'state' => 'ok',
		'key'   => jlife_scripture_credential_clean( $data['key'] ?? '' ),
		'on'    => 'off' !== $mode,
		'mode'  => $mode,
		'users' => array_values( array_filter( array_map( 'intval', (array) ( $data['users'] ?? array() ) ), static fn( $id ) => $id > 0 ) ),
	);
}

/**
 * Save the settings, encrypted. Never in plain text.
 *
 * @param string      $key   The Bible Brain key's rollback copy, or ''.
 * @param bool        $on    Audio on (for the testers, unless $mode says).
 * @param int[]       $users Testers, kept whatever the mode.
 * @param string|null $mode  off|testers|all.
 * @return bool
 */
function jlife_scripture_audio_store( $key, $on, $users, $mode = null ) {
	$mode  = $mode ?? ( $on ? 'testers' : 'off' );
	$value = jlife_scripture_credential_seal(
		(string) wp_json_encode(
			array(
				'key'   => $key,
				'on'    => 'off' !== $mode,
				'mode'  => $mode,
				'users' => $users,
			)
		),
		'jlife-scripture-audio'
	);
	if ( null === $value || ! ( update_option( JLIFE_SCRIPTURE_AUDIO_OPTION, $value, false ) || get_option( JLIFE_SCRIPTURE_AUDIO_OPTION ) === $value ) ) {
		return false;
	}
	jlife_scripture_credential_synced();
	return true;
}

/**
 * May the signed-in person change these settings?
 *
 * @return bool
 */
function jlife_scripture_audio_can_manage() {
	return jlife_scripture_credential_can_manage();
}

/**
 * People who can be chosen as testers: active participants, from jlife-challenges.
 *
 * @return array User ID => name.
 */
function jlife_scripture_audio_people() {
	return jlife_scripture_audio_can_manage() ? (array) apply_filters( 'jlife_scripture_audio_people', array() ) : array();
}

/**
 * Apply the submitted audio access form.
 *
 * @param string $method Request method.
 * @param array  $fields { nonce, do: save, mode: off|testers|all (or on: bool), users: int[] }.
 * @return string Result code; see jlife_scripture_audio_admin_notice().
 */
function jlife_scripture_audio_admin_apply( $method, array $fields ) {
	if ( ! jlife_scripture_audio_can_manage() || 'POST' !== $method || ! wp_verify_nonce( (string) ( $fields['nonce'] ?? '' ), JLIFE_SCRIPTURE_AUDIO_ACTION )
		|| 'save' !== (string) ( $fields['do'] ?? '' ) || defined( 'JLIFE_SCRIPTURE_AUDIO_USERS' ) ) {
		return 'forbidden';
	}
	$saved = jlife_scripture_audio_saved();
	$mode  = (string) ( $fields['mode'] ?? ( empty( $fields['on'] ) ? 'off' : 'testers' ) );
	if ( ! in_array( $mode, array( 'off', 'testers', 'all' ), true ) ) {
		return 'forbidden';
	}
	$known = array_merge( $saved['users'], array_map( 'intval', array_keys( jlife_scripture_audio_people() ) ) );
	$users = array_values( array_intersect( array_unique( array_map( 'intval', (array) ( $fields['users'] ?? array() ) ) ), $known ) );
	if ( 'off' !== $mode && '' === jlife_scripture_audio_key() ) {
		return 'need_key';
	}
	if ( 'testers' === $mode && ! $users ) {
		return 'need_testers';
	}
	// The rollback copy follows the key's own form.
	$page = jlife_scripture_credential_saved( 'biblebrain' )['key'];
	if ( ! jlife_scripture_audio_store( '' !== $page ? $page : $saved['key'], 'off' !== $mode, $users, $mode ) ) {
		return 'not_saved';
	}
	jlife_scripture_audio_audit( $mode, count( $users ) );
	return 'saved';
}

/**
 * One audit row: who may listen, how many testers.
 *
 * @param string $mode  off|testers|all.
 * @param int    $count Number of testers.
 */
function jlife_scripture_audio_audit( $mode, $count ) {
	if ( function_exists( 'jlife_challenges_audit' ) ) {
		jlife_challenges_audit(
			get_current_user_id(),
			'scripture_audio_settings',
			'system',
			0,
			0,
			array(
				'on'      => 'off' !== $mode,
				'mode'    => $mode,
				'testers' => $count,
			)
		);
	}
}

/**
 * One small read-only request with the key in use: a recording's notice.
 *
 * @return string test_ok|test_failed|need_key
 */
function jlife_scripture_audio_test_connection() {
	if ( '' === jlife_scripture_audio_key() ) {
		return 'need_key';
	}
	try {
		$source = jlife_scripture_audio_source();
		foreach ( (array) ( jlife_scripture_audio_config()['editions'] ?? array() ) as $e ) {
			$edition = jlife_scripture_audio_edition( (string) ( $e['bible'] ?? '' ) );
			if ( $source && $edition ) {
				$notice = $source->copyright( $edition );
				return is_string( $notice ) && '' !== trim( $notice ) ? 'test_ok' : 'test_failed';
			}
		}
	} catch ( Throwable $e ) {
		// Dropped unread, as in jlife_scripture_audio_rest(): it could hold the request URL, which has the key.
		return 'test_failed';
	}
	return 'test_failed';
}

/**
 * The admin-post.php handler: read the form, apply it, go back to the page.
 */
function jlife_scripture_audio_admin_post() {
	// phpcs:disable WordPress.Security.NonceVerification -- verified inside jlife_scripture_audio_admin_apply().
	$code = jlife_scripture_audio_admin_apply(
		isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET',
		array(
			'nonce' => isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '',
			'do'    => isset( $_POST['jls_do'] ) ? sanitize_key( wp_unslash( $_POST['jls_do'] ) ) : '',
			'mode'  => isset( $_POST['jls_mode'] ) ? sanitize_key( wp_unslash( $_POST['jls_mode'] ) ) : 'off',
			'users' => isset( $_POST['jls_users'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['jls_users'] ) ) : array(),
		)
	);
	// phpcs:enable
	if ( 'forbidden' === $code ) {
		wp_die( esc_html__( 'You are not allowed to change the Scripture audio settings.', 'jlife-scripture' ), '', array( 'response' => 403 ) );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=jlife-scripture&jls_result=' . $code . '#jls-audio' ) );
	exit;
}

/**
 * The message for a result code.
 *
 * @param string $code Result code.
 * @return string HTML, or '' for an unknown code.
 */
function jlife_scripture_audio_admin_notice( $code ) {
	$messages = array(
		'saved'        => __( 'Scripture audio settings saved.', 'jlife-scripture' ),
		'need_key'     => __( 'Nothing was changed: set a Bible Brain key first.', 'jlife-scripture' ),
		'need_testers' => __( 'Nothing was saved: choose at least one tester before turning audio on for testers.', 'jlife-scripture' ),
		'not_saved'    => __( 'Nothing was saved: this server could not store the settings securely.', 'jlife-scripture' ),
	);
	if ( ! isset( $messages[ $code ] ) ) {
		return '';
	}
	$good = 'saved' === $code;
	return '<div class="notice inline ' . ( $good ? 'notice-success' : 'notice-error' ) . '" role="' . ( $good ? 'status' : 'alert' ) . '"><p>' . esc_html( $messages[ $code ] ) . '</p></div>';
}

/**
 * The audio access section of J-Life → Scripture. Escapes everything.
 *
 * @param string $html Sections so far.
 * @return string
 */
function jlife_scripture_audio_admin_section( $html ) {
	$saved      = jlife_scripture_audio_saved();
	$host_users = defined( 'JLIFE_SCRIPTURE_AUDIO_USERS' );
	$base_users = $host_users ? (array) constant( 'JLIFE_SCRIPTURE_AUDIO_USERS' ) : ( $saved['on'] ? $saved['users'] : array() );
	$base_mode  = $host_users ? 'testers' : $saved['mode'];
	$users      = jlife_scripture_audio_users();
	$mode       = jlife_scripture_audio_mode();
	if ( array_map( 'intval', array_values( $base_users ) ) !== $users || $base_mode !== $mode ) {
		$from = __( 'set by code on this server', 'jlife-scripture' );
	} else {
		$from = $host_users ? __( 'from the server configuration', 'jlife-scripture' ) : __( 'from this page', 'jlife-scripture' );
	}
	if ( 'all' === $mode ) {
		/* translators: %s: where the setting comes from, such as "from this page". */
		$audio = sprintf( __( 'On for all enrolled participants (beta), %s', 'jlife-scripture' ), $from );
	} else {
		/* translators: 1: number of testers, 2: where the list comes from, such as "from this page". */
		$audio = $users ? sprintf( __( 'On for testers: %1$d, %2$s', 'jlife-scripture' ), count( $users ), $from ) : __( 'Off', 'jlife-scripture' );
	}
	if ( '' === jlife_scripture_audio_key() && ( 'all' === $mode || $users ) ) {
		$audio .= ' ' . __( '(no Bible Brain key, so nothing plays)', 'jlife-scripture' );
	}
	$html .= '<h2 id="jls-audio">' . esc_html__( 'Scripture audio access', 'jlife-scripture' ) . '</h2>';
	// phpcs:ignore WordPress.Security.NonceVerification -- picks a fixed message only.
	$html .= isset( $_GET['jls_provider'] ) ? '' : jlife_scripture_audio_admin_notice( isset( $_GET['jls_result'] ) ? sanitize_key( wp_unslash( $_GET['jls_result'] ) ) : '' );
	if ( 'unreadable' === $saved['state'] ) {
		$html .= '<div class="notice notice-warning inline"><p>' . esc_html__( 'The saved audio settings cannot be read here, so they are not used. This happens after a restore, a copy to another site, or a change of the security keys in the server configuration. Choose the settings again.', 'jlife-scripture' ) . '</p></div>';
	}
	$html .= '<table class="widefat striped" style="max-width:640px"><tbody><tr><th scope="row">' . esc_html__( 'Audio', 'jlife-scripture' ) . '</th><td>' . esc_html( $audio ) . '</td></tr></tbody></table>'
		. '<p class="description">' . esc_html__( 'Which recordings can play is set by the recordings list that ships with the plugin; each needs its own permission. These settings only decide who may listen.', 'jlife-scripture' ) . '</p>';
	if ( ! jlife_scripture_audio_can_manage() ) {
		return $html . '<p>' . esc_html__( 'Only a network administrator can change these settings.', 'jlife-scripture' ) . '</p>';
	}
	if ( $host_users ) {
		return $html . '<p>' . esc_html__( 'The testers are set in the server configuration.', 'jlife-scripture' ) . '</p>';
	}
	if ( '' === jlife_scripture_credential_seal_key() ) {
		return $html;
	}
	$people = jlife_scripture_audio_people();
	$modes  = array(
		'off'     => __( 'Off', 'jlife-scripture' ),
		'testers' => __( 'Selected testers only', 'jlife-scripture' ),
		'all'     => __( 'All enrolled participants (beta)', 'jlife-scripture' ),
	);
	$html  .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" autocomplete="off">'
		. '<input type="hidden" name="action" value="' . esc_attr( JLIFE_SCRIPTURE_AUDIO_ACTION ) . '">'
		. wp_nonce_field( JLIFE_SCRIPTURE_AUDIO_ACTION, '_wpnonce', true, false )
		. '<table class="form-table" role="presentation"><tbody>'
		. '<tr><th scope="row">' . esc_html__( 'Scripture audio', 'jlife-scripture' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Scripture audio', 'jlife-scripture' ) . '</legend>';
	foreach ( $modes as $value => $label ) {
		$html .= '<label><input type="radio" name="jls_mode" value="' . esc_attr( $value ) . '"' . checked( $saved['mode'], $value, false ) . '> ' . esc_html( $label ) . '</label><br>';
	}
	$html .= '<p class="description">' . esc_html__( 'All enrolled participants: everyone signed in with an active enrollment in a campaign that is not closed, including people who join later. The testers below keep access too, and stay listed whichever choice is saved.', 'jlife-scripture' ) . '</p></fieldset></td></tr>'
		. '<tr><th scope="row">' . esc_html__( 'Testers', 'jlife-scripture' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Testers', 'jlife-scripture' ) . '</legend>';
	foreach ( $saved['users'] as $id ) {
		$html .= '<label><input type="checkbox" name="jls_users[]" value="' . $id . '" checked> ' . esc_html( ( $people[ $id ] ?? __( 'Not an active participant', 'jlife-scripture' ) ) . " (#{$id})" ) . '</label><br>';
	}
	$html .= '<label for="jls-add">' . esc_html__( 'Add a participant:', 'jlife-scripture' ) . '</label> <select id="jls-add" name="jls_users[]"><option value="0">' . esc_html__( 'Choose…', 'jlife-scripture' ) . '</option>';
	foreach ( array_diff_key( $people, array_flip( $saved['users'] ) ) as $id => $name ) {
		$html .= '<option value="' . (int) $id . '">' . esc_html( $name . ' (#' . (int) $id . ')' ) . '</option>';
	}
	$html .= '</select><p class="description">' . esc_html__( 'Untick someone to remove them. Save to add more than one.', 'jlife-scripture' ) . '</p></fieldset></td></tr></tbody></table>'
		. '<p class="submit"><button class="button button-primary" name="jls_do" value="save">' . esc_html__( 'Save audio settings', 'jlife-scripture' ) . '</button></p></form>';
	return $html;
}
