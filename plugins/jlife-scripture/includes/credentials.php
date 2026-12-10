<?php
/**
 * Scripture provider keys on J-Life → Scripture (#402): API.Bible, Bible Brain
 * and YouVersion, each saved, replaced, tested and removed on its own.
 *
 * - Which key is used, for each provider: a usable key in the server
 *   configuration (JLIFE_APIBIBLE_KEY, JLIFE_BIBLEBRAIN_KEY,
 *   JLIFE_YOUVERSION_KEY) first, then the key saved on the page, then none.
 *   A provider without a key is simply not used; the site works without any.
 * - Storage: one option per provider, not autoloaded, encrypted exactly as the
 *   Bible Brain settings have been since #289 (XChaCha20-Poly1305, a key
 *   derived from this host's SECURE_AUTH_KEY and SECURE_AUTH_SALT, which are not
 *   in the database). The stored value names its provider, site address, site
 *   ID and database: copied to another site, provider or database, or after the
 *   salts change, it cannot be read and the key must be entered again.
 * - Who: super admins on multisite, administrators on a single site. POST only,
 *   with a nonce per provider. Other site admins see the status.
 * - A key is never sent to a browser, put in a URL we build, logged, audited or
 *   shown in part. Only "set", where it comes from, when it changed and the
 *   last test result are shown.
 * - A key lets this site connect. It is not a license for any Bible version or
 *   recording; those are chosen in data/bible-versions.json and
 *   data/audio-editions.json, and who may listen on the audio settings below.
 *
 * @package jlife-scripture
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_SCRIPTURE_CREDENTIAL_ACTION = 'jlife_scripture_credential';
const JLIFE_SCRIPTURE_CREDENTIAL_META   = 'jlife_scripture_cred_meta';
const JLIFE_SCRIPTURE_CREDENTIAL_SYNCED = 'jlife_scripture_cred_synced';

add_filter( 'jlife_challenges_scripture_sections', 'jlife_scripture_credentials_admin_section', 5 );
add_action( 'admin_post_' . JLIFE_SCRIPTURE_CREDENTIAL_ACTION, 'jlife_scripture_credentials_admin_post' );
add_filter( 'jlife_challenges_apibible_key', 'jlife_scripture_credential_apibible_fallback', 5 );
add_filter( 'jlife_challenges_apibible_scope', 'jlife_scripture_credential_apibible_scope' );

/**
 * The providers, in page order: the server constant each one reads.
 *
 * @return array<string, string> Provider ID => constant name.
 */
function jlife_scripture_credential_providers() {
	return array(
		'apibible'   => 'JLIFE_APIBIBLE_KEY',
		'biblebrain' => 'JLIFE_BIBLEBRAIN_KEY',
		'youversion' => 'JLIFE_YOUVERSION_KEY',
	);
}

/**
 * Is this one of the three providers?
 *
 * @param mixed $provider Provider ID.
 * @return bool
 */
function jlife_scripture_credential_known( $provider ) {
	return is_string( $provider ) && isset( jlife_scripture_credential_providers()[ $provider ] );
}

/**
 * Clean a typed or stored key: no spaces around it, printable characters, and
 * not the made-up "MARKER-" key of the QA fixture.
 *
 * @param mixed $text Key as given.
 * @return string The key to use, or '' when it cannot be one.
 */
function jlife_scripture_credential_clean( $text ) {
	$key = is_string( $text ) ? trim( $text ) : '';
	return preg_match( '/^(?!MARKER-)[!-~]{1,200}$/iD', $key ) && 'REPLACE_WITH_API_BIBLE_KEY' !== $key ? $key : '';
}

/**
 * The encryption key for saved keys. Reads the constants themselves:
 * wp_salt() would fall back to values kept in the database.
 *
 * @return string 32 bytes, or '' when this host cannot store keys safely.
 */
function jlife_scripture_credential_seal_key() {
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
 * What a saved value belongs to: this site, its database, and (for a provider
 * key) the provider.
 *
 * @param string $label 'jlife-scripture-audio' or a provider ID.
 * @return string
 */
function jlife_scripture_credential_seal_site( $label ) {
	global $wpdb;
	$prefix = 'jlife-scripture-audio' === $label ? $label : 'jlife-scripture-credential|' . $label;
	return $prefix . '|' . wp_json_encode( array( untrailingslashit( (string) get_option( 'home' ) ), get_current_blog_id(), (string) constant( 'DB_NAME' ), $wpdb->base_prefix ) );
}

/**
 * Encrypt a value for an option. Never stored in plain text.
 *
 * @param string $plain Text.
 * @param string $label See jlife_scripture_credential_seal_site().
 * @return string|null 'v1:…', or null when it cannot be done safely.
 */
function jlife_scripture_credential_seal( $plain, $label ) {
	$seal = jlife_scripture_credential_seal_key();
	if ( '' === $seal ) {
		return null;
	}
	try {
		$nonce = random_bytes( 24 );
		return 'v1:' . base64_encode( $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( (string) $plain, jlife_scripture_credential_seal_site( $label ), $nonce, $seal ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage format.
	} catch ( Throwable $e ) {
		return null;
	}
}

/**
 * Decrypt a stored value.
 *
 * @param mixed  $value Stored option value.
 * @param string $label See jlife_scripture_credential_seal_site().
 * @return string|null The text, or null when it cannot be read here.
 */
function jlife_scripture_credential_open( $value, $label ) {
	$seal = jlife_scripture_credential_seal_key();
	$raw  = is_string( $value ) && 0 === strpos( $value, 'v1:' ) ? base64_decode( substr( $value, 3 ), true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage format.
	if ( '' === $seal || false === $raw || strlen( $raw ) <= 40 ) {
		return null;
	}
	try {
		$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, 24 ), jlife_scripture_credential_seal_site( $label ), substr( $raw, 0, 24 ), $seal );
	} catch ( Throwable $e ) {
		return null;
	}
	return is_string( $plain ) ? $plain : null;
}

/**
 * The option that holds one provider's saved key.
 *
 * @param string $provider Provider ID.
 * @return string
 */
function jlife_scripture_credential_option( $provider ) {
	return 'jlife_scripture_cred_' . $provider;
}

/**
 * The key saved on the page for one provider.
 *
 * @param string $provider Provider ID.
 * @return array{ state: string, key: string } state none|unreadable|ok.
 */
function jlife_scripture_credential_saved( $provider ) {
	if ( ! jlife_scripture_credential_known( $provider ) ) {
		return array(
			'state' => 'none',
			'key'   => '',
		);
	}
	if ( 'biblebrain' === $provider ) {
		jlife_scripture_credential_migrate();
	}
	$value = get_option( jlife_scripture_credential_option( $provider ), '' );
	if ( '' === $value ) {
		return array(
			'state' => 'none',
			'key'   => '',
		);
	}
	$plain = jlife_scripture_credential_open( $value, $provider );
	$key   = null === $plain ? '' : jlife_scripture_credential_clean( $plain );
	return array(
		'state' => '' === $key ? 'unreadable' : 'ok',
		'key'   => $key,
	);
}

/**
 * Save one provider's key, encrypted, or delete it with ''.
 *
 * @param string $provider Provider ID.
 * @param string $key      Cleaned key, or '' to remove.
 * @return bool
 */
function jlife_scripture_credential_store( $provider, $key ) {
	if ( ! jlife_scripture_credential_known( $provider ) ) {
		return false;
	}
	$option = jlife_scripture_credential_option( $provider );
	if ( '' === $key ) {
		return false === get_option( $option, false ) || delete_option( $option );
	}
	$value = jlife_scripture_credential_seal( $key, $provider );
	return null !== $value && ( update_option( $option, $value, false ) || get_option( $option ) === $value );
}

/**
 * The server configuration's key for one provider.
 *
 * @param string $provider Provider ID.
 * @return string The usable key, or '' when none is set there.
 */
function jlife_scripture_credential_constant( $provider ) {
	$name = jlife_scripture_credential_providers()[ $provider ] ?? '';
	return '' !== $name && defined( $name ) && is_string( constant( $name ) ) ? jlife_scripture_credential_clean( constant( $name ) ) : '';
}

/**
 * The key this site uses for one provider: the server configuration's, else
 * the saved one, else ''. Never print or log the result.
 *
 * @param string $provider Provider ID.
 * @return string
 */
function jlife_scripture_credential( $provider ) {
	$host = jlife_scripture_credential_constant( $provider );
	return '' !== $host ? $host : jlife_scripture_credential_saved( $provider )['key'];
}

/**
 * Where the key in use comes from.
 *
 * @param string $provider Provider ID.
 * @return string server|page|none|other ("other": something on this server's code replaces it).
 */
function jlife_scripture_credential_source( $provider ) {
	$used = jlife_scripture_credential_effective( $provider );
	if ( '' === $used ) {
		return 'none';
	}
	$host = jlife_scripture_credential_constant( $provider );
	if ( '' !== $host ) {
		return hash_equals( $host, $used ) ? 'server' : 'other';
	}
	$saved = jlife_scripture_credential_saved( $provider )['key'];
	return '' !== $saved && hash_equals( $saved, $used ) ? 'page' : 'other';
}

/**
 * The key the provider's client really sends, after its filter.
 *
 * @param string $provider Provider ID.
 * @return string
 */
function jlife_scripture_credential_effective( $provider ) {
	if ( 'apibible' === $provider ) {
		return function_exists( 'jlife_challenges_apibible_key' ) ? jlife_challenges_apibible_key() : jlife_scripture_credential( $provider );
	}
	if ( 'biblebrain' === $provider ) {
		return jlife_scripture_audio_key();
	}
	return jlife_scripture_credential( $provider );
}

/**
 * API.Bible's client (jlife-challenges) reads JLIFE_APIBIBLE_KEY; without a
 * usable one it gets the key saved here.
 *
 * @param string $key The server configuration's key, or ''.
 * @return string
 */
function jlife_scripture_credential_apibible_fallback( $key ) {
	return '' !== jlife_scripture_credential_clean( $key ) ? (string) $key : jlife_scripture_credential_saved( 'apibible' )['key'];
}

/**
 * A site using its own saved API.Bible key gets its own pauses and monthly
 * count; a key from the server configuration keeps the shared ones.
 *
 * @param string $scope Scope so far.
 * @return string
 */
function jlife_scripture_credential_apibible_scope( $scope ) {
	return 'page' === jlife_scripture_credential_source( 'apibible' ) ? jlife_scripture_credential_apibible_site_scope() : $scope;
}

/**
 * This site's API.Bible scope.
 *
 * @return string
 */
function jlife_scripture_credential_apibible_site_scope() {
	return 'site' . get_current_blog_id();
}

/**
 * The Bible Brain key in the audio settings (where versions before #402 keep
 * it) is copied to its own option: on the first read after the upgrade, and
 * again whenever those settings were changed by something other than this
 * version, such as the earlier version after a code rollback. That includes a
 * key removed there, including settings deleted outright (the earlier
 * version's Remove with no testers). This version records a fingerprint of
 * the audio settings every time it writes them, so a normal read writes
 * nothing, and a site that never had them is told apart. An unreadable
 * old value is left alone and tried again later; mode and testers are never
 * changed here.
 */
function jlife_scripture_credential_migrate() {
	static $busy = false;

	$raw  = (string) get_option( JLIFE_SCRIPTURE_AUDIO_OPTION, '' );
	$seen = (string) get_option( JLIFE_SCRIPTURE_CREDENTIAL_SYNCED, '' );
	if ( $busy || hash_equals( $seen, md5( $raw ) ) || ( '' === $raw && '' === $seen ) ) {
		return; // In step, or a site that never had audio settings.
	}
	$busy = true;
	if ( '' === $raw ) {
		// The settings were there when this version last wrote them and are gone:
		// the earlier version's Remove deletes them when there are no testers.
		if ( jlife_scripture_credential_store( 'biblebrain', '' ) ) {
			update_option( JLIFE_SCRIPTURE_CREDENTIAL_SYNCED, md5( '' ), false );
			jlife_scripture_credential_note( 'biblebrain', array( 'changed_at' => time(), 'changed_by' => 0, 'test' => '', 'tested_at' => 0 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one record.
		}
		$busy = false;
		return;
	}
	$old = jlife_scripture_audio_saved();
	if ( 'ok' === $old['state'] ) {
		$now  = jlife_scripture_credential_saved( 'biblebrain' );
		$same = 'ok' === $now['state'] ? $now['key'] === $old['key'] : '' === $old['key'] && 'none' === $now['state'];
		if ( $same || jlife_scripture_credential_store( 'biblebrain', $old['key'] ) ) {
			update_option( JLIFE_SCRIPTURE_CREDENTIAL_SYNCED, md5( $raw ), false );
			if ( ! $same ) {
				jlife_scripture_credential_note( 'biblebrain', array( 'changed_at' => time(), 'changed_by' => 0, 'test' => '', 'tested_at' => 0 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one record.
			}
		}
	}
	$busy = false;
}

/**
 * Record that this version wrote the audio settings as they now are.
 */
function jlife_scripture_credential_synced() {
	update_option( JLIFE_SCRIPTURE_CREDENTIAL_SYNCED, md5( (string) get_option( JLIFE_SCRIPTURE_AUDIO_OPTION, '' ) ), false );
}

/**
 * Non-secret facts about each provider's key on this site.
 *
 * @param string $provider Provider ID.
 * @return array{ changed_at: int, changed_by: int, test: string, tested_at: int }
 */
function jlife_scripture_credential_meta( $provider ) {
	$all = get_option( JLIFE_SCRIPTURE_CREDENTIAL_META, array() );
	$one = is_array( $all ) && is_array( $all[ $provider ] ?? null ) ? $all[ $provider ] : array();
	return array(
		'changed_at' => (int) ( $one['changed_at'] ?? 0 ),
		'changed_by' => (int) ( $one['changed_by'] ?? 0 ),
		'test'       => in_array( $one['test'] ?? '', array( 'ok', 'failed' ), true ) ? $one['test'] : '',
		'tested_at'  => (int) ( $one['tested_at'] ?? 0 ),
	);
}

/**
 * Update the facts for one provider.
 *
 * @param string $provider Provider ID.
 * @param array  $changes  Fields to set.
 */
function jlife_scripture_credential_note( $provider, array $changes ) {
	$all              = get_option( JLIFE_SCRIPTURE_CREDENTIAL_META, array() );
	$all              = is_array( $all ) ? $all : array();
	$all[ $provider ] = array_merge( jlife_scripture_credential_meta( $provider ), $changes );
	update_option( JLIFE_SCRIPTURE_CREDENTIAL_META, $all, false );
}

/**
 * May the signed-in person change provider keys and audio settings?
 *
 * @return bool
 */
function jlife_scripture_credential_can_manage() {
	return is_multisite() ? is_super_admin() : current_user_can( 'manage_options' );
}

/**
 * One audit row: which provider, and what happened to its saved key. Never the key.
 *
 * @param string $provider Provider ID.
 * @param string $what     saved|replaced|removed.
 */
function jlife_scripture_credential_audit( $provider, $what ) {
	if ( function_exists( 'jlife_challenges_audit' ) ) {
		jlife_challenges_audit(
			get_current_user_id(),
			'scripture_credential',
			'system',
			0,
			0,
			array(
				'provider' => $provider,
				'key'      => $what,
			)
		);
	}
}

/**
 * After this site's API.Bible key changes, forget the pauses its old key
 * caused. Pauses for a shared key from the server configuration are kept.
 */
function jlife_scripture_credential_forget_apibible_holds() {
	if ( ! function_exists( 'jlife_challenges_apibible_hold_key' ) ) {
		return;
	}
	foreach ( jlife_scripture_registry()['versions'] as $v ) {
		if ( 'apibible' === ( $v['source'] ?? '' ) && '' !== (string) ( $v['source_id'] ?? '' ) ) {
			delete_site_transient( jlife_challenges_apibible_hold_key( (string) $v['source_id'], jlife_scripture_credential_apibible_site_scope() ) );
		}
	}
}

/**
 * Save ('' removes) the Bible Brain key, keeping the copy in the audio
 * settings in step so the version before #402 still works after a rollback.
 * The copy is written first; if either write fails nothing is left changed
 * and the caller reports failure. Removing the key also turns audio access
 * off and keeps the testers. An unreadable copy is left as it is: no version
 * can use it.
 *
 * @param string $key Key, or ''.
 * @return bool
 */
function jlife_scripture_credential_set_biblebrain( $key ) {
	$before = (string) get_option( JLIFE_SCRIPTURE_AUDIO_OPTION, '' );
	$old    = jlife_scripture_audio_saved();
	$mirror = 'ok' === $old['state'] || ( 'none' === $old['state'] && '' !== $key );
	if ( $mirror && ! jlife_scripture_audio_store( $key, '' !== $key && $old['on'], $old['users'], '' === $key ? 'off' : $old['mode'] ) ) {
		return false;
	}
	if ( jlife_scripture_credential_store( 'biblebrain', $key ) ) {
		return true;
	}
	if ( $mirror ) {
		if ( '' === $before ) {
			delete_option( JLIFE_SCRIPTURE_AUDIO_OPTION );
		} else {
			update_option( JLIFE_SCRIPTURE_AUDIO_OPTION, $before, false );
		}
		jlife_scripture_credential_synced();
	}
	return false;
}

/**
 * One request with the key in use, read-only, to see that the provider accepts it.
 *
 * @param string $provider Provider ID.
 * @return string test_ok|test_failed|need_key|test_wait
 */
function jlife_scripture_credential_test( $provider ) {
	if ( '' === jlife_scripture_credential_effective( $provider ) ) {
		return 'need_key';
	}
	/**
	 * Seconds between two tests of one provider, so a quota is not spent by clicking.
	 *
	 * @param int $seconds Default 30.
	 */
	$wait  = max( 0, (int) apply_filters( 'jlife_scripture_credential_test_interval', 30 ) );
	$guard = 'jls_cred_test_' . $provider;
	if ( $wait > 0 && get_transient( $guard ) ) {
		return 'test_wait';
	}
	if ( $wait > 0 ) {
		set_transient( $guard, 1, $wait );
	}
	try {
		if ( 'biblebrain' === $provider ) {
			$code = jlife_scripture_audio_test_connection();
		} elseif ( 'apibible' === $provider ) {
			$code = jlife_scripture_credential_test_apibible();
		} else {
			$code = jlife_scripture_credential_test_youversion();
		}
	} catch ( Throwable $e ) {
		// Dropped unread: it could hold a request URL.
		$code = 'test_failed';
	}
	if ( in_array( $code, array( 'test_ok', 'test_failed' ), true ) ) {
		jlife_scripture_credential_note(
			$provider,
			array(
				'test'      => 'test_ok' === $code ? 'ok' : 'failed',
				'tested_at' => time(),
			)
		);
	}
	return $code;
}

/**
 * API.Bible: one Bible's details (one counted call), the first API.Bible
 * version in the registry, enabled ones first.
 *
 * @return string
 */
function jlife_scripture_credential_test_apibible() {
	if ( ! function_exists( 'jlife_challenges_apibible_fetch_bible' ) ) {
		return 'test_failed';
	}
	$pick = null;
	foreach ( jlife_scripture_registry()['versions'] as $v ) {
		if ( 'apibible' === ( $v['source'] ?? '' ) && '' !== (string) ( $v['source_id'] ?? '' ) && ( null === $pick || ( ! empty( $v['enabled'] ) && empty( $pick['enabled'] ) ) ) ) {
			$pick = $v;
		}
	}
	if ( null === $pick ) {
		return 'test_failed';
	}
	$result = jlife_challenges_apibible_fetch_bible( (string) $pick['source_id'], array( 'version' => (string) $pick['key'] ) );
	return 'ok' === ( $result['outcome'] ?? '' ) ? 'test_ok' : 'test_failed';
}

/**
 * YouVersion: the documented authentication check, one catalog request with
 * the key in the X-YVP-App-Key header (docs/youversion-platform.md). This only
 * checks the key; this version of LATOC shows no YouVersion text.
 *
 * @return string
 */
function jlife_scripture_credential_test_youversion() {
	$response = wp_safe_remote_get(
		'https://api.youversion.com/v1/bibles?language_ranges[]=en&page_size=1',
		array(
			'timeout'     => 10,
			'redirection' => 0,
			'headers'     => array(
				'X-YVP-App-Key' => jlife_scripture_credential( 'youversion' ),
				'Accept'        => 'application/json',
			),
		)
	);
	return ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ? 'test_ok' : 'test_failed';
}

/**
 * Apply one submitted provider form.
 *
 * @param string $method Request method.
 * @param array  $fields { provider, nonce, do: save|remove|test, key }.
 * @return string Result code; see jlife_scripture_credentials_notice().
 */
function jlife_scripture_credential_apply( $method, array $fields ) {
	$provider = (string) ( $fields['provider'] ?? '' );
	if ( ! jlife_scripture_credential_known( $provider ) || ! jlife_scripture_credential_can_manage() || 'POST' !== $method
		|| ! wp_verify_nonce( (string) ( $fields['nonce'] ?? '' ), JLIFE_SCRIPTURE_CREDENTIAL_ACTION . '_' . $provider ) ) {
		return 'forbidden';
	}
	$do = (string) ( $fields['do'] ?? '' );
	if ( 'test' === $do ) {
		return jlife_scripture_credential_test( $provider );
	}
	$saved = jlife_scripture_credential_saved( $provider );
	if ( 'remove' === $do ) {
		if ( ! ( 'biblebrain' === $provider ? jlife_scripture_credential_set_biblebrain( '' ) : jlife_scripture_credential_store( $provider, '' ) ) ) {
			return 'not_saved';
		}
		if ( 'apibible' === $provider ) {
			jlife_scripture_credential_forget_apibible_holds();
		}
		jlife_scripture_credential_note( $provider, array( 'changed_at' => time(), 'changed_by' => get_current_user_id(), 'test' => '', 'tested_at' => 0 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one record.
		jlife_scripture_credential_audit( $provider, 'removed' );
		return 'removed';
	}
	if ( 'save' !== $do ) {
		return 'forbidden';
	}
	if ( '' === jlife_scripture_credential_seal_key() ) {
		return 'not_saved';
	}
	$key = jlife_scripture_credential_clean( (string) ( $fields['key'] ?? '' ) );
	if ( '' === $key ) {
		return 'bad_key';
	}
	if ( ! ( 'biblebrain' === $provider ? jlife_scripture_credential_set_biblebrain( $key ) : jlife_scripture_credential_store( $provider, $key ) ) ) {
		return 'not_saved';
	}
	if ( 'apibible' === $provider ) {
		jlife_scripture_credential_forget_apibible_holds();
	}
	jlife_scripture_credential_note( $provider, array( 'changed_at' => time(), 'changed_by' => get_current_user_id(), 'test' => '', 'tested_at' => 0 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one record.
	jlife_scripture_credential_audit( $provider, 'ok' === $saved['state'] ? 'replaced' : 'saved' );
	return 'saved';
}

/**
 * The admin-post.php handler: read the form, apply it, go back to the page.
 */
function jlife_scripture_credentials_admin_post() {
	// phpcs:disable WordPress.Security.NonceVerification -- verified inside jlife_scripture_credential_apply().
	$provider = isset( $_POST['jls_provider'] ) ? sanitize_key( wp_unslash( $_POST['jls_provider'] ) ) : '';
	$code     = jlife_scripture_credential_apply(
		isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET',
		array(
			'provider' => $provider,
			'nonce'    => isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '',
			'do'       => isset( $_POST['jls_do'] ) ? sanitize_key( wp_unslash( $_POST['jls_do'] ) ) : '',
			'key'      => isset( $_POST['jls_key'] ) && is_string( $_POST['jls_key'] ) ? wp_unslash( $_POST['jls_key'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a secret: checked by jlife_scripture_credential_clean(), never changed or printed.
		)
	);
	// phpcs:enable
	if ( 'forbidden' === $code ) {
		wp_die( esc_html__( 'You are not allowed to change Scripture provider keys.', 'jlife-scripture' ), '', array( 'response' => 403 ) );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=jlife-scripture&jls_provider=' . $provider . '&jls_result=' . $code . '#jls-cred-' . $provider ) );
	exit;
}

/**
 * The message for a result code.
 *
 * @param string $code Result code.
 * @return string HTML, or '' for an unknown code.
 */
function jlife_scripture_credentials_notice( $code ) {
	$messages = array(
		'saved'       => __( 'Key saved.', 'jlife-scripture' ),
		'removed'     => __( 'The saved key was removed. This does not cancel the key with the provider.', 'jlife-scripture' ),
		'test_ok'     => __( 'Connection test: success.', 'jlife-scripture' ),
		'test_failed' => __( 'Connection test: failed. The provider did not accept the request or could not be reached.', 'jlife-scripture' ),
		'test_wait'   => __( 'Please wait half a minute before testing again.', 'jlife-scripture' ),
		'need_key'    => __( 'Nothing was tested: no key is set for this provider.', 'jlife-scripture' ),
		'bad_key'     => __( 'Nothing was saved: that does not look like an API key.', 'jlife-scripture' ),
		'not_saved'   => __( 'Nothing was saved: this server could not store the key securely.', 'jlife-scripture' ),
	);
	if ( ! isset( $messages[ $code ] ) ) {
		return '';
	}
	$good = in_array( $code, array( 'saved', 'removed', 'test_ok' ), true );
	return '<div class="notice inline ' . ( $good ? 'notice-success' : 'notice-error' ) . '" role="' . ( $good ? 'status' : 'alert' ) . '"><p>' . esc_html( $messages[ $code ] ) . '</p></div>';
}

/**
 * Display text for each provider.
 *
 * @return array<string, array{ name: string, help: string, url: string, note: string }>
 */
function jlife_scripture_credential_labels() {
	return array(
		'apibible'   => array(
			'name' => __( 'API.Bible', 'jlife-scripture' ),
			'help' => __( 'Shows the text of API.Bible versions such as NLT on the page. Without a key those versions open as links.', 'jlife-scripture' ),
			'url'  => 'https://scripture.api.bible/',
			'note' => '',
		),
		'biblebrain' => array(
			'name' => __( 'Bible Brain', 'jlife-scripture' ),
			'help' => __( 'Plays Scripture audio. Who may listen is set under Scripture audio access below. Removing the key also turns audio access off.', 'jlife-scripture' ),
			'url'  => 'https://www.faithcomesbyhearing.com/bible-brain/developer-documentation',
			'note' => '',
		),
		'youversion' => array(
			'name' => __( 'YouVersion', 'jlife-scripture' ),
			'help' => __( 'The YouVersion Platform app key.', 'jlife-scripture' ),
			'url'  => 'https://developers.youversion.com/',
			'note' => __( 'Saved for later use: this version of LATOC does not show YouVersion text yet. The test only checks the key.', 'jlife-scripture' ),
		),
	);
}

/**
 * How one provider's key is described in the status table.
 *
 * @param string $provider Provider ID.
 * @return string Plain text.
 */
function jlife_scripture_credential_describe( $provider ) {
	$source = jlife_scripture_credential_source( $provider );
	$meta   = jlife_scripture_credential_meta( $provider );
	if ( 'server' === $source ) {
		$text = __( 'Set, from the server configuration', 'jlife-scripture' );
		if ( 'ok' === jlife_scripture_credential_saved( $provider )['state'] ) {
			$text .= ' ' . __( '(a key saved on this page is not in use)', 'jlife-scripture' );
		}
		return $text;
	}
	if ( 'page' === $source ) {
		/* translators: %s: date the key was saved. */
		return $meta['changed_at'] > 0 ? sprintf( __( 'Set, from this page (saved %s)', 'jlife-scripture' ), (string) wp_date( (string) get_option( 'date_format' ), $meta['changed_at'] ) ) : __( 'Set, from this page', 'jlife-scripture' );
	}
	if ( 'other' === $source ) {
		return __( 'Set by code on this server', 'jlife-scripture' );
	}
	return __( 'Not set', 'jlife-scripture' );
}

/**
 * The provider keys part of J-Life → Scripture. Escapes everything; never
 * contains a key.
 *
 * @param string $html Sections so far.
 * @return string
 */
function jlife_scripture_credentials_admin_section( $html ) {
	$labels = jlife_scripture_credential_labels();
	$html  .= '<h2 id="jls-providers">' . esc_html__( 'Scripture provider keys', 'jlife-scripture' ) . '</h2>'
		. '<p>' . esc_html__( 'Each provider is optional and separate. The site works without any of them. A key lets this site connect; it is not permission to show any Bible version or play any recording, which each need their own license.', 'jlife-scripture' ) . '</p>'
		. '<table class="widefat striped" style="max-width:760px"><thead><tr><th scope="col">' . esc_html__( 'Provider', 'jlife-scripture' ) . '</th><th scope="col">' . esc_html__( 'Key', 'jlife-scripture' ) . '</th><th scope="col">' . esc_html__( 'Last test', 'jlife-scripture' ) . '</th></tr></thead><tbody>';
	foreach ( $labels as $provider => $label ) {
		$meta = jlife_scripture_credential_meta( $provider );
		$test = '' === $meta['test'] ? '—' : sprintf(
			/* translators: 1: success or failed, 2: date and time. */
			__( '%1$s, %2$s', 'jlife-scripture' ),
			'ok' === $meta['test'] ? __( 'Success', 'jlife-scripture' ) : __( 'Failed', 'jlife-scripture' ),
			(string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $meta['tested_at'] )
		);
		$html .= '<tr><th scope="row">' . esc_html( $label['name'] ) . '</th><td>' . esc_html( jlife_scripture_credential_describe( $provider ) ) . '</td><td>' . esc_html( $test ) . '</td></tr>';
	}
	$html .= '</tbody></table><p class="description">' . esc_html__( 'A key in the server configuration is used first, then a key saved on this page.', 'jlife-scripture' ) . '</p>';

	$can_manage = jlife_scripture_credential_can_manage();
	$can_save   = '' !== jlife_scripture_credential_seal_key();
	if ( ! $can_manage ) {
		return $html . '<p>' . esc_html__( 'Only a network administrator can change these settings.', 'jlife-scripture' ) . '</p>';
	}
	if ( ! $can_save ) {
		$html .= '<div class="notice notice-error inline"><p>' . esc_html__( 'This server cannot store a key securely, so nothing can be saved here. The server configuration needs its own SECURE_AUTH_KEY and SECURE_AUTH_SALT, and PHP needs sodium.', 'jlife-scripture' ) . '</p></div>';
	}
	// phpcs:disable WordPress.Security.NonceVerification -- picks a fixed message only.
	$result_for = isset( $_GET['jls_provider'] ) ? sanitize_key( wp_unslash( $_GET['jls_provider'] ) ) : '';
	$result     = isset( $_GET['jls_result'] ) ? sanitize_key( wp_unslash( $_GET['jls_result'] ) ) : '';
	// phpcs:enable
	foreach ( $labels as $provider => $label ) {
		$saved = jlife_scripture_credential_saved( $provider );
		$host  = '' !== jlife_scripture_credential_constant( $provider );
		$field = 'jls-key-' . $provider;
		$html .= '<h3 id="jls-cred-' . esc_attr( $provider ) . '">' . esc_html( $label['name'] ) . '</h3>';
		if ( $result_for === $provider ) {
			$html .= jlife_scripture_credentials_notice( $result );
		}
		$html .= '<p>' . esc_html( $label['help'] ) . ' <a href="' . esc_url( $label['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Where to get a key', 'jlife-scripture' ) . '</a></p>';
		if ( '' !== $label['note'] ) {
			$html .= '<p class="description">' . esc_html( $label['note'] ) . '</p>';
		}
		if ( 'unreadable' === $saved['state'] ) {
			$html .= '<div class="notice notice-warning inline"><p>' . esc_html__( 'The saved key cannot be read here, so it is not used. This happens after a restore, a copy to another site, or a change of the security keys in the server configuration. Enter the key again.', 'jlife-scripture' ) . '</p></div>';
		}
		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" autocomplete="off">'
			. '<input type="hidden" name="action" value="' . esc_attr( JLIFE_SCRIPTURE_CREDENTIAL_ACTION ) . '">'
			. '<input type="hidden" name="jls_provider" value="' . esc_attr( $provider ) . '">'
			. wp_nonce_field( JLIFE_SCRIPTURE_CREDENTIAL_ACTION . '_' . $provider, '_wpnonce', true, false );
		if ( $can_save ) {
			$help  = 'ok' === $saved['state'] ? __( 'A key is saved. Enter a new one to replace it.', 'jlife-scripture' ) : __( 'Stored encrypted. It is never shown again.', 'jlife-scripture' );
			$help .= $host ? ' ' . __( 'The server configuration sets a key, so a key saved here waits until that one is removed.', 'jlife-scripture' ) : '';
			$html .= '<p><label for="' . esc_attr( $field ) . '">' . esc_html__( 'API key', 'jlife-scripture' ) . '</label><br>'
				. '<input type="password" id="' . esc_attr( $field ) . '" name="jls_key" value="" class="regular-text" autocomplete="new-password" spellcheck="false" aria-describedby="' . esc_attr( $field ) . '-help">'
				. '<br><span class="description" id="' . esc_attr( $field ) . '-help">' . esc_html( $help ) . '</span></p>';
		}
		$html .= '<p class="submit">';
		if ( $can_save ) {
			$html .= '<button class="button button-primary" name="jls_do" value="save">' . esc_html__( 'Save key', 'jlife-scripture' ) . '</button> ';
		}
		if ( '' !== jlife_scripture_credential_effective( $provider ) ) {
			$html .= '<button class="button" name="jls_do" value="test">' . esc_html__( 'Test connection', 'jlife-scripture' ) . '</button> ';
		}
		if ( 'none' !== $saved['state'] ) {
			$html .= '<button class="button button-link-delete" name="jls_do" value="remove">' . esc_html__( 'Remove saved key', 'jlife-scripture' ) . '</button>';
		}
		$html .= '</p></form>';
	}
	return $html . '<p class="description">' . esc_html__( 'A test uses the key in use, not one typed above, and sends one small request to that provider.', 'jlife-scripture' ) . '</p>';
}
