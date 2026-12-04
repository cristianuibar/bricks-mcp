<?php
/**
 * WordPress function stubs for unit tests without WordPress.
 *
 * Defined in the GLOBAL namespace so that namespaced plugin code
 * (BricksMCP\MCP\*, BricksMCP\Admin\*, etc.) can find them via
 * PHP's namespace fallback resolution.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound

// ---------------------------------------------------------------------------
// WordPress time constants.
// ---------------------------------------------------------------------------
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

// ---------------------------------------------------------------------------
// Controllable globals — tests set these in setUp() to drive stub behavior.
// ---------------------------------------------------------------------------
$GLOBALS['_bricks_mcp_test_cache']            = [];
$GLOBALS['_bricks_mcp_test_settings']         = [];
$GLOBALS['_bricks_mcp_test_ext_object_cache'] = true;
$GLOBALS['_bricks_mcp_test_transients']       = [];
$GLOBALS['_bricks_mcp_test_options']          = [];
// Frozen clock (Unix seconds); when set, transients expire against it.
$GLOBALS['_bricks_mcp_test_now']                = null;
$GLOBALS['_bricks_mcp_test_transient_expiries'] = [];

// ---------------------------------------------------------------------------
// WP_Error class.
// ---------------------------------------------------------------------------
if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Minimal WP_Error stub.
	 */
	class WP_Error {
		/** @var string */
		public string $code;
		/** @var string */
		public string $message;
		/** @var mixed */
		public mixed $data;

		/**
		 * @param string $code    Error code.
		 * @param string $message Error message.
		 * @param mixed  $data    Additional data.
		 */
		public function __construct( string $code = '', string $message = '', mixed $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message( string $code = '' ): string {
			return $this->message;
		}

		public function get_error_data( string $code = '' ): mixed {
			return $this->data;
		}
		public function has_errors(): bool {
			return '' !== $this->code;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/**
	 * Minimal WP_REST_Response stub.
	 */
	class WP_REST_Response {
		/** @var mixed */
		protected mixed $data;

		/** @var int */
		protected int $status;

		/** @var array<string, string> */
		protected array $headers = [];

		/**
		 * @param mixed $data   Response data.
		 * @param int   $status HTTP status code.
		 */
		public function __construct( mixed $data = null, int $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}

		public function get_data(): mixed {
			return $this->data;
		}

		public function get_status(): int {
			return $this->status;
		}

		public function header( string $key, string $value ): void {
			$this->headers[ $key ] = $value;
		}

		/**
		 * @return array<string, string>
		 */
		public function get_headers(): array {
			return $this->headers;
		}
	}
}

// ---------------------------------------------------------------------------
// Core WordPress functions.
// ---------------------------------------------------------------------------
if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $option, mixed $default = false ): mixed {
		if ( 'bricks_mcp_settings' === $option && ! array_key_exists( $option, $GLOBALS['_bricks_mcp_test_options'] ) ) {
			return $GLOBALS['_bricks_mcp_test_settings'] ?: $default;
		}
		$pre = apply_filters( "pre_option_{$option}", false, $option, $default );
		if ( false !== $pre ) {
			return $pre;
		}
		if ( 1 !== get_current_blog_id() ) {
			return $GLOBALS['_bricks_mcp_test_blog_options'][ get_current_blog_id() ][ $option ] ?? $default;
		}
		// Like WordPress, a stored value passes the option_{$option} filter and a missing one the default_option_{$option} filter.
		$alloptions = wp_load_alloptions();
		if ( isset( $alloptions[ $option ] ) ) {
			return apply_filters( "option_{$option}", maybe_unserialize( $alloptions[ $option ] ), $option );
		}
		if ( array_key_exists( $option, $GLOBALS['_bricks_mcp_test_options'] ) ) {
			return apply_filters( "option_{$option}", $GLOBALS['_bricks_mcp_test_options'][ $option ], $option );
		}
		return apply_filters( "default_option_{$option}", $default, $option, func_num_args() > 1 );
	}
}

if ( ! function_exists( 'wp_load_alloptions' ) ) {
	/**
	 * @return array<string, mixed>
	 */
	function wp_load_alloptions(): array {
		$alloptions = apply_filters( 'pre_wp_load_alloptions', null, false );
		if ( is_array( $alloptions ) ) {
			return $alloptions;
		}
		$alloptions = wp_cache_get( 'alloptions', 'options' );
		return (array) apply_filters( 'alloptions', is_array( $alloptions ) ? $alloptions : [] );
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $option, mixed $value, mixed $autoload = null ): bool {
		unset( $autoload );
		$GLOBALS['_bricks_mcp_test_options'][ $option ] = $value;
		$alloptions = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $alloptions ) && array_key_exists( $option, $alloptions ) ) {
			$alloptions[ $option ] = maybe_serialize( $value );
			wp_cache_set( 'alloptions', $alloptions, 'options' );
		}
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
			unset( $notoptions[ $option ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( string $option ): bool {
		$existed = array_key_exists( $option, $GLOBALS['_bricks_mcp_test_options'] );
		unset( $GLOBALS['_bricks_mcp_test_options'][ $option ] );
		return $existed;
	}
}

// ---------------------------------------------------------------------------
// Object cache functions.
// ---------------------------------------------------------------------------
if ( ! function_exists( 'wp_cache_add' ) ) {
	function wp_cache_add( string $key, mixed $data, string $group = '', int $expire = 0 ): bool {
		$full_key = $group . ':' . $key;
		if ( array_key_exists( $full_key, $GLOBALS['_bricks_mcp_test_cache'] ) ) {
			return false;
		}
		$GLOBALS['_bricks_mcp_test_cache'][ $full_key ] = $data;
		return true;
	}
}

if ( ! function_exists( 'wp_cache_incr' ) ) {
	function wp_cache_incr( string $key, int $offset = 1, string $group = '' ): int|false {
		$full_key = $group . ':' . $key;
		if ( ! array_key_exists( $full_key, $GLOBALS['_bricks_mcp_test_cache'] ) ) {
			return false;
		}
		$GLOBALS['_bricks_mcp_test_cache'][ $full_key ] += $offset;
		return $GLOBALS['_bricks_mcp_test_cache'][ $full_key ];
	}
}

if ( ! function_exists( 'wp_cache_get' ) ) {
	function wp_cache_get( int|string $key, string $group = '', bool $force = false, ?bool &$found = null ): mixed {
		unset( $force );
		$full_key = $group . ':' . $key;
		if ( ! array_key_exists( $full_key, $GLOBALS['_bricks_mcp_test_cache'] ) ) {
			$found = false;
			return false;
		}
		$found = true;
		return $GLOBALS['_bricks_mcp_test_cache'][ $full_key ];
	}
}

if ( ! function_exists( 'wp_cache_set' ) ) {
	function wp_cache_set( int|string $key, mixed $data, string $group = '', int $expire = 0 ): bool {
		unset( $expire );
		$GLOBALS['_bricks_mcp_test_cache'][ $group . ':' . $key ] = $data;
		// WordPress caches a post's meta in the post_meta group as key => stored values; get_post_meta() models it as key => value.
		if ( 'post_meta' === $group && is_array( $GLOBALS['_bricks_mcp_test_post_meta_cache'] ?? null ) ) {
			$GLOBALS['_bricks_mcp_test_post_meta_cache'][ (int) $key ] = array_map( static fn( array $values ): mixed => maybe_unserialize( $values[0] ), $data );
		}
		// get_post() models the request's post cache on its own.
		if ( 'posts' === $group && is_array( $GLOBALS['_bricks_mcp_test_post_cache'] ?? null ) && $data instanceof WP_Post ) {
			$GLOBALS['_bricks_mcp_test_post_cache'][ (int) $key ] = clone $data;
		}
		return true;
	}
}

if ( ! function_exists( 'wp_cache_set_posts_last_changed' ) ) {
	function wp_cache_set_posts_last_changed(): void {
		wp_cache_set( 'last_changed', microtime(), 'posts' );
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( int|string $key, string $group = '' ): bool {
		$full_key = $group . ':' . $key;
		$existed  = array_key_exists( $full_key, $GLOBALS['_bricks_mcp_test_cache'] );
		unset( $GLOBALS['_bricks_mcp_test_cache'][ $full_key ] );
		// WordPress keeps a post's meta cache in the post_meta group, which get_post_meta() models on its own.
		if ( 'post_meta' === $group && isset( $GLOBALS['_bricks_mcp_test_post_meta_cache'][ (int) $key ] ) ) {
			unset( $GLOBALS['_bricks_mcp_test_post_meta_cache'][ (int) $key ] );
			$existed = true;
		}
		return $existed;
	}
}

if ( ! function_exists( 'wp_cache_flush' ) ) {
	function wp_cache_flush(): bool {
		$GLOBALS['_bricks_mcp_test_cache'] = [];
		return true;
	}
}

if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
	function wp_using_ext_object_cache( ?bool $using = null ): bool {
		if ( null !== $using ) {
			$GLOBALS['_bricks_mcp_test_ext_object_cache'] = $using;
		}
		return (bool) ( $GLOBALS['_bricks_mcp_test_ext_object_cache'] ?? false );
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite(): bool {
		return (bool) ( $GLOBALS['_bricks_mcp_test_is_multisite'] ?? false );
	}
}

if ( ! function_exists( 'get_current_network_id' ) ) {
	function get_current_network_id(): int {
		return (int) ( $GLOBALS['_bricks_mcp_test_network_id'] ?? 1 );
	}
}

if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( mixed $data ): mixed {
		if ( ! is_string( $data ) ) {
			return $data;
		}
		$trimmed = trim( $data );
		$length  = strlen( $trimmed );
		$first   = $length > 0 ? $trimmed[0] : '';
		$last    = $length > 0 ? $trimmed[ $length - 1 ] : '';
		$typed   = ( 'N' === $first && ';' === $last )
			|| ( in_array( $first, [ 'b', 'i', 'd', 's', 'a', 'O', 'C' ], true ) && ':' === ( $trimmed[1] ?? '' ) && ( ';' === $last || '}' === $last ) );
		if ( ! $typed ) {
			return $data;
		}
		$value = unserialize( $trimmed );
		if ( false === $value && 'b:0;' !== $trimmed ) {
			return $data;
		}
		return $value;
	}
}

// ---------------------------------------------------------------------------
// Transient functions.
// ---------------------------------------------------------------------------
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( string $transient ): mixed {
		$now    = $GLOBALS['_bricks_mcp_test_now'] ?? null;
		$expiry = $GLOBALS['_bricks_mcp_test_transient_expiries'][ $transient ] ?? null;
		// Like core's `$timeout < time()`: still served at the expiry second.
		if ( null !== $now && null !== $expiry && $now > $expiry ) {
			delete_transient( $transient );
		}
		return $GLOBALS['_bricks_mcp_test_transients'][ $transient ] ?? false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( string $transient, mixed $value, int $expiration = 0 ): bool {
		$GLOBALS['_bricks_mcp_test_transients'][ $transient ] = $value;
		$now = $GLOBALS['_bricks_mcp_test_now'] ?? null;
		if ( null !== $now && $expiration > 0 ) {
			$GLOBALS['_bricks_mcp_test_transient_expiries'][ $transient ] = $now + $expiration;
		} else {
			unset( $GLOBALS['_bricks_mcp_test_transient_expiries'][ $transient ] );
		}
		return true;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( string $transient ): bool {
		unset( $GLOBALS['_bricks_mcp_test_transients'][ $transient ], $GLOBALS['_bricks_mcp_test_transient_expiries'][ $transient ] );
		return true;
	}
}

// ---------------------------------------------------------------------------
// Error / sanitization / i18n helpers.
// ---------------------------------------------------------------------------
$GLOBALS['_bricks_mcp_test_site_transients'] = [];
$GLOBALS['_bricks_mcp_test_sitemeta_count']  = [];

if ( ! function_exists( 'bricks_mcp_test_cached_option' ) ) {
	/**
	 * Option value the way get_option() reads it: alloptions, then notoptions, then the row.
	 *
	 * @param string $option Option name.
	 * @return mixed
	 */
	function bricks_mcp_test_cached_option( string $option ): mixed {
		$alloptions = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $alloptions ) && array_key_exists( $option, $alloptions ) ) {
			return maybe_unserialize( $alloptions[ $option ] );
		}
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
			return false;
		}
		return get_option( $option );
	}
}

if ( ! function_exists( 'bricks_mcp_test_network_option' ) ) {
	/**
	 * Network option the way get_network_option() reads it, including the missing-option cache.
	 *
	 * @param string $option Option name.
	 * @return mixed
	 */
	function bricks_mcp_test_network_option( string $option ): mixed {
		$network_id = (int) get_current_network_id();
		$notoptions = wp_cache_get( $network_id . ':notoptions', 'site-options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
			return false;
		}
		$found  = false;
		$cached = wp_cache_get( $network_id . ':' . $option, 'site-options', false, $found );
		if ( $found && false !== $cached ) {
			return $cached;
		}
		if ( ! array_key_exists( $option, $GLOBALS['_bricks_mcp_test_options'] ) ) {
			return false;
		}
		return $GLOBALS['_bricks_mcp_test_options'][ $option ];
	}
}

if ( ! function_exists( 'bricks_mcp_test_write_network_option' ) ) {
	/**
	 * Update a network option, or insert one the way add_network_option() does.
	 *
	 * A notoptions hit skips the existence check. sitemeta has no unique key, so
	 * that insert adds a row beside one a concurrent request already stored.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Option value.
	 * @return bool
	 */
	function bricks_mcp_test_write_network_option( string $option, mixed $value ): bool {
		$network_id = (int) get_current_network_id();
		if ( false === bricks_mcp_test_network_option( $option ) ) {
			if ( array_key_exists( $option, $GLOBALS['_bricks_mcp_test_options'] ) ) {
				$GLOBALS['_bricks_mcp_test_sitemeta_count'][ $option ] = ( $GLOBALS['_bricks_mcp_test_sitemeta_count'][ $option ] ?? 1 ) + 1;
			} else {
				$GLOBALS['_bricks_mcp_test_options'][ $option ]        = $value;
				$GLOBALS['_bricks_mcp_test_sitemeta_count'][ $option ] = 1;
			}
		} else {
			$GLOBALS['_bricks_mcp_test_options'][ $option ]        = $value;
			$GLOBALS['_bricks_mcp_test_sitemeta_count'][ $option ] ??= 1;
		}
		wp_cache_set( $network_id . ':' . $option, $value, 'site-options' );
		$notoptions = wp_cache_get( $network_id . ':notoptions', 'site-options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
			unset( $notoptions[ $option ] );
			wp_cache_set( $network_id . ':notoptions', $notoptions, 'site-options' );
		}
		return true;
	}
}

if ( ! function_exists( 'get_site_transient' ) ) {
	function get_site_transient( string $transient ): mixed {
		// WordPress filters the stored value through "site_transient_{$transient}".
		if ( wp_using_ext_object_cache() ) {
			$stored = $GLOBALS['_bricks_mcp_test_site_transients'][ $transient ] ?? false;
		} elseif ( is_multisite() ) {
			$stored = bricks_mcp_test_network_option( '_site_transient_' . $transient );
		} else {
			$stored = bricks_mcp_test_cached_option( '_site_transient_' . $transient );
		}
		return bricks_mcp_test_run_filter( "site_transient_{$transient}", $stored, $transient );
	}
}

if ( ! function_exists( 'set_site_transient' ) ) {
	function set_site_transient( string $transient, mixed $value, int $expiration = 0 ): bool {
		unset( $expiration );
		if ( wp_using_ext_object_cache() ) {
			$GLOBALS['_bricks_mcp_test_site_transients'][ $transient ] = $value;
			wp_cache_set( $transient, $value, 'site-transient' );
			return true;
		}
		$option = '_site_transient_' . $transient;
		if ( is_multisite() ) {
			return bricks_mcp_test_write_network_option( $option, $value );
		}
		update_option( $option, $value );
		return true;
	}
}

if ( ! function_exists( 'delete_site_transient' ) ) {
	function delete_site_transient( string $transient ): bool {
		if ( wp_using_ext_object_cache() ) {
			unset( $GLOBALS['_bricks_mcp_test_site_transients'][ $transient ] );
			wp_cache_delete( $transient, 'site-transient' );
			return true;
		}
		return delete_option( '_site_transient_' . $transient );
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof \WP_Error;
	}
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( string $text ): string {
		return $text;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Return the value unchanged, or run the registered callbacks once a test sets `_bricks_mcp_test_run_filters`.
	 *
	 * @param string $tag     Filter name.
	 * @param mixed  $value   Value to filter.
	 * @param mixed  ...$args Extra filter arguments.
	 * @return mixed
	 */
	function apply_filters( string $tag, mixed $value, mixed ...$args ): mixed {
		return empty( $GLOBALS['_bricks_mcp_test_run_filters'] ) ? $value : bricks_mcp_test_run_filter( $tag, $value, ...$args );
	}
}

if ( ! function_exists( 'status_header' ) ) {
	function status_header( int $code ): void {
		// No-op in tests.
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $data, $flags, $depth );
	}
}

if ( ! function_exists( 'did_action' ) ) {
	function did_action( string $hook_name ): int {
		return count( array_filter( $GLOBALS['_bricks_mcp_test_actions'] ?? [], static fn( array $action ): bool => $hook_name === $action[0] ) );
	}
}

// Registered callbacks: $GLOBALS['_bricks_mcp_test_hooks'][ hook ][ priority ][] = [ callback, accepted_args ].
$GLOBALS['_bricks_mcp_test_hooks'] = [];

if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		return add_filter( $hook_name, $callback, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['_bricks_mcp_test_hooks'][ $hook_name ][ $priority ][] = [ $callback, $accepted_args ];
		return true;
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( string $hook_name, callable|string|array $callback, int $priority = 10 ): bool {
		foreach ( $GLOBALS['_bricks_mcp_test_hooks'][ $hook_name ][ $priority ] ?? [] as $index => $registered ) {
			if ( $callback === $registered[0] ) {
				unset( $GLOBALS['_bricks_mcp_test_hooks'][ $hook_name ][ $priority ][ $index ] );
				return true;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( string $hook_name, callable|string|array|false $callback = false, int|false $priority = false ): bool|int {
		$callbacks = $GLOBALS['_bricks_mcp_test_hooks'][ $hook_name ] ?? [];
		if ( false === $callback ) {
			return array() !== array_filter( $callbacks );
		}
		// Like WordPress, a callback check returns the priority it is registered at, or false.
		foreach ( $callbacks as $at => $registered ) {
			if ( ( false === $priority || $priority === $at ) && in_array( $callback, array_column( $registered, 0 ), true ) ) {
				return false === $priority ? $at : true;
			}
		}
		return false;
	}
}

/**
 * Run the callbacks registered for a filter in priority order, as WP_Hook does.
 *
 * The apply_filters() stub stays a passthrough unless a test sets `_bricks_mcp_test_run_filters`, so other tests are unaffected.
 *
 * @param string $hook_name Filter name.
 * @param mixed  $value     Value to filter.
 * @param mixed  ...$args   Extra filter arguments.
 * @return mixed
 */
function bricks_mcp_test_run_filter( string $hook_name, mixed $value, mixed ...$args ): mixed {
	$callbacks = $GLOBALS['_bricks_mcp_test_hooks'][ $hook_name ] ?? [];
	ksort( $callbacks );
	foreach ( $callbacks as $registered ) {
		foreach ( $registered as [ $callback, $accepted_args ] ) {
			$value = $callback( ...array_slice( [ $value, ...$args ], 0, $accepted_args ) );
		}
	}
	return $value;
}

if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( string $file ): void {
		$GLOBALS['_bricks_mcp_test_deleted_files'][] = $file;
		if ( file_exists( $file ) ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( string $str ): string {
		return apply_filters( 'sanitize_text_field', trim( strip_tags( $str ) ), $str );
	}
}

if ( ! function_exists( 'absint' ) ) {
	function absint( mixed $maybeint ): int {
		return abs( (int) $maybeint );
	}
}

if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( array|string $args, array $defaults = [] ): array {
		if ( is_string( $args ) ) {
			parse_str( $args, $args );
		}
		return array_merge( $defaults, $args );
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( array $args = [] ): array {
		$GLOBALS['_bricks_mcp_test_last_get_posts_args'] = $args;
		$return = $GLOBALS['_bricks_mcp_test_get_posts_return'] ?? [];
		// A closure answers from the query args, for tests that need a lookup to see posts they created.
		return $return instanceof Closure ? $return( $args ) : $return;
	}
}

if ( ! function_exists( 'get_users' ) ) {
	function get_users( array $args = [] ): array {
		$GLOBALS['_bricks_mcp_test_last_get_users_args'] = $args;
		return $GLOBALS['_bricks_mcp_test_get_users_return'] ?? [];
	}
}

if ( ! function_exists( 'update_postmeta_cache' ) ) {
	function update_postmeta_cache( array $post_ids ): array|false {
		if ( ! is_array( $GLOBALS['_bricks_mcp_test_post_meta_cache'] ?? null ) ) {
			return false;
		}
		// Like update_meta_cache(), one query loads the meta of every listed post not cached yet.
		$missing = array_diff( array_unique( array_map( 'intval', $post_ids ) ), array_keys( $GLOBALS['_bricks_mcp_test_post_meta_cache'] ) );
		if ( [] !== $missing ) {
			++$GLOBALS['_bricks_mcp_test_post_meta_queries'];
		}
		foreach ( $missing as $post_id ) {
			$GLOBALS['_bricks_mcp_test_post_meta_cache'][ $post_id ] = $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ] ?? [];
		}
		return array_intersect_key( $GLOBALS['_bricks_mcp_test_post_meta_cache'], array_flip( array_map( 'intval', $post_ids ) ) );
	}
}

if ( ! function_exists( 'wp_list_pluck' ) ) {
	function wp_list_pluck( array $input_list, string $field ): array {
		$output = [];
		foreach ( $input_list as $item ) {
			if ( is_object( $item ) ) {
				$output[] = $item->$field ?? null;
			} elseif ( is_array( $item ) ) {
				$output[] = $item[ $field ] ?? null;
			}
		}
		return $output;
	}
}

if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( int $post_id ): string {
		return 'https://example.com/?p=' . $post_id;
	}
}

if ( ! function_exists( 'get_the_post_thumbnail_url' ) ) {
	function get_the_post_thumbnail_url( int $post_id, string $size = 'thumbnail' ): string|false {
		return false;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ): string|int|array|null|false {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( string $path = '', ?string $scheme = null ): string {
		return rtrim( (string) get_option( 'home', 'https://example.com' ), '/' ) . '/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( string $text, bool $remove_breaks = false ): string {
		$text = trim( strip_tags( (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text ) ) );
		return $remove_breaks ? trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $text ) ) : $text;
	}
}

if ( ! function_exists( 'download_url' ) ) {
	function download_url( string $url, int $timeout = 300 ): string|\WP_Error {
		return $GLOBALS['_bricks_mcp_test_download_url_return'] ?? '/tmp/test-file.jpg';
	}
}

if ( ! function_exists( 'wp_http_validate_url' ) ) {
	function wp_http_validate_url( string $url ): string|false {
		return $GLOBALS['_bricks_mcp_test_wp_http_validate_url_return'] ?? $url;
	}
}

if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	function wp_safe_remote_get( string $url, array $args = [] ): array|\WP_Error {
		$GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'][] = [ 'url' => $url, 'args' => $args ];
		if ( isset( $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_responses'][ $url ] ) ) {
			return $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_responses'][ $url ];
		}
		return $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_return'] ?? [];
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( array|\WP_Error $response ): int|string {
		return $response['response']['code'] ?? 200;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( array|\WP_Error $response ): string {
		return $response['body'] ?? '';
	}
}

if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( array|\WP_Error $response, string $name ): string {
		if ( is_wp_error( $response ) ) {
			return '';
		}
		$headers = $response['headers'] ?? array();
		if ( is_array( $headers ) ) {
			foreach ( $headers as $key => $value ) {
				if ( strtolower( (string) $key ) === strtolower( $name ) ) {
					return is_array( $value ) ? (string) ( $value[0] ?? '' ) : (string) $value;
				}
			}
		}
		return $GLOBALS['_bricks_mcp_test_wp_remote_retrieve_header_return'] ?? 'application/json';
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $capability, mixed ...$args ): bool {
		$object_id = isset( $args[0] ) && is_scalar( $args[0] ) ? (int) $args[0] : 0;
		if ( isset( $GLOBALS['_bricks_mcp_test_object_caps'][ $capability ] ) && array_key_exists( $object_id, $GLOBALS['_bricks_mcp_test_object_caps'][ $capability ] ) ) {
			// A callable decides as map_meta_cap() would, from the posts it loads.
			$granted = $GLOBALS['_bricks_mcp_test_object_caps'][ $capability ][ $object_id ];
			return (bool) ( is_callable( $granted ) ? $granted() : $granted );
		}
		if ( isset( $GLOBALS['_bricks_mcp_test_caps'] ) && array_key_exists( $capability, $GLOBALS['_bricks_mcp_test_caps'] ) ) {
			return (bool) $GLOBALS['_bricks_mcp_test_caps'][ $capability ];
		}
		return $GLOBALS['_bricks_mcp_test_current_user_can'] ?? true;
	}
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound
if ( ! class_exists( 'WP_REST_Request' ) ) {
	/**
	 * Minimal WP_REST_Request stub.
	 */
	class WP_REST_Request {
		/** @var array<string, string> */
		private array $headers = [];
		/** @var string */
		private string $body = '';

		public function get_header( string $name ): ?string {
			return $this->headers[ strtolower( $name ) ] ?? null;
		}

		public function set_header( string $name, string $value ): void {
			$this->headers[ strtolower( $name ) ] = $value;
		}

		public function get_body(): string {
			return $this->body;
		}

		public function set_body( string $body ): void {
			$this->body = $body;
		}
	}
}
// phpcs:enable
