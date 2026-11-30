<?php
/**
 * Plugin update checker.
 *
 * Hooks into WordPress 5.8+ Update URI system to check GitHub Releases
 * for new plugin versions.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Updates;

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * UpdateChecker class.
 *
 * Manages plugin update checking via the modern `update_plugins_{$hostname}` filter,
 * with transient-based caching.
 */
final class UpdateChecker {

	/**
	 * GitHub Releases API URL for the most recent releases.
	 *
	 * @var string
	 */
	private const GITHUB_API_URL = 'https://api.github.com/repos/cristianuibar/bricks-mcp/releases?per_page=20';

	/**
	 * Pattern a release asset URL must match: this repository's release downloads on github.com.
	 *
	 * Tag and asset segments allow only RFC 3986 unreserved characters, so no
	 * percent-encoded or backslash form of a dot segment or separator can pass.
	 * The tag also allows "+" and its encoded "%2B" for semver build metadata
	 * (v2.1.0+build.7), which GitHub percent-encodes in download URLs.
	 *
	 * @var string
	 */
	private const RELEASE_ASSET_URL_PATTERN = '#^https://github\.com/cristianuibar/bricks-mcp/releases/download/(?!\.\.?/)(?:[A-Za-z0-9._~+-]|%2[Bb])+/(?!\.\.?\z)[A-Za-z0-9._~-]+\z#';

	/**
	 * Prefix on the package URL offered to WordPress.
	 *
	 * WordPress only downloads http(s) packages, so an offer it cached can be
	 * downloaded only through verify_download(), which strips this prefix. An
	 * offer that outlives the verifier (plugin inactive) cannot be installed.
	 *
	 * @var string
	 */
	private const VERIFIED_PACKAGE_PREFIX = 'bricks-mcp-verified+';

	/**
	 * Transient key for cached update data.
	 *
	 * @var string
	 */
	private const TRANSIENT_KEY = 'bricks_mcp_update_data';

	/**
	 * Cache TTL in seconds (12 hours).
	 *
	 * @var int
	 */
	private const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Initialize update checker hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		// Modern WP 5.8+ update hook (hostname extracted from Update URI header).
		add_filter( 'update_plugins_github.com', [ $this, 'check_update' ], 10, 4 );

		// Intercept the plugin download to verify SHA-256 checksum before WP installs.
		// Runs last, so a ZIP supplied by any other download filter is verified too.
		add_filter( 'upgrader_pre_download', [ $this, 'verify_download' ], PHP_INT_MAX, 4 );

		// AJAX handler for "Check Now" button on settings page.
		add_action( 'wp_ajax_bricks_mcp_check_update', [ $this, 'ajax_check_update' ] );

		// Refresh update data on plugins page when our cache has expired.
		add_action( 'load-plugins.php', [ $this, 'maybe_refresh_on_plugins_page' ] );
	}

	/**
	 * Refresh update data when visiting the plugins page if our cache expired.
	 *
	 * WordPress only runs wp_update_plugins() on cron (every 12 hours).
	 * This ensures the plugins page always reflects the latest release by
	 * forcing a re-check when our local cache has expired.
	 *
	 * @return void
	 */
	public function maybe_refresh_on_plugins_page(): void {
		if ( false !== get_transient( self::TRANSIENT_KEY ) ) {
			return;
		}

		// Our cache expired — clear WordPress update cache and force re-check.
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
	}

	/**
	 * Check for plugin updates via the update_plugins_{$hostname} filter.
	 *
	 * @param mixed                $update      The update data. Default false.
	 * @param array<string,string> $plugin_data Plugin header data.
	 * @param string               $plugin_file Plugin file relative to plugins directory.
	 * @param array<string>        $locales     Installed locales.
	 * @return mixed Update data array if update available, original value otherwise.
	 */
	public function check_update( $update, array $plugin_data, string $plugin_file, array $locales ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature fixed by the update_plugins_{$hostname} filter.
		if ( BRICKS_MCP_PLUGIN_BASENAME !== $plugin_file ) {
			return $update;
		}

		// Offer only a trusted package with a valid checksum, so WordPress never caches an update that installs unverified.
		$remote = self::offerable( $this->get_update_data() );

		if ( empty( $remote['version'] ) ) {
			return $update;
		}

		// Only return update data if remote version is newer.
		if ( ! self::is_newer_version( (string) $plugin_data['Version'], (string) $remote['version'] ) ) {
			return $update;
		}

		return [
			'id'           => $plugin_data['UpdateURI'],
			'slug'         => 'bricks-mcp',
			'version'      => $remote['version'],
			'url'          => $remote['url'] ?? '',
			'package'      => self::VERIFIED_PACKAGE_PREFIX . $remote['package'],
			'tested'       => $remote['tested'] ?? '',
			'requires_php' => $remote['requires_php'] ?? '8.2',
		];
	}

	/**
	 * Get update data from cache or GitHub Releases API.
	 *
	 * Fetches the highest-versioned stable release from GitHub, extracts the version from
	 * `tag_name` (stripping a leading "v"), the download URL of the first
	 * `.zip` asset, and the SHA-256 from the `<zip name>.sha256` asset.
	 *
	 * @return array<string,mixed> Update data array.
	 */
	private function get_update_data(): array {
		$cached = get_transient( self::TRANSIENT_KEY );

		// Use the cache only when it is empty (a cached failure) or binds its checksum to its package.
		// Data cached by older versions paired the ZIP URL with whichever .sha256 asset came last, so it is refetched.
		if ( is_array( $cached ) && ( [] === $cached || array_key_exists( 'sha256_package', $cached ) ) ) {
			return $cached;
		}

		$response = wp_remote_get(
			self::GITHUB_API_URL,
			[
				'timeout' => 10,
				'headers' => [
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'Bricks-MCP-UpdateChecker/1.0',
				],
			]
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			// Cache empty result briefly to avoid hammering on failure.
			set_transient( self::TRANSIENT_KEY, [], 5 * MINUTE_IN_SECONDS );
			return [];
		}

		$releases = json_decode( wp_remote_retrieve_body( $response ), true );
		$release  = [];
		$version  = '';

		foreach ( is_array( $releases ) ? $releases : [] as $candidate ) {
			if ( ! is_array( $candidate ) || ! empty( $candidate['draft'] ) || ! empty( $candidate['prerelease'] ) || ! is_string( $candidate['tag_name'] ?? null ) ) {
				continue;
			}

			// Strip leading "v" from tag name (e.g. "v1.2.3" → "1.2.3").
			$candidate_version = ltrim( $candidate['tag_name'], 'v' );

			if ( 1 !== preg_match( '/^\d+\.\d+\.\d+(?:\+[0-9A-Za-z.-]+)?\z/', $candidate_version ) ) {
				continue;
			}

			if ( '' === $version || self::is_newer_version( $version, $candidate_version ) ) {
				$release = $candidate;
				$version = $candidate_version;
			}
		}

		if ( '' === $version ) {
			set_transient( self::TRANSIENT_KEY, [], 5 * MINUTE_IN_SECONDS );
			return [];
		}

		// Find the first trusted plugin ZIP, then the checksum file published for that ZIP ("<zip name>.sha256").
		$package  = '';
		$zip_name = '';
		$sha256   = '';
		$assets   = [];
		if ( ! empty( $release['assets'] ) && is_array( $release['assets'] ) ) {
			foreach ( $release['assets'] as $asset ) {
				if ( is_array( $asset ) && is_string( $asset['name'] ?? null ) ) {
					$assets[] = $asset;
				}
			}
		}
		foreach ( $assets as $asset ) {
			if ( str_ends_with( $asset['name'], '.zip' ) && self::is_release_asset_url( $asset['browser_download_url'] ?? null ) ) {
				$package  = $asset['browser_download_url'];
				$zip_name = $asset['name'];
				break;
			}
		}
		foreach ( $assets as $asset ) {
			if ( '' === $zip_name || $asset['name'] !== $zip_name . '.sha256' ) {
				continue;
			}
			$url = self::is_release_asset_url( $asset['browser_download_url'] ?? null ) ? $asset['browser_download_url'] : '';
			if ( '' !== $url ) {
				$checksum_response = wp_safe_remote_get(
					$url,
					[
						'timeout'    => 10,
						'User-Agent' => 'Bricks-MCP-UpdateChecker/1.0',
					]
				);
				// sha256sum format: "hexhash  filename" — accept only a leading 64-char hex hash.
				if ( ! is_wp_error( $checksum_response ) && 200 === wp_remote_retrieve_response_code( $checksum_response )
					&& preg_match( '/^([a-f0-9]{64})(?:\s|\z)/i', trim( wp_remote_retrieve_body( $checksum_response ) ), $matches ) ) {
					$sha256 = strtolower( $matches[1] );
				}
			}

			// A published checksum that cannot be fetched or parsed leaves the release without one:
			// it is not offered and its download is refused, and the card reports it as blocked.
			break;
		}

		$data = [
			'version'        => $version,
			'package'        => $package,
			'url'            => is_string( $release['html_url'] ?? null ) ? $release['html_url'] : '',
			'sha256'         => $sha256,
			// The package URL this checksum was read for ("<zip name>.sha256" of that ZIP).
			'sha256_package' => '' !== $sha256 ? $package : '',
		];

		// A release without its checksum yet is cached briefly, so a checksum uploaded after the ZIP is picked up soon.
		set_transient( self::TRANSIENT_KEY, $data, '' !== $sha256 ? self::CACHE_TTL : 5 * MINUTE_IN_SECONDS );

		return $data;
	}

	/**
	 * Verify the downloaded plugin ZIP against the expected SHA-256 hash.
	 *
	 * Hooked to `upgrader_pre_download`. Returning a file path short-circuits
	 * WordPress's own download and uses our already-verified temp file. A ZIP
	 * that an earlier filter supplied for this plugin is verified the same way.
	 * Returning WP_Error aborts the update with a clear error message, including
	 * when the release has no valid checksum. Returning false (the default $reply
	 * value) lets WordPress handle downloads for other plugins normally.
	 *
	 * The expected hash comes from the cached release data (refetched if the cache
	 * is empty or does not bind the hash to its package), because WordPress often installs from its own cached update data
	 * without running check_update() in the same request.
	 *
	 * @param false|string|\WP_Error $reply      Current reply value (false = not handled yet, string = ZIP path from an earlier filter).
	 * @param string                 $package    URL of the package to download.
	 * @param \WP_Upgrader           $upgrader   WP_Upgrader instance.
	 * @param array<string,mixed>    $hook_extra Extra data about the update (includes 'plugin' key).
	 * @return false|string|\WP_Error
	 */
	public function verify_download( $reply, string $package, $upgrader, array $hook_extra ) {
		// Only verify our own plugin (same basename check_update() offers updates for) — leave other plugins untouched.
		$plugin = $hook_extra['plugin'] ?? '';
		if ( BRICKS_MCP_PLUGIN_BASENAME !== $plugin ) {
			return $reply;
		}

		// An earlier filter already aborted the download.
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}

		// Offers carry the release URL behind a prefix only this verifier resolves.
		if ( str_starts_with( $package, self::VERIFIED_PACKAGE_PREFIX ) ) {
			$package = substr( $package, strlen( self::VERIFIED_PACKAGE_PREFIX ) );
		}

		// Refuse a package that is not one of this repository's release downloads.
		if ( ! self::is_release_asset_url( $package ) ) {
			return new \WP_Error(
				'untrusted_package',
				__( 'Update refused: the package URL is not a Bricks MCP release download on GitHub.', 'bricks-mcp' )
			);
		}

		// Refuse the update when the release has no valid checksum.
		$remote   = $this->get_update_data();
		$expected = self::release_sha256( $remote );
		if ( '' === $expected ) {
			return new \WP_Error(
				'checksum_missing',
				__( 'Update integrity check failed: the release has no valid SHA-256 checksum file.', 'bricks-mcp' )
			);
		}

		// The checksum belongs to one release: refuse a package from an older offer WordPress still has cached.
		if ( ( $remote['package'] ?? '' ) !== $package ) {
			return new \WP_Error(
				'stale_package',
				__( 'Update refused: the update offer is out of date. Check for updates again.', 'bricks-mcp' )
			);
		}

		if ( false === $reply ) {
			// Download the ZIP ourselves so we can verify it before WordPress uses it.
			$temp_file = download_url( $package );

			if ( is_wp_error( $temp_file ) ) {
				return $temp_file;
			}
		} elseif ( is_string( $reply ) ) {
			// Verify the ZIP an earlier filter supplied; it is not ours to delete.
			$temp_file = $reply;
		} else {
			$temp_file = '';
		}

		$actual_hash = ( '' !== $temp_file && is_file( $temp_file ) ) ? hash_file( 'sha256', $temp_file ) : false;

		if ( ! is_string( $actual_hash ) || ! hash_equals( $expected, $actual_hash ) ) {
			if ( false === $reply ) {
				wp_delete_file( $temp_file );
			}
			return new \WP_Error(
				'checksum_mismatch',
				__( 'Update integrity check failed: SHA-256 checksum does not match expected value.', 'bricks-mcp' )
			);
		}

		// Hash matches — return the verified temp file path so WordPress skips its redundant download.
		return $temp_file;
	}

	/**
	 * The release's SHA-256 checksum, lowercased, or '' when it has no valid one
	 * or it was not read for the release's package.
	 *
	 * @param array<string,mixed> $remote Release data from get_update_data().
	 * @return string
	 */
	private static function release_sha256( array $remote ): string {
		$sha256 = is_string( $remote['sha256'] ?? null ) ? strtolower( $remote['sha256'] ) : '';
		$bound  = '' !== ( $remote['package'] ?? '' ) && ( $remote['sha256_package'] ?? null ) === $remote['package'];

		return $bound && 1 === preg_match( '/^[0-9a-f]{64}\z/', $sha256 ) ? $sha256 : '';
	}

	/**
	 * The release data when WordPress can be offered it: a trusted package with a
	 * checksum read for that package. Otherwise [], so nothing advertises it.
	 *
	 * @param array<string,mixed> $remote Release data from get_update_data().
	 * @return array<string,mixed>
	 */
	private static function offerable( array $remote ): array {
		return self::is_release_asset_url( $remote['package'] ?? null ) && '' !== self::release_sha256( $remote ) ? $remote : [];
	}

	/**
	 * Update status for the Settings card: the offerable release data plus
	 * `update_available`, whether WordPress is offered a newer release, and
	 * `blocked_version`, the version of a newer release it is not offered
	 * because no valid checksum was read for its package ('' when none).
	 *
	 * @param array<string,mixed> $remote Release data from get_update_data().
	 * @return array<string,mixed>
	 */
	private static function update_status( array $remote ): array {
		$data     = self::offerable( $remote );
		$version  = is_string( $remote['version'] ?? null ) ? $remote['version'] : '';
		$is_newer = '' !== $version && self::is_newer_version( BRICKS_MCP_VERSION, $version );

		$data['update_available'] = $is_newer && [] !== $data;
		$data['blocked_version']  = $is_newer && ! $data['update_available'] ? $version : '';

		return $data;
	}

	/**
	 * Whether a release version takes precedence over the installed version.
	 *
	 * Build metadata ("+build.7") is ignored, as SemVer gives it no precedence:
	 * 2.1.0+build.7 is not newer than 2.1.0+build.6 or 2.1.0.
	 *
	 * @param string $installed Installed plugin version.
	 * @param string $release   Release version.
	 * @return bool
	 */
	public static function is_newer_version( string $installed, string $release ): bool {
		return version_compare( (string) preg_replace( '/\+.*\z/s', '', $installed ), (string) preg_replace( '/\+.*\z/s', '', $release ), '<' );
	}

	/**
	 * Whether a URL is a release asset download of this repository on github.com over https.
	 *
	 * @param mixed $url Candidate URL from the release JSON or the update transient.
	 * @return bool
	 */
	private static function is_release_asset_url( $url ): bool {
		return is_string( $url ) && 1 === preg_match( self::RELEASE_ASSET_URL_PATTERN, $url );
	}

	/**
	 * Remove this plugin's entries from WordPress's cached plugin updates.
	 *
	 * Runs on plugin deactivation: an inactive plugin loads no verifier, so a
	 * cached offer must not stay installable.
	 *
	 * @return void
	 */
	public static function forget_update_offer(): void {
		if ( function_exists( 'wp_installing' ) && wp_installing() ) {
			return;
		}

		if ( wp_using_ext_object_cache() ) {
			if ( self::cached_update_offers_plugin( wp_cache_get( 'update_plugins', 'site-transient' ) ) ) {
				delete_site_transient( 'update_plugins' );
			}
			return;
		}

		$option_name = '_site_transient_update_plugins';

		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$raw = self::read_raw_update_plugins_option( $option_name );
			if ( ! is_string( $raw ) ) {
				return;
			}

			$updates = maybe_unserialize( $raw );
			if ( ! self::drop_cached_plugin_entries( $updates ) ) {
				self::refresh_update_plugins_option_cache( $option_name, $updates );
				return;
			}

			$replaced = self::replace_update_plugins_option( $option_name, $raw, $updates );
			if ( false === $replaced ) {
				self::delete_unchanged_update_plugins_offer( $option_name, $raw );
				return;
			}
			if ( $replaced > 0 ) {
				self::refresh_update_plugins_option_cache( $option_name, $updates );
				return;
			}
		}

		$raw = self::read_raw_update_plugins_option( $option_name );
		if ( ! is_string( $raw ) ) {
			return;
		}

		self::delete_unchanged_update_plugins_offer( $option_name, $raw );
	}

	/**
	 * Whether the cached update record offers an installable release of this plugin.
	 *
	 * @param mixed $updates Value of the update_plugins site transient.
	 * @return bool
	 */
	private static function cached_update_offers_plugin( mixed $updates ): bool {
		return is_object( $updates )
			&& isset( $updates->response )
			&& is_array( $updates->response )
			&& array_key_exists( BRICKS_MCP_PLUGIN_BASENAME, $updates->response );
	}

	/**
	 * Drop this plugin from the response and no_update lists of a cached update record.
	 *
	 * @param mixed $updates Value of the update_plugins site transient.
	 * @return bool Whether an entry was removed.
	 */
	private static function drop_cached_plugin_entries( mixed $updates ): bool {
		if ( ! is_object( $updates ) ) {
			return false;
		}

		$removed = false;

		foreach ( [ 'response', 'no_update' ] as $bucket ) {
			if ( ! isset( $updates->{$bucket} ) || ! is_array( $updates->{$bucket} ) || ! array_key_exists( BRICKS_MCP_PLUGIN_BASENAME, $updates->{$bucket} ) ) {
				continue;
			}

			unset( $updates->{$bucket}[ BRICKS_MCP_PLUGIN_BASENAME ] );
			$removed = true;
		}

		return $removed;
	}

	/**
	 * Raw option_value or meta_value of the update_plugins site transient.
	 *
	 * @param string $option_name Option name (`_site_transient_update_plugins`).
	 * @return string|null Serialized stored value, or null when the row is absent.
	 */
	private static function read_raw_update_plugins_option( string $option_name ): ?string {
		global $wpdb;

		if ( is_multisite() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- get_site_option() applies filters and does not return the stored bytes.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT meta_value AS option_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d LIMIT 1",
					$option_name,
					(int) get_current_network_id()
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- get_option() applies filters and does not return the stored bytes.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
					$option_name
				)
			);
		}

		if ( ! is_object( $row ) || ! is_string( $row->option_value ) ) {
			return null;
		}

		return $row->option_value;
	}

	/**
	 * Replace the stored transient when it still holds $expected_raw.
	 *
	 * @param string $option_name  Option name (`_site_transient_update_plugins`).
	 * @param string $expected_raw Serialized value read before the update.
	 * @param object $updates      Transient value with this plugin removed.
	 * @return int|false Rows changed, 0 when a concurrent write kept the row, false when the database refused the UPDATE.
	 */
	private static function replace_update_plugins_option( string $option_name, string $expected_raw, object $updates ): int|false {
		global $wpdb;

		$serialized = maybe_serialize( $updates );

		if ( is_multisite() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- update_site_option() cannot match the previous value in its UPDATE.
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->sitemeta} SET meta_value = %s WHERE site_id = %d AND meta_key = %s AND CAST( CONVERT( meta_value USING utf8mb4 ) AS BINARY ) = CAST( CONVERT( %s USING utf8mb4 ) AS BINARY )",
					$serialized,
					(int) get_current_network_id(),
					$option_name,
					$expected_raw
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() cannot match the previous value in its UPDATE.
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST( CONVERT( option_value USING utf8mb4 ) AS BINARY ) = CAST( CONVERT( %s USING utf8mb4 ) AS BINARY )",
					$serialized,
					$option_name,
					$expected_raw
				)
			);
		}

		return false === $result ? false : (int) $result;
	}

	/**
	 * Delete the stored update row when that read still offers this plugin and its bytes are unchanged.
	 *
	 * @param string $option_name  Option name (`_site_transient_update_plugins`).
	 * @param string $expected_raw Serialized value of the last read.
	 * @return void
	 */
	private static function delete_unchanged_update_plugins_offer( string $option_name, string $expected_raw ): void {
		if ( ! self::cached_update_offers_plugin( maybe_unserialize( $expected_raw ) ) ) {
			return;
		}

		$deleted = self::delete_update_plugins_row( $option_name, $expected_raw );
		if ( false === $deleted ) {
			return;
		}
		if ( $deleted > 0 ) {
			self::refresh_update_plugins_option_cache( $option_name, false );
			return;
		}

		$raw = self::read_raw_update_plugins_option( $option_name );
		if ( ! is_string( $raw ) ) {
			self::refresh_update_plugins_option_cache( $option_name, false );
			return;
		}

		$updates = maybe_unserialize( $raw );
		if ( self::cached_update_offers_plugin( $updates ) ) {
			return;
		}

		self::refresh_update_plugins_option_cache( $option_name, $updates );
	}

	/**
	 * Delete the stored transient when it still holds $expected_raw.
	 *
	 * @param string $option_name  Option name (`_site_transient_update_plugins`).
	 * @param string $expected_raw Serialized value read before the delete.
	 * @return int|false Rows deleted, 0 when a concurrent write kept the row, false when the database refused the DELETE.
	 */
	private static function delete_update_plugins_row( string $option_name, string $expected_raw ): int|false {
		global $wpdb;

		if ( is_multisite() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_site_option() cannot match the previous value in its DELETE.
			$result = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s AND CAST( CONVERT( meta_value USING utf8mb4 ) AS BINARY ) = CAST( CONVERT( %s USING utf8mb4 ) AS BINARY )",
					(int) get_current_network_id(),
					$option_name,
					$expected_raw
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() cannot match the previous value in its DELETE.
			$result = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST( CONVERT( option_value USING utf8mb4 ) AS BINARY ) = CAST( CONVERT( %s USING utf8mb4 ) AS BINARY )",
					$option_name,
					$expected_raw
				)
			);
		}

		return false === $result ? false : (int) $result;
	}

	/**
	 * Point the option cache at the value just written and drop the negative cache.
	 *
	 * @param string $option_name Option name (`_site_transient_update_plugins`).
	 * @param mixed  $updates     Value stored for the option.
	 * @return void
	 */
	private static function refresh_update_plugins_option_cache( string $option_name, mixed $updates ): void {
		if ( is_multisite() ) {
			$network_id = (int) get_current_network_id();
			if ( is_object( $updates ) ) {
				wp_cache_set( $network_id . ':' . $option_name, $updates, 'site-options' );
			} else {
				wp_cache_delete( $network_id . ':' . $option_name, 'site-options' );
			}
			self::unset_notoptions( $network_id . ':notoptions', 'site-options', $option_name );
			return;
		}

		wp_cache_delete( $option_name, 'options' );
		self::unset_notoptions( 'notoptions', 'options', $option_name );

		$alloptions = wp_cache_get( 'alloptions', 'options' );
		if ( ! is_array( $alloptions ) || ! array_key_exists( $option_name, $alloptions ) ) {
			return;
		}
		if ( is_object( $updates ) ) {
			$alloptions[ $option_name ] = maybe_serialize( $updates );
		} else {
			unset( $alloptions[ $option_name ] );
		}
		wp_cache_set( 'alloptions', $alloptions, 'options' );
	}

	/**
	 * Remove one option from a negative-cache map.
	 *
	 * @param string $cache_key   Cache key of the notoptions map.
	 * @param string $group       Cache group.
	 * @param string $option_name Option name stored in the map.
	 * @return void
	 */
	private static function unset_notoptions( string $cache_key, string $group, string $option_name ): void {
		$notoptions = wp_cache_get( $cache_key, $group );
		if ( ! is_array( $notoptions ) || ! isset( $notoptions[ $option_name ] ) ) {
			return;
		}

		unset( $notoptions[ $option_name ] );
		wp_cache_set( $cache_key, $notoptions, $group );
	}

	/**
	 * Clear the cached update data.
	 *
	 * @return void
	 */
	public function clear_cache(): void {
		delete_transient( self::TRANSIENT_KEY );
	}

	/**
	 * Get cached update data without triggering a remote fetch.
	 *
	 * Used by the Settings page version card to display update status.
	 *
	 * @return array<string,mixed> Update status of the cached release (see update_status()); no release data if no cache or WordPress cannot be offered the release.
	 */
	public function get_cached_update_data(): array {
		$cached = get_transient( self::TRANSIENT_KEY );

		return self::update_status( is_array( $cached ) ? $cached : [] );
	}

	/**
	 * AJAX handler for "Check Now" button.
	 *
	 * Clears all caches and forces a fresh update check. Responds with the
	 * update status of the fresh release data (see update_status()).
	 *
	 * @return void
	 */
	public function ajax_check_update(): void {
		check_ajax_referer( 'bricks_mcp_settings_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'bricks-mcp' ) ], 403 );
		}

		// Clear our own cache.
		$this->clear_cache();

		// Clear WordPress core update cache.
		delete_site_transient( 'update_plugins' );

		// Force WordPress to re-check all plugin updates.
		wp_update_plugins();

		// Fetch fresh data; precedence is decided here, with the rule WordPress uses, so build metadata never shows an update.
		wp_send_json_success( self::update_status( $this->get_update_data() ) );
	}
}
