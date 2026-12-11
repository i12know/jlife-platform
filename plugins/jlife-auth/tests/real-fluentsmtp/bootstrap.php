<?php
/**
 * PHPUnit bootstrap for the real-FluentSMTP harness.
 *
 * Same as ../bootstrap.php, but loads the REAL FluentSMTP first (it defines
 * wp_mail() itself), so the J-Life mail guard is exercised against the actual
 * plugin rather than a stand-in. Fetch the pinned plugin first:
 *   node plugins/jlife-auth/tests/real-fluentsmtp/fetch-fluentsmtp.js
 *
 * @package jlife-auth
 */

$_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $_tests_dir ) {
	$_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( "{$_tests_dir}/includes/functions.php" ) ) {
	echo "Could not find {$_tests_dir}/includes/functions.php — is WP_TESTS_DIR set? (wp-env sets it in the tests-cli container.)" . PHP_EOL;
	exit( 1 );
}

$_fluentsmtp_main = __DIR__ . '/vendor/fluent-smtp-2.5.0/fluent-smtp/fluent-smtp.php';

if ( ! file_exists( $_fluentsmtp_main ) ) {
	echo 'The pinned FluentSMTP is missing. Run: node plugins/jlife-auth/tests/real-fluentsmtp/fetch-fluentsmtp.js' . PHP_EOL;
	exit( 1 );
}

require_once "{$_tests_dir}/includes/functions.php";

tests_add_filter(
	'muplugins_loaded',
	function () use ( $_fluentsmtp_main ) {
		require $_fluentsmtp_main;
		require dirname( __DIR__, 3 ) . '/jlife-challenges/jlife-challenges.php';
		require dirname( __DIR__, 2 ) . '/jlife-auth.php';
	}
);

require "{$_tests_dir}/includes/bootstrap.php";
