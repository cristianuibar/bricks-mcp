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
		foreach ( $this->filters as [ $hook, $callback ] ) {
			remove_filter( $hook, $callback );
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
	 * @return void
	 */
	public function test_publishing_keeps_a_page_template_made_valid_by_a_featured_image_set_meanwhile(): void {
		global $wpdb;

		$page_id = $this->page_id;
		$raced   = false;
		$this->add_filter(
			'query',
			static function ( string $query ) use ( $wpdb, $page_id, &$raced ): string {
				if ( ! $raced && str_starts_with( ltrim( $query ), 'UPDATE' ) && str_contains( $query, '_wp_page_template' ) ) {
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
		$this->assertSame( 'publish', $result['status'] );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'hero.php', $this->stored_template() );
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
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_page_template'", $this->page_id ) );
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
