<?php
/**
 * PHPUnit bootstrap for the WordPress test suite.
 *
 * @package AutoRedirectCleaner
 */

$arc_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $arc_tests_dir ) {
	$arc_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $arc_tests_dir . '/includes/functions.php' ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI bootstrap message.
	fwrite( STDERR, "Could not find the WordPress test suite. Set the WP_TESTS_DIR environment variable.\n" );
	exit( 1 );
}

require_once $arc_tests_dir . '/includes/functions.php';

if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	$arc_polyfills = dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills';

	if ( file_exists( $arc_polyfills . '/phpunitpolyfills-autoload.php' ) ) {
		define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $arc_polyfills );
	}
}

tests_add_filter(
	'muplugins_loaded',
	function () {
		require_once dirname( __DIR__ ) . '/auto-redirect-cleaner.php';
	}
);

require $arc_tests_dir . '/includes/bootstrap.php';
