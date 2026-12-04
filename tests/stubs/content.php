<?php
/**
 * WordPress stubs used by the content ability tests.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( string $url ): string {
		return preg_match( '#^https?://#', $url ) ? $url : '';
	}
}

if ( ! function_exists( 'get_date_from_gmt' ) ) {
	function get_date_from_gmt( string $date_string ): string {
		return $date_string;
	}
}

if ( ! function_exists( 'get_post_type_object' ) ) {
	function get_post_type_object( string $post_type ): object {
		return (object) [
			'name' => $post_type,
			'cap'  => (object) [ 'publish_posts' => 'publish_posts' ],
		];
	}
}

if ( ! function_exists( 'post_type_supports' ) ) {
	function post_type_supports( string $post_type, string $feature ): bool {
		return ! in_array( $post_type, $GLOBALS['_bricks_mcp_test_no_thumbnail_types'] ?? [], true );
	}
}

if ( ! function_exists( 'wp_check_post_lock' ) ) {
	function wp_check_post_lock( int $post_id ): int|false {
		return $GLOBALS['_bricks_mcp_test_post_locks'][ $post_id ] ?? false;
	}
}

if ( ! function_exists( 'wp_attachment_is_image' ) ) {
	function wp_attachment_is_image( int $post_id ): bool {
		$post = get_post( $post_id );
		return $post && str_starts_with( (string) ( $post->post_mime_type ?? '' ), 'image/' );
	}
}

if ( ! function_exists( 'wp_get_attachment_url' ) ) {
	function wp_get_attachment_url( int $post_id ): string|false {
		return get_post( $post_id ) ? 'https://example.test/uploads/' . $post_id . '.jpg' : false;
	}
}

if ( ! function_exists( 'attachment_url_to_postid' ) ) {
	function attachment_url_to_postid( string $url ): int {
		$id = preg_match( '#^https://example\.test/uploads/(\d+)\.jpg$#', $url, $match ) ? (int) $match[1] : 0;

		return get_post( $id ) ? $id : 0;
	}
}

if ( ! function_exists( 'get_post_thumbnail_id' ) ) {
	function get_post_thumbnail_id( int $post_id ): int|false {
		$id = (int) get_post_meta( $post_id, '_thumbnail_id', true );
		return $id > 0 ? $id : false;
	}
}

if ( ! function_exists( 'set_post_thumbnail' ) ) {
	function set_post_thumbnail( int $post_id, int $thumbnail_id ): int|bool {
		return update_post_meta( $post_id, '_thumbnail_id', $thumbnail_id );
	}
}

if ( ! function_exists( 'delete_post_thumbnail' ) ) {
	function delete_post_thumbnail( int $post_id ): bool {
		return delete_post_meta( $post_id, '_thumbnail_id' );
	}
}

if ( ! function_exists( 'add_shortcode' ) ) {
	function add_shortcode( string $tag, callable $callback ): void {
		$GLOBALS['shortcode_tags'][ $tag ] = $callback;
	}
}

if ( ! function_exists( 'shortcode_exists' ) ) {
	function shortcode_exists( string $tag ): bool {
		return array_key_exists( $tag, $GLOBALS['shortcode_tags'] ?? [] );
	}
}

if ( ! class_exists( 'WP_Theme' ) ) {
	/**
	 * Active theme stub; page templates per post type come from $GLOBALS['_bricks_mcp_test_page_templates'].
	 */
	class WP_Theme {
		/**
		 * Page templates of the theme and its parent for a post type, file => name.
		 *
		 * Like WordPress, the theme_{$post_type}_templates filter gets the post, so a theme or plugin can offer a template only for some posts.
		 *
		 * @param WP_Post|null $post      Post; its type wins over $post_type.
		 * @param string       $post_type Post type.
		 * @return array<string, string>
		 */
		public function get_page_templates( $post = null, $post_type = 'page' ): array {
			$post_type = $post ? get_post_type( $post ) : $post_type;
			return (array) apply_filters( "theme_{$post_type}_templates", $GLOBALS['_bricks_mcp_test_page_templates'][ $post_type ] ?? [], $this, $post, $post_type );
		}
	}
}

if ( ! function_exists( 'wp_get_theme' ) ) {
	function wp_get_theme( string $stylesheet = '', string $theme_root = '' ): WP_Theme {
		return new WP_Theme();
	}
}

if ( ! function_exists( 'get_theme_root' ) ) {
	function get_theme_root( string $stylesheet_or_template = '' ): string {
		return '/themes';
	}
}

if ( ! function_exists( 'sanitize_post' ) ) {
	function sanitize_post( object|array $post, string $context = 'display' ): object|array {
		return $post;
	}
}

if ( ! function_exists( 'get_object_taxonomies' ) ) {
	function get_object_taxonomies( string|array|WP_Post $object_type, string $output = 'names' ): array {
		return $GLOBALS['_bricks_mcp_test_object_taxonomies'][ $object_type instanceof WP_Post ? $object_type->post_type : (string) $object_type ] ?? [];
	}
}

if ( ! function_exists( 'has_term' ) ) {
	/**
	 * Like WordPress, the post's terms come from its relationships cache, loaded from the stored relationships on a miss.
	 *
	 * @param int|string   $term     Term ID.
	 * @param string       $taxonomy Taxonomy.
	 * @param int|WP_Post  $post     Post.
	 * @return bool
	 */
	function has_term( int|string $term = '', string $taxonomy = '', int|WP_Post|null $post = null ): bool {
		$post_id  = $post instanceof WP_Post ? $post->ID : (int) $post;
		$term_ids = wp_cache_get( $post_id, "{$taxonomy}_relationships" );
		if ( false === $term_ids ) {
			$term_ids = $GLOBALS['_bricks_mcp_test_object_terms'][ $post_id ][ $taxonomy ] ?? [];
		}
		return in_array( (int) $term, array_map( 'intval', $term_ids ), true );
	}
}

if ( ! function_exists( 'get_stylesheet' ) ) {
	function get_stylesheet(): string {
		return (string) get_option( 'stylesheet' );
	}
}

if ( ! function_exists( 'get_template' ) ) {
	function get_template(): string {
		return (string) get_option( 'template' );
	}
}

if ( ! function_exists( 'wp_is_recovery_mode' ) ) {
	function wp_is_recovery_mode(): bool {
		return (bool) $GLOBALS['_bricks_mcp_test_recovery_mode'];
	}
}

if ( ! function_exists( 'wp_cache_set_terms_last_changed' ) ) {
	function wp_cache_set_terms_last_changed(): void {
		wp_cache_set( 'last_changed', microtime(), 'terms' );
	}
}

if ( ! function_exists( 'wp_get_object_terms' ) ) {
	/**
	 * A post's stored terms in the given taxonomies, in the order a test stored them, as objects with their object ID.
	 *
	 * @param int|int[]            $object_ids Post ID.
	 * @param string|string[]      $taxonomies Taxonomies.
	 * @param array<string, mixed> $args       Query arguments.
	 * @return object[]
	 */
	function wp_get_object_terms( int|array $object_ids, string|array $taxonomies, array $args = [] ): array {
		$terms = [];
		foreach ( (array) $object_ids as $object_id ) {
			foreach ( (array) $taxonomies as $taxonomy ) {
				foreach ( $GLOBALS['_bricks_mcp_test_object_terms'][ (int) $object_id ][ $taxonomy ] ?? [] as $term_id ) {
					$terms[] = (object) [
						'term_id'   => (int) $term_id,
						'taxonomy'  => $taxonomy,
						'object_id' => (int) $object_id,
					];
				}
			}
		}
		return $terms;
	}
}

if ( ! function_exists( 'sanitize_term' ) ) {
	function sanitize_term( array|object $term, string $taxonomy, string $context = 'display' ): array|object {
		return $term;
	}
}
