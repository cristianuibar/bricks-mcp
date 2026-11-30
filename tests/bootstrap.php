<?php
/**
 * PHPUnit bootstrap file.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

// Define testing constant.
if ( ! defined( 'BRICKS_MCP_TESTING' ) ) {
	define( 'BRICKS_MCP_TESTING', true );
}

// Get the WordPress test suite directory.
$_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $_tests_dir ) {
	$_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

// Check if the WordPress test suite is available.
if ( ! file_exists( "{$_tests_dir}/includes/functions.php" ) ) {
	// Fall back to simple unit tests without WordPress.
	require_once __DIR__ . '/bootstrap-simple.php';
	return;
}

// Load WordPress test functions.
require_once "{$_tests_dir}/includes/functions.php";

/**
 * Manually load the plugin.
 *
 * @return void
 */
function _manually_load_plugin(): void {
	require dirname( __DIR__ ) . '/bricks-mcp.php';

	// wp-env installs the MCP Adapter; load it so tests reach the real MCP endpoint.
	if ( file_exists( WP_PLUGIN_DIR . '/mcp-adapter/mcp-adapter.php' ) ) {
		require WP_PLUGIN_DIR . '/mcp-adapter/mcp-adapter.php';
	}

	// Bricks is proprietary and absent here, so bricks_mcp_init() stops before it registers the abilities.
	if ( ! class_exists( '\Bricks\Abilities\Manager' ) ) {
		( new BricksMCP\Abilities\Registrar() )->init();
	}
}
tests_add_filter( 'muplugins_loaded', '_manually_load_plugin' );

// Start up the WordPress test environment.
require "{$_tests_dir}/includes/bootstrap.php";
