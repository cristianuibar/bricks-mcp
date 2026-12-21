<?php
/**
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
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
			$required = getenv( 'BRICKS_MCP_REQUIRE_MCP_ADAPTER' );

			if ( is_string( $required ) && '' !== $required && '0' !== $required ) {
				$this->fail( 'The bricks-mcp/set-post-status ability must be registered for the CI integration run.' );
			}

			$this->markTestSkipped( 'Needs the Abilities API with bricks-mcp/set-post-status registered (wp-env).' );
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

		$this->add_filter(
			'theme_page_templates',
			static function ( array $templates ): array {
				$templates['landing.php'] = 'Landing';
				return $templates;
			},
			1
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
		$this->assertSame( 'default', get_post_meta( $this->page_id, '_wp_page_template', true ) );
	}

	/**
	 * @return void
	 */
	public function test_publishing_reports_a_missing_template_forced_by_a_read_filter(): void {
		$this->add_filter(
			'get_post_metadata',
			function ( $value, $post_id, $key ) {
				return $this->page_id === $post_id && '_wp_page_template' === $key ? 'hero.php' : $value;
			},
			3
		);

		$result = $this->publish();

		$this->assertSame( 'default', $this->stored_template() );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertSame( 'hero.php', $result->get_error_data()['pageTemplate'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function templates_selected_during_the_reset(): array {
		return [
			'a template the theme provides'        => [ 'landing.php' ],
			'the stale file in other case'         => [ 'HERO.PHP' ],
			'the stale file with a trailing space' => [ 'hero.php ' ],
		];
	}

	/**
	 * @param string $selected Template another request saves between the check and the reset.
	 * @return void
	 */
	#[DataProvider( 'templates_selected_during_the_reset' )]
	public function test_publishing_keeps_a_page_template_selected_before_the_reset_writes( string $selected ): void {
		global $wpdb;

		$saved = false;
		$this->add_filter(
			'query',
			function ( string $query ) use ( $wpdb, $selected, &$saved ): string {
				if ( ! $saved && str_starts_with( $query, 'UPDATE ' ) && str_contains( $query, $wpdb->postmeta ) && str_contains( $query, "'_wp_page_template'" ) ) {
					$saved = true;
					$wpdb->update(
						$wpdb->postmeta,
						[ 'meta_value' => $selected ],
						[
							'post_id'  => $this->page_id,
							'meta_key' => '_wp_page_template',
						]
					);
				}
				return $query;
			},
			1
		);

		$result = $this->publish();

		if ( 'landing.php' === $selected ) {
			$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
			$this->assertSame( 'publish', $result['status'] );
			$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		} else {
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
			$this->assertSame( $selected, $result->get_error_data()['pageTemplate'] );
		}
		$this->assertSame( $selected, $this->stored_template() );
		$this->assertSame( $selected, get_post_meta( $this->page_id, '_wp_page_template', true ) );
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
