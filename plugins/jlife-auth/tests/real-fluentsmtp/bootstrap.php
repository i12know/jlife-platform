<?php
/**
 * PHPUnit bootstrap for the real-FluentSMTP harness.
 *
 * Same as ../bootstrap.php, but loads the REAL FluentSMTP first (it defines
 * wp_mail() itself), so the J-Life mail guard is exercised against the actual
 * plugin rather than a stand-in.
 *
 * Fail closed: before any plugin code is required, every extracted file is
 * hashed and the result must equal tree_sha256 in pinned-release.json. A
 * missing, stale, modified, extended or linked extraction (or an invalid pin
 * file) stops the run here.
 * (fetch-fluentsmtp.js computes the same tree hash: keep them in step.)
 * Fetch the verified plugin first:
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

$_fluentsmtp_refuse = static function () {
	echo 'Refusing to run: the FluentSMTP extraction is missing, stale, modified or linked, or pinned-release.json is invalid (it must match the pinned tree hash). Run: node plugins/jlife-auth/tests/real-fluentsmtp/fetch-fluentsmtp.js' . PHP_EOL;
	exit( 1 );
};

$_fluentsmtp_pin = json_decode( (string) file_get_contents( __DIR__ . '/pinned-release.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local file.

if (
	! is_array( $_fluentsmtp_pin )
	|| ! isset( $_fluentsmtp_pin['version'], $_fluentsmtp_pin['tree_sha256'] )
	|| ! is_string( $_fluentsmtp_pin['version'] )
	|| ! is_string( $_fluentsmtp_pin['tree_sha256'] )
	|| ! preg_match( '/^\d+\.\d+\.\d+$/', $_fluentsmtp_pin['version'] )
	|| ! preg_match( '/^[0-9a-f]{64}$/', $_fluentsmtp_pin['tree_sha256'] )
) {
	$_fluentsmtp_refuse();
}

$_fluentsmtp_cache = __DIR__ . '/vendor';
$_fluentsmtp_root  = $_fluentsmtp_cache . '/fluent-smtp-' . $_fluentsmtp_pin['version'];
$_fluentsmtp_dir   = $_fluentsmtp_root . '/fluent-smtp';

// Links are never followed: the cache folder, the extraction root and the plugin folder must be real directories.
foreach ( array( $_fluentsmtp_cache, $_fluentsmtp_root, $_fluentsmtp_dir ) as $_fluentsmtp_part ) {
	if ( is_link( $_fluentsmtp_part ) || ! is_dir( $_fluentsmtp_part ) ) {
		$_fluentsmtp_refuse();
	}
}

/**
 * Tree hash of a directory: SHA-256 over "<file sha256>  <relative/path>\n" lines in byte order of the path.
 * Returns null when the directory is missing or holds anything but regular files and directories.
 * (A plain scandir() walk: RecursiveDirectoryIterator skipped entries on Docker Desktop bind mounts.)
 */
$_fluentsmtp_tree_hash = static function ( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return null;
	}
	$files = array();
	$walk  = static function ( $current, $prefix ) use ( &$walk, &$files ) {
		foreach ( scandir( $current ) as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $current . '/' . $name;
			if ( is_link( $path ) ) {
				return false;
			}
			if ( is_dir( $path ) ) {
				if ( ! $walk( $path, $prefix . $name . '/' ) ) {
					return false;
				}
			} elseif ( is_file( $path ) ) {
				$files[] = $prefix . $name;
			} else {
				return false;
			}
		}
		return true;
	};
	if ( ! $walk( $dir, '' ) ) {
		return null;
	}
	usort( $files, 'strcmp' );
	$lines = '';
	foreach ( $files as $relative ) {
		$lines .= hash_file( 'sha256', $dir . '/' . $relative ) . '  ' . $relative . "\n";
	}
	return hash( 'sha256', $lines );
};

$_fluentsmtp_actual = $_fluentsmtp_tree_hash( $_fluentsmtp_dir );

if ( $_fluentsmtp_actual !== $_fluentsmtp_pin['tree_sha256'] ) {
	$_fluentsmtp_refuse();
}

require_once "{$_tests_dir}/includes/functions.php";

tests_add_filter(
	'muplugins_loaded',
	function () use ( $_fluentsmtp_dir ) {
		require $_fluentsmtp_dir . '/fluent-smtp.php';
		require dirname( __DIR__, 3 ) . '/jlife-challenges/jlife-challenges.php';
		require dirname( __DIR__, 2 ) . '/jlife-auth.php';
	}
);

require "{$_tests_dir}/includes/bootstrap.php";
