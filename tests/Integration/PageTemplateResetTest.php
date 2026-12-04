<?php
/**
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class PageTemplateResetTest extends TestCase {

	/**
	 * @var int
	 */
	private int $page_id = 0;

	/**
	 * @var int
	 */
	private int $user_id = 0;

	/**
	 * @var array<int, array{string, callable}>
	 */
	private array $filters = [];

	/**
	 * @var array<string, string>
	 */
	private array $front_page = [];

	/**
	 * @return void
	 */
	protected function setUp(): void {
		if ( ! function_exists( 'wp_get_ability' ) || ! wp_get_ability( 'bricks-mcp/set-post-status' ) ) {
			$this->markTestSkipped( 'Needs the Abilities API with the bricks-mcp abilities (wp-env).' );
		}

		$this->user_id = (int) wp_insert_user(
			[
				'user_login' => 'bricks-mcp-template-' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'editor',
			]
		);
		wp_set_current_user( $this->user_id );
		$this->page_id = (int) wp_insert_post(
			[
				'post_type'   => 'page',
				'post_title'  => 'Template reset target',
				'post_status' => 'draft',
			]
		);
		update_post_meta( $this->page_id, '_wp_page_template', 'hero.php' );
		update_post_meta( $this->page_id, '_thumbnail_id', '0' );

		$this->add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				if ( $post && get_post_thumbnail_id( $post ) ) {
					$templates['hero.php'] = 'Hero';
				}
				return $templates;
			},
			3
		);
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		global $wpdb;

		foreach ( $this->filters as [ $hook, $callback ] ) {
			remove_filter( $hook, $callback );
		}
		foreach ( $this->front_page as $name => $value ) {
			$wpdb->update( $wpdb->options, [ 'option_value' => $value ], [ 'option_name' => $name ] );
		}
		if ( $this->front_page ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
		if ( $this->page_id ) {
			wp_delete_post( $this->page_id, true );
		}
		if ( $this->user_id ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $this->user_id );
		}
		wp_set_current_user( 0 );
	}

	/**
	 * @return void
	 */
	public function test_publishing_resets_a_page_template_the_theme_lacks(): void {
		$result = $this->publish();

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'publish', $result['status'] );
		$this->assertSame( 'hero.php', $result['pageTemplateReset'] );
		$this->assertSame( 'default', $this->stored_template() );
	}

	/**
	 * A REST save of the featured image the template check reads waits until the reset is committed, also when the
	 * server's isolation level is READ COMMITTED.
	 *
	 * @return void
	 */
	public function test_a_featured_image_save_waits_for_the_reset(): void {
		global $wpdb;

		$wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' );

		try {
			$blocked = $this->contend_during_check( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = '20' WHERE post_id = %d AND meta_key = '_thumbnail_id'", $this->page_id ) );
			$result  = $this->publish();
		} finally {
			$wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		}

		$this->assertSame( [ true ], array_slice( $blocked->getArrayCopy(), -1 ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'hero.php', $result['pageTemplateReset'] );
		$this->assertSame( 'default', $this->stored_template() );
	}

	/**
	 * A category assignment the template check could read waits until the reset is committed.
	 *
	 * @return void
	 */
	public function test_a_category_assignment_waits_for_the_reset(): void {
		global $wpdb;

		$category = (int) $wpdb->get_var( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'category' ORDER BY term_taxonomy_id LIMIT 1" );
		$blocked  = $this->contend_during_check( $wpdb->prepare( "INSERT INTO {$wpdb->term_relationships} ( object_id, term_taxonomy_id ) VALUES ( %d, %d )", $this->page_id, $category ) );
		$result   = $this->publish();

		$this->assertSame( [ true ], array_slice( $blocked->getArrayCopy(), -1 ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'hero.php', $result['pageTemplateReset'] );
	}

	/**
	 * A category a REST request committed but whose term query cache it has not yet cleared is still seen by the check.
	 *
	 * @return void
	 */
	public function test_a_category_committed_before_its_cache_was_cleared_keeps_the_template(): void {
		global $wpdb;

		register_taxonomy_for_object_type( 'category', 'page' );
		$category = (int) $wpdb->get_var( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'category' ORDER BY term_taxonomy_id LIMIT 1" );
		update_post_meta( $this->page_id, '_wp_page_template', 'news.php' );
		$this->add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ) use ( $category ): array {
				if ( $post && in_array( $category, array_map( 'intval', wp_get_post_terms( $post->ID, 'category', [ 'fields' => 'tt_ids' ] ) ), true ) ) {
					$templates['news.php'] = 'News';
				}
				return $templates;
			},
			3
		);
		$page_id = $this->page_id;
		$raced   = false;
		$this->add_filter(
			'query',
			static function ( string $query ) use ( $wpdb, $page_id, $category, &$raced ): string {
				// Just before the reset, REST in another request commits News and has not yet cleared the term caches.
				if ( ! $raced && str_starts_with( ltrim( $query ), 'SET TRANSACTION' ) ) {
					$raced = true;
					wp_get_post_terms( $page_id, 'category', [ 'fields' => 'tt_ids' ] );
					$wpdb->insert(
						$wpdb->term_relationships,
						[
							'object_id'        => $page_id,
							'term_taxonomy_id' => $category,
						]
					);
				}
				return $query;
			},
			1
		);

		try {
			$result = $this->publish();
		} finally {
			unregister_taxonomy_for_object_type( 'category', 'page' );
		}

		$this->assertTrue( $raced, 'The reset transaction never started.' );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'news.php', $this->stored_template() );
	}

	/**
	 * A category another request renamed to news, whose cached term it has not yet cleared, is seen renamed by the check.
	 *
	 * @return void
	 */
	public function test_a_category_renamed_before_its_cache_was_cleared_keeps_the_template(): void {
		global $wpdb;

		register_taxonomy_for_object_type( 'category', 'page' );
		$category = (int) $wpdb->get_var( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'category' ORDER BY term_taxonomy_id LIMIT 1" );
		$slug     = get_term( $category )->slug;
		wp_set_object_terms( $this->page_id, [ $category ], 'category' );
		update_post_meta( $this->page_id, '_wp_page_template', 'news.php' );
		$this->add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				if ( $post && in_array( 'news', wp_list_pluck( (array) get_the_terms( $post, 'category' ), 'slug' ), true ) ) {
					$templates['news.php'] = 'News';
				}
				return $templates;
			},
			3
		);
		$raced = false;
		$this->add_filter(
			'query',
			static function ( string $query ) use ( $wpdb, $category, &$raced ): string {
				// Just before the reset, REST in another request renames the category to news and has not yet cleared its cache.
				if ( ! $raced && str_starts_with( ltrim( $query ), 'SET TRANSACTION' ) ) {
					$raced = true;
					get_term( $category );
					$wpdb->update( $wpdb->terms, [ 'slug' => 'news' ], [ 'term_id' => $category ] );
				}
				return $query;
			},
			1
		);

		try {
			$result = $this->publish();
		} finally {
			$wpdb->update( $wpdb->terms, [ 'slug' => $slug ], [ 'term_id' => $category ] );
			clean_term_cache( $category, 'category' );
			unregister_taxonomy_for_object_type( 'category', 'page' );
		}

		$this->assertTrue( $raced, 'The reset transaction never started.' );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'news.php', $this->stored_template() );
	}

	/**
	 * The check judges the template WordPress reads through its meta filters, so a stored value a filter maps to a valid
	 * template is kept as stored.
	 *
	 * @return void
	 */
	public function test_a_stored_template_a_meta_filter_maps_to_a_valid_one_is_kept(): void {
		$page_id = $this->page_id;
		update_post_meta( $page_id, '_wp_page_template', 'legacy.php' );
		$this->add_filter(
			'theme_page_templates',
			static fn( array $templates ): array => $templates + [ 'landing.php' => 'Landing' ],
			1
		);
		$this->add_filter(
			'get_post_metadata',
			static fn( $value, $object_id, $meta_key ) => $page_id === (int) $object_id && '_wp_page_template' === $meta_key ? [ 'landing.php' ] : $value,
			3
		);

		$result = $this->publish();

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'legacy.php', $this->stored_template() );
	}

	/**
	 * @return void
	 */
	public function test_publishing_keeps_a_page_template_made_valid_on_this_connection_before_the_write(): void {
		global $wpdb;

		$page_id = $this->page_id;
		$raced   = false;
		$this->add_filter(
			'query',
			static function ( string $query ) use ( $wpdb, $page_id, &$raced ): string {
				if ( ! $raced && str_starts_with( ltrim( $query ), 'UPDATE' ) && str_contains( $query, '@bricks_mcp_template_reset' ) ) {
					$raced = true;
					$wpdb->update(
						$wpdb->postmeta,
						[ 'meta_value' => '20' ],
						[
							'post_id'  => $page_id,
							'meta_key' => '_thumbnail_id',
						]
					);
				}
				return $query;
			},
			1
		);

		$result = $this->publish();

		$this->assertTrue( $raced, 'The reset UPDATE never ran.' );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'hero.php', $this->stored_template() );
		$this->assertSame( '20', $this->stored_meta( '_thumbnail_id' ) );
	}

	/**
	 * @return void
	 */
	public function test_publishing_keeps_a_page_template_an_image_saved_once_during_the_reset_validates(): void {
		$page_id = $this->page_id;
		$saved   = false;
		$this->add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) use ( $page_id, &$saved ) {
				if ( ! $saved && $page_id === (int) $object_id && '_wp_page_template' === $meta_key ) {
					$saved = true;
					update_post_meta( $page_id, '_thumbnail_id', 20 );
				}
				return $check;
			},
			3
		);
		$this->add_filter(
			'query',
			static fn( string $query ): string => preg_match( "/^\\s*UPDATE\\s.+\\sSET\\s+(m\\.)?meta_value\\s*=\\s*'hero\\.php'/is", $query ) ? "{$query} AND 0 = 1" : $query,
			1
		);

		$result = $this->publish();

		$this->assertTrue( $saved, 'The reset never ran its update_post_metadata filter.' );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'hero.php', $this->stored_template() );
		$this->assertSame( '20', $this->stored_meta( '_thumbnail_id' ) );
	}

	/**
	 * @return void
	 */
	public function test_publishing_checks_the_page_template_against_a_front_page_another_request_set(): void {
		global $wpdb;

		$page_id          = $this->page_id;
		$this->front_page = [
			'show_on_front' => (string) get_option( 'show_on_front' ),
			'page_on_front' => (string) get_option( 'page_on_front' ),
		];
		update_post_meta( $page_id, '_wp_page_template', 'front.php' );
		$this->add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				if ( $post && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post->ID ) {
					$templates['front.php'] = 'Front page';
				}
				return $templates;
			},
			3
		);
		$other = $this->other_connection();
		$raced = false;
		$this->add_filter(
			'query',
			static function ( string $query ) use ( $wpdb, $other, $page_id, &$raced ): string {
				if ( ! $raced && str_starts_with( $query, 'SET @bricks_mcp_template_reset' ) ) {
					$raced = true;
					$other->query( "UPDATE {$wpdb->options} SET option_value = 'page' WHERE option_name = 'show_on_front'" );
					$other->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = 'page_on_front'", $page_id ) );
				}
				return $query;
			},
			1
		);

		$result = $this->publish();

		$this->assertTrue( $raced, 'The reset never set its session token.' );
		$this->assertSame( $this->front_page['page_on_front'], (string) get_option( 'page_on_front' ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'front.php', $this->stored_template() );
	}

	/**
	 * A theme switch waits until the reset is committed, so the template is checked against the theme still stored.
	 *
	 * @return void
	 */
	public function test_a_theme_switch_waits_for_the_reset(): void {
		global $wpdb;

		$blocked = $this->contend_during_check( "UPDATE {$wpdb->options} SET option_value = option_value WHERE option_name = 'stylesheet'" );
		$result  = $this->publish();

		$this->assertSame( [ true ], array_slice( $blocked->getArrayCopy(), -1 ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'hero.php', $result['pageTemplateReset'] );
	}

	/**
	 * A template is kept when the stored theme is not the one whose callbacks this request loaded.
	 *
	 * @return void
	 */
	public function test_a_template_is_kept_when_the_stored_theme_was_not_loaded(): void {
		$stylesheet = get_option( 'stylesheet' );
		update_option( 'stylesheet', 'bricks-mcp-child' );

		try {
			$result = $this->publish();
		} finally {
			update_option( 'stylesheet', $stylesheet );
		}

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'hero.php', $this->stored_template() );
	}

	/**
	 * Run a write on a second database connection each time the theme's templates are read, as a concurrent request would.
	 *
	 * @param string $sql Write to attempt.
	 * @return \ArrayObject<int, bool> Per attempt, whether the write waited for a lock and gave up.
	 */
	private function contend_during_check( string $sql ): \ArrayObject {
		$other = $this->other_connection();
		$other->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
		$blocked = new \ArrayObject();
		$this->add_filter(
			'theme_page_templates',
			static function ( array $templates ) use ( $other, $sql, $blocked ): array {
				$blocked[] = false === $other->query( $sql ) && 1205 === $other->errno;
				return $templates;
			},
			1
		);

		return $blocked;
	}

	/**
	 * @return \mysqli
	 */
	private function other_connection(): \mysqli {
		global $wpdb;

		[ $host, $port, $socket ] = $wpdb->parse_db_host( DB_HOST );

		return new \mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, $port ? (int) $port : 3306, $socket );
	}

	/**
	 * @return mixed
	 */
	private function publish(): mixed {
		return wp_get_ability( 'bricks-mcp/set-post-status' )->execute(
			[
				'postId' => $this->page_id,
				'status' => 'publish',
			]
		);
	}

	/**
	 * @return string|null
	 */
	private function stored_template(): ?string {
		return $this->stored_meta( '_wp_page_template' );
	}

	/**
	 * @param string $key Meta key.
	 * @return string|null
	 */
	private function stored_meta( string $key ): ?string {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $this->page_id, $key ) );
	}

	/**
	 * @param string   $hook     Hook name.
	 * @param callable $callback Callback.
	 * @param int      $args     Accepted arguments.
	 * @return void
	 */
	private function add_filter( string $hook, callable $callback, int $args ): void {
		add_filter( $hook, $callback, 10, $args );
		$this->filters[] = [ $hook, $callback ];
	}
}
