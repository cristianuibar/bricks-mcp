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

/**
 * Reset every in-memory store shared by the stubs.
 *
 * @return void
 */
function bricks_mcp_test_reset(): void {
	// Every site stores its active theme in these options.
	$GLOBALS['_bricks_mcp_test_options']            = [
		'stylesheet' => 'bricks',
		'template'   => 'bricks',
	];
	$GLOBALS['wp_stylesheet_path']                  = '/themes/bricks';
	$GLOBALS['wp_template_path']                    = '/themes/bricks';
	$GLOBALS['_bricks_mcp_test_recovery_mode']      = false;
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
	// Term IDs assigned to a post, per post ID and taxonomy, as stored in its term relationships.
	$GLOBALS['_bricks_mcp_test_object_terms'] = [];
	// Taxonomies registered for each post type.
	$GLOBALS['_bricks_mcp_test_object_taxonomies'] = [ 'post' => [ 'category', 'post_tag' ] ];
	// Writes of other requests that wait for this request's transaction to end, as InnoDB makes them wait for its locks.
	$GLOBALS['_bricks_mcp_test_waiting_writes'] = [];
	// Every failed query, as wpdb::print_error() records it.
	$GLOBALS['EZSQL_ERROR'] = [];
	if ( isset( $GLOBALS['wpdb'] ) ) {
		$GLOBALS['wpdb'] = new wpdb();
	}
}

/**
 * Run a write of another request now, or when this request's SERIALIZABLE transaction ends, as InnoDB lets it wait for the
 * shared locks that transaction's reads hold.
 *
 * @param callable $write Write to run.
 * @return void
 */
function bricks_mcp_test_concurrently( callable $write ): void {
	if ( $GLOBALS['wpdb']->locked ) {
		$GLOBALS['_bricks_mcp_test_waiting_writes'][] = $write;
		return;
	}
	$write();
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
		// The other wp_posts columns, with WordPress's defaults.
		/** @var string|int */
		public $post_author = 0;
		/** @var string */
		public $post_date = '0000-00-00 00:00:00';
		/** @var string */
		public $post_date_gmt = '0000-00-00 00:00:00';
		/** @var string */
		public $comment_status = 'open';
		/** @var string */
		public $ping_status = 'open';
		/** @var string */
		public $post_password = '';
		/** @var string */
		public $to_ping = '';
		/** @var string */
		public $pinged = '';
		/** @var string */
		public $post_modified = '0000-00-00 00:00:00';
		/** @var string */
		public $post_modified_gmt = '0000-00-00 00:00:00';
		/** @var string */
		public $post_content_filtered = '';
		/** @var int */
		public $post_parent = 0;
		/** @var string */
		public $guid = '';
		/** @var int */
		public $menu_order = 0;
		/** @var string */
		public $post_mime_type = '';
		/** @var string|int */
		public $comment_count = 0;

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
		$id     = $post instanceof WP_Post ? $post->ID : (int) $post;
		$stored = $GLOBALS['_bricks_mcp_test_posts'][ $id ] ?? null;
		if ( null === $stored || ! is_array( $GLOBALS['_bricks_mcp_test_post_cache'] ?? null ) ) {
			return $stored;
		}
		// Like WordPress, a cached post keeps the fields it had when first loaded in this request.
		$GLOBALS['_bricks_mcp_test_post_cache'][ $id ] ??= clone $stored;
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
		$check = apply_filters( 'get_post_metadata', null, $post_id, $key, $single, 'post' );
		if ( null !== $check ) {
			return $single && is_array( $check ) ? $check[0] : $check;
		}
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
		// Like WordPress, the value is sanitized for the object's subtype before a filter can stop the write.
		$meta_value = sanitize_meta( $meta_key, $meta_value, $meta_type, get_object_subtype( $meta_type, $object_id ) );
		// Like WordPress, a filter that returns a value stops the write.
		$check = apply_filters( "update_{$meta_type}_metadata", null, $object_id, $meta_key, $meta_value, $prev_value );
		if ( null !== $check ) {
			return (bool) $check;
		}
		$meta       = $GLOBALS['_bricks_mcp_test_post_meta'][ $object_id ] ?? [];
		// Like WordPress, a value unchanged from the one in the request's meta cache returns false without a query.
		$cached = is_array( $GLOBALS['_bricks_mcp_test_post_meta_cache'] ?? null ) ? ( $GLOBALS['_bricks_mcp_test_post_meta_cache'][ $object_id ] ?? $meta ) : $meta;
		if ( empty( $prev_value ) && array_key_exists( $meta_key, $cached ) && $cached[ $meta_key ] === $meta_value ) {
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
			$where = array_diff_key( $data, [ 'meta_value' => true ] );
			// Like WordPress, a previous value limits the update to the row that still holds it.
			if ( ! empty( $prev_value ) ) {
				$where['meta_value'] = maybe_serialize( $prev_value );
			}
			$result = (bool) $GLOBALS['wpdb']->update( $GLOBALS['wpdb']->postmeta, [ 'meta_value' => $meta_value ], $where );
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
		public string $postmeta = 'wp_postmeta';

		/** @var string */
		public string $posts = 'wp_posts';

		/** @var string */
		public string $options = 'wp_options';

		/** @var string */
		public string $sitemeta = 'wp_sitemeta';

		/** @var string */
		public string $terms = 'wp_terms';

		/** @var string */
		public string $term_relationships = 'wp_term_relationships';

		/** @var string */
		public string $term_taxonomy = 'wp_term_taxonomy';

		/** @var string Storage engine of every table. */
		public string $engine = 'InnoDB';

		/** @var bool Whether a SERIALIZABLE transaction is open, so other requests' writes wait for it. */
		public bool $locked = false;

		/** @var bool Whether a transaction is open. */
		protected bool $in_transaction = false;

		/** @var string|null Isolation level set for the next transaction. */
		protected ?string $next_isolation = null;

		/** @var array<string, string> Session user variables. */
		protected array $session = [];

		/** @var array<int, array<string, mixed>>|null Post meta as stored when the transaction started, restored by ROLLBACK. */
		protected ?array $before = null;

		/** @var array<int, array<string, mixed>>|null Post meta as stored at the open savepoint, restored by ROLLBACK TO SAVEPOINT. */
		protected ?array $savepoint = null;

		/** @var string Character set of the meta_value column: utf8mb4 or latin1. */
		public string $meta_value_charset = 'utf8mb4';

		/** @var int ID of the last inserted row. */
		public int $insert_id = 0;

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
		 * Update the post meta row matching post_id and meta_key, and meta_value when given.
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
			// Like MySQL's default collations, a meta_value match ignores letter case and trailing spaces.
			$collate = static fn( string $text ): string => mb_strtolower( rtrim( $text, ' ' ) );
			if ( isset( $where['meta_value'] ) && $collate( (string) maybe_serialize( $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ][ $meta_key ] ) ) !== $collate( (string) $where['meta_value'] ) ) {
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

		/**
		 * Read one option or site-meta value, serialized as MySQL returns it.
		 *
		 * @param string $query Prepared SELECT.
		 * @return object|null Row with option_value, or null when the row is absent.
		 */
		public function get_row( string $query ): ?object {
			$quoted = "'((?:[^'\\\\]|\\\\.)*)'";
			$option = preg_quote( $this->options, '/' );
			$site   = preg_quote( $this->sitemeta, '/' );
			if ( preg_match( "/^\\s*SELECT\\s+option_value\\s+FROM\\s+(?-i:{$option})\\s+WHERE\\s+option_name\\s*=\\s*{$quoted}\\s+LIMIT\\s+1\\s*$/i", $query, $matches ) ) {
				return $this->stored_option_row( stripslashes( $matches[1] ) );
			}
			if ( preg_match( '/^\\s*SELECT\\s+\\*\\s+FROM\\s+(?-i:' . preg_quote( $this->posts, '/' ) . ')\\s+WHERE\\s+ID\\s*=\\s*(\\d+)\\s*$/i', $query, $matches ) ) {
				$post = $GLOBALS['_bricks_mcp_test_posts'][ (int) $matches[1] ] ?? null;
				return null === $post ? null : clone $post;
			}
			$value = "\\(\\s*SELECT\\s+option_value\\s+FROM\\s+(?-i:{$option})\\s+WHERE\\s+option_name\\s*=\\s*{$quoted}\\s*\\)\\s+AS\\s+(\\w+)";
			if ( preg_match( "/^\\s*SELECT\\s+{$value}(\\s*,\\s*{$value})*\\s*$/i", $query ) && preg_match_all( "/{$value}/i", $query, $matches, PREG_SET_ORDER ) ) {
				$row = [];
				foreach ( $matches as [ , $name, $alias ] ) {
					$row[ $alias ] = $this->stored_option_row( stripslashes( $name ) )?->option_value;
				}
				return (object) $row;
			}
			if ( preg_match( "/^\\s*SELECT\\s+meta_value\\s+AS\\s+option_value\\s+FROM\\s+(?-i:{$site})\\s+WHERE\\s+meta_key\\s*=\\s*{$quoted}\\s+AND\\s+site_id\\s*=\\s*(\\d+)\\s+LIMIT\\s+1\\s*$/i", $query, $matches ) ) {
				return $this->stored_option_row( stripslashes( $matches[1] ) );
			}
			throw new LogicException( "Unsupported query: {$query}" );
		}

		/**
		 * Run a post meta DELETE, a meta UPDATE by meta_id, or a transaction statement; any other query fails the test.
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
			$quoted = "'((?:[^'\\\\]|\\\\.)*)'";
			$table  = preg_quote( $this->postmeta, '/' );
			$prefix = "\\s*DELETE\\s+FROM\\s+(?-i:{$table})\\s+WHERE\\s+post_id\\s*=\\s*(\\d+)\\s+AND\\s+meta_key\\s*=\\s*{$quoted}\\s+AND\\s+";
			$utf8   = static fn( string $operand ): string => "CAST\\(\\s*CONVERT\\s*\\(\\s*{$operand}\\s+USING\\s+utf8mb4\\s*\\)\\s+AS\\s+BINARY\\s*\\)";
			// Like MySQL, the isolation level of a transaction cannot change while one is open.
			if ( preg_match( '/^\s*SET\s+TRANSACTION\s+ISOLATION\s+LEVEL\s+(SERIALIZABLE|REPEATABLE\s+READ|READ\s+COMMITTED)\s*$/i', $query, $matches ) ) {
				if ( $this->in_transaction ) {
					return false;
				}
				$this->next_isolation = strtoupper( $matches[1] );
				return 0;
			}
			if ( preg_match( "/^\\s*SET\\s+@(\\w+)\\s*=\\s*{$quoted}\\s*$/i", $query, $matches ) ) {
				$this->session[ $matches[1] ] = stripslashes( $matches[2] );
				return 0;
			}
			if ( preg_match( '/^\s*START\s+TRANSACTION\s*$/i', $query ) ) {
				$this->in_transaction = true;
				$this->locked         = 'SERIALIZABLE' === $this->next_isolation;
				$this->next_isolation = null;
				$this->before         = $GLOBALS['_bricks_mcp_test_post_meta'];
				return 0;
			}
			// Like MySQL, a savepoint exists only inside the transaction that set it.
			if ( preg_match( '/^\s*(SAVEPOINT|RELEASE\s+SAVEPOINT|ROLLBACK\s+TO\s+SAVEPOINT)\s+\w+\s*$/i', $query, $matches ) ) {
				$command = strtoupper( (string) preg_replace( '/\s+/', ' ', $matches[1] ) );
				if ( ! $this->in_transaction || ( 'SAVEPOINT' !== $command && null === $this->savepoint ) ) {
					return false;
				}
				if ( 'ROLLBACK TO SAVEPOINT' === $command ) {
					$GLOBALS['_bricks_mcp_test_post_meta'] = $this->savepoint;
				}
				$this->savepoint = 'RELEASE SAVEPOINT' === $command ? null : $GLOBALS['_bricks_mcp_test_post_meta'];
				return 0;
			}
			if ( preg_match( '/^\s*(COMMIT|ROLLBACK)\s*$/i', $query, $matches ) ) {
				if ( 'ROLLBACK' === strtoupper( $matches[1] ) && null !== $this->before ) {
					$GLOBALS['_bricks_mcp_test_post_meta'] = $this->before;
				}
				$this->in_transaction = false;
				$this->locked         = false;
				$this->before         = null;
				$this->savepoint      = null;
				$waiting = $GLOBALS['_bricks_mcp_test_waiting_writes'];
				$GLOBALS['_bricks_mcp_test_waiting_writes'] = [];
				foreach ( $waiting as $write ) {
					$write();
				}
				return 0;
			}
			// Like MySQL, a user variable another connection never set is NULL and matches nothing.
			if ( preg_match( "/^\\s*UPDATE\\s+(?-i:{$table})\\s+AS\\s+m\\s+INNER\\s+JOIN\\s+\\(\\s*SELECT\\s+(.+)\\s+AS\\s+fingerprint\\s+LIMIT\\s+1\\s*\\)\\s+AS\\s+checked\\s+ON\\s+checked\\.fingerprint\\s*=\\s*{$quoted}\\s+SET\\s+m\\.meta_value\\s*=\\s*{$quoted}\\s+WHERE\\s+m\\.meta_id\\s*=\\s*(\\d+)\\s+AND\\s+{$utf8( 'm\\.meta_value' )}\\s*=\\s*{$utf8( $quoted )}\\s+AND\\s+@(\\w+)\\s*=\\s*{$quoted}\\s*$/is", $query, $matches ) ) {
				[ $post_id, $meta_key ] = $this->meta_row( (int) $matches[4] );
				$value                  = maybe_unserialize( stripslashes( $matches[3] ) );
				if ( null === $meta_key || $this->fingerprint( $matches[1] ) !== stripslashes( $matches[2] ) || ( $this->session[ $matches[6] ] ?? null ) !== stripslashes( $matches[7] ) || (string) maybe_serialize( $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ][ $meta_key ] ) !== stripslashes( $matches[5] ) || $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ][ $meta_key ] === $value ) {
					return 0;
				}
				$GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ][ $meta_key ] = $value;
				return 1;
			}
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
		 * Read a post's meta rows or its terms; any other query fails the test.
		 *
		 * @param string|null $query  Prepared SELECT.
		 * @param string      $output Row format; only objects are modelled.
		 * @return array<int, object>
		 */
		public function get_results( ?string $query = null, string $output = 'OBJECT' ): array {
			unset( $output );
			$table = preg_quote( $this->postmeta, '/' );
			if ( preg_match( "/^\\s*SELECT\\s+meta_id\\s*,\\s*meta_key\\s*,\\s*meta_value\\s+FROM\\s+(?-i:{$table})\\s+WHERE\\s+post_id\\s*=\\s*(\\d+)\\s+ORDER\\s+BY\\s+meta_id(\\s+FOR\\s+UPDATE)?\\s*$/i", (string) $query, $matches ) ) {
				return $this->meta_rows( (int) $matches[1] );
			}
			$relationships = preg_quote( $this->term_relationships, '/' );
			$taxonomy      = preg_quote( $this->term_taxonomy, '/' );
			$terms         = preg_quote( $this->terms, '/' );
			if ( ! preg_match( "/^\\s*SELECT\\s+t\\.\\*\\s*,\\s*tt\\.\\*\\s*,\\s*tr\\.term_order\\s+FROM\\s+(?-i:{$relationships})\\s+AS\\s+tr\\s+INNER\\s+JOIN\\s+(?-i:{$taxonomy})\\s+AS\\s+tt\\s+ON\\s+tt\\.term_taxonomy_id\\s*=\\s*tr\\.term_taxonomy_id\\s+INNER\\s+JOIN\\s+(?-i:{$terms})\\s+AS\\s+t\\s+ON\\s+t\\.term_id\\s*=\\s*tt\\.term_id\\s+WHERE\\s+tr\\.object_id\\s*=\\s*(\\d+)\\s+ORDER\\s+BY\\s+tt\\.term_taxonomy_id\\s*$/i", (string) $query, $matches ) ) {
				throw new LogicException( "Unsupported query: {$query}" );
			}
			return $this->term_rows( (int) $matches[1] );
		}

		/**
		 * @param int $post_id Post ID.
		 * @return array<int, object>
		 */
		protected function term_rows( int $post_id ): array {
			$rows = [];
			// A post's terms are stored in their term_order, the position each holds in its taxonomy's list.
			foreach ( $GLOBALS['_bricks_mcp_test_object_terms'][ $post_id ] ?? [] as $name => $term_ids ) {
				foreach ( array_values( $term_ids ) as $order => $term_id ) {
					$rows[] = (object) [
						'term_id'          => (string) $term_id,
						'name'             => (string) $term_id,
						'slug'             => (string) $term_id,
						'term_taxonomy_id' => (string) $term_id,
						'taxonomy'         => (string) $name,
						'term_order'       => (string) $order,
					];
				}
			}
			usort( $rows, static fn( object $a, object $b ): int => (int) $a->term_taxonomy_id <=> (int) $b->term_taxonomy_id );
			return $rows;
		}

		/**
		 * @param string $expression Fingerprint SQL expression.
		 * @return string
		 */
		protected function fingerprint( string $expression ): string {
			$quoted = "'((?:[^'\\\\]|\\\\.)*)'";
			if ( ! preg_match( '/\sFROM\s+(?-i:' . preg_quote( $this->posts, '/' ) . ')\s+WHERE\s+ID\s*=\s*(\d+)\s/i', $expression, $post )
				|| ! preg_match( '/\sFROM\s+(?-i:' . preg_quote( $this->postmeta, '/' ) . ')\s+WHERE\s+post_id\s*=\s*' . $post[1] . '\s/i', $expression )
				|| ! preg_match( '/\sWHERE\s+tr\.object_id\s*=\s*' . $post[1] . '\s/i', $expression )
				|| ! preg_match( '/\sFROM\s+(?-i:' . preg_quote( $this->options, '/' ) . ')\s+WHERE\s+option_name\s+IN\s*\(([^)]*)\)/i', $expression, $options ) ) {
				throw new LogicException( "Unsupported fingerprint: {$expression}" );
			}
			preg_match_all( "/{$quoted}/", $options[1], $names );
			$post_id = (int) $post[1];
			$post    = $GLOBALS['_bricks_mcp_test_posts'][ $post_id ] ?? null;
			return md5(
				serialize(
					[
						null === $post ? null : get_object_vars( $post ),
						$this->meta_rows( $post_id ),
						$this->term_rows( $post_id ),
						array_map( fn( string $name ): ?object => $this->stored_option_row( stripslashes( $name ) ), $names[1] ),
					]
				)
			);
		}

		/**
		 * Read a table's storage engine count, lock a post row or read a session user variable; any other query fails the test.
		 *
		 * @param string|null $query Prepared SELECT.
		 * @return string|null
		 */
		public function get_var( ?string $query = null ): ?string {
			if ( preg_match( '/^\s*SELECT\s+COUNT\(\*\)\s+FROM\s+information_schema\.TABLES\s+WHERE\s+TABLE_SCHEMA\s*=\s*DATABASE\(\)\s+AND\s+ENGINE\s*=\s*\'InnoDB\'\s+AND\s+TABLE_NAME\s+IN\s*\(([^)]*)\)\s*$/i', (string) $query, $matches ) ) {
				return 'InnoDB' === $this->engine ? (string) count( explode( ',', $matches[1] ) ) : '0';
			}
			if ( preg_match( '/^\s*SELECT\s+\*\s+FROM\s+(?-i:' . preg_quote( $this->posts, '/' ) . ')\s+WHERE\s+ID\s*=\s*(\d+)\s+FOR\s+UPDATE\s*$/i', (string) $query, $matches ) ) {
				return isset( $GLOBALS['_bricks_mcp_test_posts'][ (int) $matches[1] ] ) ? $matches[1] : null;
			}
			if ( preg_match( '/^\s*SELECT\s+@(\w+)\s*$/i', (string) $query, $matches ) ) {
				return $this->session[ $matches[1] ] ?? null;
			}
			if ( preg_match( '/^\s*SELECT\s+(CONCAT_WS\s*\(.+\))\s*$/is', (string) $query, $matches ) ) {
				return $this->fingerprint( $matches[1] );
			}
			throw new LogicException( "Unsupported query: {$query}" );
		}

		/**
		 * Every stored meta row of a post, with a meta_id that stays the same while the row exists.
		 *
		 * @param int $post_id Post ID.
		 * @return array<int, object>
		 */
		protected function meta_rows( int $post_id ): array {
			$rows = [];
			foreach ( array_keys( $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ] ?? [] ) as $index => $key ) {
				$rows[] = (object) [
					'meta_id'    => (string) ( $post_id * 1000 + $index + 1 ),
					'meta_key'   => (string) $key,
					'meta_value' => (string) maybe_serialize( $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ][ $key ] ),
				];
			}
			return $rows;
		}

		/**
		 * The post ID and meta key of a meta_id from meta_rows(), with a null key when the row is gone.
		 *
		 * @param int $meta_id Meta ID.
		 * @return array{int, string|null}
		 */
		protected function meta_row( int $meta_id ): array {
			$post_id = intdiv( $meta_id, 1000 );
			foreach ( $this->meta_rows( $post_id ) as $row ) {
				if ( (string) $meta_id === $row->meta_id ) {
					return [ $post_id, $row->meta_key ];
				}
			}
			return [ $post_id, null ];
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
		if ( ! $post ) {
			return $wp_error ? new WP_Error( 'invalid_post', 'Invalid post ID.' ) : 0;
		}
		// Like wp_insert_post(), the row is written and the post's cache cleaned first; a page template comes from the post when not given.
		$template = (string) ( $fields['page_template'] ?? get_page_template_slug( $post ) );
		unset( $fields['page_template'] );
		$post = $GLOBALS['_bricks_mcp_test_posts'][ $post->ID ];
		foreach ( $fields as $key => $value ) {
			$post->$key = $value;
		}
		clean_post_cache( $post->ID );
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
