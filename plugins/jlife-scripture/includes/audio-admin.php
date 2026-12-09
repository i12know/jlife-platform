<?php
/**
 * Bible Brain settings on J-Life → Scripture (#289): the API key, audio on or
 * off, the testers, and a connection test.
 *
 * - Who: super admins on multisite, administrators on a single site. POST only,
 *   with a nonce. Other site admins see the status.
 * - Storage: one option, not autoloaded, holding everything encrypted
 *   (XChaCha20-Poly1305, the cipher invite-secret.php uses). The encryption key
 *   is derived from this host's SECURE_AUTH_KEY and SECURE_AUTH_SALT constants,
 *   which are not in the database. Not from JLIFE_INVITE_KEY: sites made by the
 *   LATOC installer have none. Without usable constants nothing can be saved.
 * - The saved value also names its site address, site ID and database. In a
 *   copied database, or after the salts change, it cannot be read: audio is off
 *   and the key must be entered again.
 * - The saved key is never sent to a browser, logged or audited.
 * - JLIFE_BIBLEBRAIN_KEY and JLIFE_SCRIPTURE_AUDIO_USERS, when defined, win.
 *
 * @package jlife-scripture
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_SCRIPTURE_AUDIO_OPTION = 'jlife_scripture_audio_settings';
const JLIFE_SCRIPTURE_AUDIO_ACTION = 'jlife_scripture_audio';

add_filter( 'jlife_challenges_scripture_sections', 'jlife_scripture_audio_admin_section' );
add_action( 'admin_post_' . JLIFE_SCRIPTURE_AUDIO_ACTION, 'jlife_scripture_audio_admin_post' );

/**
 * Clean a typed or stored key. The one rule for saving, reading back and
 * turning audio on: no spaces around it, printable characters, and not the
 * made-up "MARKER-" key of the QA fixture.
 *
 * @param mixed $text Key as given.
 * @return string The key to use, or '' when it cannot be one.
 */
function jlife_scripture_audio_real_key( $text ) {
	$key = is_string( $text ) ? trim( $text ) : '';
	return preg_match( '/^(?!MARKER-)[!-~]{1,200}$/iD', $key ) ? $key : '';
}

/**
 * The encryption key for the saved settings. Reads the constants themselves:
 * wp_salt() would fall back to values kept in the database.
 *
 * @return string 32 bytes, or '' when this host cannot store settings safely.
 */
function jlife_scripture_audio_seal_key() {
	$parts = array();
	foreach ( array( 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT' ) as $name ) {
		$parts[] = defined( $name ) ? (string) constant( $name ) : '';
	}
	/**
	 * Filters the two host secrets. For tests only.
	 *
	 * @param string[] $parts SECURE_AUTH_KEY and SECURE_AUTH_SALT.
	 */
	$parts = array_map( 'strval', array_values( (array) apply_filters( 'jlife_scripture_audio_host_secrets', $parts ) ) );
	// WordPress's sample text is shorter than 32 characters and the same in both.
	if ( 2 !== count( $parts ) || strlen( $parts[0] ) < 32 || strlen( $parts[1] ) < 32 || $parts[0] === $parts[1]
		|| ! function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ) {
		return '';
	}
	return hash_hkdf( 'sha256', $parts[0] . $parts[1], 32, 'jlife-scripture-audio-v1' );
}

/**
 * What the saved settings belong to: this address, site and database.
 *
 * @return string
 */
function jlife_scripture_audio_seal_site() {
	global $wpdb;
	return 'jlife-scripture-audio|' . wp_json_encode( array( untrailingslashit( (string) get_option( 'home' ) ), get_current_blog_id(), (string) constant( 'DB_NAME' ), $wpdb->base_prefix ) );
}

/**
 * The settings saved on the page.
 *
 * @return array { state: none|unreadable|ok, key: string, on: bool, mode: off|testers|all, users: int[] }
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
	$seal         = jlife_scripture_audio_seal_key();
	$raw          = is_string( $value ) && 0 === strpos( $value, 'v1:' ) ? base64_decode( substr( $value, 3 ), true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage format.
	if ( '' === $seal || false === $raw || strlen( $raw ) <= 40 ) {
		return $out;
	}
	try {
		$json = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, 24 ), jlife_scripture_audio_seal_site(), substr( $raw, 0, 24 ), $seal );
	} catch ( Throwable $e ) {
		return $out;
	}
	$data = is_string( $json ) ? json_decode( $json, true ) : null;
	if ( ! is_array( $data ) ) {
		return $out;
	}
	// Saved before there were modes: on meant the testers.
	$mode = $data['mode'] ?? ( true === ( $data['on'] ?? false ) ? 'testers' : 'off' );
	$mode = in_array( $mode, array( 'testers', 'all' ), true ) ? $mode : 'off';
	return array(
		'state' => 'ok',
		'key'   => jlife_scripture_audio_real_key( $data['key'] ?? '' ),
		'on'    => 'off' !== $mode,
		'mode'  => $mode,
		'users' => array_values( array_filter( array_map( 'intval', (array) ( $data['users'] ?? array() ) ), static fn( $id ) => $id > 0 ) ),
	);
}

/**
 * Save the settings, encrypted. Never in plain text.
 *
 * @param string      $key   Cleaned key, or ''.
 * @param bool        $on    Audio on (for the testers, unless $mode says).
 * @param int[]       $users Testers, kept whatever the mode.
 * @param string|null $mode  off|testers|all.
 * @return bool
 */
function jlife_scripture_audio_store( $key, $on, $users, $mode = null ) {
	$mode = $mode ?? ( $on ? 'testers' : 'off' );
	$seal = jlife_scripture_audio_seal_key();
	if ( '' === $seal ) {
		return false;
	}
	$data = array(
		'key'   => $key,
		'on'    => 'off' !== $mode,
		'mode'  => $mode,
		'users' => $users,
	);
	try {
		$nonce = random_bytes( 24 );
		$value = 'v1:' . base64_encode( $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( (string) wp_json_encode( $data ), jlife_scripture_audio_seal_site(), $nonce, $seal ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage format.
	} catch ( Throwable $e ) {
		return false;
	}
	return update_option( JLIFE_SCRIPTURE_AUDIO_OPTION, $value, false );
}

/**
 * May the signed-in person change these settings?
 *
 * @return bool
 */
function jlife_scripture_audio_can_manage() {
	return is_multisite() ? is_super_admin() : current_user_can( 'manage_options' );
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
 * Apply one submitted form.
 *
 * @param string $method Request method.
 * @param array  $fields { nonce, do: save|remove|test, key, mode: off|testers|all (or on: bool), users: int[] }.
 * @return string Result code; see jlife_scripture_audio_admin_notice().
 */
function jlife_scripture_audio_admin_apply( $method, array $fields ) {
	if ( ! jlife_scripture_audio_can_manage() || 'POST' !== $method || ! wp_verify_nonce( (string) ( $fields['nonce'] ?? '' ), JLIFE_SCRIPTURE_AUDIO_ACTION ) ) {
		return 'forbidden';
	}
	$do = (string) ( $fields['do'] ?? '' );
	if ( 'test' === $do ) {
		return jlife_scripture_audio_test_connection();
	}
	$saved = jlife_scripture_audio_saved();
	if ( 'remove' === $do ) {
		// Deletes even what this host cannot read. Testers stay listed; audio goes off.
		$done = $saved['users'] ? jlife_scripture_audio_store( '', false, $saved['users'] ) : ( 'none' === $saved['state'] || delete_option( JLIFE_SCRIPTURE_AUDIO_OPTION ) );
		if ( ! $done ) {
			return 'not_saved';
		}
		jlife_scripture_audio_audit( 'removed', 'off', count( $saved['users'] ) );
		return 'removed';
	}
	if ( 'save' !== $do ) {
		return 'forbidden';
	}

	$key   = $saved['key'];
	$typed = (string) ( $fields['key'] ?? '' );
	if ( '' !== $typed && ! defined( 'JLIFE_BIBLEBRAIN_KEY' ) ) {
		$key = jlife_scripture_audio_real_key( $typed );
		if ( '' === $key ) {
			return 'bad_key';
		}
	}
	$mode  = $saved['mode'];
	$users = $saved['users'];
	if ( ! defined( 'JLIFE_SCRIPTURE_AUDIO_USERS' ) ) {
		$mode = (string) ( $fields['mode'] ?? ( empty( $fields['on'] ) ? 'off' : 'testers' ) );
		if ( ! in_array( $mode, array( 'off', 'testers', 'all' ), true ) ) {
			return 'forbidden';
		}
		$on    = 'off' !== $mode;
		$known = array_merge( $users, array_map( 'intval', array_keys( jlife_scripture_audio_people() ) ) );
		$users = array_values( array_intersect( array_unique( array_map( 'intval', (array) ( $fields['users'] ?? array() ) ) ), $known ) );
		if ( $on && '' === jlife_scripture_audio_real_key( defined( 'JLIFE_BIBLEBRAIN_KEY' ) ? (string) constant( 'JLIFE_BIBLEBRAIN_KEY' ) : $key ) ) {
			return 'need_key';
		}
		if ( 'testers' === $mode && ! $users ) {
			return 'need_testers';
		}
	}
	if ( ! jlife_scripture_audio_store( $key, 'off' !== $mode, $users, $mode ) ) {
		return 'not_saved';
	}
	jlife_scripture_audio_audit( $key === $saved['key'] ? 'kept' : 'replaced', $mode, count( $users ) );
	return 'saved';
}

/**
 * One audit row: what happened to the key, who may listen, how many testers.
 *
 * @param string $key   kept|replaced|removed.
 * @param string $mode  off|testers|all.
 * @param int    $count Number of testers.
 */
function jlife_scripture_audio_audit( $key, $mode, $count ) {
	if ( function_exists( 'jlife_challenges_audit' ) ) {
		jlife_challenges_audit(
			get_current_user_id(),
			'scripture_audio_settings',
			'system',
			0,
			0,
			array(
				'key'     => $key,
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
			'key'   => isset( $_POST['jls_key'] ) && is_string( $_POST['jls_key'] ) ? wp_unslash( $_POST['jls_key'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a secret: checked by jlife_scripture_audio_real_key(), never changed or printed.
			'mode'  => isset( $_POST['jls_mode'] ) ? sanitize_key( wp_unslash( $_POST['jls_mode'] ) ) : 'off',
			'users' => isset( $_POST['jls_users'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['jls_users'] ) ) : array(),
		)
	);
	// phpcs:enable
	if ( 'forbidden' === $code ) {
		wp_die( esc_html__( 'You are not allowed to change the Bible Brain settings.', 'jlife-scripture' ), '', array( 'response' => 403 ) );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=jlife-scripture&jls_result=' . $code . '#jls-bible-brain' ) );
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
		'saved'        => __( 'Bible Brain settings saved.', 'jlife-scripture' ),
		'removed'      => __( 'The saved key was removed and audio saved on this page is off. This does not cancel the key at Bible Brain.', 'jlife-scripture' ),
		'test_ok'      => __( 'Connection test: success.', 'jlife-scripture' ),
		'test_failed'  => __( 'Connection test: failed. Bible Brain did not accept the request or could not be reached.', 'jlife-scripture' ),
		'bad_key'      => __( 'Nothing was saved: that does not look like an API key.', 'jlife-scripture' ),
		'need_key'     => __( 'Nothing was changed: enter and save a Bible Brain key first.', 'jlife-scripture' ),
		'need_testers' => __( 'Nothing was saved: choose at least one tester before turning audio on for testers.', 'jlife-scripture' ),
		'not_saved'    => __( 'Nothing was saved: this server could not store the settings securely.', 'jlife-scripture' ),
	);
	if ( ! isset( $messages[ $code ] ) ) {
		return '';
	}
	$good = in_array( $code, array( 'saved', 'removed', 'test_ok' ), true );
	return '<div class="notice inline ' . ( $good ? 'notice-success' : 'notice-error' ) . '" role="' . ( $good ? 'status' : 'alert' ) . '"><p>' . esc_html( $messages[ $code ] ) . '</p></div>';
}

/**
 * The Bible Brain section of J-Life → Scripture. Escapes everything; never
 * contains a key.
 *
 * @param string $html Sections so far.
 * @return string
 */
function jlife_scripture_audio_admin_section( $html ) {
	$saved      = jlife_scripture_audio_saved();
	$host_key   = defined( 'JLIFE_BIBLEBRAIN_KEY' );
	$host_users = defined( 'JLIFE_SCRIPTURE_AUDIO_USERS' );
	$base_key   = $host_key ? trim( (string) constant( 'JLIFE_BIBLEBRAIN_KEY' ) ) : $saved['key'];
	$base_users = $host_users ? (array) constant( 'JLIFE_SCRIPTURE_AUDIO_USERS' ) : ( $saved['on'] ? $saved['users'] : array() );
	$base_mode  = $host_users ? 'testers' : $saved['mode'];
	$key        = jlife_scripture_audio_key();
	$users      = jlife_scripture_audio_users();
	$mode       = jlife_scripture_audio_mode();
	$place      = static function ( $temporary, $host ) {
		if ( $temporary ) {
			return __( 'from a temporary file on this server', 'jlife-scripture' );
		}
		return $host ? __( 'from the server configuration', 'jlife-scripture' ) : __( 'from this page', 'jlife-scripture' );
	};
	$key_from   = $place( $key !== $base_key, $host_key );
	$users_from = $place( array_map( 'intval', array_values( $base_users ) ) !== $users || $base_mode !== $mode, $host_users );
	if ( 'all' === $mode ) {
		/* translators: %s: where the setting comes from, such as "from this page". */
		$audio = sprintf( __( 'On for all enrolled participants (beta), %s', 'jlife-scripture' ), $users_from );
	} else {
		/* translators: 1: number of testers, 2: where the list comes from, such as "from this page". */
		$audio = $users ? sprintf( __( 'On for testers: %1$d, %2$s', 'jlife-scripture' ), count( $users ), $users_from ) : __( 'Off', 'jlife-scripture' );
	}
	$html .= '<h2 id="jls-bible-brain">' . esc_html__( 'Bible Brain (Scripture audio)', 'jlife-scripture' ) . '</h2>';
	// phpcs:ignore WordPress.Security.NonceVerification -- picks a fixed message only.
	$html .= jlife_scripture_audio_admin_notice( isset( $_GET['jls_result'] ) ? sanitize_key( wp_unslash( $_GET['jls_result'] ) ) : '' );
	if ( 'unreadable' === $saved['state'] ) {
		$html .= '<div class="notice notice-warning inline"><p>' . esc_html__( 'The saved settings cannot be read here, so they are not used. This happens after a restore, a copy to another site, or a change of the security keys in the server configuration. Enter the key and testers again.', 'jlife-scripture' ) . '</p></div>';
	}
	$rows  = array(
		/* translators: %s: where the key comes from, such as "from this page". */
		array( __( 'API key', 'jlife-scripture' ), '' === $key ? __( 'Not set', 'jlife-scripture' ) : sprintf( __( 'Set, %s', 'jlife-scripture' ), $key_from ) ),
		array( __( 'Audio', 'jlife-scripture' ), $audio ),
	);
	$html .= '<table class="widefat striped" style="max-width:640px"><tbody>';
	foreach ( $rows as $row ) {
		$html .= '<tr><th scope="row">' . esc_html( $row[0] ) . '</th><td>' . esc_html( $row[1] ) . '</td></tr>';
	}
	$html .= '</tbody></table><p class="description">' . esc_html__( 'A temporary file on the server is used first, then the server configuration, then this page.', 'jlife-scripture' ) . '</p>';
	if ( ! jlife_scripture_audio_can_manage() ) {
		return $html . '<p>' . esc_html__( 'Only a network administrator can change these settings.', 'jlife-scripture' ) . '</p>';
	}

	$html    .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" autocomplete="off">'
		. '<input type="hidden" name="action" value="' . esc_attr( JLIFE_SCRIPTURE_AUDIO_ACTION ) . '">'
		. wp_nonce_field( JLIFE_SCRIPTURE_AUDIO_ACTION, '_wpnonce', true, false );
	$can_save = '' !== jlife_scripture_audio_seal_key();
	if ( ! $can_save ) {
		$html .= '<div class="notice notice-error inline"><p>' . esc_html__( 'This server cannot store a key securely, so nothing can be saved here. The server configuration needs its own SECURE_AUTH_KEY and SECURE_AUTH_SALT, and PHP needs sodium.', 'jlife-scripture' ) . '</p></div>';
	} elseif ( ! $host_key || ! $host_users ) {
		$html .= '<table class="form-table" role="presentation"><tbody>';
		if ( ! $host_key ) {
			$html .= '<tr><th scope="row"><label for="jls-key">' . esc_html__( 'Bible Brain API key', 'jlife-scripture' ) . '</label></th><td>'
				. '<input type="password" id="jls-key" name="jls_key" value="" class="regular-text" autocomplete="new-password" spellcheck="false" aria-describedby="jls-key-help">'
				. '<p class="description" id="jls-key-help">' . esc_html( '' === $saved['key'] ? __( 'Stored encrypted. It is never shown again.', 'jlife-scripture' ) : __( 'A key is saved. Leave this empty to keep it, or enter a new one to replace it.', 'jlife-scripture' ) ) . '</p></td></tr>';
		}
		if ( ! $host_users ) {
			$people = jlife_scripture_audio_people();
			$modes  = array(
				'off'     => __( 'Off', 'jlife-scripture' ),
				'testers' => __( 'Selected testers only', 'jlife-scripture' ),
				'all'     => __( 'All enrolled participants (beta)', 'jlife-scripture' ),
			);
			$html  .= '<tr><th scope="row">' . esc_html__( 'Scripture audio', 'jlife-scripture' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Scripture audio', 'jlife-scripture' ) . '</legend>';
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
			$html .= '</select><p class="description">' . esc_html__( 'Untick someone to remove them. Save to add more than one.', 'jlife-scripture' ) . '</p></fieldset></td></tr>';
		}
		$html .= '</tbody></table>';
	}
	$html .= '<p class="submit">';
	if ( $can_save && ( ! $host_key || ! $host_users ) ) {
		$html .= '<button class="button button-primary" name="jls_do" value="save">' . esc_html__( 'Save Bible Brain settings', 'jlife-scripture' ) . '</button> ';
	}
	if ( '' !== $key ) {
		$html .= '<button class="button" name="jls_do" value="test">' . esc_html__( 'Test connection', 'jlife-scripture' ) . '</button> ';
	}
	if ( '' !== $saved['key'] || 'unreadable' === $saved['state'] ) {
		$html .= '<button class="button button-link-delete" name="jls_do" value="remove">' . esc_html__( 'Remove saved key', 'jlife-scripture' ) . '</button>';
	}
	return $html . '</p><p class="description">' . esc_html__( 'The test uses the key already in use, not one typed above, and sends one small request to Bible Brain.', 'jlife-scripture' ) . '</p></form>';
}
