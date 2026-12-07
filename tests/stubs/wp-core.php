<?php
/**
 * In-memory WordPress core stubs: Abilities API, posts and post meta.
 *
 * Tests reset state with bricks_mcp_test_reset() in setUp().
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound

if ( ! defined( 'DB_NAME' ) ) {
	define( 'DB_NAME', 'wordpress_test' );
}

/**
 * Reset every in-memory store shared by the stubs.
 *
 * @return void
 */
function bricks_mcp_test_reset(): void {
	$GLOBALS['_bricks_mcp_test_options']            = [];
	$GLOBALS['_bricks_mcp_test_settings']           = [];
	$GLOBALS['_bricks_mcp_test_transients']         = [];
	$GLOBALS['_bricks_mcp_test_cache']              = [];
	$GLOBALS['_bricks_mcp_test_caps']               = [];
	$GLOBALS['_bricks_mcp_test_object_caps']        = [];
	$GLOBALS['_bricks_mcp_test_current_user_can']   = true;
	$GLOBALS['_bricks_mcp_test_current_user_id']    = 1;
	$GLOBALS['_bricks_mcp_test_posts']              = [];
	$GLOBALS['_bricks_mcp_test_post_meta']          = [];
	$GLOBALS['_bricks_mcp_test_abilities']          = [];
	$GLOBALS['_bricks_mcp_test_ability_categories'] = [];
	$GLOBALS['_bricks_mcp_test_ability_calls']      = [];
	$GLOBALS['_bricks_mcp_test_db_named_locks']    = [];
	$GLOBALS['_bricks_mcp_test_actions']            = [];
	$GLOBALS['_bricks_mcp_test_page_templates']     = [];
	$GLOBALS['shortcode_tags']                      = [];
	$GLOBALS['_bricks_mcp_test_wp_update_post_error_after_save'] = false;
	$GLOBALS['_bricks_mcp_test_wp_update_post_deleted']          = false;
	// An array turns on the request's post cache in get_post(), as WordPress keeps it; null leaves it off.
	$GLOBALS['_bricks_mcp_test_post_cache'] = null;
	// An array turns on the request's post meta cache in get_post_meta(), as WordPress keeps it; null leaves it off.
	$GLOBALS['_bricks_mcp_test_post_meta_cache'] = null;
	// Database reads that loaded posts' meta into that cache.
	$GLOBALS['_bricks_mcp_test_post_meta_queries'] = 0;
}

bricks_mcp_test_reset();

if ( ! class_exists( 'WP_Post' ) ) {
	/**
	 * Minimal WP_Post stub built from an array of fields.
	 */
	#[AllowDynamicProperties]
	class WP_Post {
		/** @var int */
		public int $ID = 0;
		/** @var string */
		public string $post_type = 'page';
		/** @var string */
		public string $post_status = 'publish';
		/** @var string */
		public string $post_title = '';
		/** @var string */
		public string $post_name = '';
		/** @var string */
		public string $post_content = '';
		/** @var string */
		public string $post_excerpt = '';

		/**
		 * @param array<string, mixed> $fields Post fields.
		 */
		public function __construct( array $fields = [] ) {
			foreach ( $fields as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}

/**
 * Add a post to the in-memory store and return it.
 *
 * @param array<string, mixed> $fields Post fields; ID is required.
 * @param array<string, mixed> $meta   Post meta, key => single value.
 * @return WP_Post
 */
function bricks_mcp_test_add_post( array $fields, array $meta = [] ): WP_Post {
	$post                                                = new WP_Post( $fields );
	$GLOBALS['_bricks_mcp_test_posts'][ $post->ID ]     = $post;
	$GLOBALS['_bricks_mcp_test_post_meta'][ $post->ID ] = $meta;
	return $post;
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( mixed $post = null ): ?WP_Post {
		$id = $post instanceof WP_Post ? $post->ID : (int) $post;
		if ( isset( $GLOBALS['_bricks_mcp_test_post_cache'][ $id ] ) ) {
			return $GLOBALS['_bricks_mcp_test_post_cache'][ $id ];
		}
		// Like WP_Post::get_instance(), a cache miss reads the row, so a failed query also returns null.
		$stored = $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( "SELECT * FROM {$GLOBALS['wpdb']->posts} WHERE ID = %d LIMIT 1", $id ) );
		if ( ! is_array( $GLOBALS['_bricks_mcp_test_post_cache'] ?? null ) ) {
			return $stored;
		}
		// Like WordPress, a cached post keeps the fields it had when first loaded in this request, even once its row is deleted.
		if ( null === $stored ) {
			return null;
		}
		$GLOBALS['_bricks_mcp_test_post_cache'][ $id ] = clone $stored;
		return $GLOBALS['_bricks_mcp_test_post_cache'][ $id ];
	}
}

if ( ! function_exists( 'clean_post_cache' ) ) {
	function clean_post_cache( int|WP_Post $post ): void {
		if ( is_array( $GLOBALS['_bricks_mcp_test_post_cache'] ?? null ) ) {
			unset( $GLOBALS['_bricks_mcp_test_post_cache'][ $post instanceof WP_Post ? $post->ID : $post ] );
		}
		if ( is_array( $GLOBALS['_bricks_mcp_test_post_meta_cache'] ?? null ) ) {
			unset( $GLOBALS['_bricks_mcp_test_post_meta_cache'][ $post instanceof WP_Post ? $post->ID : $post ] );
		}
	}
}

if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( mixed $post = null ): string|false {
		$found = get_post( $post );
		return $found ? $found->post_type : false;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( int $post_id, string $key = '', bool $single = false ): mixed {
		$meta = $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ] ?? [];
		if ( is_array( $GLOBALS['_bricks_mcp_test_post_meta_cache'] ?? null ) ) {
			// Like WordPress, the first read caches all of the post's meta in one query, kept until a meta write or clean_post_cache().
			if ( ! array_key_exists( $post_id, $GLOBALS['_bricks_mcp_test_post_meta_cache'] ) ) {
				++$GLOBALS['_bricks_mcp_test_post_meta_queries'];
			}
			$meta = $GLOBALS['_bricks_mcp_test_post_meta_cache'][ $post_id ] ??= $meta;
		}
		if ( '' === $key ) {
			return array_map( static fn( $value ) => [ $value ], $meta );
		}
		if ( ! array_key_exists( $key, $meta ) ) {
			return $single ? get_metadata_default( 'post', $post_id, $key ) : [];
		}
		return $single ? $meta[ $key ] : [ $meta[ $key ] ];
	}
}

if ( ! function_exists( 'metadata_exists' ) ) {
	function metadata_exists( string $meta_type, int $object_id, string $meta_key ): bool {
		$meta = $GLOBALS['_bricks_mcp_test_post_meta'][ $object_id ] ?? [];
		if ( is_array( $GLOBALS['_bricks_mcp_test_post_meta_cache'] ?? null ) ) {
			$meta = $GLOBALS['_bricks_mcp_test_post_meta_cache'][ $object_id ] ??= $meta;
		}

		return array_key_exists( $meta_key, $meta );
	}
}

if ( ! function_exists( 'get_metadata_default' ) ) {
	function get_metadata_default( string $meta_type, int $object_id, string $meta_key, bool $single = true ): mixed {
		return apply_filters( "default_{$meta_type}_metadata", '', $object_id, $meta_key, $single );
	}
}

if ( ! function_exists( 'wp_is_post_revision' ) ) {
	function wp_is_post_revision( mixed $post ): int|false {
		$found = get_post( $post );
		return $found && 'revision' === $found->post_type ? (int) ( $found->post_parent ?? 0 ) : false;
	}
}

if ( ! function_exists( 'get_object_subtype' ) ) {
	function get_object_subtype( string $object_type, int $object_id ): string {
		// WordPress's implementation for posts: the subtype is the post type.
		$object_subtype = 'post' === $object_type ? (string) get_post_type( $object_id ) : '';
		return apply_filters( "get_object_subtype_{$object_type}", $object_subtype, $object_id );
	}
}

if ( ! function_exists( 'sanitize_meta' ) ) {
	function sanitize_meta( string $meta_key, mixed $meta_value, string $object_type, string $object_subtype = '' ): mixed {
		// WordPress core's implementation: a subtype sanitizer, when registered, replaces the general one.
		if ( ! empty( $object_subtype ) && has_filter( "sanitize_{$object_type}_meta_{$meta_key}_for_{$object_subtype}" ) ) {
			return apply_filters( "sanitize_{$object_type}_meta_{$meta_key}_for_{$object_subtype}", $meta_value, $meta_key, $object_type, $object_subtype );
		}
		return apply_filters( "sanitize_{$object_type}_meta_{$meta_key}", $meta_value, $meta_key, $object_type );
	}
}

if ( ! function_exists( 'update_metadata' ) ) {
	function update_metadata( string $meta_type, int $object_id, string $meta_key, mixed $meta_value, mixed $prev_value = '' ): int|bool {
		// WordPress unslashes meta values before storing them.
		$meta_value = wp_unslash( $meta_value );
		$meta       = $GLOBALS['_bricks_mcp_test_post_meta'][ $object_id ] ?? [];
		// Like WordPress, a value unchanged from the one in the request's meta cache returns false without a query.
		$cached = is_array( $GLOBALS['_bricks_mcp_test_post_meta_cache'] ?? null ) ? ( $GLOBALS['_bricks_mcp_test_post_meta_cache'][ $object_id ] ?? $meta ) : $meta;
		if ( array_key_exists( $meta_key, $cached ) && $cached[ $meta_key ] === $meta_value ) {
			return false;
		}
		$data = [
			'post_id'    => $object_id,
			'meta_key'   => $meta_key,
			'meta_value' => $meta_value,
		];
		// Otherwise, like WordPress, it updates the existing row, or adds one through add_metadata(), and returns false when
		// the query fails or changes no row, keeping the post's meta cache; only a write that changed a row clears it.
		if ( array_key_exists( $meta_key, $meta ) ) {
			$result = (bool) $GLOBALS['wpdb']->update( $GLOBALS['wpdb']->postmeta, [ 'meta_value' => $meta_value ], array_diff_key( $data, [ 'meta_value' => true ] ) );
		} else {
			$result = $GLOBALS['wpdb']->insert( $GLOBALS['wpdb']->postmeta, $data ) ? $GLOBALS['wpdb']->insert_id : false;
		}
		if ( $result ) {
			unset( $GLOBALS['_bricks_mcp_test_post_meta_cache'][ $object_id ] );
		}
		return $result;
	}
}

if ( ! function_exists( 'delete_metadata' ) ) {
	function delete_metadata( string $meta_type, int $object_id, string $meta_key, mixed $meta_value = '', bool $delete_all = false ): bool {
		$meta_value = wp_unslash( $meta_value );
		$meta       = $GLOBALS['_bricks_mcp_test_post_meta'][ $object_id ] ?? [];
		if ( ! array_key_exists( $meta_key, $meta ) ) {
			return false;
		}
		// Like WordPress, a given value selects the row only while its stored, serialized value matches.
		if ( '' !== $meta_value && null !== $meta_value && false !== $meta_value && (string) maybe_serialize( $meta_value ) !== (string) maybe_serialize( $meta[ $meta_key ] ) ) {
			return false;
		}
		// Then, like WordPress, it deletes the selected row by ID, whatever the row holds by now, and clears the meta cache.
		unset( $GLOBALS['_bricks_mcp_test_post_meta_cache'][ $object_id ] );
		return (bool) $GLOBALS['wpdb']->delete(
			$GLOBALS['wpdb']->postmeta,
			[
				'post_id'  => $object_id,
				'meta_key' => $meta_key,
			]
		);
	}
}

if ( ! class_exists( 'wpdb' ) ) {
	/**
	 * Minimal wpdb stub: deletes post meta rows from the in-memory store.
	 *
	 * Like MySQL's default utf8mb4 collations, a meta_value comparison ignores letter case and trailing spaces unless it is cast to BINARY.
	 * The connection is utf8mb4; a BINARY cast of the column compares the bytes of its own character set.
	 */
	class wpdb {
		/** @var string */
		public string $posts = 'wp_posts';

		/** @var string */
		public string $postmeta = 'wp_postmeta';

		/** @var string */
		public string $options = 'wp_options';

		/** @var string */
		public string $sitemeta = 'wp_sitemeta';

		/** @var string Character set of the meta_value column: utf8mb4 or latin1. */
		public string $meta_value_charset = 'utf8mb4';

		/** @var int ID of the last inserted row. */
		public int $insert_id = 0;

		/** @var string Error of the last query, empty when it succeeded. */
		public string $last_error = '';

		public bool $named_locks_available = true;

		/**
		 * Insert a post meta row. The in-memory store keeps the value unserialized.
		 *
		 * @param string               $table  Table name.
		 * @param array<string, mixed> $data   Column values.
		 * @param string[]|string|null $format Formats.
		 * @return int|false Rows inserted.
		 */
		public function insert( string $table, array $data, array|string|null $format = null ): int|false {
			if ( $this->postmeta !== $table ) {
				return false;
			}
			$GLOBALS['_bricks_mcp_test_post_meta'][ (int) $data['post_id'] ][ (string) $data['meta_key'] ] = $data['meta_value'];
			++$this->insert_id;
			return 1;
		}

		/**
		 * Update the post meta row matching post_id and meta_key.
		 *
		 * @param string                $table        Table name.
		 * @param array<string, mixed>  $data         Column values to set.
		 * @param array<string, mixed>  $where        Column values to match.
		 * @param string[]|string|null  $format       Formats of $data.
		 * @param string[]|string|null  $where_format Formats of $where.
		 * @return int|false Rows changed; 0 when the row already held the value, like MySQL.
		 */
		public function update( string $table, array $data, array $where, array|string|null $format = null, array|string|null $where_format = null ): int|false {
			$post_id  = (int) $where['post_id'];
			$meta_key = (string) $where['meta_key'];
			if ( $this->postmeta !== $table || ! array_key_exists( $meta_key, $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ] ?? [] ) ) {
				return 0;
			}
			if ( (string) maybe_serialize( $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ][ $meta_key ] ) === (string) maybe_serialize( $data['meta_value'] ) ) {
				return 0;
			}
			$GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ][ $meta_key ] = $data['meta_value'];
			return 1;
		}

		/**
		 * Delete the post meta row matching post_id and meta_key, and meta_value when given.
		 *
		 * @param string               $table  Table name.
		 * @param array<string, mixed> $where  Column values.
		 * @param string[]|null        $format Formats.
		 * @return int|false Rows deleted.
		 */
		public function delete( string $table, array $where, ?array $format = null ): int|false {
			if ( $this->postmeta !== $table ) {
				return 0;
			}
			return $this->delete_post_meta_row( (int) $where['post_id'], (string) $where['meta_key'], isset( $where['meta_value'] ) ? (string) $where['meta_value'] : null, false );
		}

		/**
		 * Replace %d and %s placeholders like wpdb::prepare(), quoting and escaping strings.
		 *
		 * @param string $query   Query with placeholders.
		 * @param mixed  ...$args Values.
		 * @return string
		 */
		public function prepare( string $query, mixed ...$args ): string {
			return (string) preg_replace_callback(
				'/%[ds]/',
				static function ( array $placeholder ) use ( &$args ): string {
					$arg = array_shift( $args );
					return '%d' === $placeholder[0] ? (string) (int) $arg : "'" . addslashes( (string) $arg ) . "'";
				},
				$query
			);
		}

		public bool $suppress_errors = false;

		public function suppress_errors( bool $suppress = true ): bool {
			$previous              = $this->suppress_errors;
			$this->suppress_errors = $suppress;
			return $previous;
		}

		public function get_var( ?string $query = null, int $x = 0, int $y = 0 ): ?string {
			$this->last_error = '';
			if ( 1 === preg_match( "/^SELECT GET_LOCK\(\s*'([^']+)'\s*,\s*0\s*\)$/i", $query ?? '', $matches ) ) {
				$name = $matches[1];
				if ( ! $this->named_locks_available || strlen( $name ) > 64 ) {
					return null;
				}
				$lock = $GLOBALS['_bricks_mcp_test_db_named_locks'][ $name ] ?? [ 'owner' => $this, 'count' => 0 ];
				if ( $this !== $lock['owner'] ) {
					return '0';
				}
				++$lock['count'];
				$GLOBALS['_bricks_mcp_test_db_named_locks'][ $name ] = $lock;
				return '1';
			}
			if ( 1 === preg_match( "/^SELECT RELEASE_LOCK\(\s*'([^']+)'\s*\)$/i", $query ?? '', $matches ) ) {
				$name = $matches[1];
				$lock = $GLOBALS['_bricks_mcp_test_db_named_locks'][ $name ] ?? null;
				if ( null === $lock ) {
					return null;
				}
				if ( $this !== $lock['owner'] ) {
					return '0';
				}
				if ( 1 === $lock['count'] ) {
					unset( $GLOBALS['_bricks_mcp_test_db_named_locks'][ $name ] );
				} else {
					--$GLOBALS['_bricks_mcp_test_db_named_locks'][ $name ]['count'];
				}
				return '1';
			}
			throw new LogicException( "Unsupported query: {$query}" );
		}

		/**
		 * Read the meta IDs of a post's rows for one key, as update_metadata() does. The store keeps one row per key,
		 * so its ID is the key's position among the post's meta, plus one.
		 *
		 * @param string $query Prepared SELECT.
		 * @param int    $x     Column offset.
		 * @return string[] Meta IDs, empty when the post has no row for the key.
		 */
		public function get_col( string $query, int $x = 0 ): array {
			$this->last_error = '';
			$quoted           = "'((?:[^'\\\\]|\\\\.)*)'";
			$table            = preg_quote( $this->postmeta, '/' );
			if ( ! preg_match( "/^\\s*SELECT\\s+meta_id\\s+FROM\\s+(?-i:{$table})\\s+WHERE\\s+meta_key\\s*=\\s*{$quoted}\\s+AND\\s+post_id\\s*=\\s*(\\d+)\\s*$/i", $query, $matches ) ) {
				throw new LogicException( "Unsupported query: {$query}" );
			}
			$position = array_search( stripslashes( $matches[1] ), array_keys( $GLOBALS['_bricks_mcp_test_post_meta'][ (int) $matches[2] ] ?? [] ), true );
			return false === $position ? [] : [ (string) ( $position + 1 ) ];
		}

		/**
		 * Read one post, or one option or site-meta value serialized as MySQL returns it.
		 *
		 * @param string $query Prepared SELECT.
		 * @return object|null The stored post, a row with option_value, or null when the row is absent.
		 */
		public function get_row( string $query ): ?object {
			// Like wpdb::query(), each query clears the previous one's error.
			$this->last_error = '';
			$posts            = preg_quote( $this->posts, '/' );
			if ( preg_match( "/^\\s*SELECT\\s+\\*\\s+FROM\\s+(?-i:{$posts})\\s+WHERE\\s+ID\\s*=\\s*(\\d+)\\s+LIMIT\\s+1\\s*$/i", $query, $matches ) ) {
				return $GLOBALS['_bricks_mcp_test_posts'][ (int) $matches[1] ] ?? null;
			}
			$quoted = "'((?:[^'\\\\]|\\\\.)*)'";
			$option = preg_quote( $this->options, '/' );
			$site   = preg_quote( $this->sitemeta, '/' );
			if ( preg_match( "/^\\s*SELECT\\s+option_value\\s+FROM\\s+(?-i:{$option})\\s+WHERE\\s+option_name\\s*=\\s*{$quoted}\\s+LIMIT\\s+1\\s*$/i", $query, $matches ) ) {
				return $this->stored_option_row( stripslashes( $matches[1] ) );
			}
			if ( preg_match( "/^\\s*SELECT\\s+meta_value\\s+AS\\s+option_value\\s+FROM\\s+(?-i:{$site})\\s+WHERE\\s+meta_key\\s*=\\s*{$quoted}\\s+AND\\s+site_id\\s*=\\s*(\\d+)\\s+LIMIT\\s+1\\s*$/i", $query, $matches ) ) {
				return $this->stored_option_row( stripslashes( $matches[1] ) );
			}
			throw new LogicException( "Unsupported query: {$query}" );
		}

		/**
		 * Run a post meta DELETE on post_id, meta_key and meta_value; any other query fails the test.
		 *
		 * Like MySQL, keywords ignore letter case and whitespace is optional inside parentheses and around "=";
		 * CAST must be followed directly by "(", as MySQL requires without IGNORE_SPACE.
		 *
		 * @param string $query Prepared query.
		 * @return int|false Rows deleted.
		 */
		public function query( string $query ): int|false {
			$replaced = $this->replace_option_if_unchanged( $query );
			if ( null !== $replaced ) {
				return $replaced;
			}
			$deleted = $this->delete_option_if_unchanged( $query );
			if ( null !== $deleted ) {
				return $deleted;
			}
			$updated = $this->replace_post_meta_if_unchanged( $query );
			if ( null !== $updated ) {
				return $updated;
			}
			$added = $this->add_post_meta_if_absent( $query );
			if ( null !== $added ) {
				return $added;
			}
			$quoted = "'((?:[^'\\\\]|\\\\.)*)'";
			$table  = preg_quote( $this->postmeta, '/' );
			$prefix = "\\s*DELETE\\s+FROM\\s+(?-i:{$table})\\s+WHERE\\s+post_id\\s*=\\s*(\\d+)\\s+AND\\s+meta_key\\s*=\\s*{$quoted}\\s+AND\\s+";
			$utf8   = static fn( string $operand ): string => "CAST\\(\\s*CONVERT\\s*\\(\\s*{$operand}\\s+USING\\s+utf8mb4\\s*\\)\\s+AS\\s+BINARY\\s*\\)";
			if ( preg_match( "/^{$prefix}{$utf8( 'meta_value' )}\\s*=\\s*{$utf8( $quoted )}\\s*$/i", $query, $matches ) ) {
				return $this->delete_post_meta_row( (int) $matches[1], stripslashes( $matches[2] ), stripslashes( $matches[3] ), true );
			}
			if ( ! preg_match( "/^{$prefix}meta_value\\s*=\\s*(CAST\\(\\s*)?{$quoted}(\\s+AS\\s+BINARY\\s*\\))?\\s*$/i", $query, $matches ) ) {
				throw new LogicException( "Unsupported query: {$query}" );
			}
			$value  = stripslashes( $matches[4] );
			$binary = '' !== $matches[3] && '' !== ( $matches[5] ?? '' );
			// The utf8mb4 bytes of the literal, read as the column's character set, are what the column bytes must equal.
			if ( $binary && 'latin1' === $this->meta_value_charset ) {
				$value = mb_convert_encoding( $value, 'UTF-8', 'Windows-1252' );
			}
			return $this->delete_post_meta_row( (int) $matches[1], stripslashes( $matches[2] ), $value, $binary );
		}

		/**
		 * The option row as a SELECT would return it, or null when it is not stored.
		 *
		 * @param string $option_name Option or site-meta key.
		 * @return object|null
		 */
		protected function stored_option_row( string $option_name ): ?object {
			if ( ! array_key_exists( $option_name, $GLOBALS['_bricks_mcp_test_options'] ) ) {
				return null;
			}
			return (object) [
				'option_value' => (string) maybe_serialize( $GLOBALS['_bricks_mcp_test_options'][ $option_name ] ),
			];
		}

		/**
		 * Conditional UPDATE of an option or site-meta value. Null when $query is not that statement.
		 *
		 * Like the post-meta DELETE, the value comparison is binary, so a concurrent write of other bytes does not match.
		 *
		 * @param string $query Prepared UPDATE.
		 * @return int|null Rows changed, 0 when the stored bytes differ, null for a different statement.
		 */
		protected function replace_option_if_unchanged( string $query ): ?int {
			$quoted  = "'((?:[^'\\\\]|\\\\.)*)'";
			$utf8    = static fn( string $operand ): string => "CAST\\(\\s*CONVERT\\s*\\(\\s*{$operand}\\s+USING\\s+utf8mb4\\s*\\)\\s+AS\\s+BINARY\\s*\\)";
			$options = preg_quote( $this->options, '/' );
			$site    = preg_quote( $this->sitemeta, '/' );
			$name    = null;
			$new     = null;
			$expected = null;
			if ( preg_match( "/^\\s*UPDATE\\s+(?-i:{$options})\\s+SET\\s+option_value\\s*=\\s*{$quoted}\\s+WHERE\\s+option_name\\s*=\\s*{$quoted}\\s+AND\\s+{$utf8( 'option_value' )}\\s*=\\s*{$utf8( $quoted )}\\s*$/i", $query, $matches ) ) {
				$new      = stripslashes( $matches[1] );
				$name     = stripslashes( $matches[2] );
				$expected = stripslashes( $matches[3] );
			} elseif ( preg_match( "/^\\s*UPDATE\\s+(?-i:{$site})\\s+SET\\s+meta_value\\s*=\\s*{$quoted}\\s+WHERE\\s+site_id\\s*=\\s*(\\d+)\\s+AND\\s+meta_key\\s*=\\s*{$quoted}\\s+AND\\s+{$utf8( 'meta_value' )}\\s*=\\s*{$utf8( $quoted )}\\s*$/i", $query, $matches ) ) {
				$new      = stripslashes( $matches[1] );
				$name     = stripslashes( $matches[3] );
				$expected = stripslashes( $matches[4] );
			}
			if ( null === $name || null === $new || null === $expected ) {
				return null;
			}
			if ( ! array_key_exists( $name, $GLOBALS['_bricks_mcp_test_options'] ) ) {
				return 0;
			}
			$stored = (string) maybe_serialize( $GLOBALS['_bricks_mcp_test_options'][ $name ] );
			if ( $stored !== $expected ) {
				return 0;
			}
			$GLOBALS['_bricks_mcp_test_options'][ $name ] = maybe_unserialize( $new );
			return 1;
		}

		/**
		 * Conditional DELETE of an option or site-meta row. Null when $query is not that statement.
		 *
		 * The value comparison is binary, so a concurrent write of other bytes does not match.
		 *
		 * @param string $query Prepared DELETE.
		 * @return int|null Rows deleted, 0 when the stored bytes differ, null for a different statement.
		 */
		protected function delete_option_if_unchanged( string $query ): ?int {
			$quoted   = "'((?:[^'\\\\]|\\\\.)*)'";
			$utf8     = static fn( string $operand ): string => "CAST\\(\\s*CONVERT\\(\\s*{$operand}\\s+USING\\s+utf8mb4\\s*\\)\\s+AS\\s+BINARY\\s*\\)";
			$options  = preg_quote( $this->options, '/' );
			$site     = preg_quote( $this->sitemeta, '/' );
			$name     = null;
			$expected = null;
			if ( preg_match( "/^\\s*DELETE\\s+FROM\\s+(?-i:{$options})\\s+WHERE\\s+option_name\\s*=\\s*{$quoted}\\s+AND\\s+{$utf8( 'option_value' )}\\s*=\\s*{$utf8( $quoted )}\\s*$/i", $query, $matches ) ) {
				$name     = stripslashes( $matches[1] );
				$expected = stripslashes( $matches[2] );
			} elseif ( preg_match( "/^\\s*DELETE\\s+FROM\\s+(?-i:{$site})\\s+WHERE\\s+site_id\\s*=\\s*(\\d+)\\s+AND\\s+meta_key\\s*=\\s*{$quoted}\\s+AND\\s+{$utf8( 'meta_value' )}\\s*=\\s*{$utf8( $quoted )}\\s*$/i", $query, $matches ) ) {
				$name     = stripslashes( $matches[2] );
				$expected = stripslashes( $matches[3] );
			}
			if ( null === $name || null === $expected ) {
				return null;
			}
			if ( ! array_key_exists( $name, $GLOBALS['_bricks_mcp_test_options'] ) ) {
				return 0;
			}
			$stored = (string) maybe_serialize( $GLOBALS['_bricks_mcp_test_options'][ $name ] );
			if ( $stored !== $expected ) {
				return 0;
			}
			unset( $GLOBALS['_bricks_mcp_test_options'][ $name ] );
			return 1;
		}

		/**
		 * Conditional UPDATE of a post meta value joined to its post, matching the stored bytes and the post's status.
		 *
		 * Like MySQL's default collation, the status comparison ignores letter case and trailing spaces.
		 *
		 * @param string $query Prepared UPDATE.
		 * @return int|null Rows changed, 0 when the stored bytes or the post status differ, null for a different statement.
		 */
		protected function replace_post_meta_if_unchanged( string $query ): ?int {
			$quoted = "'((?:[^'\\\\]|\\\\.)*)'";
			$utf8   = static fn( string $operand ): string => "CAST\\(\\s*CONVERT\\s*\\(\\s*{$operand}\\s+USING\\s+utf8mb4\\s*\\)\\s+AS\\s+BINARY\\s*\\)";
			$table  = preg_quote( $this->postmeta, '/' );
			$posts  = preg_quote( $this->posts, '/' );
			if ( ! preg_match( "/^\\s*UPDATE\\s+(?-i:{$table})\\s+pm\\s+INNER\\s+JOIN\\s+(?-i:{$posts})\\s+p\\s+ON\\s+p\\.ID\\s*=\\s*pm\\.post_id\\s+SET\\s+pm\\.meta_value\\s*=\\s*{$quoted}\\s+WHERE\\s+(.*)$/is", $query, $matches ) ) {
				return null;
			}
			$where = $this->and_predicates(
				$matches[2],
				[
					'post_id'     => 'pm\\.post_id\\s*=\\s*(\\d+)',
					'meta_key'    => "pm\\.meta_key\\s*=\\s*{$quoted}",
					'meta_value'  => "{$utf8( 'pm\\.meta_value' )}\\s*=\\s*{$utf8( $quoted )}",
					'post_status' => "p\\.post_status\\s*=\\s*{$quoted}",
				]
			);
			if ( null === $where ) {
				return null;
			}
			$post_id  = (int) $where['post_id'][0];
			$meta_key = stripslashes( $where['meta_key'][0] );
			$meta     = $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ] ?? [];
			$post     = $GLOBALS['_bricks_mcp_test_posts'][ $post_id ] ?? null;
			if ( ! $post || 0 !== strcasecmp( rtrim( $post->post_status, ' ' ), rtrim( stripslashes( $where['post_status'][0] ), ' ' ) ) ) {
				return 0;
			}
			if ( ! array_key_exists( $meta_key, $meta ) || (string) maybe_serialize( $meta[ $meta_key ] ) !== stripslashes( $where['meta_value'][0] ) ) {
				return 0;
			}
			$GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ][ $meta_key ] = maybe_unserialize( stripslashes( $matches[1] ) );
			return 1;
		}

		/**
		 * Conditional INSERT ... SELECT of a post meta row, added only while the post has the given status and no row for the key.
		 *
		 * Like MySQL's default collation, the status comparison ignores letter case and trailing spaces.
		 *
		 * @param string $query Prepared INSERT.
		 * @return int|null Rows added, 0 when the post status differs or a row exists, null for a different statement.
		 */
		protected function add_post_meta_if_absent( string $query ): ?int {
			$quoted = "'((?:[^'\\\\]|\\\\.)*)'";
			$table  = preg_quote( $this->postmeta, '/' );
			$posts  = preg_quote( $this->posts, '/' );
			$literal = "'(?:[^'\\\\]|\\\\.)*'";
			if ( ! preg_match( "/^\\s*INSERT\\s+INTO\\s+(?-i:{$table})\\s*\\(\\s*post_id\\s*,\\s*meta_key\\s*,\\s*meta_value\\s*\\)\\s*SELECT\\s+p\\.ID\\s*,\\s*{$quoted}\\s*,\\s*{$quoted}\\s+FROM\\s+(?-i:{$posts})\\s+p\\s+WHERE\\s+(.*)$/is", $query, $matches ) ) {
				return null;
			}
			$where = $this->and_predicates(
				$matches[3],
				[
					'post_id'     => 'p\\.ID\\s*=\\s*(\\d+)',
					'post_status' => "p\\.post_status\\s*=\\s*{$quoted}",
					'absent'      => "NOT\\s+EXISTS\\s*\\(\\s*SELECT\\s+1\\s+FROM\\s+(?-i:{$table})\\s+pm\\s+WHERE\\s+((?:[^'()]|{$literal})*?)\\s*\\)",
				]
			);
			$row   = null === $where ? null : $this->and_predicates(
				$where['absent'][0],
				[
					'post_id'  => 'pm\\.post_id\\s*=\\s*(\\d+)',
					'meta_key' => "pm\\.meta_key\\s*=\\s*{$quoted}",
				]
			);
			if ( null === $row ) {
				return null;
			}
			$post_id  = (int) $where['post_id'][0];
			$meta_key = stripslashes( $matches[1] );
			$post     = $GLOBALS['_bricks_mcp_test_posts'][ $post_id ] ?? null;
			if ( ! $post || 0 !== strcasecmp( rtrim( $post->post_status, ' ' ), rtrim( stripslashes( $where['post_status'][0] ), ' ' ) ) ) {
				return 0;
			}
			if ( array_key_exists( stripslashes( $row['meta_key'][0] ), $GLOBALS['_bricks_mcp_test_post_meta'][ (int) $row['post_id'][0] ] ?? [] ) ) {
				return 0;
			}
			$GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ][ $meta_key ] = maybe_unserialize( stripslashes( $matches[2] ) );
			++$this->insert_id;
			return 1;
		}

		/**
		 * Match a WHERE clause made of the given predicates joined by AND, in any order, as MySQL treats them.
		 *
		 * @param string                $where    Text after WHERE.
		 * @param array<string, string> $patterns Regex of each predicate, by name; each must appear once.
		 * @return array<string, string[]>|null Each predicate's captured groups, or null when the clause holds other predicates.
		 */
		protected function and_predicates( string $where, array $patterns ): ?array {
			$found = [];
			while ( $patterns ) {
				$next = 1 === count( $patterns ) ? '\\s*$' : '\\s+AND\\s+';
				foreach ( $patterns as $name => $pattern ) {
					if ( preg_match( "/^\\s*{$pattern}{$next}/is", $where, $matches ) ) {
						$found[ $name ] = array_slice( $matches, 1 );
						$where          = substr( $where, strlen( $matches[0] ) );
						unset( $patterns[ $name ] );
						continue 2;
					}
				}
				return null;
			}
			return $found;
		}

		/**
		 * Delete one post meta row in one step, like one DELETE statement.
		 *
		 * @param int         $post_id  Post ID.
		 * @param string      $meta_key Meta key.
		 * @param string|null $value    Serialized value to match, or null for any.
		 * @param bool        $binary   Whether the value is compared byte for byte.
		 * @return int Rows deleted.
		 */
		protected function delete_post_meta_row( int $post_id, string $meta_key, ?string $value, bool $binary ): int {
			$meta = $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ] ?? [];
			if ( ! array_key_exists( $meta_key, $meta ) ) {
				return 0;
			}
			$stored  = (string) maybe_serialize( $meta[ $meta_key ] );
			$collate = static fn( string $text ): string => $binary ? $text : mb_strtolower( rtrim( $text, ' ' ) );
			if ( null !== $value && $collate( $value ) !== $collate( $stored ) ) {
				return 0;
			}
			unset( $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ][ $meta_key ] );
			return 1;
		}
	}
}

if ( ! isset( $GLOBALS['wpdb'] ) ) {
	$GLOBALS['wpdb'] = new wpdb();
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( int $post_id, string $key, mixed $value, mixed $prev_value = '' ): int|bool {
		// Like WordPress, write a revision's meta to its parent.
		return update_metadata( 'post', wp_is_post_revision( $post_id ) ?: $post_id, $key, $value, $prev_value );
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( int $post_id, string $key, mixed $value = '' ): bool {
		// Like WordPress, delete a revision's meta from its parent.
		return delete_metadata( 'post', wp_is_post_revision( $post_id ) ?: $post_id, $key, $value );
	}
}

if ( ! function_exists( 'wp_basename' ) ) {
	function wp_basename( string $path, string $suffix = '' ): string {
		// WordPress core's implementation: a multibyte-safe basename().
		return urldecode( basename( str_replace( [ '%2F', '%5C' ], '/', urlencode( $path ) ), $suffix ) );
	}
}

if ( ! function_exists( 'wp_delete_attachment' ) ) {
	function wp_delete_attachment( int $post_id, bool $force_delete = false ): WP_Post|false|null {
		$post = get_post( $post_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return false;
		}
		unset( $GLOBALS['_bricks_mcp_test_posts'][ $post_id ], $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ] );
		return $post;
	}
}

if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( array|object $postarr = [], bool $wp_error = false ): int|WP_Error {
		$fields = (array) $postarr;
		// A test sets this to delete the post permanently, as a concurrent request can, before the update reads it.
		if ( ! empty( $GLOBALS['_bricks_mcp_test_wp_update_post_deleted'] ) ) {
			unset( $GLOBALS['_bricks_mcp_test_posts'][ (int) ( $fields['ID'] ?? 0 ) ] );
		}
		$post = get_post( (int) ( $fields['ID'] ?? 0 ) );
		$row  = $post ? $GLOBALS['_bricks_mcp_test_posts'][ $post->ID ] ?? null : null;
		if ( ! $row ) {
			return $wp_error ? new WP_Error( 'invalid_post', 'Invalid post ID.' ) : 0;
		}
		// Like wp_insert_post(), the row is written first; a page template comes from the post when not given.
		$template = (string) ( $fields['page_template'] ?? get_page_template_slug( $post ) );
		unset( $fields['page_template'] );
		foreach ( $fields as $key => $value ) {
			$row->$key = $value;
		}
		// Then it clears the post's cache and loads the saved post for its hooks, which caches it again.
		clean_post_cache( $row->ID );
		$post = get_post( $row->ID );
		// A test sets this to fail the way a hook or late check does after the row is saved.
		if ( ! empty( $GLOBALS['_bricks_mcp_test_wp_update_post_error_after_save'] ) ) {
			return $wp_error ? new WP_Error( 'late_error', 'Late failure.' ) : 0;
		}
		if ( '' !== $template ) {
			if ( 'default' !== $template && ! isset( wp_get_theme()->get_page_templates( $post )[ $template ] ) ) {
				if ( $wp_error ) {
					return new WP_Error( 'invalid_page_template', 'Invalid page template.' );
				}
				$template = 'default';
			}
			update_post_meta( $post->ID, '_wp_page_template', $template );
		}
		// Like wp_insert_post(), save_post runs once the row and its template are saved.
		do_action( 'save_post', $post->ID, $post, true );
		return $post->ID;
	}
}

if ( ! function_exists( 'get_page_template_slug' ) ) {
	function get_page_template_slug( int|WP_Post|null $post = null ): string|false {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}
		$template = get_post_meta( $post->ID, '_wp_page_template', true );
		return ! $template || 'default' === $template ? '' : $template;
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return (int) $GLOBALS['_bricks_mcp_test_current_user_id'];
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( string $url ): string {
		return $url;
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( string $path = '' ): string {
		return 'http://localhost/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'do_action' ) ) {
	/**
	 * Record the action, and run its callbacks once a test sets `_bricks_mcp_test_run_filters`.
	 *
	 * Like WP_Hook::do_action(), every callback gets the original arguments: a callback's return value is discarded.
	 *
	 * @param string $hook_name Action name.
	 * @param mixed  ...$args   Action arguments.
	 * @return void
	 */
	function do_action( string $hook_name, mixed ...$args ): void {
		$GLOBALS['_bricks_mcp_test_actions'][] = [ $hook_name, $args ];
		if ( empty( $GLOBALS['_bricks_mcp_test_run_filters'] ) ) {
			return;
		}
		$args      = [] === $args ? [ null ] : $args;
		$callbacks = $GLOBALS['_bricks_mcp_test_hooks'][ $hook_name ] ?? [];
		ksort( $callbacks );
		foreach ( $callbacks as $registered ) {
			foreach ( $registered as [ $callback, $accepted_args ] ) {
				$callback( ...array_slice( $args, 0, $accepted_args ) );
			}
		}
	}
}

if ( ! class_exists( 'WP_Ability' ) ) {
	/**
	 * Minimal WP_Ability stub: execute() runs the permission and execute callbacks.
	 */
	class WP_Ability {
		/** @var string */
		private string $name;
		/** @var array<string, mixed> */
		private array $args;

		/**
		 * @param string               $name Ability name.
		 * @param array<string, mixed> $args Registration arguments.
		 */
		public function __construct( string $name, array $args ) {
			$this->name = $name;
			$this->args = $args;
		}

		public function get_name(): string {
			return $this->name;
		}

		/**
		 * @return array<string, mixed>
		 */
		public function get_meta(): array {
			return $this->args['meta'] ?? [];
		}

		/**
		 * @return array<string, mixed>
		 */
		public function get_args(): array {
			return $this->args;
		}

		public function execute( mixed $input = null ): mixed {
			$GLOBALS['_bricks_mcp_test_ability_calls'][] = [ $this->name, $input ];
			if ( is_array( $input ) && isset( $this->args['input_schema'] ) ) {
				$valid = rest_validate_value_from_schema( $input, $this->args['input_schema'], 'input' );
				if ( is_wp_error( $valid ) ) {
					return new WP_Error( 'ability_invalid_input', sprintf( 'Ability "%s" has invalid input. Reason: %s', $this->name, $valid->get_error_message() ) );
				}
			}
			if ( isset( $this->args['permission_callback'] ) ) {
				$allowed = call_user_func( $this->args['permission_callback'], $input );
				if ( true !== $allowed ) {
					return $allowed instanceof WP_Error ? $allowed : new WP_Error( 'ability_invalid_permissions', 'Permission denied.' );
				}
			}
			return call_user_func( $this->args['execute_callback'], $input );
		}
	}
}

if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( string $name, array $args ): ?WP_Ability {
		$ability                                       = new WP_Ability( $name, $args );
		$GLOBALS['_bricks_mcp_test_abilities'][ $name ] = $ability;
		return $ability;
	}
}

if ( ! function_exists( 'wp_register_ability_category' ) ) {
	function wp_register_ability_category( string $slug, array $args ): ?array {
		$GLOBALS['_bricks_mcp_test_ability_categories'][ $slug ] = $args;
		return $args;
	}
}

if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $name ): ?WP_Ability {
		return $GLOBALS['_bricks_mcp_test_abilities'][ $name ] ?? null;
	}
}

if ( ! function_exists( 'wp_has_ability' ) ) {
	function wp_has_ability( string $name ): bool {
		return isset( $GLOBALS['_bricks_mcp_test_abilities'][ $name ] );
	}
}

if ( ! function_exists( 'rest_validate_value_from_schema' ) ) {
	/**
	 * Subset of core's schema validation that WP_Ability::execute() runs before the callbacks: object
	 * required/additionalProperties/properties and string minLength/maxLength (counted like core, with mb_strlen).
	 * Other keywords are not checked, so the stub only ever rejects input core rejects too.
	 *
	 * @param mixed                $value Value to validate.
	 * @param array<string, mixed> $args  Schema.
	 * @param string               $param Parameter name for messages.
	 * @return true|WP_Error
	 */
	function rest_validate_value_from_schema( mixed $value, array $args, string $param = '' ): bool|WP_Error {
		if ( is_array( $value ) && 'object' === ( $args['type'] ?? null ) ) {
			foreach ( (array) ( $args['required'] ?? [] ) as $name ) {
				if ( ! array_key_exists( $name, $value ) ) {
					return new WP_Error( 'rest_property_required', sprintf( '%s is a required property of %s.', $name, $param ) );
				}
			}
			$properties = $args['properties'] ?? [];
			foreach ( $value as $name => $property ) {
				if ( isset( $properties[ $name ] ) ) {
					$valid = rest_validate_value_from_schema( $property, $properties[ $name ], $param . '[' . $name . ']' );
					if ( is_wp_error( $valid ) ) {
						return $valid;
					}
				} elseif ( false === ( $args['additionalProperties'] ?? true ) ) {
					return new WP_Error( 'rest_additional_properties_forbidden', sprintf( '%s is not a valid property of Object.', $name ) );
				}
			}
		}
		if ( is_string( $value ) && 'string' === ( $args['type'] ?? null ) ) {
			if ( isset( $args['minLength'] ) && mb_strlen( $value ) < $args['minLength'] ) {
				return new WP_Error( 'rest_too_short', sprintf( '%s must be at least %d characters long.', $param, $args['minLength'] ) );
			}
			if ( isset( $args['maxLength'] ) && mb_strlen( $value ) > $args['maxLength'] ) {
				return new WP_Error( 'rest_too_long', sprintf( '%s must be at most %d characters long.', $param, $args['maxLength'] ) );
			}
		}
		return true;
	}
}
