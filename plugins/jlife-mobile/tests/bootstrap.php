<?php
/**
 * PHPUnit bootstrap: the WordPress test suite with the real JLife plugins
 * (jlife-studies, jlife-huddles, jlife-challenges, jlife-auth) and this one.
 *
 * The gate is opened for the test site only (local environment, blog 1).
 * Nothing here talks to a network or a hosted site. Run via:
 *   npx wp-env run tests-cli --env-cwd=wp-content/plugins/jlife-mobile vendor/bin/phpunit
 * and with WP_MULTISITE=1 for the site-isolation cases.
 *
 * @package jlife-mobile
 */

$_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $_tests_dir ) {
	$_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( "{$_tests_dir}/includes/functions.php" ) ) {
	echo "Could not find {$_tests_dir}/includes/functions.php — is WP_TESTS_DIR set? (wp-env sets it in the tests-cli container.)" . PHP_EOL;
	exit( 1 );
}

// The site's private configuration for a local test run: enabled on blog 1 only.
define( 'JLIFE_MOBILE_ENABLED', true );
define( 'JLIFE_MOBILE_BLOG_ID', 1 );
// The optional 0.3 capabilities, switched on for the test site the same way (constants only).
// Their off state is tested through the pure decisions (test-optional-off.php).
define( 'JLIFE_MOBILE_HISTORY_ENABLED', true );
define( 'JLIFE_MOBILE_REFRESH_ENABLED', true );

require_once "{$_tests_dir}/includes/functions.php";

// Tests run inside the framework's transaction: let jlife_challenges_atomic() use a savepoint there.
tests_add_filter( 'jlife_challenges_atomic_nested', '__return_true' );

tests_add_filter(
	'muplugins_loaded',
	function () {
		$plugins = dirname( __DIR__, 2 );
		require $plugins . '/jlife-studies/jlife-studies.php';
		require $plugins . '/jlife-huddles/jlife-huddles.php';
		require $plugins . '/jlife-challenges/jlife-challenges.php';
		require $plugins . '/jlife-auth/jlife-auth.php';
		require dirname( __DIR__ ) . '/jlife-mobile.php';
	}
);

require "{$_tests_dir}/includes/bootstrap.php";

// The engine's shared fixture (real campaign calendar, participants, clock), then this plugin's.
require_once dirname( __DIR__, 2 ) . '/jlife-challenges/tests/class-jlife-challenges-testcase.php';
require_once __DIR__ . '/class-jlife-mobile-testcase.php';
