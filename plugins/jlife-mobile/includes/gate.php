<?php
/**
 * The site/environment gate. Inert by default: without every condition below,
 * no route is registered and the website is unchanged.
 *
 * - `JLIFE_MOBILE_ENABLED === true` in this site's private configuration;
 * - the WordPress environment type is local, development or staging; or it is
 *   production (the WordPress default) and `JLIFE_MOBILE_PRODUCTION_APPROVED === true`
 *   is also set, as the owner's separate production approval. Any other type
 *   never opens it;
 * - `JLIFE_MOBILE_BLOG_ID` names the current site (one site, never network-wide);
 * - JLife Auth has the app code purpose, and JLife Challenges and the
 *   jlife-huddles privacy gate (S5 app-session actor) are loaded.
 *
 * Rollback is removing `JLIFE_MOBILE_ENABLED` (routes then answer 404) or
 * deactivating the plugin. Neither touches website data.
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

/**
 * The pure gate decision, separated so tests can cover every input.
 *
 * @param mixed  $enabled     Value of JLIFE_MOBILE_ENABLED (null when undefined).
 * @param string $environment wp_get_environment_type().
 * @param mixed  $blog_id     Value of JLIFE_MOBILE_BLOG_ID (null when undefined).
 * @param int    $current     get_current_blog_id().
 * @param mixed  $production  Value of JLIFE_MOBILE_PRODUCTION_APPROVED (null when undefined).
 * @return bool
 */
function jlife_mobile_gate_open( $enabled, $environment, $blog_id, $current, $production = null ) {
	$environment_ok = in_array( $environment, array( 'local', 'development', 'staging' ), true )
		|| ( 'production' === $environment && true === $production );
	return true === $enabled
		&& $environment_ok
		&& null !== $blog_id && is_numeric( $blog_id ) && (int) $blog_id > 0
		&& (int) $blog_id === (int) $current;
}

/**
 * Is the API open on this site, with its dependencies present?
 *
 * @return bool
 */
function jlife_mobile_enabled() {
	$open = jlife_mobile_gate_open(
		defined( 'JLIFE_MOBILE_ENABLED' ) ? JLIFE_MOBILE_ENABLED : null,
		wp_get_environment_type(),
		defined( 'JLIFE_MOBILE_BLOG_ID' ) ? JLIFE_MOBILE_BLOG_ID : null,
		get_current_blog_id(),
		defined( 'JLIFE_MOBILE_PRODUCTION_APPROVED' ) ? JLIFE_MOBILE_PRODUCTION_APPROVED : null
	);
	return $open && function_exists( 'jlife_auth_check_app_signin_code' ) && function_exists( 'jlife_challenges_day_view' )
		&& function_exists( 'jlife_challenges_entry_version' ) && function_exists( 'jlife_challenges_with_entry_lock' )
		&& function_exists( 'jlife_huddles_app_session_can' );
}

/**
 * HTTPS is required. Plain HTTP is accepted only on a `local` environment that
 * also sets JLIFE_MOBILE_ALLOW_LOCAL_HTTP (a developer's loopback-only test).
 *
 * @return bool
 */
function jlife_mobile_transport_ok() {
	if ( is_ssl() ) {
		return true;
	}
	return 'local' === wp_get_environment_type() && defined( 'JLIFE_MOBILE_ALLOW_LOCAL_HTTP' ) && true === JLIFE_MOBILE_ALLOW_LOCAL_HTTP;
}

/*
 * Where the API is open, native writes exist, so the website's form and
 * autosave must use the shared entry guard (jlife-challenges entry-lock.php):
 * the day lock, the #436 rule inside it, and a refresh for pages that carry
 * no saved version. Where it is not open, the website is unchanged.
 */
add_filter(
	'jlife_challenges_entry_guard',
	static function ( $on ) {
		return true === $on || jlife_mobile_enabled();
	}
);
