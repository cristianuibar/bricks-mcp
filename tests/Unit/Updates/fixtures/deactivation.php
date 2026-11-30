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
 * - ext-object-cache-others: that cache lists other plugins only.
 * - stale-negative-cache: multisite, and this request still has the option
 *   cached as missing. After deactivation, get then set the transient.
 * - stale-negative-cache-retry: the same, but the compare-and-swap loses and
 *   the retried read no longer lists this plugin.
 * - stale-negative-cache-site: the single-site notoptions cache is stale.
 * - stale-negative-cache-autoload: the single-site alloptions cache is stale.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/load-plugin.php';

$scenario   = $argv[1] ?? '';
$stale_miss = in_array( $scenario, [ 'stale-negative-cache', 'stale-negative-cache-retry', 'stale-negative-cache-site' ], true );
$autoload   = 'stale-negative-cache-autoload' === $scenario;
$stale      = $stale_miss || $autoload;
$multisite  = in_array( $scenario, [ 'stale-negative-cache', 'stale-negative-cache-retry' ], true );
$external   = str_starts_with( $scenario, 'ext-object-cache' );
$GLOBALS['_bricks_mcp_test_is_multisite'] = $multisite;
wp_using_ext_object_cache( $external );

$response  = [];
$no_update = [];
if ( 'ext-object-cache-others' !== $scenario ) {
	$response['bricks-mcp/bricks-mcp.php']  = (object) [
		'new_version' => '99.0.0',
		'package'     => 'https://github.com/cristianuibar/bricks-mcp/releases/download/v99.0.0/bricks-mcp.zip',
	];
	$no_update['bricks-mcp/bricks-mcp.php'] = (object) [
		'new_version' => '2.0.0',
	];
}
$response['other/other.php']  = (object) [
	'new_version' => '1.0.0',
	'package'     => 'https://downloads.wordpress.org/plugin/other.1.0.0.zip',
];
$no_update['third/third.php'] = (object) [
	'new_version' => '3.0.0',
];

// WordPress cached an installable offer for this plugin and for another plugin,
// and a no_update row for this plugin and for a third plugin.
set_site_transient(
	'update_plugins',
	(object) [
		'response'  => $response,
		'no_update' => $no_update,
	]
);

if ( $autoload ) {
	$alloptions = wp_cache_get( 'alloptions', 'options' );
	if ( ! is_array( $alloptions ) ) {
		$alloptions = [];
	}
	$alloptions['_site_transient_update_plugins'] = maybe_serialize( $GLOBALS['_bricks_mcp_test_options']['_site_transient_update_plugins'] );
	wp_cache_set( 'alloptions', $alloptions, 'options' );
}

if ( $stale_miss ) {
	$option_name = '_site_transient_update_plugins';
	if ( $multisite ) {
		$network_id = (int) get_current_network_id();
		wp_cache_delete( $network_id . ':' . $option_name, 'site-options' );
		$notoptions = wp_cache_get( $network_id . ':notoptions', 'site-options' );
		if ( ! is_array( $notoptions ) ) {
			$notoptions = [];
		}
		$notoptions[ $option_name ] = true;
		wp_cache_set( $network_id . ':notoptions', $notoptions, 'site-options' );
	} else {
		wp_cache_delete( $option_name, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( ! is_array( $notoptions ) ) {
			$notoptions = [];
		}
		$notoptions[ $option_name ] = true;
		wp_cache_set( 'notoptions', $notoptions, 'options' );
	}
}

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

if ( 'stale-negative-cache-retry' === $scenario ) {
	$GLOBALS['wpdb'] = new class() extends wpdb {
		private bool $published = false;

		public function get_row( string $query ): ?object {
			$row = parent::get_row( $query );
			if ( $this->published || ! str_contains( $query, '_site_transient_update_plugins' ) ) {
				return $row;
			}
			$this->published = true;
			$GLOBALS['_bricks_mcp_test_options']['_site_transient_update_plugins'] = (object) [
				'response' => [
					'other/other.php' => (object) [
						'new_version' => '1.0.1',
						'package'     => 'https://downloads.wordpress.org/plugin/other.1.0.1.zip',
					],
				],
			];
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

$bucket_versions = static function ( mixed $updates, string $bucket ): ?array {
	if ( ! is_object( $updates ) || ! isset( $updates->{$bucket} ) || ! is_array( $updates->{$bucket} ) ) {
		return null;
	}

	return array_map( static fn( $offer ) => $offer->new_version, $updates->{$bucket} );
};

$encoded_buckets = static function ( mixed $updates ) use ( $bucket_versions ): array {
	return [
		'response'  => $bucket_versions( $updates, 'response' ),
		'no_update' => $bucket_versions( $updates, 'no_update' ),
	];
};

if ( $stale ) {
	$option_name = '_site_transient_update_plugins';
	$read        = get_site_transient( 'update_plugins' );
	set_site_transient(
		'update_plugins',
		(object) [
			'response'  => [
				'other/other.php' => (object) [
					'new_version' => '1.2.0',
					'package'     => 'https://downloads.wordpress.org/plugin/other.1.2.0.zip',
				],
			],
			'no_update' => [
				'third/third.php' => (object) [
					'new_version' => '3.0.0',
				],
			],
		]
	);
	$rows = $GLOBALS['_bricks_mcp_test_sitemeta_count'][ $option_name ] ?? ( array_key_exists( $option_name, $GLOBALS['_bricks_mcp_test_options'] ) ? 1 : 0 );
	echo wp_json_encode(
		[
			'read'   => $encoded_buckets( $read ),
			'stored' => $encoded_buckets( get_site_transient( 'update_plugins' ) ),
			'rows'   => (int) $rows,
		]
	);
	return;
}

$updates = wp_using_ext_object_cache()
	? ( $GLOBALS['_bricks_mcp_test_site_transients']['update_plugins'] ?? false )
	: get_option( '_site_transient_update_plugins' );

echo wp_json_encode( $encoded_buckets( $updates ) );
