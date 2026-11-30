<?php
/**
 * Deactivates bricks-mcp.php and reports the stored plugin update offers.
 *
 * Executed in its own PHP process by UpdateCheckerTest. Prints JSON for the
 * raw update_plugins value: each bucket is plugin file => version, or null
 * when that bucket is absent.
 *
 * Arguments:
 * - final-read: during the raw option read, another plugin's 1.0.1 offer is
 *   stored, while the read still returns the previous row.
 * - filtered-offer: a site_transient_update_plugins callback swaps in a beta
 *   for the other plugin.
 * - ext-object-cache: the offer lives in the external object cache.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/load-plugin.php';

$scenario = $argv[1] ?? '';
wp_using_ext_object_cache( 'ext-object-cache' === $scenario );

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

if ( 'final-read' === $scenario ) {
	$GLOBALS['wpdb'] = new class() extends wpdb {
		private bool $published = false;

		public function get_row( string $query ): ?object {
			$row = parent::get_row( $query );
			if ( $this->published || ! str_contains( $query, '_site_transient_update_plugins' ) ) {
				return $row;
			}
			$this->published = true;
			update_option(
				'_site_transient_update_plugins',
				(object) [
					'response' => [
						'other/other.php' => (object) [
							'new_version' => '1.0.1',
							'package'     => 'https://downloads.wordpress.org/plugin/other.1.0.1.zip',
						],
					],
				]
			);
			return $row;
		}
	};
}

if ( 'filtered-offer' === $scenario ) {
	add_filter(
		'site_transient_update_plugins',
		static function ( $value ) {
			if ( ! is_object( $value ) || ! isset( $value->response ) || ! is_array( $value->response ) ) {
				return $value;
			}
			$filtered           = clone $value;
			$response           = $value->response;
			$response['other/other.php'] = (object) [
				'new_version' => '9.9.9-beta',
				'package'     => 'https://downloads.wordpress.org/plugin/other.9.9.9-beta.zip',
			];
			$filtered->response = $response;
			return $filtered;
		}
	);
}

// WordPress runs the plugin's deactivation hook when the admin deactivates it.
if ( isset( $GLOBALS['_bricks_mcp_test_deactivation_hook'] ) ) {
	( $GLOBALS['_bricks_mcp_test_deactivation_hook'] )();
}

$updates = wp_using_ext_object_cache()
	? ( $GLOBALS['_bricks_mcp_test_site_transients']['update_plugins'] ?? false )
	: get_option( '_site_transient_update_plugins' );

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
