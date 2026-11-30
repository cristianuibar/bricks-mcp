<?php
/**
 * Deactivates bricks-mcp.php and reports WordPress's cached plugin update offers.
 *
 * Executed in its own PHP process by UpdateCheckerTest. With the argument
 * "concurrent-refresh", a cron update check stores a fresh update_plugins
 * transient right after the deactivation hook reads it. Prints a JSON result
 * with this plugin removed from response and no_update: each bucket is
 * plugin file => version, or null when that bucket is absent.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/load-plugin.php';

// WordPress cached an installable offer for this plugin and for another plugin,
// and a no_update row for this plugin and for a third plugin.
set_site_transient(
	'update_plugins',
	(object) [
		'response'  => [
			'bricks-mcp/bricks-mcp.php' => (object) [
				'new_version' => '99.0.0',
				'package'     => 'https://github.com/cristianuibar/bricks-mcp/releases/download/v99.0.0/bricks-mcp.zip',
			],
			'other/other.php'           => (object) [
				'new_version' => '1.0.0',
				'package'     => 'https://downloads.wordpress.org/plugin/other.1.0.0.zip',
			],
		],
		'no_update' => [
			'bricks-mcp/bricks-mcp.php' => (object) [
				'new_version' => '2.0.0',
			],
			'third/third.php'           => (object) [
				'new_version' => '3.0.0',
			],
		],
	]
);

if ( 'concurrent-refresh' === ( $argv[1] ?? '' ) ) {
	$refreshed = false;
	add_filter(
		'site_transient_update_plugins',
		static function ( $value ) use ( &$refreshed ) {
			// Cron publishes another plugin's security release once the cached data has been read.
			if ( ! $refreshed ) {
				$refreshed = true;
				set_site_transient(
					'update_plugins',
					(object) [
						'response' => [
							'other/other.php' => (object) [
								'new_version' => '1.0.1',
								'package'     => 'https://downloads.wordpress.org/plugin/other.1.0.1.zip',
							],
						],
					]
				);
			}
			return $value;
		}
	);
}

// WordPress runs the plugin's deactivation hook when the admin deactivates it.
if ( isset( $GLOBALS['_bricks_mcp_test_deactivation_hook'] ) ) {
	( $GLOBALS['_bricks_mcp_test_deactivation_hook'] )();
}

$updates = get_site_transient( 'update_plugins' );

$bucket_versions = static function ( string $bucket ) use ( $updates ): ?array {
	if ( ! is_object( $updates ) || ! isset( $updates->{$bucket} ) || ! is_array( $updates->{$bucket} ) ) {
		return null;
	}

	return array_map( static fn( $offer ) => $offer->new_version, $updates->{$bucket} );
};

echo wp_json_encode(
	[
		'response'  => $bucket_versions( 'response' ),
		'no_update' => $bucket_versions( 'no_update' ),
	]
);
