<?php
/**
 * Local overlap evidence (P1A), step 1: a synthetic fixture on a local
 * development site. Run only on a developer's loopback wp-env, never on a
 * hosted site:
 *
 * Usage:
 *
 *   wp eval-file wp-content/plugins/jlife-mobile/tests/overlap/setup.php <participants>
 *
 * It refuses to run unless the environment type is `local` and the API gate is
 * open. It makes one campaign whose today is plan day 38 (d001 is a past open
 * day), one group, and <participants> synthetic `@example.test` participants
 * with consent. For each it prints a native bearer session and a website
 * logged-in cookie with its REST and SOAP-form nonces, as JSON, for run.sh.
 * Nothing here is part of the plugin; PHPUnit does not load this folder.
 *
 * @package jlife-mobile
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited,WordPress.Security.ValidatedSanitizedInput -- a CLI fixture script.

if ( ! defined( 'WP_CLI' ) || 'local' !== wp_get_environment_type() || ! function_exists( 'jlife_mobile_enabled' ) || ! jlife_mobile_enabled() ) {
	fwrite( STDERR, "Refused: needs WP-CLI, a local environment and the open API gate.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit( 1 );
}

$jlife_count = max( 1, (int) ( $args[0] ?? 10 ) );
$jlife_run   = strtolower( wp_generate_password( 6, false ) );
$jlife_org   = 1;
wp_set_current_user( $jlife_org );

$jlife_plan = json_decode( (string) file_get_contents( WP_PLUGIN_DIR . '/jlife-studies/tests/fixtures/plan-primary.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
$jlife_got  = jlife_studies_import_reading_plan( $jlife_plan );
if ( is_wp_error( $jlife_got ) && 'jlife_plan_exists' !== $jlife_got->get_error_code() ) {
	WP_CLI::error( 'plan: ' . $jlife_got->get_error_code() );
}

$jlife_start = gmdate( 'Y-m-d', strtotime( wp_date( 'Y-m-d' ) . ' -37 days' ) ); // Today is day 38.
$jlife_cid   = jlife_challenges_create_campaign(
	$jlife_org,
	array(
		'campaign_key' => 'p1a-overlap-' . $jlife_run,
		'plan_id'      => 'rpl-life-and-teachings-of-jesus-2026',
		'title'        => 'P1A overlap (synthetic)',
		'start_date'   => $jlife_start,
		'end_date'     => gmdate( 'Y-m-d', strtotime( $jlife_start . ' +103 days' ) ),
		'status'       => 'active',
	)
);
if ( ! is_int( $jlife_cid ) ) {
	WP_CLI::error( 'campaign: ' . ( is_wp_error( $jlife_cid ) ? $jlife_cid->get_error_code() : 'failed' ) );
}
$jlife_group = jlife_challenges_create_group( $jlife_org, $jlife_cid, 'Overlap group' );
if ( is_wp_error( $jlife_group ) ) {
	WP_CLI::error( 'group: ' . $jlife_group->get_error_code() );
}

$jlife_out = array(
	'run'          => $jlife_run,
	'campaign_id'  => $jlife_cid,
	'group_id'     => (int) $jlife_group['id'],
	'cookie_name'  => LOGGED_IN_COOKIE,
	'participants' => array(),
);
for ( $jlife_i = 1; $jlife_i <= $jlife_count; $jlife_i++ ) {
	$jlife_uid = wp_insert_user(
		array(
			'user_login' => "p1a-ovl-{$jlife_run}-{$jlife_i}",
			'user_email' => "p1a-ovl-{$jlife_run}-{$jlife_i}@example.test",
			'user_pass'  => wp_generate_password( 32 ),
			'role'       => 'subscriber',
		)
	);
	if ( is_wp_error( $jlife_uid ) ) {
		WP_CLI::error( 'user: ' . $jlife_uid->get_error_code() );
	}
	if ( is_multisite() ) {
		add_user_to_blog( get_current_blog_id(), $jlife_uid, 'subscriber' );
	}
	update_user_meta( $jlife_uid, 'jlife_consent_version', JLIFE_AUTH_CONSENT_VERSION );
	wp_set_current_user( $jlife_org );
	$jlife_enrolled = jlife_challenges_enroll( $jlife_org, $jlife_uid, (int) $jlife_group['id'] );
	if ( ! is_int( $jlife_enrolled ) ) {
		WP_CLI::error( 'enroll: ' . ( is_wp_error( $jlife_enrolled ) ? $jlife_enrolled->get_error_code() : 'failed' ) );
	}
	$jlife_session = jlife_mobile_start_session( $jlife_uid );

	// A website session: the logged-in cookie, and nonces made with that session, as a browser would hold them.
	$jlife_expires               = time() + HOUR_IN_SECONDS;
	$jlife_token                 = WP_Session_Tokens::get_instance( $jlife_uid )->create( $jlife_expires );
	$jlife_cookie                = wp_generate_auth_cookie( $jlife_uid, $jlife_expires, 'logged_in', $jlife_token );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $jlife_cookie;
	wp_set_current_user( $jlife_uid );
	$jlife_out['participants'][] = array(
		'user_id'    => $jlife_uid,
		'bearer'     => $jlife_session['token'],
		'cookie'     => $jlife_cookie,
		'rest_nonce' => wp_create_nonce( 'wp_rest' ),
		'soap_nonce' => array(
			'd001' => wp_create_nonce( 'jlife_soap_' . $jlife_cid . '_d001' ),
			'd038' => wp_create_nonce( 'jlife_soap_' . $jlife_cid . '_d038' ),
		),
	);
	unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	wp_set_current_user( $jlife_org );
}
echo wp_json_encode( $jlife_out ) . "\n";
