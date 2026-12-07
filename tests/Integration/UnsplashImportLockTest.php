<?php

declare(strict_types=1);

namespace BricksMCP\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class UnsplashImportLockTest extends TestCase {

	public function test_import_unsplash_refuses_a_lock_held_by_another_db_connection(): void {
		global $wpdb;

		if ( ! function_exists( 'tests_add_filter' ) || ! function_exists( 'wp_get_ability' ) ) {
			$required = getenv( 'BRICKS_MCP_REQUIRE_MCP_ADAPTER' );
			if ( is_string( $required ) && '' !== $required && '0' !== $required ) {
				$this->fail( 'WordPress and the Abilities API must be loaded for the CI integration run.' );
			}
			$this->markTestSkipped( 'Needs WordPress and the Abilities API (wp-env).' );
		}

		$import = wp_get_ability( 'bricks-mcp/import-unsplash-photo' );
		$this->assertInstanceOf( \WP_Ability::class, $import );
		$photo_id  = 'race_347_' . wp_generate_password( 8, false );
		$photo_url = 'https://api.unsplash.com/photos/' . $photo_id;
		$image_url = 'https://images.unsplash.com/' . $photo_id;
		$settings  = static fn(): array => [ 'apiKeyUnsplash' => 'test-key' ];
		$requests  = [];
		$respond   = static function ( mixed $preempt, array $args, string $url ) use ( $photo_id, $photo_url, $image_url, &$requests ): array|\WP_Error {
			$requests[] = $url;
			return match ( $url ) {
				$photo_url => [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode(
						[
							'id'   => $photo_id,
							'urls' => [ 'regular' => $image_url ],
							'user' => [ 'name' => 'Pat' ],
						]
					),
				],
				$image_url => [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'content-type' => 'image/webp' ],
					'body'     => 'RIFFwebpdata',
				],
				default    => new \WP_Error( 'unexpected_http_request' ),
			};
		};

		$user_id = wp_insert_user(
			[
				'user_login' => 'bricks-mcp-' . $photo_id,
				'user_pass'  => wp_generate_password(),
				'role'       => 'author',
			]
		);
		$this->assertIsInt( $user_id );
		$previous_user_id   = get_current_user_id();
		$attachment_id      = 0;
		$registered         = false;
		$other_connection   = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock_name          = 'bricks_mcp_unsplash_' . md5( DB_NAME . '|' . $wpdb->options . '|' . $photo_id );
		$lock_during_upload = null;

		try {
			$this->assertSame( '1', $other_connection->get_var( $other_connection->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock_name ) ) );
			$upload = \WP_Abilities_Registry::get_instance()->register(
				'bricks/upload-media',
				[
					'label'               => 'Upload media',
					'description'         => 'Create a media attachment for the test.',
					'category'            => 'bricks-mcp-media',
					'input_schema'        => [ 'type' => 'object' ],
					'permission_callback' => static fn(): bool => current_user_can( 'upload_files' ),
					'execute_callback'    => static function () use ( &$attachment_id, &$lock_during_upload, $other_connection, $lock_name ): array|\WP_Error {
						$lock_during_upload = $other_connection->get_var( $other_connection->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock_name ) );
						$post_id = wp_insert_attachment( [ 'post_title' => 'Unsplash test upload', 'post_mime_type' => 'image/webp' ], false, 0, true );
						if ( is_wp_error( $post_id ) ) {
							return $post_id;
						}
						$attachment_id = $post_id;
						return [ 'id' => $attachment_id ];
					},
				]
			);
			$this->assertInstanceOf( \WP_Ability::class, $upload );
			$registered = true;
			add_filter( 'pre_option_bricks_global_settings', $settings );
			add_filter( 'pre_http_request', $respond, 10, 3 );
			wp_set_current_user( $user_id );

			$result = $import->execute( [ 'photoId' => $photo_id ] );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'bricks_mcp_unsplash_import_in_progress', $result->get_error_code() );
			$this->assertSame( [ 'status' => 409 ], $result->get_error_data() );
			$this->assertSame( [ $photo_url ], $requests );
			$this->assertSame( 0, $attachment_id );

			$this->assertSame( '1', $other_connection->get_var( $other_connection->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) ) );
			$imported = $import->execute( [ 'photoId' => $photo_id ] );

			$this->assertIsArray( $imported );
			$this->assertSame( $attachment_id, $imported['attachmentId'] );
			$this->assertSame( '0', $lock_during_upload );
			$this->assertSame( '1', $other_connection->get_var( $other_connection->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock_name ) ) );
		} finally {
			$other_connection->close();
			remove_filter( 'pre_http_request', $respond );
			remove_filter( 'pre_option_bricks_global_settings', $settings );
			if ( $registered ) {
				wp_unregister_ability( 'bricks/upload-media' );
			}
			if ( $attachment_id > 0 ) {
				wp_delete_attachment( $attachment_id, true );
			}
			wp_set_current_user( $previous_user_id );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $user_id );
		}
	}
}
