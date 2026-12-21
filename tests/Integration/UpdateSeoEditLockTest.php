<?php
/**
 * Tests the open-editor warning of bricks-mcp/update-seo against real WordPress post locks.
 *
 * Runs in wp-env (`npm run test:integration`).
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * update-seo with an active, expired or missing `_edit_lock`.
 */
final class UpdateSeoEditLockTest extends TestCase {

	private const SET_PAGE_SETTINGS = 'bricks/set-page-settings';

	/**
	 * Page the SEO is written to.
	 *
	 * @var int
	 */
	private int $page_id = 0;

	/**
	 * Logged-in editor.
	 *
	 * @var int
	 */
	private int $user_id = 0;

	/**
	 * Whether this test registered the stand-in for the Bricks page settings ability.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Log in an editor, create a page and stand in for bricks/set-page-settings, as Bricks is not installed.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if ( ! function_exists( 'tests_add_filter' ) || ! function_exists( 'wp_get_ability' ) ) {
			$required = getenv( 'BRICKS_MCP_REQUIRE_MCP_ADAPTER' );

			if ( is_string( $required ) && '' !== $required && '0' !== $required ) {
				$this->fail( 'WordPress and the Abilities API must be loaded for the CI integration run.' );
			}

			$this->markTestSkipped( 'Needs WordPress and the Abilities API (wp-env).' );
		}

		$user_id = wp_insert_user(
			[
				'user_login' => 'bricks-mcp-seo-lock-' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'editor',
			]
		);
		if ( is_wp_error( $user_id ) ) {
			$this->fail( $user_id->get_error_message() );
		}
		$this->assertGreaterThan( 0, $user_id );
		$this->user_id = $user_id;
		wp_set_current_user( $this->user_id );

		$page_id = wp_insert_post(
			[
				'post_type'   => 'page',
				'post_title'  => 'SEO lock target',
				'post_status' => 'draft',
			],
			true
		);
		if ( is_wp_error( $page_id ) ) {
			$this->fail( $page_id->get_error_message() );
		}
		$this->assertGreaterThan( 0, $page_id );
		$this->page_id = $page_id;

		if ( ! wp_has_ability( self::SET_PAGE_SETTINGS ) ) {
			\WP_Abilities_Registry::get_instance()->register(
				self::SET_PAGE_SETTINGS,
				[
					'label'               => self::SET_PAGE_SETTINGS,
					'description'         => self::SET_PAGE_SETTINGS,
					'category'            => 'bricks-mcp-content',
					'input_schema'        => [
						'type'       => 'object',
						'properties' => [
							'postId'   => [ 'type' => 'integer' ],
							'settings' => [ 'type' => 'object' ],
						],
					],
					'execute_callback'    => static function ( array $input ): array {
						$settings = get_post_meta( $input['postId'], '_bricks_page_settings', true );
						$settings = array_filter( array_merge( is_array( $settings ) ? $settings : [], $input['settings'] ), static fn( mixed $value ): bool => null !== $value );
						update_post_meta( $input['postId'], '_bricks_page_settings', $settings );

						return $settings;
					},
					'permission_callback' => static fn(): bool => true,
				]
			);
			$this->registered = true;
		}
	}

	/**
	 * The current user's own active lock, the common case, warns; the Open Graph title is still written.
	 *
	 * @return void
	 */
	public function test_same_user_lock_warns_and_still_writes(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		wp_set_post_lock( $this->page_id );

		// wp_check_post_lock() skips the current user's lock, which is why update-seo reads the meta itself.
		$this->assertFalse( wp_check_post_lock( $this->page_id ) );

		$result = $this->update_og_title( 'Roofing in Cluj' );

		$this->assertIsArray( $result );
		$this->assertSame( [ 'ogTitle' ], $result['updated'] );
		$this->assertSame( 'Roofing in Cluj', get_post_meta( $this->page_id, '_bricks_page_settings', true )['sharingTitle'] );
		$this->assertSame( [ 'post_open_in_editor' ], array_column( $result['warnings'], 'type' ) );
		$this->assertSame( [ 'severity', 'type', 'message', 'fix' ], array_keys( $result['warnings'][0] ) );
	}

	/**
	 * A missing or expired lock does not warn.
	 *
	 * @return void
	 */
	public function test_missing_or_expired_lock_does_not_warn(): void {
		$missing = $this->update_og_title( 'Roofing in Cluj' );

		update_post_meta( $this->page_id, '_edit_lock', ( time() - 600 ) . ':' . $this->user_id );
		$expired = $this->update_og_title( 'Roof repairs in Cluj' );

		$this->assertIsArray( $missing );
		$this->assertSame( [], $missing['warnings'] );
		$this->assertIsArray( $expired );
		$this->assertSame( [], $expired['warnings'] );
		$this->assertSame( 'Roof repairs in Cluj', get_post_meta( $this->page_id, '_bricks_page_settings', true )['sharingTitle'] );
	}

	/**
	 * Run bricks-mcp/update-seo on the page with an Open Graph title.
	 *
	 * @param string $title Open Graph title.
	 * @return mixed
	 */
	private function update_og_title( string $title ): mixed {
		return wp_get_ability( 'bricks-mcp/update-seo' )->execute(
			[
				'postId' => $this->page_id,
				'seo'    => [ 'ogTitle' => $title ],
			]
		);
	}

	/**
	 * Remove the stand-in ability, the page and the user.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ( $this->registered ) {
			wp_unregister_ability( self::SET_PAGE_SETTINGS );
		}

		if ( $this->page_id > 0 ) {
			wp_delete_post( $this->page_id, true );
		}

		if ( $this->user_id > 0 ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $this->user_id );
		}

		wp_set_current_user( 0 );
	}
}
