<?php
/**
 * Unit tests for BricksMCP\Abilities\Media.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Tests\Unit\Abilities;

use BricksMCP\Abilities\Media;
use BricksMCP\Abilities\Registrar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Behaviour tests for the Media ability module.
 */
final class MediaTest extends TestCase {

	/**
	 * Reset in-memory WordPress and Bricks test stores before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		bricks_mcp_test_reset();
		$this->reset_media_globals();

		\Bricks\Database::$global_settings     = [];
		\Bricks\Capabilities::$can_use_builder = true;

		foreach ( ( new Media() )->abilities() as $name => $args ) {
			wp_register_ability( $name, Registrar::prepare( $args ) );
		}
	}

	/**
	 * Clear Media-specific stub globals so state never leaks into other tests.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$this->reset_media_globals();
		parent::tearDown();
	}

	/**
	 * Reset Media-specific stub globals to their defaults.
	 *
	 * @return void
	 */
	private function reset_media_globals(): void {
		$GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls']    = [];
		$GLOBALS['_bricks_mcp_test_wp_safe_remote_get_return']   = [];
		$GLOBALS['_bricks_mcp_test_get_posts_return']            = [];
		$GLOBALS['_bricks_mcp_test_last_get_posts_args']         = [];
		$GLOBALS['_bricks_mcp_test_max_upload_size']             = 10485760;
		$GLOBALS['_bricks_mcp_test_media_http_handler']          = null;
		$GLOBALS['_bricks_mcp_test_media_update_option_fail']    = false;
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
		$GLOBALS['_bricks_mcp_test_media_wp_update_post_fail']   = false;
		$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = false;
		$GLOBALS['_bricks_mcp_test_media_before_delete_attachment']  = null;
		$GLOBALS['_bricks_mcp_test_media_on_update_post_meta_fail']  = null;
		$GLOBALS['_bricks_mcp_test_media_before_update_post_meta']   = [];
		$GLOBALS['_bricks_mcp_test_media_delete_post_meta_fail']     = false;
		$GLOBALS['_bricks_mcp_test_posts_last_changed']              = 0;
	}

	/**
	 * Search maps Unsplash results with UTM attribution and never leaks the API key.
	 *
	 * @return void
	 */
	public function test_search_unsplash_maps_results_and_hides_api_key(): void {
		$secret_key                        = 'unsplash-secret-key-xyz-999';
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => $secret_key ];

		$GLOBALS['_bricks_mcp_test_wp_safe_remote_get_return'] = [
			'response' => [ 'code' => 200 ],
			'body'     => wp_json_encode(
				[
					'total'       => 42,
					'total_pages' => 5,
					'results'     => [
						[
							'id'              => 'abc_123',
							'description'     => 'Mountain sunrise',
							'alt_description' => 'Orange sunrise over peaks',
							'width'           => 4000,
							'height'          => 3000,
							'urls'            => [
								'thumb'   => 'https://images.unsplash.com/photo-1?w=200',
								'regular' => 'https://images.unsplash.com/photo-1?w=1080',
							],
							'links'           => [
								'download_location' => 'https://api.unsplash.com/photos/abc_123/download?ixid=1',
							],
							'user'            => [
								'name'  => 'Jane Doe',
								'links' => [ 'html' => 'https://unsplash.com/@janedoe' ],
							],
						],
					],
				]
			),
		];

		$result = wp_get_ability( 'bricks-mcp/search-unsplash' )->execute(
			[
				'query'       => 'mountain',
				'page'        => 2,
				'perPage'     => 15,
				'orientation' => 'landscape',
			]
		);

		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['total'] );
		$this->assertSame( 5, $result['totalPages'] );
		$this->assertSame( 2, $result['page'] );
		$this->assertSame( 15, $result['perPage'] );
		$this->assertCount( 1, $result['results'] );

		$photo = $result['results'][0];
		$this->assertSame( 'abc_123', $photo['id'] );
		$this->assertSame( 'Mountain sunrise', $photo['description'] );
		$this->assertSame( 'Orange sunrise over peaks', $photo['alt'] );
		$this->assertSame( 4000, $photo['width'] );
		$this->assertSame( 3000, $photo['height'] );
		$this->assertSame( 'https://images.unsplash.com/photo-1?w=200', $photo['thumbUrl'] );
		$this->assertSame( 'https://images.unsplash.com/photo-1?w=1080', $photo['regularUrl'] );
		$this->assertSame( 'Jane Doe', $photo['photographer'] );
		$this->assertSame( 'https://unsplash.com/@janedoe?utm_source=bricks_mcp&utm_medium=referral', $photo['photographerUrl'] );
		$this->assertSame( 'https://api.unsplash.com/photos/abc_123/download?ixid=1', $photo['downloadLocation'] );
		$this->assertStringNotContainsString( $secret_key, (string) wp_json_encode( $result ) );

		$calls = $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'];
		$this->assertCount( 1, $calls );
		$this->assertStringContainsString( 'query=mountain', $calls[0]['url'] );
		$this->assertStringContainsString( 'page=2', $calls[0]['url'] );
		$this->assertStringContainsString( 'per_page=15', $calls[0]['url'] );
		$this->assertStringContainsString( 'orientation=landscape', $calls[0]['url'] );
		$this->assertSame( 'Client-ID ' . $secret_key, $calls[0]['args']['headers']['Authorization'] );
	}

	/**
	 * Search returns a clear error when no Unsplash API key is configured.
	 *
	 * @return void
	 */
	public function test_search_unsplash_returns_error_when_key_missing(): void {
		$result = wp_get_ability( 'bricks-mcp/search-unsplash' )->execute( [ 'query' => 'ocean' ] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_unsplash_no_key', $result->get_error_code() );
		$this->assertStringContainsString( 'Bricks > Settings > API keys', $result->get_error_message() );
		$this->assertSame( 412, $result->get_error_data()['status'] );
		$this->assertEmpty( $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'] );
	}

	/**
	 * Search rejects callers lacking upload_files capability.
	 *
	 * @return void
	 */
	public function test_search_unsplash_permission_denied_without_upload_files(): void {
		$GLOBALS['_bricks_mcp_test_caps']['upload_files'] = false;

		$result = wp_get_ability( 'bricks-mcp/search-unsplash' )->execute( [ 'query' => 'forest' ] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	/**
	 * Import deduplicates on _unsplash_photo_id without calling bricks/upload-media or HTTP.
	 *
	 * @return void
	 */
	public function test_import_unsplash_dedup_returns_existing_attachment(): void {
		bricks_mcp_test_add_post(
			[
				'ID'             => 42,
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_title'     => 'Existing Mountain',
				'post_excerpt'   => 'Photo by Jane Doe on Unsplash',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => 7,
			],
			[
				'_unsplash_photo_id'       => 'dup_99',
				'_wp_attachment_image_alt' => 'Existing alt',
				'_wp_attachment_metadata'  => [
					'width'  => 1600,
					'height' => 900,
				],
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 42 ];

		$upload_called = false;
		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static function () use ( &$upload_called ): array {
					$upload_called = true;
					return [ 'id' => 999 ];
				},
			]
		);

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['duplicate'] );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertSame( 'https://example.test/uploads/42.jpg', $result['url'] );
		$this->assertSame( 'Existing Mountain', $result['title'] );
		$this->assertSame( 'Existing alt', $result['alt'] );
		$this->assertSame( 'Photo by Jane Doe on Unsplash', $result['caption'] );
		$this->assertSame( 7, $result['postId'] );
		$this->assertSame( 1600, $result['width'] );
		$this->assertSame( 900, $result['height'] );
		// Imported before attribution meta was stored: unknown, not a silent empty string.
		$this->assertNull( $result['photographer'] );
		$this->assertNull( $result['photographerUrl'] );
		$this->assertFalse( $upload_called );
		$this->assertEmpty( $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'] );
	}

	/**
	 * A duplicate import saved without attribution, as before it was stored, gets its credit from Unsplash when the
	 * caller can edit it, and is returned as it is when the caller cannot edit it or the Unsplash lookup fails for any
	 * reason, so an upgraded 1.x site keeps deduplicating while Unsplash rate-limits.
	 *
	 * @return void
	 */
	public function test_import_unsplash_dedup_completes_missing_attribution(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => 7,
			],
			[
				'_unsplash_photo_id' => 'dup_99',
				// Releases before stored attribution kept the Unsplash image file name.
				'_wp_attached_file'  => '2024/05/photo-1506744038136-46273834b3fb.jpg',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 42 ];
		wp_register_ability(
			'bricks/upload-media',
			[ 'execute_callback' => static fn(): array => [ 'id' => 999 ] ]
		);
		$import = static fn(): array|\WP_Error => wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$unsplash_code                                  = 429;
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function () use ( &$unsplash_code ): array {
			return [
				'response' => [ 'code' => $unsplash_code ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => '{}',
			];
		};
		foreach ( [ 429, 503, 404 ] as $code ) {
			$unsplash_code = $code;
			$unavailable   = $import();
			$this->assertIsArray( $unavailable, (string) $code );
			$this->assertSame( 42, $unavailable['attachmentId'], (string) $code );
			$this->assertTrue( $unavailable['duplicate'], (string) $code );
			$this->assertNull( $unavailable['photographer'], (string) $code );
			$this->assertNull( $unavailable['photographerUrl'], (string) $code );
		}

		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static fn(): array => [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode(
				[
					'id'   => 'dup_99',
					'user' => [
						'name'  => 'Jane Doe',
						'links' => [ 'html' => 'https://unsplash.com/@jane' ],
					],
				]
			),
		];
		$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] = false;
		$read_only = $import();
		$this->assertSame( 42, $read_only['attachmentId'] );
		$this->assertNull( $read_only['photographerUrl'] );
		$this->assertSame( '', get_post_meta( 42, '_unsplash_photographer_url', true ) );

		unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] );

		// An editor still gets the attachment as it is when its credit does not persist.
		foreach ( [ [ '_unsplash_credit' ] ] as $failing_keys ) {
			$label = implode( ',', $failing_keys );
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = $failing_keys;
			$unsaved = $import();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
			$this->assertIsArray( $unsaved, $label );
			$this->assertSame( 42, $unsaved['attachmentId'], $label );
			$this->assertTrue( $unsaved['duplicate'], $label );
			$this->assertSame( 7, $unsaved['postId'], $label );
			$this->assertNull( $unsaved['photographerUrl'], $label );
			$this->assertSame( '', get_post_meta( 42, '_unsplash_photographer_url', true ), $label );
		}

		$completed = $import();
		$this->assertIsArray( $completed );
		$this->assertSame( 42, $completed['attachmentId'] );
		$this->assertTrue( $completed['duplicate'] );
		$this->assertSame( 'Jane Doe', $completed['photographer'] );
		$this->assertSame( 'https://unsplash.com/@jane?utm_source=bricks_mcp&utm_medium=referral', $completed['photographerUrl'] );
		$this->assertSame( 'https://unsplash.com/@jane?utm_source=bricks_mcp&utm_medium=referral', get_post_meta( 42, '_unsplash_photographer_url', true ) );
	}

	/**
	 * A malformed Unsplash response during a repair neither erases the saved photographer name nor marks the credit
	 * complete (#269), and a legacy attachment is still returned as it is to a caller who can still see it.
	 *
	 * @return void
	 */
	public function test_import_unsplash_repair_keeps_saved_credit_on_malformed_response(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => 7,
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
				'_unsplash_photographer'        => 'Pat',
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'          => 43,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => 7,
			],
			[
				'_unsplash_photo_id' => 'legacy_1',
				'_wp_attached_file'  => '2024/05/photo-1506744038136-46273834b3fb.jpg',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = static fn( array $args ): array => 'legacy_1' === $args['meta_value'] ? [ 43 ] : [ 42 ];
		wp_register_ability(
			'bricks/upload-media',
			[ 'execute_callback' => static fn(): array => [ 'id' => 999 ] ]
		);
		$import = static fn( string $photo_id = 'dup_99' ): array|\WP_Error => wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => $photo_id ] );

		$body                                           = '{}';
		$on_api_fetch                                   = null;
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function () use ( &$body, &$on_api_fetch ): array {
			if ( null !== $on_api_fetch ) {
				$on_api_fetch();
			}

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => $body,
			];
		};

		$malformed = $import();
		$this->assertInstanceOf( \WP_Error::class, $malformed );
		$this->assertSame( 'bricks_mcp_unsplash_parse_error', $malformed->get_error_code() );
		$this->assertSame( 'Pat', get_post_meta( 42, '_unsplash_photographer', true ) );
		$this->assertSame( '', get_post_meta( 42, '_unsplash_photographer_url', true ) );
		$this->assertSame( '1', get_post_meta( 42, '_unsplash_attribution_pending', true ) );

		// A caller who can read but not edit the unfinished import gets the same error, not it without its credit (#371).
		$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] = false;
		$read_only = $import();
		unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] );
		$this->assertInstanceOf( \WP_Error::class, $read_only );
		$this->assertSame( 'bricks_mcp_unsplash_parse_error', $read_only->get_error_code() );
		$this->assertSame( [ 'status' => 502 ], $read_only->get_error_data() );
		$this->assertSame( '1', get_post_meta( 42, '_unsplash_attribution_pending', true ) );

		$legacy = $import( 'legacy_1' );
		$this->assertIsArray( $legacy );
		$this->assertSame( 43, $legacy['attachmentId'] );
		$this->assertTrue( $legacy['duplicate'] );
		$this->assertNull( $legacy['photographerUrl'] );
		$this->assertSame( '', get_post_meta( 43, '_unsplash_photographer_url', true ) );

		// A caller who loses access to the legacy attachment while waiting on Unsplash does not get its details.
		$on_api_fetch = static function (): void {
			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][43] = false;
			$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][43] = false;
		};
		$revoked      = $import( 'legacy_1' );
		unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][43], $GLOBALS['_bricks_mcp_test_object_caps']['read_post'][43] );
		$on_api_fetch = null;
		$this->assertInstanceOf( \WP_Error::class, $revoked );
		$this->assertSame( 'bricks_mcp_unsplash_import_incomplete', $revoked->get_error_code() );

		$body      = (string) wp_json_encode(
			[
				'id'   => 'dup_99',
				'user' => [ 'links' => [ 'html' => 'https://unsplash.com/@pat' ] ],
			]
		);
		$completed = $import();
		$this->assertIsArray( $completed );
		$this->assertSame( 42, $completed['attachmentId'] );
		$this->assertNull( $completed['photographer'] );
		$this->assertSame( 'Pat', get_post_meta( 42, '_unsplash_photographer', true ) );
		$this->assertSame( 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral', get_post_meta( 42, '_unsplash_photographer_url', true ) );
	}

	/**
	 * A repair whose Unsplash response has no photographer name keeps the name a concurrent repair saved while it waited
	 * on Unsplash, rather than the one this request read into its meta cache before (#369).
	 *
	 * @return void
	 */
	public function test_import_unsplash_nameless_repair_keeps_name_saved_meanwhile(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
				'_unsplash_photographer'        => 'Pat',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return']  = [ 42 ];
		$GLOBALS['_bricks_mcp_test_post_meta_cache']   = [];
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function (): array {
			// The concurrent repair writes the database; this request's meta cache still holds the attachment as it read it.
			$GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_photographer']     = 'Pat Lee';
			$GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_photographer_url'] = 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral';
			unset( $GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_attribution_pending'] );

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'   => 'dup_99',
						'user' => [ 'links' => [ 'html' => 'https://unsplash.com/@pat' ] ],
					]
				),
			];
		};

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertSame( 'Pat Lee', $result['photographer'] );
		$this->assertSame( 'Pat Lee', $GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_photographer'] );
	}

	/**
	 * A repair whose Unsplash response has no photographer name does not write back the name it read when another retry
	 * corrects that name before this repair saves its credit (#370).
	 *
	 * @return void
	 */
	public function test_import_unsplash_nameless_repair_keeps_name_corrected_after_its_read(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
				'_unsplash_photographer'        => 'Pat',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return']   = [ 42 ];
		$requested                                      = false;
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function () use ( &$requested ): array {
			$requested = true;

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'   => 'dup_99',
						'user' => [ 'links' => [ 'html' => 'https://unsplash.com/@pat' ] ],
					]
				),
			];
		};
		// The other retry saves its credit after this repair has read the stored name, while it checks edit access.
		$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] = static function () use ( &$requested ): bool {
			if ( $requested ) {
				$GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_photographer']     = 'Pat Lee';
				$GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_photographer_url'] = 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral';
			}

			return true;
		};

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertSame( 'Pat Lee', $result['photographer'] );
		$this->assertSame( 'Pat Lee', $GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_photographer'] );
		$this->assertArrayNotHasKey( '_unsplash_attribution_pending', $GLOBALS['_bricks_mcp_test_post_meta'][42] );
	}

	/**
	 * A nameless repair completes when another repair saves the identical profile URL after this one read the attachment
	 * into its meta cache, rather than report a false failure from that stale cache (#389).
	 *
	 * @return void
	 */
	public function test_import_unsplash_nameless_repair_completes_when_identical_url_saved_meanwhile(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
				'_unsplash_photographer'        => 'Pat',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return']   = [ 42 ];
		$GLOBALS['_bricks_mcp_test_post_meta_cache']    = [];
		$requested                                      = false;
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function () use ( &$requested ): array {
			$requested = true;

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'   => 'dup_99',
						'user' => [ 'links' => [ 'html' => 'https://unsplash.com/@pat' ] ],
					]
				),
			];
		};
		// The other repair writes the database after this one has read the stored name, while it checks edit access.
		$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] = static function () use ( &$requested ): bool {
			if ( $requested ) {
				$GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_photographer_url'] = 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral';
				unset( $GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_attribution_pending'] );
			}

			return true;
		};

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertSame( 'Pat', $result['photographer'] );
		$this->assertSame( 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral', $result['photographerUrl'] );
		$this->assertArrayNotHasKey( '_unsplash_attribution_pending', $GLOBALS['_bricks_mcp_test_post_meta'][42] );
	}

	/**
	 * Unsplash failures a waiting repair can receive after another editor saved the credit.
	 *
	 * @return array<string, array{0: int, 1: string, 2: bool}>
	 */
	public static function failures_after_concurrent_repair(): array {
		return [
			'malformed response, editor'       => [ 200, '{}', true ],
			'malformed response, read-only'    => [ 200, '{}', false ],
			'Unsplash server error, editor'    => [ 503, 'unavailable', true ],
			'Unsplash server error, read-only' => [ 503, 'unavailable', false ],
		];
	}

	/**
	 * A repair whose Unsplash request fails after another editor saved the credit while it waited returns the completed
	 * attachment with that credit, not a stale error for an import that is no longer unfinished (#372).
	 *
	 * @param int    $code     Unsplash HTTP status.
	 * @param string $body     Unsplash response body.
	 * @param bool   $can_edit Whether the waiting caller can edit the attachment.
	 * @return void
	 */
	#[DataProvider( 'failures_after_concurrent_repair' )]
	public function test_import_unsplash_failed_repair_returns_credit_saved_meanwhile( int $code, string $body, bool $can_edit ): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
				'_unsplash_photographer'        => 'Pat',
			]
		);
		if ( ! $can_edit ) {
			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] = false;
		}
		$GLOBALS['_bricks_mcp_test_get_posts_return']   = [ 42 ];
		$GLOBALS['_bricks_mcp_test_post_meta_cache']    = [];
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function () use ( $code, $body ): array {
			// The other editor's repair writes the database; this request's meta cache still holds the unfinished import.
			$GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_photographer_url'] = 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral';
			unset( $GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_attribution_pending'] );

			return [
				'response' => [ 'code' => $code ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => $body,
			];
		};

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertTrue( $result['duplicate'] );
		$this->assertSame( 'Pat', $result['photographer'] );
		$this->assertSame( 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral', $result['photographerUrl'] );
	}

	/**
	 * Races between a retry that completes an Unsplash attachment's credit and another editor's import of the photo:
	 * when the other import runs, whether this retry's credit write fails, and the credit a later import returns.
	 *
	 * @return array<string, array{0: string, 1: bool, 2: string, 3: string}>
	 */
	public static function concurrent_credit_writes(): array {
		$other = 'https://unsplash.com/@patlee?utm_source=bricks_mcp&utm_medium=referral';
		$own   = 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral';

		return [
			'other import during the request, write fails'      => [ 'during the request', true, 'Pat Lee', $other ],
			'other import before the credit write, which fails' => [ 'before the credit write', true, 'Pat Lee', $other ],
			'other import before the credit write, which keeps it' => [ 'before the credit write', false, 'Pat Lee', $other ],
			'other import as the credit write fails'            => [ 'as the credit write fails', true, 'Pat Lee', $other ],
			'other import after the credit write'               => [ 'before the separate rows', false, 'Pat', $own ],
		];
	}

	/**
	 * A retry and another editor's import of the photo, racing to save its credit, leave one import's whole credit,
	 * never this retry's name beside the other's URL (#426), for an unfinished and a legacy import.
	 *
	 * @param string $when        When the other import runs, relative to this retry.
	 * @param bool   $write_fails Whether this retry's credit write fails.
	 * @param string $name        Photographer name a later import returns.
	 * @param string $url         Photographer URL a later import returns.
	 * @return void
	 */
	#[DataProvider( 'concurrent_credit_writes' )]
	public function test_import_unsplash_concurrent_credit_writes_leave_a_whole_credit( string $when, bool $write_fails, string $name, string $url ): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 42 ];
		foreach ( [ 'unfinished' => [ '_unsplash_attribution_pending' => '1' ], 'legacy' => [ '_wp_attached_file' => '2024/05/photo-1506744038136-46273834b3fb.jpg' ] ] as $import => $meta ) {
			bricks_mcp_test_add_post(
				[
					'ID'          => 42,
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
				],
				[
					'_unsplash_photo_id'     => 'dup_99',
					'_unsplash_photographer' => 'Old Name',
				] + $meta
			);
			$GLOBALS['_bricks_mcp_test_post_meta_cache'] = [];
			$user                                        = [
				'name'  => 'Pat',
				'links' => [ 'html' => 'https://unsplash.com/@pat' ],
			];
			$other_ran                                   = false;
			// The other editor's import gets Pat Lee from Unsplash, and its own writes persist.
			$other_import = static function () use ( &$user, &$other_ran ): void {
				if ( $other_ran ) {
					return;
				}
				$other_ran = true;
				$own_user  = $user;
				$fail      = $GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'];
				$user      = [
					'name'  => 'Pat Lee',
					'links' => [ 'html' => 'https://unsplash.com/@patlee' ],
				];
				$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
				wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
				$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = $fail;
				$user = $own_user;
			};
			$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function () use ( &$user, $when, $other_import ): array {
				$body = (string) wp_json_encode(
					[
						'id'   => 'dup_99',
						'user' => $user,
					]
				);
				if ( 'during the request' === $when ) {
					$other_import();
				}

				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'content-type' => 'application/json' ],
					'body'     => $body,
				];
			};
			// This retry's credit write fails, in this release the combined row and in earlier ones the URL row saved last.
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']   = $write_fails ? [ '_unsplash_credit', '_unsplash_photographer_url' ] : false;
			$GLOBALS['_bricks_mcp_test_media_before_update_post_meta'] = match ( $when ) {
				'before the credit write'  => [
					'_unsplash_credit'       => $other_import,
					'_unsplash_photographer' => $other_import,
				],
				'before the separate rows' => [ '_unsplash_photographer' => $other_import ],
				default                    => [],
			};
			$GLOBALS['_bricks_mcp_test_media_on_update_post_meta_fail'] = 'as the credit write fails' === $when ? $other_import : null;

			$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

			$this->assertTrue( $other_ran, $import );
			if ( $result instanceof \WP_Error ) {
				// Only an unfinished import whose credit write failed reports it; it may then carry another's credit.
				$this->assertTrue( 'unfinished' === $import && $write_fails, $import );
				$this->assertSame( 'bricks_mcp_unsplash_meta_failed', $result->get_error_code(), $import );
			} else {
				$this->assertSame( [ $name, $url ], [ $result['photographer'], $result['photographerUrl'] ], $import );
			}

			// A later import returns the saved credit as it is, whole.
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']    = false;
			$GLOBALS['_bricks_mcp_test_media_before_update_post_meta']  = [];
			$GLOBALS['_bricks_mcp_test_media_on_update_post_meta_fail'] = null;
			$GLOBALS['_bricks_mcp_test_media_http_handler']             = static fn(): array => [
				'response' => [ 'code' => 503 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => 'unavailable',
			];
			$later = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

			$this->assertIsArray( $later, $import );
			$this->assertTrue( $later['duplicate'], $import );
			$this->assertSame( [ $name, $url ], [ $later['photographer'], $later['photographerUrl'] ], $import );
		}
	}

	/**
	 * A failed credit write leaves no name of its own behind, so a retry whose Unsplash response has no name does not
	 * save that failed attempt's name with its URL (#426).
	 *
	 * @return void
	 */
	public function test_import_unsplash_nameless_retry_does_not_save_a_failed_attempts_name(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return']   = [ 42 ];
		$user                                           = [
			'name'  => 'Pat',
			'links' => [ 'html' => 'https://unsplash.com/@pat' ],
		];
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function () use ( &$user ): array {
			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'   => 'dup_99',
						'user' => $user,
					]
				),
			];
		};
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit', '_unsplash_photographer_url' ];
		$failed = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
		$this->assertInstanceOf( \WP_Error::class, $failed );
		$this->assertSame( 'bricks_mcp_unsplash_meta_failed', $failed->get_error_code() );

		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
		$user    = [ 'links' => [ 'html' => 'https://unsplash.com/@patlee' ] ];
		$retried = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertIsArray( $retried );
		$this->assertNull( $retried['photographer'] );
		$this->assertSame( 'https://unsplash.com/@patlee?utm_source=bricks_mcp&utm_medium=referral', $retried['photographerUrl'] );
	}

	/**
	 * A name saved before its URL, then a nameless retry for another profile, does not become that profile's credit.
	 *
	 * @return void
	 */
	public function test_import_unsplash_name_only_pending_row_is_not_paired_with_a_new_profile(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
				'_unsplash_photographer'        => 'Pat',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return']   = [ 42 ];
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static fn(): array => [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode(
				[
					'id'   => 'dup_99',
					'user' => [ 'links' => [ 'html' => 'https://unsplash.com/@patlee' ] ],
				]
			),
		];

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$profile = 'https://unsplash.com/@patlee?utm_source=bricks_mcp&utm_medium=referral';
		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertTrue( $result['duplicate'] );
		$this->assertNull( $result['photographer'] );
		$this->assertSame( $profile, $result['photographerUrl'] );
		$this->assertSame( 'Pat', get_post_meta( 42, '_unsplash_photographer', true ) );
		$this->assertSame( $profile, get_post_meta( 42, '_unsplash_photographer_url', true ) );
		$this->assertSame(
			[
				'name' => '',
				'url'  => $profile,
			],
			json_decode( (string) get_post_meta( 42, '_unsplash_credit', true ), true )
		);
		$this->assertSame( '1', get_post_meta( 42, '_unsplash_attribution_pending', true ) );

		$again = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
		$this->assertIsArray( $again );
		$this->assertNull( $again['photographer'] );
		$this->assertSame(
			[
				'name' => '',
				'url'  => $profile,
			],
			json_decode( (string) get_post_meta( 42, '_unsplash_credit', true ), true )
		);
	}

	/**
	 * @return void
	 */
	public function test_import_unsplash_named_retry_replaces_nameless_credit_saved_first(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 42 ];
		$pass                                         = 'named';
		$nameless                                     = null;
		$import                                       = static fn(): array|\WP_Error => wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function () use ( &$pass, &$nameless, $import ): array {
			$user = [
				'name'  => 'Pat',
				'links' => [ 'html' => 'https://unsplash.com/@pat' ],
			];
			if ( 'named' === $pass ) {
				$pass     = 'nameless';
				$nameless = $import();
				$pass     = 'named-done';
			} elseif ( 'nameless' === $pass ) {
				$user = [ 'links' => [ 'html' => 'https://unsplash.com/@pat' ] ];
			}

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'   => 'dup_99',
						'user' => $user,
					]
				),
			];
		};

		$result = $import();

		$this->assertIsArray( $nameless );
		$this->assertNull( $nameless['photographer'] );
		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertSame( 'Pat', $result['photographer'] );
		$this->assertSame( 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral', $result['photographerUrl'] );
		$this->assertSame(
			[
				'name' => 'Pat',
				'url'  => 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral',
			],
			json_decode( (string) get_post_meta( 42, '_unsplash_credit', true ), true )
		);
		$this->assertArrayNotHasKey( '_unsplash_attribution_pending', $GLOBALS['_bricks_mcp_test_post_meta'][42] );

		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static fn(): array => [
			'response' => [ 'code' => 503 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => 'unavailable',
		];
		$later = $import();
		$this->assertIsArray( $later );
		$this->assertTrue( $later['duplicate'] );
		$this->assertSame( 'Pat', $later['photographer'] );
	}

	/**
	 * @return void
	 */
	public function test_import_unsplash_named_repair_of_provisional_credit_reports_meta_failure(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		$stored_url                        = 'https://unsplash.com/@old?utm_source=bricks_mcp&utm_medium=referral';
		$stored                            = (string) wp_json_encode(
			[
				'name' => '',
				'url'  => $stored_url,
			],
			JSON_UNESCAPED_SLASHES
		);
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
				'_unsplash_credit'              => $stored,
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return']       = [ 42 ];
		$GLOBALS['_bricks_mcp_test_media_http_handler']     = static fn(): array => [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode(
				[
					'id'   => 'dup_99',
					'user' => [
						'name'  => 'Pat',
						'links' => [ 'html' => 'https://unsplash.com/@pat' ],
					],
				]
			),
		];
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit', '_unsplash_photographer_url' ];

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_unsplash_meta_failed', $result->get_error_code() );
		$this->assertSame( [ 'status' => 500, 'attachmentId' => 42 ], $result->get_error_data() );
		$this->assertSame( '1', get_post_meta( 42, '_unsplash_attribution_pending', true ) );
		$this->assertSame( $stored, get_post_meta( 42, '_unsplash_credit', true ) );

		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
		$retried = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
		$this->assertIsArray( $retried );
		$this->assertSame( 'Pat', $retried['photographer'] );
		$this->assertSame( 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral', $retried['photographerUrl'] );
		$this->assertArrayNotHasKey( '_unsplash_attribution_pending', $GLOBALS['_bricks_mcp_test_post_meta'][42] );
	}

	public function test_import_unsplash_named_repair_of_legacy_unnamed_credit_reports_meta_failure(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		$stored_url                        = 'https://unsplash.com/@old?utm_source=bricks_mcp&utm_medium=referral';
		$stored                            = (string) wp_json_encode(
			[
				'name' => '',
				'url'  => $stored_url,
			],
			JSON_UNESCAPED_SLASHES
		);
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id' => 'dup_99',
				'_wp_attached_file'  => '2024/05/photo-1506744038136-46273834b3fb.jpg',
				'_unsplash_credit'   => $stored,
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = static function ( array $args ): array {
			return $args['meta_value'] === get_post_meta( 42, $args['meta_key'], true ) ? [ 42 ] : [];
		};
		$GLOBALS['_bricks_mcp_test_media_http_handler']          = static fn(): array => [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode(
				[
					'id'   => 'dup_99',
					'user' => [
						'name'  => 'Pat',
						'links' => [ 'html' => 'https://unsplash.com/@pat' ],
					],
				]
			),
		];
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit', '_unsplash_photographer_url' ];

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_unsplash_meta_failed', $result->get_error_code() );
		$this->assertSame( [ 'status' => 500, 'attachmentId' => 42 ], $result->get_error_data() );
		$this->assertSame( '', get_post_meta( 42, '_unsplash_attribution_pending', true ) );
		$this->assertSame( $stored, get_post_meta( 42, '_unsplash_credit', true ) );

		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
		$retried = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
		$this->assertIsArray( $retried );
		$this->assertSame( 42, $retried['attachmentId'] );
		$this->assertTrue( $retried['duplicate'] );
		$this->assertSame( 'Pat', $retried['photographer'] );
		$this->assertSame( 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral', $retried['photographerUrl'] );
	}

	/**
	 * A reader of an old attachment whose combined credit has no name gets that credit and does not call Unsplash.
	 *
	 * @return void
	 */
	public function test_import_unsplash_reader_of_unnamed_legacy_credit_makes_no_request(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		$stored_url                        = 'https://unsplash.com/@old?utm_source=bricks_mcp&utm_medium=referral';
		$stored                            = (string) wp_json_encode(
			[
				'name' => '',
				'url'  => $stored_url,
			],
			JSON_UNESCAPED_SLASHES
		);
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'Old mountain',
			],
			[
				'_unsplash_photo_id' => 'dup_99',
				'_wp_attached_file'  => '2024/05/photo-1506744038136-46273834b3fb.jpg',
				'_unsplash_credit'   => $stored,
			]
		);
		$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] = false;
		$GLOBALS['_bricks_mcp_test_get_posts_return']             = [ 42 ];

		$results = [];
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$results[] = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
		}

		$this->assertSame( [], $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'] );
		foreach ( $results as $result ) {
			$this->assertIsArray( $result );
			$this->assertSame( 42, $result['attachmentId'] );
			$this->assertTrue( $result['duplicate'] );
			$this->assertNull( $result['photographer'] );
			$this->assertSame( $stored_url, $result['photographerUrl'] );
		}
		$this->assertSame( $stored, get_post_meta( 42, '_unsplash_credit', true ) );
	}

	/**
	 * @return void
	 */
	public function test_import_unsplash_named_repair_of_legacy_provisional_credit_reports_meta_failure(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id' => 'dup_99',
				'_wp_attached_file'  => '2024/05/photo-1506744038136-46273834b3fb.jpg',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 42 ];
		$respond                                      = static fn( array $user ): array => [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode(
				[
					'id'   => 'dup_99',
					'user' => $user,
				]
			),
		];
		$import                                       = static fn(): array|\WP_Error => wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		// A nameless response gives the legacy attachment a provisional credit and no pending mark.
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static fn(): array => $respond( [ 'links' => [ 'html' => 'https://unsplash.com/@pat' ] ] );
		$provisional                                    = $import();
		$this->assertIsArray( $provisional );
		$this->assertNull( $provisional['photographer'] );
		$stored = (string) get_post_meta( 42, '_unsplash_credit', true );
		$this->assertSame(
			[
				'name' => '',
				'url'  => 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral',
			],
			json_decode( $stored, true )
		);
		$this->assertArrayNotHasKey( '_unsplash_attribution_pending', $GLOBALS['_bricks_mcp_test_post_meta'][42] );

		$GLOBALS['_bricks_mcp_test_media_http_handler']          = static fn(): array => $respond(
			[
				'name'  => 'Pat',
				'links' => [ 'html' => 'https://unsplash.com/@pat' ],
			]
		);
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit', '_unsplash_photographer_url' ];

		$failed = $import();

		$this->assertInstanceOf( \WP_Error::class, $failed );
		$this->assertSame( 'bricks_mcp_unsplash_meta_failed', $failed->get_error_code() );
		$this->assertSame( [ 'status' => 500, 'attachmentId' => 42 ], $failed->get_error_data() );
		$this->assertSame( $stored, get_post_meta( 42, '_unsplash_credit', true ) );

		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
		$repaired = $import();
		$this->assertIsArray( $repaired );
		$this->assertSame( 42, $repaired['attachmentId'] );
		$this->assertSame( 'Pat', $repaired['photographer'] );
		$this->assertSame( 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral', $repaired['photographerUrl'] );
	}

	/**
	 * @return void
	 */
	public function test_import_unsplash_provisional_attachment_is_not_returned_without_read_access(): void {
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'Private mountain',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
				'_unsplash_credit'              => (string) wp_json_encode(
					[
						'name' => '',
						'url'  => 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral',
					],
					JSON_UNESCAPED_SLASHES
				),
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return']             = [ 42 ];
		$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][42] = false;

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		unset( $GLOBALS['_bricks_mcp_test_object_caps']['read_post'][42] );
	}

	public function test_import_unsplash_provisional_attachment_is_reused_when_refresh_is_unavailable(): void {
		$profile = 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral';
		$credit  = [
			'name' => '',
			'url'  => $profile,
		];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'Saved mountain',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
				'_unsplash_credit'              => (string) wp_json_encode( $credit, JSON_UNESCAPED_SLASHES ),
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 42 ];
		$uploads                                      = 0;
		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static function () use ( &$uploads ): array {
					++$uploads;

					return [ 'id' => 999 ];
				},
			]
		);
		$import = static fn(): array|\WP_Error => wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$without_key = $import();
		$this->assertIsArray( $without_key );
		$this->assertSame( 42, $without_key['attachmentId'] );
		$this->assertTrue( $without_key['duplicate'] );
		$this->assertNull( $without_key['photographer'] );
		$this->assertSame( $profile, $without_key['photographerUrl'] );
		$this->assertSame( '1', get_post_meta( 42, '_unsplash_attribution_pending', true ) );
		$this->assertSame( 0, $uploads );
		$this->assertSame( [], $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'] );

		\Bricks\Database::$global_settings              = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static fn(): array => [
			'response' => [ 'code' => 503 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => 'unavailable',
		];
		$unavailable = $import();
		$this->assertIsArray( $unavailable );
		$this->assertSame( 42, $unavailable['attachmentId'] );
		$this->assertTrue( $unavailable['duplicate'] );
		$this->assertNull( $unavailable['photographer'] );
		$this->assertSame( $profile, $unavailable['photographerUrl'] );
		$this->assertSame( '1', get_post_meta( 42, '_unsplash_attribution_pending', true ) );
		$this->assertSame( $credit, json_decode( (string) get_post_meta( 42, '_unsplash_credit', true ), true ) );
		$this->assertSame( 0, $uploads );

		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static fn(): array => [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode(
				[
					'id'   => 'dup_99',
					'user' => [
						'name'  => 'Pat',
						'links' => [ 'html' => 'https://unsplash.com/@pat' ],
					],
				]
			),
		];
		$completed = $import();
		$this->assertIsArray( $completed );
		$this->assertSame( 'Pat', $completed['photographer'] );
		$this->assertSame( $profile, $completed['photographerUrl'] );
		$this->assertArrayNotHasKey( '_unsplash_attribution_pending', $GLOBALS['_bricks_mcp_test_post_meta'][42] );
		$this->assertSame( 0, $uploads );
	}

	/**
	 * @return void
	 */
	public function test_import_unsplash_nameless_retry_keeps_name_from_matching_legacy_rows(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		$profile                           = 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral';
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
				'_unsplash_photographer'        => 'Pat',
				'_unsplash_photographer_url'    => $profile,
				'_wp_attached_file'             => '2024/05/photo-1506744038136-46273834b3fb.jpg',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return']   = [ 42 ];
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static fn(): array => [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode(
				[
					'id'   => 'dup_99',
					'user' => [ 'links' => [ 'html' => 'https://unsplash.com/@pat' ] ],
				]
			),
		];

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertSame( 'Pat', $result['photographer'] );
		$this->assertSame( $profile, $result['photographerUrl'] );
		$this->assertSame( 'Pat', get_post_meta( 42, '_unsplash_photographer', true ) );

		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static fn(): array => [
			'response' => [ 'code' => 503 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => 'unavailable',
		];
		$later = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
		$this->assertIsArray( $later );
		$this->assertSame( 'Pat', $later['photographer'] );
		$this->assertSame( $profile, $later['photographerUrl'] );
	}

	/**
	 * The combined row is the credit: once it is saved, the import is complete even when the separate rows that earlier
	 * releases read do not persist, and a later import returns that credit (#426).
	 *
	 * @return void
	 */
	public function test_import_unsplash_credit_is_complete_without_its_separate_rows(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return']   = [ 42 ];
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static fn(): array => [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode(
				[
					'id'   => 'dup_99',
					'user' => [
						'name'  => 'Pat',
						'links' => [ 'html' => 'https://unsplash.com/@pat' ],
					],
				]
			),
		];
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_photographer', '_unsplash_photographer_url' ];
		$completed = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;

		$this->assertIsArray( $completed );
		$this->assertFalse( $completed['duplicate'] );
		$this->assertSame( [ 'Pat', 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral' ], [ $completed['photographer'], $completed['photographerUrl'] ] );

		// A later import, while Unsplash is unavailable, returns the saved credit rather than an unfinished import.
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static fn(): array => [
			'response' => [ 'code' => 503 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => 'unavailable',
		];
		$later = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertIsArray( $later );
		$this->assertTrue( $later['duplicate'] );
		$this->assertSame( [ 'Pat', 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral' ], [ $later['photographer'], $later['photographerUrl'] ] );
	}

	/**
	 * A read-only retry returns the credit an editor saved while it waited, not the older name and URL in its response.
	 *
	 * @return void
	 */
	public function test_import_unsplash_read_only_retry_returns_credit_saved_meanwhile(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
			]
		);
		$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] = false;
		$GLOBALS['_bricks_mcp_test_get_posts_return']            = [ 42 ];
		$GLOBALS['_bricks_mcp_test_post_meta_cache']             = [];
		$stored_url = 'https://unsplash.com/@patlee?utm_source=bricks_mcp&utm_medium=referral';
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function () use ( $stored_url ): array {
			$GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_credit'] = (string) wp_json_encode(
				[
					'name' => 'Pat Lee',
					'url'  => $stored_url,
				]
			);
			unset( $GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_attribution_pending'] );

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'   => 'dup_99',
						'user' => [
							'name'  => 'Pat',
							'links' => [ 'html' => 'https://unsplash.com/@pat' ],
						],
					]
				),
			];
		};

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertSame( 'Pat Lee', $result['photographer'] );
		$this->assertSame( $stored_url, $result['photographerUrl'] );
		$stored = json_decode( (string) get_post_meta( 42, '_unsplash_credit', true ), true );
		$this->assertSame( [ 'name' => 'Pat Lee', 'url' => $stored_url ], $stored );
	}

	/**
	 * A duplicate import of an attachment whose legacy URL is an array reports no profile URL and does not rewrite it.
	 *
	 * @return void
	 */
	public function test_import_unsplash_duplicate_does_not_report_array_legacy_url(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		$legacy_url                        = [ 'https://unsplash.com/@pat' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'         => 'dup_99',
				'_unsplash_photographer'     => [ 'Pat' ],
				'_unsplash_photographer_url' => $legacy_url,
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 42 ];
		$uploads                                      = 0;
		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static function () use ( &$uploads ): array {
					++$uploads;

					return [ 'id' => 999 ];
				},
			]
		);
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static fn(): array => [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode(
				[
					'id'   => 'dup_99',
					'user' => [
						'name'  => 'Pat Lee',
						'links' => [ 'html' => 'https://unsplash.com/@patlee' ],
					],
				]
			),
		];

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertTrue( $result['duplicate'] );
		$this->assertNull( $result['photographer'] );
		$this->assertNull( $result['photographerUrl'] );
		$this->assertSame( 0, $uploads );
		$this->assertSame( $legacy_url, get_post_meta( 42, '_unsplash_photographer_url', true ) );
		$this->assertSame( [ 'Pat' ], get_post_meta( 42, '_unsplash_photographer', true ) );
		$this->assertSame( '', get_post_meta( 42, '_unsplash_credit', true ) );
	}

	/**
	 * An array-valued legacy URL does not stop an editor from naming a provisional credit, and a failed write is reported.
	 *
	 * @return void
	 */
	public function test_import_unsplash_completes_provisional_credit_beside_array_legacy_url(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		$profile                           = 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral';
		$provisional                       = (string) wp_json_encode(
			[
				'name' => '',
				'url'  => $profile,
			],
			JSON_UNESCAPED_SLASHES
		);
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'         => 'dup_99',
				'_wp_attached_file'          => '2024/05/photo-1506744038136-46273834b3fb.jpg',
				'_unsplash_credit'           => $provisional,
				'_unsplash_photographer_url' => [ 'https://unsplash.com/@pat' ],
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 42 ];
		$requests                                     = 0;
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function () use ( &$requests ): array {
			++$requests;

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'   => 'dup_99',
						'user' => [
							'name'  => 'Pat',
							'links' => [ 'html' => 'https://unsplash.com/@pat' ],
						],
					]
				),
			];
		};
		$import = static fn(): array|\WP_Error => wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit', '_unsplash_photographer_url' ];
		$failed = $import();

		$this->assertSame( 1, $requests );
		$this->assertInstanceOf( \WP_Error::class, $failed );
		$this->assertSame( 'bricks_mcp_unsplash_meta_failed', $failed->get_error_code() );
		$this->assertSame( $provisional, get_post_meta( 42, '_unsplash_credit', true ) );

		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
		$repaired = $import();

		$this->assertSame( 2, $requests );
		$this->assertIsArray( $repaired );
		$this->assertSame( 42, $repaired['attachmentId'] );
		$this->assertSame( 'Pat', $repaired['photographer'] );
		$this->assertSame( $profile, $repaired['photographerUrl'] );
		$this->assertSame( [ 'name' => 'Pat', 'url' => $profile ], json_decode( (string) get_post_meta( 42, '_unsplash_credit', true ), true ) );
	}

	/**
	 * A legacy URL left as an array by a failed write does not fail the import once the combined credit is saved.
	 *
	 * @return void
	 */
	public function test_import_unsplash_keeps_saved_credit_when_array_legacy_url_survives(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		$profile                           = 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral';
		$legacy_url                        = [ 'https://unsplash.com/@pat' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'         => 'dup_99',
				'_wp_attached_file'          => '2024/05/photo-1506744038136-46273834b3fb.jpg',
				'_unsplash_credit'           => (string) wp_json_encode(
					[
						'name' => '',
						'url'  => $profile,
					],
					JSON_UNESCAPED_SLASHES
				),
				'_unsplash_photographer_url' => $legacy_url,
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return']           = [ 42 ];
		$GLOBALS['_bricks_mcp_test_media_http_handler']         = static fn(): array => [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode(
				[
					'id'   => 'dup_99',
					'user' => [
						'name'  => 'Pat',
						'links' => [ 'html' => 'https://unsplash.com/@pat' ],
					],
				]
			),
		];
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_photographer_url' ];
		$warnings = [];
		set_error_handler(
			static function ( int $errno, string $errstr ) use ( &$warnings ): bool {
				$warnings[] = $errstr;

				return true;
			}
		);
		try {
			$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( [], $warnings );
		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertSame( 'Pat', $result['photographer'] );
		$this->assertSame( $profile, $result['photographerUrl'] );
		$this->assertSame( [ 'name' => 'Pat', 'url' => $profile ], json_decode( (string) get_post_meta( 42, '_unsplash_credit', true ), true ) );
		$this->assertSame( $legacy_url, get_post_meta( 42, '_unsplash_photographer_url', true ) );
	}

	/**
	 * An unfinished import that turns unreadable while Unsplash fails is refused for that, on the original and on a replacement found after it was trashed.
	 *
	 * @return void
	 */
	public function test_import_unsplash_unreadable_pending_attachment_is_incomplete_when_unsplash_fails(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		$uploads                           = 0;
		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static function () use ( &$uploads ): array {
					++$uploads;

					return [ 'id' => 999 ];
				},
			]
		);
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function (): array {
			$GLOBALS['_bricks_mcp_test_posts'][42]->post_status = 'trash';
			bricks_mcp_test_add_post(
				[
					'ID'          => 43,
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
				],
				[
					'_unsplash_photo_id'            => 'dup_99',
					'_unsplash_attribution_pending' => '1',
				]
			);

			return [
				'response' => [ 'code' => 429 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => '{}',
			];
		};
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = static function ( array $args ): array {
			if ( in_array( 42, $args['post__not_in'] ?? [], true ) ) {
				$GLOBALS['_bricks_mcp_test_posts'][43]->post_status           = 'private';
				$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][43]     = false;
				$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][43]     = false;

				return [ 43 ];
			}

			return [ 42 ];
		};

		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
			]
		);
		$replaced = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
		$this->assertInstanceOf( \WP_Error::class, $replaced );
		$this->assertSame( 'bricks_mcp_unsplash_import_incomplete', $replaced->get_error_code() );
		$this->assertSame( [ 'status' => 403 ], $replaced->get_error_data() );
		$this->assertSame( 0, $uploads );

		unset( $GLOBALS['_bricks_mcp_test_posts'][43], $GLOBALS['_bricks_mcp_test_post_meta'][43] );
		$GLOBALS['_bricks_mcp_test_posts'][42]->post_status = 'inherit';
		$GLOBALS['_bricks_mcp_test_media_http_handler']     = static function (): array {
			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] = false;
			$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][42] = false;

			return [
				'response' => [ 'code' => 429 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => '{}',
			];
		};
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 42 ];
		$original = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );
		$this->assertInstanceOf( \WP_Error::class, $original );
		$this->assertSame( 'bricks_mcp_unsplash_import_incomplete', $original->get_error_code() );
		$this->assertSame( [ 'status' => 403 ], $original->get_error_data() );
		$this->assertSame( 0, $uploads );
	}

	/**
	 * A read-only retry of an unfinished import reads a parent made private during the request from that post alone.
	 *
	 * @return void
	 */
	public function test_import_unsplash_read_only_retry_sees_private_ancestor_without_busting_post_queries(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 15,
				'post_type'   => 'page',
				'post_status' => 'publish',
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'          => 700,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => 15,
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => 700,
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 42 ];
		$GLOBALS['_bricks_mcp_test_post_cache']       = [];
		$this->assertSame( 'publish', get_post( 15 )->post_status );
		$this->assertSame( 700, get_post( 42 )->post_parent );
		$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] = false;
		$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][42] = static function (): bool {
			$post = get_post( 42 );
			while ( $post && 'attachment' === $post->post_type && 'inherit' === $post->post_status && (int) $post->post_parent > 0 ) {
				$post = get_post( (int) $post->post_parent );
			}

			return ! $post || 'private' !== $post->post_status;
		};
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function (): array {
			$GLOBALS['_bricks_mcp_test_posts'][15]->post_status = 'private';

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'   => 'dup_99',
						'user' => [
							'name'  => 'Pat',
							'links' => [ 'html' => 'https://unsplash.com/@pat' ],
						],
					]
				),
			];
		};

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_unsplash_import_incomplete', $result->get_error_code() );
		$this->assertSame( [ 'status' => 403 ], $result->get_error_data() );
		$this->assertSame( 0, $GLOBALS['_bricks_mcp_test_posts_last_changed'] );
		$this->assertSame( '1', get_post_meta( 42, '_unsplash_attribution_pending', true ) );
	}

	/**
	 * A retry reuses the original attachment when an editor restores it to inherit before the replacement query, which excludes it.
	 *
	 * @return void
	 */
	public function test_import_unsplash_reuses_original_restored_before_replacement_query(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		$stored_url                        = 'https://unsplash.com/@patlee?utm_source=bricks_mcp&utm_medium=referral';
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
			]
		);
		$uploads                                      = 0;
		$GLOBALS['_bricks_mcp_test_post_cache']       = [];
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = static function ( array $args ) use ( $stored_url ): array {
			if ( in_array( 42, $args['post__not_in'] ?? [], true ) ) {
				$GLOBALS['_bricks_mcp_test_posts'][42]->post_status = 'inherit';

				return [];
			}

			return [ 42 ];
		};
		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static function () use ( &$uploads ): array {
					++$uploads;

					return [ 'id' => 999 ];
				},
			]
		);
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function () use ( $stored_url ): array {
			$GLOBALS['_bricks_mcp_test_posts'][42]->post_status        = 'trash';
			$GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_credit'] = (string) wp_json_encode(
				[
					'name' => 'Pat Lee',
					'url'  => $stored_url,
				]
			);
			unset( $GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_attribution_pending'] );

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'   => 'dup_99',
						'urls' => [ 'regular' => 'https://images.unsplash.com/photo-99' ],
						'user' => [
							'name'  => 'Pat',
							'links' => [ 'html' => 'https://unsplash.com/@pat' ],
						],
					]
				),
			];
		};

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'dup_99' ] );

		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertTrue( $result['duplicate'] );
		$this->assertSame( 'Pat Lee', $result['photographer'] );
		$this->assertSame( $stored_url, $result['photographerUrl'] );
		$this->assertSame( 0, $uploads );
		$this->assertSame( 0, $GLOBALS['_bricks_mcp_test_posts_last_changed'] );
	}

	/**
	 * A target draft whose author changes while a retry waits on Unsplash, so the caller can no longer edit it, does not
	 * get the attachment: here another editor completes the repair meanwhile and the retry receives {} (#427).
	 *
	 * @return void
	 */
	public function test_import_unsplash_reuse_refuses_target_draft_whose_author_changed_meanwhile(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 15,
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_author' => 1,
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'          => 42,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => 0,
			],
			[
				'_unsplash_photo_id'            => 'dup_99',
				'_unsplash_attribution_pending' => '1',
				'_unsplash_photographer'        => 'Pat',
			]
		);
		// An author edits only their own drafts, as map_meta_cap() decides from the post it loads.
		$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][15] = static fn(): bool => get_current_user_id() === (int) get_post( 15 )->post_author;
		$GLOBALS['_bricks_mcp_test_get_posts_return']             = [ 42 ];
		$GLOBALS['_bricks_mcp_test_post_cache']                   = [];
		$GLOBALS['_bricks_mcp_test_post_meta_cache']              = [];
		$GLOBALS['_bricks_mcp_test_media_http_handler']           = static function (): array {
			// Another request completes the credit and hands the draft to another author; this request caches both as before.
			$GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_photographer_url'] = 'https://unsplash.com/@pat?utm_source=bricks_mcp&utm_medium=referral';
			unset( $GLOBALS['_bricks_mcp_test_post_meta'][42]['_unsplash_attribution_pending'] );
			$GLOBALS['_bricks_mcp_test_posts'][15]->post_author = 2;

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => '{}',
			];
		};

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute(
			[
				'photoId' => 'dup_99',
				'postId'  => 15,
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( 0, $GLOBALS['_bricks_mcp_test_posts'][42]->post_parent );
	}

	/**
	 * A new upload is not attached to a target draft whose author changed during the download either (#427).
	 *
	 * @return void
	 */
	public function test_import_unsplash_upload_refuses_target_draft_whose_author_changed_meanwhile(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'          => 15,
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_author' => 1,
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'          => 88,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => 0,
			]
		);
		$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][15] = static fn(): bool => get_current_user_id() === (int) get_post( 15 )->post_author;
		$GLOBALS['_bricks_mcp_test_post_cache']                   = [];
		$image_url                                                = 'https://images.unsplash.com/photo-1234567890?fm=jpg';
		$GLOBALS['_bricks_mcp_test_media_http_handler']           = static function ( string $url ) use ( $image_url ): array {
			if ( $image_url === $url ) {
				$GLOBALS['_bricks_mcp_test_posts'][15]->post_author = 2;

				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'content-type' => 'image/jpeg' ],
					'body'     => "\xFF\xD8\xFF\xE0fake-jpeg-payload",
				];
			}

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'   => 'photo_42',
						'urls' => [ 'regular' => $image_url ],
						'user' => [
							'name'  => 'Alex Rivera',
							'links' => [ 'html' => 'https://unsplash.com/@alexrivera' ],
						],
					]
				),
			];
		};
		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static fn(): array => [ 'id' => 88 ],
			]
		);

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute(
			[
				'photoId' => 'photo_42',
				'postId'  => 15,
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_forbidden', $result->get_error_code() );
		$this->assertSame( 0, $GLOBALS['_bricks_mcp_test_posts'][88]->post_parent );
	}

	/**
	 * Unsplash user payloads with the photographer name both imports should report.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string|null}>
	 */
	public static function unsplash_users(): array {
		return [
			'named, with a backslash' => [
				[
					'name'  => 'North\\West Studio',
					'links' => [ 'html' => 'https://unsplash.com/@sampeak' ],
				],
				'North\\West Studio',
			],
			'profile URL but no name' => [ [ 'links' => [ 'html' => 'https://unsplash.com/@sampeak' ] ], null ],
		];
	}

	/**
	 * Importing the same photo twice returns the same sizing and attribution on the duplicate call (#49), backslashes included (#172),
	 * and a missing photographer name is reported as unknown (null), never "" (#174).
	 *
	 * @param array<string, mixed> $user                  Unsplash `user` payload.
	 * @param string|null          $expected_photographer Photographer both imports should report.
	 * @return void
	 */
	#[DataProvider( 'unsplash_users' )]
	public function test_import_unsplash_twice_returns_same_dimensions_and_attribution( array $user, ?string $expected_photographer ): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'        => 15,
				'post_type' => 'page',
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'             => 17,
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => 0,
			]
		);

		$image_url = 'https://images.unsplash.com/photo-alpine?w=1080';

		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function ( string $url ) use ( $image_url, $user ): array {
			if ( 'https://api.unsplash.com/photos/Tr-faG4v38w' === $url ) {
				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'content-type' => 'application/json' ],
					'body'     => (string) wp_json_encode(
						[
							'id'    => 'Tr-faG4v38w',
							'urls'  => [ 'regular' => $image_url ],
							'user'  => $user,
							'links' => [ 'download_location' => 'https://api.unsplash.com/photos/Tr-faG4v38w/download' ],
						]
					),
				];
			}

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'image/jpeg' ],
				'body'     => "\xFF\xD8\xFF\xE0alpine",
			];
		};

		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static function ( array $input ): array {
					// WordPress stores the generated image sizes as attachment metadata on upload.
					update_post_meta(
						17,
						'_wp_attachment_metadata',
						[
							'width'  => 1080,
							'height' => 540,
						]
					);
					return [
						'id'       => 17,
						'url'      => 'https://example.test/uploads/17.jpg',
						'title'    => $input['title'],
						'mimeType' => 'image/jpeg',
						'width'    => 1080,
						'height'   => 540,
					];
				},
			]
		);

		$input = [
			'photoId' => 'Tr-faG4v38w',
			'postId'  => 15,
		];
		$first = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( $input );

		$this->assertIsArray( $first );
		$this->assertFalse( $first['duplicate'] );

		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 17 ];
		$second = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( $input );

		$this->assertIsArray( $second );
		$this->assertTrue( $second['duplicate'] );
		$this->assertSame( 17, $second['attachmentId'] );
		foreach ( [ 'width', 'height', 'photographer', 'photographerUrl' ] as $field ) {
			$this->assertSame( $first[ $field ], $second[ $field ], $field );
		}
		$this->assertSame( 1080, $second['width'] );
		$this->assertSame( 540, $second['height'] );
		$this->assertSame( $expected_photographer, $second['photographer'] );
		$this->assertSame( 'https://unsplash.com/@sampeak?utm_source=bricks_mcp&utm_medium=referral', $second['photographerUrl'] );
	}

	/**
	 * Dedup retry attaches an unattached existing attachment to postId, fails on attach error, and preserves existing parents.
	 *
	 * @return void
	 */
	public function test_import_unsplash_dedup_attaches_unattached_attachment_on_retry(): void {
		bricks_mcp_test_add_post(
			[
				'ID'        => 15,
				'post_type' => 'page',
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'        => 16,
				'post_type' => 'page',
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'             => 42,
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_title'     => 'Unattached Photo',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => 0,
			],
			[
				'_unsplash_photo_id' => 'dup_retry',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = [ 42 ];

		$GLOBALS['_bricks_mcp_test_media_wp_update_post_fail'] = true;
		$failed                                                = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute(
			[
				'photoId' => 'dup_retry',
				'postId'  => 15,
			]
		);
		$this->assertInstanceOf( \WP_Error::class, $failed );
		$this->assertSame( 'bricks_mcp_unsplash_attach_failed', $failed->get_error_code() );
		$this->assertSame( 500, $failed->get_error_data()['status'] );
		$this->assertSame( 0, get_post( 42 )->post_parent );

		$GLOBALS['_bricks_mcp_test_media_wp_update_post_fail'] = false;
		$attached                                              = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute(
			[
				'photoId' => 'dup_retry',
				'postId'  => 15,
			]
		);
		$this->assertIsArray( $attached );
		$this->assertTrue( $attached['duplicate'] );
		$this->assertSame( 42, $attached['attachmentId'] );
		$this->assertSame( 15, $attached['postId'] );
		$this->assertSame( 15, get_post( 42 )->post_parent );

		$preserved = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute(
			[
				'photoId' => 'dup_retry',
				'postId'  => 16,
			]
		);
		$this->assertIsArray( $preserved );
		$this->assertSame( 15, $preserved['postId'] );
		$this->assertSame( 15, get_post( 42 )->post_parent );
		$this->assertEmpty( $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'] );
	}

	/**
	 * Dedup never re-parents an existing attachment the user cannot edit, but still returns it.
	 *
	 * @return void
	 */
	public function test_import_unsplash_dedup_skips_attach_without_edit_rights_on_attachment(): void {
		bricks_mcp_test_add_post(
			[
				'ID'        => 15,
				'post_type' => 'page',
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'             => 42,
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_title'     => 'Someone Else Photo',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => 0,
			],
			[
				'_unsplash_photo_id' => 'dup_foreign',
			]
		);
		$GLOBALS['_bricks_mcp_test_get_posts_return']            = [ 42 ];
		$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][15] = true;
		$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][42] = false;

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute(
			[
				'photoId' => 'dup_foreign',
				'postId'  => 15,
			]
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['duplicate'] );
		$this->assertSame( 42, $result['attachmentId'] );
		$this->assertSame( 0, $result['postId'] );
		$this->assertSame( 0, get_post( 42 )->post_parent );
		$this->assertEmpty( $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'] );
	}

	/**
	 * Import downloads from images.unsplash.com, sends base64 + unsplash-<id>.jpg to bricks/upload-media, pings download_location, and sets meta/parent.
	 *
	 * @return void
	 */
	public function test_import_unsplash_downloads_and_uploads_base64_with_filename(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'         => 15,
				'post_type'  => 'page',
				'post_title' => 'Landing',
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'          => 88,
				'post_type'   => 'attachment',
				'post_parent' => 0,
			]
		);

		$image_url       = 'https://images.unsplash.com/photo-1234567890?auto=format&fit=crop&w=1080&fm=jpg';
		$fake_jpeg_bytes = "\xFF\xD8\xFF\xE0fake-jpeg-payload";

		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function ( string $url ) use ( $image_url, $fake_jpeg_bytes ): array {
			if ( 'https://api.unsplash.com/photos/photo_42' === $url ) {
				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'content-type' => 'application/json' ],
					'body'     => (string) wp_json_encode(
						[
							'id'              => 'photo_42',
							'description'     => 'Minimalist workspace',
							'alt_description' => 'Desk with laptop',
							'urls'            => [
								'regular' => $image_url,
							],
							'links'           => [
								'download_location' => 'https://api.unsplash.com/photos/photo_42/download?ixid=abc',
							],
							'user'            => [
								'name'  => 'Alex Rivera',
								'links' => [ 'html' => 'https://unsplash.com/@alexrivera' ],
							],
						]
					),
				];
			}

			if ( $image_url === $url ) {
				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'content-type' => 'image/jpeg; charset=binary' ],
					'body'     => $fake_jpeg_bytes,
				];
			}

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => '{}',
			];
		};

		$captured_upload_input = null;
		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static function ( array $input ) use ( &$captured_upload_input ): array {
					$captured_upload_input = $input;
					return [
						'id'       => 88,
						'url'      => 'https://example.com/uploads/unsplash-photo_42.jpg',
						'title'    => $input['title'],
						'alt'      => $input['alt'],
						'mimeType' => 'image/jpeg',
						'width'    => 1080,
						'height'   => 720,
					];
				},
			]
		);

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute(
			[
				'photoId' => 'photo_42',
				'alt'     => 'Hero workspace',
				'title'   => 'Workspace Hero',
				'postId'  => 15,
			]
		);

		$this->assertIsArray( $result );
		$this->assertFalse( $result['duplicate'] );
		$this->assertSame( 88, $result['attachmentId'] );
		$this->assertSame( 'Photo by Alex Rivera on Unsplash', $result['caption'] );
		$this->assertSame( 15, $result['postId'] );
		$this->assertSame( 'photo_42', get_post_meta( 88, '_unsplash_photo_id', true ) );
		$this->assertSame( 15, get_post( 88 )->post_parent );

		$this->assertSame(
			[
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Asserting expected base64 upload payload.
				'base64'   => base64_encode( $fake_jpeg_bytes ),
				'filename' => 'unsplash-photo_42.jpg',
				'title'    => 'Workspace Hero',
				'caption'  => 'Photo by Alex Rivera on Unsplash',
				'alt'      => 'Hero workspace',
			],
			$captured_upload_input
		);

		$calls = $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'];
		$this->assertCount( 3, $calls );
		$this->assertSame( 'https://api.unsplash.com/photos/photo_42', $calls[0]['url'] );
		$this->assertSame( $image_url, $calls[1]['url'] );
		$this->assertSame( 20, $calls[1]['args']['timeout'] );
		$this->assertSame( 10485761, $calls[1]['args']['limit_response_size'] );
		$this->assertSame( 'https://api.unsplash.com/photos/photo_42/download?ixid=abc', $calls[2]['url'] );
		$this->assertFalse( $calls[2]['args']['blocking'] );
	}

	/**
	 * Import rejects non-Unsplash image hosts, non-image content types, non-200 downloads, and oversized images.
	 *
	 * @return void
	 */
	public function test_import_unsplash_rejects_untrusted_host_bad_mime_and_oversized_body(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];

		$upload_called = false;
		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static function () use ( &$upload_called ): array {
					$upload_called = true;
					return [ 'id' => 999 ];
				},
			]
		);

		$cases = [
			'non-unsplash host'       => [
				'image_url'       => 'https://evil.example.com/photo.jpg',
				'download_result' => [],
				'expected_code'   => 'bricks_mcp_unsplash_invalid_image_url',
				'expected_status' => 502,
				'expected_calls'  => 1,
			],
			'http instead of https'   => [
				'image_url'       => 'http://images.unsplash.com/photo-1',
				'download_result' => [],
				'expected_code'   => 'bricks_mcp_unsplash_invalid_image_url',
				'expected_status' => 502,
				'expected_calls'  => 1,
			],
			'non-image content type'  => [
				'image_url'       => 'https://images.unsplash.com/photo-1?w=1080',
				'download_result' => [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'content-type' => 'text/html; charset=utf-8' ],
					'body'     => '<html>not an image</html>',
				],
				'expected_code'   => 'bricks_mcp_unsplash_invalid_content_type',
				'expected_status' => 502,
				'expected_calls'  => 2,
			],
			'non-200 image download'  => [
				'image_url'       => 'https://images.unsplash.com/photo-1?w=1080',
				'download_result' => [
					'response' => [ 'code' => 503 ],
					'headers'  => [ 'content-type' => 'image/jpeg' ],
					'body'     => 'unavailable',
				],
				'expected_code'   => 'bricks_mcp_unsplash_download_error',
				'expected_status' => 502,
				'expected_calls'  => 2,
			],
			'body exceeds upload cap' => [
				'image_url'       => 'https://images.unsplash.com/photo-1?w=1080',
				'download_result' => [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'content-type' => 'image/png' ],
					'body'     => str_repeat( 'A', 65 ),
				],
				'expected_code'   => 'bricks_mcp_unsplash_image_too_large',
				'expected_status' => 413,
				'expected_calls'  => 2,
				'max_upload_size' => 64,
			],
		];

		foreach ( $cases as $label => $case ) {
			$GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'] = [];
			$GLOBALS['_bricks_mcp_test_max_upload_size']          = $case['max_upload_size'] ?? 10485760;

			$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function ( string $url ) use ( $case ): array {
				if ( str_starts_with( $url, 'https://api.unsplash.com/photos/' ) ) {
					return [
						'response' => [ 'code' => 200 ],
						'headers'  => [ 'content-type' => 'application/json' ],
						'body'     => (string) wp_json_encode(
							[
								'id'   => 'photo_bad',
								'urls' => [ 'regular' => $case['image_url'] ],
								'user' => [ 'name' => 'Someone' ],
							]
						),
					];
				}

				return $case['download_result'];
			};

			$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'photo_bad' ] );

			$this->assertInstanceOf( \WP_Error::class, $result, $label );
			$this->assertSame( $case['expected_code'], $result->get_error_code(), $label );
			$this->assertSame( $case['expected_status'], $result->get_error_data()['status'], $label );
			$this->assertCount( $case['expected_calls'], $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'], $label );
			$this->assertFalse( $upload_called, $label );
		}
	}

	/**
	 * Import returns an error instead of success when Unsplash photo ID or attribution meta, or the post_parent update, fails.
	 * A failed meta write removes the uploaded attachment, so a retry does not leave a duplicate behind.
	 * When WordPress refuses that delete, a retry completes the kept attachment instead of uploading again.
	 *
	 * @return void
	 */
	public function test_import_unsplash_fails_when_meta_or_post_parent_write_fails(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];
		bricks_mcp_test_add_post(
			[
				'ID'        => 15,
				'post_type' => 'page',
			]
		);

		$image_url                                      = 'https://images.unsplash.com/photo-77?w=1080';
		$api_code                                       = 200;
		$on_api_fetch                                   = null;
		$photographer                                   = 'Pat';
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function ( string $url ) use ( $image_url, &$api_code, &$on_api_fetch, &$photographer ): array {
			if ( $image_url === $url ) {
				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'content-type' => 'image/webp' ],
					'body'     => 'RIFFwebpdata',
				];
			}

			// Runs once, while this call waits on Unsplash, as a concurrent request would.
			if ( null !== $on_api_fetch ) {
				$concurrent   = $on_api_fetch;
				$on_api_fetch = null;
				$concurrent();
			}

			return [
				'response' => [ 'code' => $api_code ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'              => 'photo_77',
						'alt_description' => 'Red barn',
						'urls'            => [ 'regular' => $image_url ],
						'user'            => [ 'name' => $photographer ],
					]
				),
			];
		};

		// Each upload creates a new attachment, like the real upload-media ability.
		$next_id = 88;
		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static function ( array $input ) use ( &$next_id ): array {
					$id = $next_id++;
					bricks_mcp_test_add_post(
						[
							'ID'          => $id,
							'post_type'   => 'attachment',
							'post_status' => 'inherit',
							'post_parent' => 0,
						],
						// WordPress stores the sanitized file path with the attachment, adding -N when the name is taken.
						[
							'_wp_attached_file'        => '2026/11/' . preg_replace( '/-+/', '-', str_replace( '.', '-' . $id . '.', $input['filename'] ) ),
							'_wp_attachment_metadata'  => [
								'width'  => 1080,
								'height' => 720,
							],
							'_wp_attachment_image_alt' => $input['alt'] ?? '',
						]
					);

					return [
						'id'  => $id,
						'url' => 'https://example.com/uploads/unsplash-photo_77-' . $id . '.webp',
					];
				},
			]
		);
		$attachment_ids = static fn(): array => array_keys(
			array_filter(
				$GLOBALS['_bricks_mcp_test_posts'],
				static fn( $post ): bool => 'attachment' === $post->post_type
			)
		);
		// The attachment lookup matches the post status and stored meta like a WordPress query on MySQL: meta_key/meta_value
		// or meta_query clauses using = and REGEXP (both case-insensitive unless the type is BINARY) and NOT EXISTS, skipping
		// post__not_in. It returns the newest matches first, up to posts_per_page.
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = static function ( array $args ) use ( $attachment_ids ): array {
			$matched = array_filter(
				array_diff( $attachment_ids(), $args['post__not_in'] ?? [] ),
				static function ( int $id ) use ( $args ): bool {
					if ( ! in_array( $GLOBALS['_bricks_mcp_test_posts'][ $id ]->post_status, (array) ( $args['post_status'] ?? 'inherit' ), true ) ) {
						return false;
					}
					$meta    = $GLOBALS['_bricks_mcp_test_post_meta'][ $id ] ?? [];
					$clauses = $args['meta_query'] ?? [
						[
							'key'   => $args['meta_key'],
							'value' => $args['meta_value'],
							'type'  => $args['meta_type'] ?? 'CHAR',
						],
					];
					foreach ( $clauses as $clause ) {
						$binary  = 'BINARY' === ( $clause['type'] ?? 'CHAR' );
						$stored  = $meta[ $clause['key'] ] ?? null;
						$matches = match ( $clause['compare'] ?? '=' ) {
							'NOT EXISTS' => ! array_key_exists( $clause['key'], $meta ),
							'REGEXP'     => null !== $stored && 1 === preg_match( '#' . $clause['value'] . '#' . ( $binary ? '' : 'i' ), (string) $stored ),
							default      => null !== $stored && ( $binary ? (string) $stored === $clause['value'] : 0 === strcasecmp( (string) $stored, $clause['value'] ) ),
						};
						if ( ! $matches ) {
							return false;
						}
					}

					return true;
				}
			);
			rsort( $matched );
			$limit = (int) ( $args['posts_per_page'] ?? -1 );

			return $limit > 0 ? array_slice( $matched, 0, $limit ) : $matched;
		};
		$import         = static fn( string $photo_id = 'photo_77' ): array|\WP_Error => wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute(
			[
				'photoId' => $photo_id,
				'postId'  => 15,
			]
		);

		$clear_attachments = static function () use ( $attachment_ids ): void {
			$GLOBALS['_bricks_mcp_test_posts'] = array_diff_key( $GLOBALS['_bricks_mcp_test_posts'], array_flip( $attachment_ids() ) );
		};

		// A failed photo ID write is an error and removes the upload, which a retry could not find by it.
		foreach ( [ [ '_unsplash_photo_id' ], true ] as $failing_keys ) {
			$label = (string) wp_json_encode( $failing_keys );
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = $failing_keys;
			$meta_error = $import();
			$this->assertInstanceOf( \WP_Error::class, $meta_error, $label );
			$this->assertSame( 'bricks_mcp_unsplash_meta_failed', $meta_error->get_error_code(), $label );
			$this->assertSame( [], $attachment_ids(), $label );
			$this->assertSame( [ 'status' => 500 ], $meta_error->get_error_data(), $label );
		}

		// The retry after the failures leaves exactly one attachment, carrying the photo ID.
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
		$retried = $import();
		$this->assertIsArray( $retried );
		$this->assertSame( [ $retried['attachmentId'] ], $attachment_ids() );
		$this->assertSame( 'photo_77', get_post_meta( $retried['attachmentId'], '_unsplash_photo_id', true ) );

		// When WordPress refuses that delete, also after stripping the meta, the error names the upload it left behind.
		foreach ( [ true, 'after_meta' ] as $delete_fail ) {
			$label = (string) wp_json_encode( $delete_fail );
			$clear_attachments();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = [ '_unsplash_photo_id' ];
			$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = $delete_fail;
			$refused = $import();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = false;
			$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = false;
			$this->assertInstanceOf( \WP_Error::class, $refused, $label );
			$this->assertSame( 'bricks_mcp_unsplash_meta_failed', $refused->get_error_code(), $label );
			$left = $attachment_ids();
			$this->assertCount( 1, $left, $label );
			$this->assertSame(
				[
					'status'       => 500,
					'attachmentId' => $left[0],
				],
				$refused->get_error_data(),
				$label
			);
		}

		// A failed photographer URL write keeps the upload, which an editor may already have picked from the media
		// library, intact, even where a cleanup delete would strip its meta and then fail. Another author, who cannot edit
		// it, gets it with its credit instead of a refusal or a second upload, and an editor's retry completes it.
		foreach ( [ false, 'after_meta' ] as $delete_fail ) {
			$label = (string) wp_json_encode( $delete_fail );
			$clear_attachments();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = [ '_unsplash_credit' ];
			$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = $delete_fail;
			$GLOBALS['_bricks_mcp_test_media_on_update_post_meta_fail']  = static function ( int $upload_id ): void {
				update_post_meta( 15, '_thumbnail_id', $upload_id );
			};
			$kept_error = $import();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = false;
			$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = false;
			$this->assertInstanceOf( \WP_Error::class, $kept_error, $label );
			$this->assertSame( 'bricks_mcp_unsplash_meta_failed', $kept_error->get_error_code(), $label );
			$kept_id = $kept_error->get_error_data()['attachmentId'];
			$this->assertSame( [ $kept_id ], $attachment_ids(), $label );
			$this->assertSame( $kept_id, (int) get_post_meta( 15, '_thumbnail_id', true ), $label );

			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $kept_id ] = false;
			$other_author = $import();
			unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $kept_id ] );
			$this->assertIsArray( $other_author, $label );
			$this->assertSame( $kept_id, $other_author['attachmentId'], $label );
			$this->assertTrue( $other_author['duplicate'], $label );
			$this->assertSame( 0, $other_author['postId'], $label );
			$this->assertSame( 'Pat', $other_author['photographer'], $label );
			$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', $other_author['photographerUrl'], $label );
			$this->assertSame( '', get_post_meta( $kept_id, '_unsplash_photographer_url', true ), $label );
			$this->assertSame( [ $kept_id ], $attachment_ids(), $label );

			// An author who cannot read it either, as when an editor attached it to a private post, is refused without
			// its caption, parent or ID, and gets no second upload, also when the editor attaches it during the lookup.
			// Refused from the start, it gets the refusal without a request to Unsplash, even while Unsplash is rate-limited.
			foreach ( [ false, true ] as $during_lookup ) {
				$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $kept_id ] = false;
				$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $kept_id ] = $during_lookup;
				$api_code         = $during_lookup ? 200 : 429;
				$reached_unsplash = false;
				$on_api_fetch     = static function () use ( $during_lookup, $kept_id, &$reached_unsplash ): void {
					$reached_unsplash = true;
					if ( $during_lookup ) {
						$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $kept_id ] = false;
					}
				};
				$unreadable       = $import();
				$api_code         = 200;
				$on_api_fetch     = null;
				unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $kept_id ], $GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $kept_id ] );
				$this->assertInstanceOf( \WP_Error::class, $unreadable, $label . $during_lookup );
				$this->assertSame( 'bricks_mcp_unsplash_import_incomplete', $unreadable->get_error_code(), $label . $during_lookup );
				$this->assertSame( [ 'status' => 403 ], $unreadable->get_error_data(), $label . $during_lookup );
				$this->assertSame( $during_lookup, $reached_unsplash, $label . $during_lookup );
				$this->assertSame( [ $kept_id ], $attachment_ids(), $label . $during_lookup );
			}

			// The same holds when an editor attaches it to the import's target post and makes that post private during
			// the lookup, although the permission check loaded the target post into the request's cache before.
			$GLOBALS['_bricks_mcp_test_post_cache']                            = [];
			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $kept_id ] = false;
			$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $kept_id ] = static function () use ( $kept_id ): bool {
				$parent_id = get_post( $kept_id )->post_parent;
				return 0 === $parent_id || 'private' !== get_post( $parent_id )->post_status;
			};
			$target_status = get_post( 15 )->post_status;
			$on_api_fetch  = static function () use ( $kept_id ): void {
				$GLOBALS['_bricks_mcp_test_posts'][ $kept_id ]->post_parent = 15;
				$GLOBALS['_bricks_mcp_test_posts'][15]->post_status         = 'private';
			};
			$privatized = $import();
			$GLOBALS['_bricks_mcp_test_post_cache']                    = null;
			$GLOBALS['_bricks_mcp_test_posts'][ $kept_id ]->post_parent = 0;
			$GLOBALS['_bricks_mcp_test_posts'][15]->post_status         = $target_status;
			unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $kept_id ], $GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $kept_id ] );
			$this->assertInstanceOf( \WP_Error::class, $privatized, $label );
			$this->assertSame( [ 'status' => 403 ], $privatized->get_error_data(), $label );
			$this->assertSame( [ $kept_id ], $attachment_ids(), $label );

			$editor = $import();
			$this->assertIsArray( $editor, $label );
			$this->assertSame( $kept_id, $editor['attachmentId'], $label );
			$this->assertFalse( $editor['duplicate'], $label );
			$this->assertSame( 15, $editor['postId'], $label );
			$this->assertSame( 'Red barn', $editor['alt'], $label );
			$this->assertSame( [ 1080, 720 ], [ $editor['width'], $editor['height'] ], $label );
			$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', get_post_meta( $kept_id, '_unsplash_photographer_url', true ), $label );
			delete_post_meta( 15, '_thumbnail_id' );
		}

		$clear_attachments();
		$concurrent = null;
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']    = [ '_unsplash_photo_id' ];
		$GLOBALS['_bricks_mcp_test_media_before_delete_attachment'] = static function () use ( $import, &$concurrent ): void {
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
			$concurrent = $import();
		};
		$cleaned = $import();
		$this->assertInstanceOf( \WP_Error::class, $cleaned );
		$this->assertSame( [ 'status' => 500 ], $cleaned->get_error_data() );
		$this->assertInstanceOf( \WP_Error::class, $concurrent );
		$this->assertSame( 'bricks_mcp_unsplash_import_in_progress', $concurrent->get_error_code() );
		$this->assertSame( [ 'status' => 409 ], $concurrent->get_error_data() );
		$this->assertSame( [], $attachment_ids() );
		$after_cleanup = $import();
		$this->assertIsArray( $after_cleanup );
		$this->assertSame( [ $after_cleanup['attachmentId'] ], $attachment_ids() );
		$this->assertSame( 'photo_77', get_post_meta( $after_cleanup['attachmentId'], '_unsplash_photo_id', true ) );
		$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', $after_cleanup['photographerUrl'] );

		// An editor's retry that runs just before or as the attribution write fails, and sees the photographer renamed,
		// completes the unfinished upload, which stays: a failed import never deletes an attachment that a retry has
		// returned, and its failed write leaves the retry's whole credit, not its own name beside the retry's URL (#426).
		foreach ( [ 'before the write', 'as the write fails' ] as $when ) {
			$clear_attachments();
			$concurrent = null;
			$retry      = static function () use ( $import, &$concurrent, &$photographer ): void {
				if ( null !== $concurrent ) {
					return;
				}
				$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
				$photographer = 'Pat Lee';
				$concurrent   = $import();
				$photographer = 'Pat';
				$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit', '_unsplash_photographer_url' ];
			};
			// This import's credit write fails, in this release the combined row and in earlier ones the URL row.
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']    = [ '_unsplash_credit', '_unsplash_photographer_url' ];
			$GLOBALS['_bricks_mcp_test_media_before_update_post_meta']  = 'before the write' === $when ? [
				'_unsplash_credit'       => $retry,
				'_unsplash_photographer' => $retry,
			] : [];
			$GLOBALS['_bricks_mcp_test_media_on_update_post_meta_fail'] = 'as the write fails' === $when ? $retry : null;
			$cleaned = $import();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']    = false;
			$GLOBALS['_bricks_mcp_test_media_before_update_post_meta']  = [];
			$GLOBALS['_bricks_mcp_test_media_on_update_post_meta_fail'] = null;
			$this->assertIsArray( $cleaned, $when );
			$this->assertIsArray( $concurrent, $when );
			$this->assertSame( $concurrent['attachmentId'], $cleaned['attachmentId'], $when );
			$this->assertSame( [ 'Pat Lee', $concurrent['photographerUrl'] ], [ $cleaned['photographer'], $cleaned['photographerUrl'] ], $when );
			$this->assertSame( [ $concurrent['attachmentId'] ], $attachment_ids(), $when );
			$this->assertSame( 15, get_post( $concurrent['attachmentId'] )->post_parent, $when );
			$this->assertSame( 'Pat Lee', $concurrent['photographer'], $when );
			$duplicate = $import();
			$this->assertSame( $concurrent['attachmentId'], $duplicate['attachmentId'], $when );
			$this->assertSame( [ 'Pat Lee', $concurrent['photographerUrl'] ], [ $duplicate['photographer'], $duplicate['photographerUrl'] ], $when );
		}

		// When the photographer URL write fails, the upload is kept with its photo ID, and a retry completes it
		// instead of uploading a second one. No cleanup delete runs that could strip its meta and then fail, and
		// a photo ID that WordPress's file name sanitizing would alter is found the same way.
		foreach ( [ 'photo_77', '-photo_77' ] as $photo_id ) {
			$clear_attachments();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = [ '_unsplash_credit' ];
			$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = 'after_meta';
			$kept_error = $import( $photo_id );
			$this->assertInstanceOf( \WP_Error::class, $kept_error, $photo_id );
			$this->assertSame( 'bricks_mcp_unsplash_meta_failed', $kept_error->get_error_code(), $photo_id );
			$this->assertSame( 500, $kept_error->get_error_data()['status'], $photo_id );
			$kept_id = $kept_error->get_error_data()['attachmentId'];
			$this->assertSame( [ $kept_id ], $attachment_ids(), $photo_id );
			$this->assertSame( '', get_post_meta( $kept_id, '_unsplash_photographer_url', true ), $photo_id );

			// A user who cannot edit the kept upload gets it with its credit rather than a second upload.
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']             = false;
			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $kept_id ] = false;
			$reused = $import( $photo_id );
			unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $kept_id ] );
			$this->assertSame( $kept_id, $reused['attachmentId'], $photo_id );
			$this->assertSame( 'Pat', $reused['photographer'], $photo_id );
			$this->assertSame( [ $kept_id ], $attachment_ids(), $photo_id );

			// A retry whose meta writes fail again keeps the upload, which may already be in use, even though deletion now works.
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = true;
			$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = false;
			$repeat_error = $import( $photo_id );
			$this->assertInstanceOf( \WP_Error::class, $repeat_error, $photo_id );
			$this->assertSame( $kept_id, $repeat_error->get_error_data()['attachmentId'], $photo_id );
			$this->assertSame( [ $kept_id ], $attachment_ids(), $photo_id );

			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
			$completed = $import( $photo_id );
			$this->assertIsArray( $completed, $photo_id );
			$this->assertSame( $kept_id, $completed['attachmentId'], $photo_id );
			$this->assertFalse( $completed['duplicate'], $photo_id );
			$this->assertSame( 15, $completed['postId'], $photo_id );
			$this->assertSame( 'Pat', $completed['photographer'], $photo_id );
			$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', $completed['photographerUrl'], $photo_id );
			$this->assertSame( [ $kept_id ], $attachment_ids(), $photo_id );
			$this->assertSame( $photo_id, get_post_meta( $kept_id, '_unsplash_photo_id', true ), $photo_id );
			$duplicate = $import( $photo_id );
			$this->assertSame( $kept_id, $duplicate['attachmentId'], $photo_id );
			$this->assertTrue( $duplicate['duplicate'], $photo_id );
		}

		// A rejected pending mark does not hide the upload: with deletion refused, a retry returns the same attachment
		// instead of uploading a second one, with its attribution completed. Alone, the mark failure does not fail the import.
		foreach ( [ [ '_unsplash_attribution_pending' ], [ '_unsplash_attribution_pending', '_unsplash_credit' ] ] as $failing_keys ) {
			$label = (string) wp_json_encode( $failing_keys );
			$clear_attachments();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = $failing_keys;
			$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = true;
			$first = $import();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = false;
			$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = false;
			if ( 1 === count( $failing_keys ) ) {
				$this->assertIsArray( $first, $label );
				$this->assertSame( 'Pat', $first['photographer'], $label );
				$first_id = $first['attachmentId'];
			} else {
				$this->assertInstanceOf( \WP_Error::class, $first, $label );
				$this->assertSame( 'bricks_mcp_unsplash_meta_failed', $first->get_error_code(), $label );
				$first_id = $first->get_error_data()['attachmentId'];
			}
			$this->assertSame( [ $first_id ], $attachment_ids(), $label );

			// Without its mark the upload is still an unfinished import, not a legacy one: a retry that cannot fetch the
			// credit (rate-limited, or the photo is gone) gets an error, not null credits, and a user who cannot edit it
			// gets it with its credit.
			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $first_id ] = false;
			$other_author = $import();
			unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $first_id ] );
			$failed_codes = [];
			foreach ( [ 429, 404 ] as $code ) {
				$api_code       = $code;
				$failed_codes[] = $import();
			}
			$api_code = 200;
			$this->assertSame( $first_id, $other_author['attachmentId'], $label );
			$this->assertSame( 'Pat', $other_author['photographer'], $label );
			if ( 1 === count( $failing_keys ) ) {
				$this->assertSame( [ $first_id, $first_id ], array_column( $failed_codes, 'attachmentId' ), $label );
			} else {
				$this->assertSame(
					[ 429, 404 ],
					array_map( static fn( $failed ): int => $failed instanceof \WP_Error ? $failed->get_error_data()['status'] : 0, $failed_codes ),
					$label
				);
			}
			$this->assertSame( [ $first_id ], $attachment_ids(), $label );

			$retry = $import();
			$this->assertIsArray( $retry, $label );
			$this->assertSame( $first_id, $retry['attachmentId'], $label );
			$this->assertSame( 'Pat', $retry['photographer'], $label );
			$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', $retry['photographerUrl'], $label );
			$this->assertSame( [ $first_id ], $attachment_ids(), $label );
		}

		// A pending mark that WordPress fails to delete after the attribution saves, on a fresh import or on the retry that
		// completes a kept upload, does not leave the photo unfinished: another author, who can read but not edit it, gets
		// it with its saved credit even while Unsplash is rate-limited, rather than waiting on Unsplash to complete it, and
		// an editor gets it as a duplicate.
		foreach ( [ 'fresh', 'retry' ] as $completion ) {
			$clear_attachments();
			if ( 'retry' === $completion ) {
				$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit' ];
				$this->assertInstanceOf( \WP_Error::class, $import(), $completion );
				$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
			}
			$GLOBALS['_bricks_mcp_test_media_delete_post_meta_fail'] = [ '_unsplash_attribution_pending' ];
			$completed = $import();
			$GLOBALS['_bricks_mcp_test_media_delete_post_meta_fail'] = false;
			$this->assertIsArray( $completed, $completion );
			$this->assertFalse( $completed['duplicate'], $completion );
			$completed_id = $completed['attachmentId'];
			$this->assertSame( '1', get_post_meta( $completed_id, '_unsplash_attribution_pending', true ), $completion );

			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $completed_id ] = false;
			$api_code     = 429;
			$other_author = $import();
			$api_code     = 200;
			unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $completed_id ] );
			$this->assertIsArray( $other_author, $completion );
			$this->assertSame( $completed_id, $other_author['attachmentId'], $completion );
			$this->assertTrue( $other_author['duplicate'], $completion );
			$this->assertSame( 'Pat', $other_author['photographer'], $completion );
			$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', $other_author['photographerUrl'], $completion );

			$editor = $import();
			$this->assertSame( $completed_id, $editor['attachmentId'], $completion );
			$this->assertTrue( $editor['duplicate'], $completion );
			$this->assertSame( [ $completed_id ], $attachment_ids(), $completion );
		}

		// Another retry that completes the kept upload while this retry waits on Unsplash leaves one attachment:
		// this retry returns the repaired upload instead of uploading a second one.
		$clear_attachments();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = [ '_unsplash_credit' ];
		$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = 'after_meta';
		$kept_error = $import();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = false;
		$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = false;
		$this->assertInstanceOf( \WP_Error::class, $kept_error );
		$kept_id      = $kept_error->get_error_data()['attachmentId'];
		$concurrent   = null;
		$on_api_fetch = static function () use ( $import, &$concurrent ): void {
			$concurrent = $import();
		};
		$raced = $import();
		$this->assertIsArray( $concurrent );
		$this->assertSame( $kept_id, $concurrent['attachmentId'] );
		$this->assertIsArray( $raced );
		$this->assertSame( $kept_id, $raced['attachmentId'] );
		$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', $raced['photographerUrl'] );
		$this->assertSame( [ $kept_id ], $attachment_ids() );
		$this->assertSame( 'photo_77', get_post_meta( $kept_id, '_unsplash_photo_id', true ) );

		// Photo IDs are case-sensitive. Newer imports of case variants of the photo ID do not hide the kept upload from
		// its retry, and an import of another case variant uploads its own attachment instead of returning one of them.
		$clear_attachments();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = [ '_unsplash_credit' ];
		$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = 'after_meta';
		$kept_error = $import();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = false;
		$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = false;
		$this->assertInstanceOf( \WP_Error::class, $kept_error );
		$kept_id  = $kept_error->get_error_data()['attachmentId'];
		$variants = [ 'Photo_77', 'pHoto_77', 'phOto_77', 'phoTo_77', 'photO_77', 'PHoto_77', 'PhOto_77', 'PhoTo_77', 'PhotO_77', 'PHOTO_77' ];
		foreach ( $variants as $offset => $variant ) {
			bricks_mcp_test_add_post(
				[
					'ID'          => 900 + $offset,
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
					'post_parent' => 0,
				],
				[
					'_unsplash_photo_id'         => $variant,
					'_unsplash_photographer'     => 'Sam',
					'_unsplash_photographer_url' => 'https://unsplash.com/@sam?utm_source=bricks_mcp&utm_medium=referral',
				]
			);
		}
		$variant_ids = range( 900, 909 );
		$completed   = $import();
		$this->assertIsArray( $completed );
		$this->assertSame( $kept_id, $completed['attachmentId'] );
		$this->assertFalse( $completed['duplicate'] );
		$this->assertSame( 'Pat', $completed['photographer'] );
		$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', get_post_meta( $kept_id, '_unsplash_photographer_url', true ) );
		$this->assertSame( array_merge( [ $kept_id ], $variant_ids ), $attachment_ids() );
		$this->assertSame( $kept_id, $import()['attachmentId'] );
		$this->assertSame( 900, $import( 'Photo_77' )['attachmentId'] );
		$fresh_variant = $import( 'PHOTo_77' );
		$this->assertIsArray( $fresh_variant );
		$this->assertNotContains( $fresh_variant['attachmentId'], array_merge( [ $kept_id ], $variant_ids ) );
		$this->assertFalse( $fresh_variant['duplicate'] );
		$this->assertSame( 'PHOTo_77', get_post_meta( $fresh_variant['attachmentId'], '_unsplash_photo_id', true ) );
		unset( $GLOBALS['_bricks_mcp_test_posts'][ $fresh_variant['attachmentId'] ] );
		foreach ( $variant_ids as $variant_id ) {
			unset( $GLOBALS['_bricks_mcp_test_posts'][ $variant_id ], $GLOBALS['_bricks_mcp_test_post_meta'][ $variant_id ] );
		}

		// A kept upload that an editor trashes before the retry is not returned as the import: WordPress purges
		// trashed media later, so the retry uploads an attachment of its own, which outlives the purge.
		$clear_attachments();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = [ '_unsplash_credit' ];
		$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = 'after_meta';
		$kept_error = $import();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail']     = false;
		$GLOBALS['_bricks_mcp_test_media_wp_delete_attachment_fail'] = false;
		$this->assertInstanceOf( \WP_Error::class, $kept_error );
		$trashed_id = $kept_error->get_error_data()['attachmentId'];
		// As wp_trash_post() does with MEDIA_TRASH on.
		$GLOBALS['_bricks_mcp_test_posts'][ $trashed_id ]->post_status                 = 'trash';
		$GLOBALS['_bricks_mcp_test_post_meta'][ $trashed_id ]['_wp_trash_meta_status'] = 'inherit';
		$after_trash = $import();
		$this->assertIsArray( $after_trash );
		$this->assertNotSame( $trashed_id, $after_trash['attachmentId'] );
		$this->assertFalse( $after_trash['duplicate'] );
		$this->assertSame( 15, $after_trash['postId'] );
		$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', $after_trash['photographerUrl'] );
		unset( $GLOBALS['_bricks_mcp_test_posts'][ $trashed_id ], $GLOBALS['_bricks_mcp_test_post_meta'][ $trashed_id ] );
		$this->assertSame( [ $after_trash['attachmentId'] ], $attachment_ids() );
		$this->assertSame( 'photo_77', get_post_meta( $after_trash['attachmentId'], '_unsplash_photo_id', true ) );
		$after_purge = $import();
		$this->assertSame( $after_trash['attachmentId'], $after_purge['attachmentId'] );
		$this->assertTrue( $after_purge['duplicate'] );

		// A kept upload that its uploader deletes while a retry waits on Unsplash is not returned, to an editor or to an
		// author who could read it: the retry uploads an attachment of its own, credited and attached to its post.
		foreach ( [ 'editor', 'reader' ] as $retrier ) {
			$clear_attachments();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit' ];
			$kept_error = $import();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
			$this->assertInstanceOf( \WP_Error::class, $kept_error, $retrier );
			$deleted_id = $kept_error->get_error_data()['attachmentId'];
			if ( 'reader' === $retrier ) {
				$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $deleted_id ] = false;
			}
			$on_api_fetch = static function () use ( $deleted_id ): void {
				wp_delete_attachment( $deleted_id, true );
			};
			$after_delete = $import();
			unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $deleted_id ] );
			$this->assertIsArray( $after_delete, $retrier );
			$this->assertNotSame( $deleted_id, $after_delete['attachmentId'], $retrier );
			$this->assertFalse( $after_delete['duplicate'], $retrier );
			$this->assertSame( 15, $after_delete['postId'], $retrier );
			$this->assertSame( [ $after_delete['attachmentId'] ], $attachment_ids(), $retrier );
			$this->assertSame( 'photo_77', get_post_meta( $after_delete['attachmentId'], '_unsplash_photo_id', true ), $retrier );
			$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', get_post_meta( $after_delete['attachmentId'], '_unsplash_photographer_url', true ), $retrier );
		}

		// When another import uploads the photo again after the kept upload is deleted, while the retry waits on Unsplash,
		// the retry returns that replacement rather than upload a second one: as it is once credited, completed by this
		// retry while its own attribution is unfinished.
		foreach ( [ 'credited' => false, 'unfinished' => [ '_unsplash_credit' ] ] as $replacement => $failing_keys ) {
			$clear_attachments();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit' ];
			$kept_error = $import();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
			$this->assertInstanceOf( \WP_Error::class, $kept_error, $replacement );
			$deleted_id     = $kept_error->get_error_data()['attachmentId'];
			$replacement_id = null;
			$on_api_fetch   = static function () use ( $deleted_id, $failing_keys, $import, &$replacement_id ): void {
				wp_delete_attachment( $deleted_id, true );
				$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = $failing_keys;
				$replaced = $import();
				$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
				$replacement_id = is_wp_error( $replaced ) ? $replaced->get_error_data()['attachmentId'] : $replaced['attachmentId'];
			};
			$after_replace = $import();
			$this->assertIsArray( $after_replace, $replacement );
			$this->assertSame( [ $replacement_id ], $attachment_ids(), $replacement );
			$this->assertSame( $replacement_id, $after_replace['attachmentId'], $replacement );
			$this->assertSame( 'credited' === $replacement, $after_replace['duplicate'], $replacement );
			$this->assertSame( 15, $after_replace['postId'], $replacement );
			$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', $after_replace['photographerUrl'], $replacement );
			$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', get_post_meta( $replacement_id, '_unsplash_photographer_url', true ), $replacement );
		}

		// A credited replacement that an editor trashes or deletes right after the retry finds it is not returned, since
		// WordPress purges trashed media later: the retry uploads an attachment of its own.
		$lookup       = $GLOBALS['_bricks_mcp_test_get_posts_return'];
		$after_lookup = null;
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = static function ( array $args ) use ( $lookup, &$after_lookup ): array {
			$found = $lookup( $args );
			if ( null !== $after_lookup ) {
				$concurrent   = $after_lookup;
				$after_lookup = null;
				$concurrent();
			}

			return $found;
		};
		foreach ( [ 'trashed', 'deleted' ] as $gone ) {
			$clear_attachments();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit' ];
			$kept_error = $import();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
			$this->assertInstanceOf( \WP_Error::class, $kept_error, $gone );
			$deleted_id     = $kept_error->get_error_data()['attachmentId'];
			$replacement_id = null;
			$on_api_fetch   = static function () use ( $deleted_id, $gone, $import, &$replacement_id, &$after_lookup ): void {
				wp_delete_attachment( $deleted_id, true );
				$replacement_id = $import()['attachmentId'];
				$after_lookup   = static function () use ( $gone, $replacement_id ): void {
					if ( 'deleted' === $gone ) {
						wp_delete_attachment( $replacement_id, true );
						return;
					}
					// As wp_trash_post() does with MEDIA_TRASH on.
					$GLOBALS['_bricks_mcp_test_posts'][ $replacement_id ]->post_status                 = 'trash';
					$GLOBALS['_bricks_mcp_test_post_meta'][ $replacement_id ]['_wp_trash_meta_status'] = 'inherit';
				};
			};
			$after_gone = $import();
			$this->assertIsArray( $after_gone, $gone );
			$this->assertNotSame( $replacement_id, $after_gone['attachmentId'], $gone );
			$this->assertFalse( $after_gone['duplicate'], $gone );
			$this->assertSame( 15, $after_gone['postId'], $gone );
			$this->assertSame( 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral', get_post_meta( $after_gone['attachmentId'], '_unsplash_photographer_url', true ), $gone );
			$this->assertSame( 'trashed' === $gone ? [ $replacement_id, $after_gone['attachmentId'] ] : [ $after_gone['attachmentId'] ], $attachment_ids(), $gone );
		}

		// When another live attachment of the photo remains after the found replacement is trashed, the retry looks the
		// photo up again and reuses that one rather than upload another.
		$clear_attachments();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit' ];
		$kept_error = $import();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
		$this->assertInstanceOf( \WP_Error::class, $kept_error );
		$deleted_id     = $kept_error->get_error_data()['attachmentId'];
		$live_id        = null;
		$replacement_id = null;
		$on_api_fetch   = static function () use ( $deleted_id, $import, &$live_id, &$replacement_id, &$after_lookup ): void {
			wp_delete_attachment( $deleted_id, true );
			$live_id = $import()['attachmentId'];
			// A second credited import of the photo, as two imports racing on the same lookup leave; the lookup finds it first.
			$replacement_id = wp_get_ability( 'bricks/upload-media' )->execute( [ 'filename' => 'unsplash-photo_77.webp' ] )['id'];
			update_post_meta( $replacement_id, '_unsplash_photo_id', 'photo_77' );
			update_post_meta( $replacement_id, '_unsplash_photographer_url', 'https://unsplash.com?utm_source=bricks_mcp&utm_medium=referral' );
			$after_lookup = static function () use ( $replacement_id ): void {
				$GLOBALS['_bricks_mcp_test_posts'][ $replacement_id ]->post_status                 = 'trash';
				$GLOBALS['_bricks_mcp_test_post_meta'][ $replacement_id ]['_wp_trash_meta_status'] = 'inherit';
			};
		};
		$after_stale = $import();
		$this->assertIsArray( $after_stale );
		$this->assertSame( $live_id, $after_stale['attachmentId'] );
		$this->assertTrue( $after_stale['duplicate'] );
		$this->assertSame( 15, $after_stale['postId'] );
		$this->assertSame( [ $live_id, $replacement_id ], $attachment_ids() );

		// A credited replacement that an editor makes private right after the retry finds it is still live, so it is not
		// uploaded again: it is reused for a caller who can edit it, and refused to one who cannot read it.
		foreach ( [ 'editable', 'unreadable' ] as $access ) {
			$clear_attachments();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit' ];
			$kept_error = $import();
			$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
			$this->assertInstanceOf( \WP_Error::class, $kept_error, $access );
			$deleted_id     = $kept_error->get_error_data()['attachmentId'];
			$replacement_id = null;
			$on_api_fetch   = static function () use ( $deleted_id, $access, $import, &$replacement_id, &$after_lookup ): void {
				wp_delete_attachment( $deleted_id, true );
				$replacement_id = $import()['attachmentId'];
				$after_lookup   = static function () use ( $access, $replacement_id ): void {
					$GLOBALS['_bricks_mcp_test_posts'][ $replacement_id ]->post_status = 'private';
					if ( 'unreadable' === $access ) {
						$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $replacement_id ] = false;
						$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $replacement_id ] = false;
					}
				};
			};
			$after_private = $import();
			unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $replacement_id ], $GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $replacement_id ] );
			if ( 'editable' === $access ) {
				$this->assertIsArray( $after_private, $access );
				$this->assertSame( $replacement_id, $after_private['attachmentId'], $access );
				$this->assertTrue( $after_private['duplicate'], $access );
				$this->assertSame( 15, $after_private['postId'], $access );
			} else {
				$this->assertInstanceOf( \WP_Error::class, $after_private, $access );
				$this->assertSame( 'bricks_mcp_forbidden', $after_private->get_error_code(), $access );
				$this->assertSame( 403, $after_private->get_error_data()['status'], $access );
			}
			$this->assertSame( [ $replacement_id ], $attachment_ids(), $access );
		}
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = $lookup;

		// A credited replacement that an editor attaches to a post this caller cannot read is not shown to the caller, nor
		// uploaded again: the retry is refused.
		$clear_attachments();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit' ];
		$kept_error = $import();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
		$this->assertInstanceOf( \WP_Error::class, $kept_error );
		$deleted_id     = $kept_error->get_error_data()['attachmentId'];
		$replacement_id = null;
		$on_api_fetch   = static function () use ( $deleted_id, $import, &$replacement_id ): void {
			wp_delete_attachment( $deleted_id, true );
			$replacement_id = $import()['attachmentId'];
			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $replacement_id ] = false;
			$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $replacement_id ] = false;
		};
		$unreadable = $import();
		// A later import of the photo finds that attachment before asking Unsplash, and refuses it all the same.
		$unreadable_again = $import();
		unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $replacement_id ], $GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $replacement_id ] );
		foreach ( [ 'retry' => $unreadable, 'later import' => $unreadable_again ] as $label => $refused ) {
			$this->assertInstanceOf( \WP_Error::class, $refused, $label );
			$this->assertSame( 'bricks_mcp_forbidden', $refused->get_error_code(), $label );
			$this->assertSame( 403, $refused->get_error_data()['status'], $label );
		}
		$this->assertSame( [ $replacement_id ], $attachment_ids() );

		// The same holds when the caller can read only attachments on public posts and an editor makes the target post,
		// which this request cached as public, private and imports the credited replacement onto it meanwhile.
		$clear_attachments();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit' ];
		$kept_error = $import();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
		$this->assertInstanceOf( \WP_Error::class, $kept_error );
		$deleted_id                            = $kept_error->get_error_data()['attachmentId'];
		$replacement_id                        = null;
		$GLOBALS['_bricks_mcp_test_post_cache'] = [];
		$this->assertSame( 'publish', get_post( 15 )->post_status );
		$on_api_fetch = static function () use ( $deleted_id, $import, &$replacement_id ): void {
			wp_delete_attachment( $deleted_id, true );
			$GLOBALS['_bricks_mcp_test_posts'][15]->post_status = 'private';
			// The editor's import is another request, with a post cache of its own.
			$cache                                  = $GLOBALS['_bricks_mcp_test_post_cache'];
			$GLOBALS['_bricks_mcp_test_post_cache'] = null;
			$replacement_id                         = $import()['attachmentId'];
			$GLOBALS['_bricks_mcp_test_post_cache'] = $cache;
			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $replacement_id ] = false;
			$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $replacement_id ] = static function () use ( $replacement_id ): bool {
				$parent_id = get_post( $replacement_id )->post_parent;
				return 0 === $parent_id || 'private' !== get_post( $parent_id )->post_status;
			};
		};
		$private_parent = $import();
		$GLOBALS['_bricks_mcp_test_post_cache']             = null;
		$GLOBALS['_bricks_mcp_test_posts'][15]->post_status = 'publish';
		unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $replacement_id ], $GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $replacement_id ] );
		$this->assertInstanceOf( \WP_Error::class, $private_parent );
		$this->assertSame( 'bricks_mcp_forbidden', $private_parent->get_error_code() );
		$this->assertSame( 15, get_post( $replacement_id )->post_parent );
		$this->assertSame( [ $replacement_id ], $attachment_ids() );

		// Nor when the replacement is moved onto another attachment, whose status it inherits, on that target post made
		// private meanwhile: WordPress reads the status up the chain of attachments to the post.
		$clear_attachments();
		bricks_mcp_test_add_post(
			[
				'ID'          => 700,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => 15,
			]
		);
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = [ '_unsplash_credit' ];
		$kept_error = $import();
		$GLOBALS['_bricks_mcp_test_media_update_post_meta_fail'] = false;
		$this->assertInstanceOf( \WP_Error::class, $kept_error );
		$deleted_id                            = $kept_error->get_error_data()['attachmentId'];
		$replacement_id                        = null;
		$GLOBALS['_bricks_mcp_test_post_cache'] = [];
		$this->assertSame( 'publish', get_post( 15 )->post_status );
		$on_api_fetch = static function () use ( $deleted_id, $import, &$replacement_id ): void {
			wp_delete_attachment( $deleted_id, true );
			$GLOBALS['_bricks_mcp_test_posts'][15]->post_status = 'private';
			$cache                                  = $GLOBALS['_bricks_mcp_test_post_cache'];
			$GLOBALS['_bricks_mcp_test_post_cache'] = null;
			$replacement_id                         = $import()['attachmentId'];
			$GLOBALS['_bricks_mcp_test_posts'][ $replacement_id ]->post_parent = 700;
			$GLOBALS['_bricks_mcp_test_post_cache']                            = $cache;
			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $replacement_id ] = false;
			$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $replacement_id ] = static function () use ( $replacement_id ): bool {
				$post = get_post( $replacement_id );
				while ( 'attachment' === $post->post_type && 'inherit' === $post->post_status && $post->post_parent > 0 ) {
					$post = get_post( $post->post_parent );
				}
				return 'private' !== $post->post_status;
			};
		};
		$private_ancestor = $import();
		$GLOBALS['_bricks_mcp_test_post_cache']             = null;
		$GLOBALS['_bricks_mcp_test_posts'][15]->post_status = 'publish';
		unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][ $replacement_id ], $GLOBALS['_bricks_mcp_test_object_caps']['read_post'][ $replacement_id ] );
		$this->assertInstanceOf( \WP_Error::class, $private_ancestor );
		$this->assertSame( 'bricks_mcp_forbidden', $private_ancestor->get_error_code() );
		$this->assertSame( [ 700, $replacement_id ], $attachment_ids() );

		// A legacy attachment deleted while its credit backfill waits on a failing Unsplash request is not returned either.
		$clear_attachments();
		bricks_mcp_test_add_post(
			[
				'ID'          => 600,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => 0,
			],
			[ '_unsplash_photo_id' => 'photo_77' ]
		);
		$api_code     = 429;
		$on_api_fetch = static function (): void {
			wp_delete_attachment( 600, true );
		};
		$legacy_deleted = $import();
		$api_code       = 200;
		$this->assertInstanceOf( \WP_Error::class, $legacy_deleted );
		$this->assertSame( 429, $legacy_deleted->get_error_data()['status'] );
		$this->assertSame( [], $attachment_ids() );

		// A legacy attachment that an editor recaptions and attaches to a post made private, revoking this caller's edit
		// access, while the backfill waits on a failing Unsplash request, is not returned: the caller gets the Unsplash error.
		bricks_mcp_test_add_post(
			[
				'ID'           => 601,
				'post_type'    => 'attachment',
				'post_status'  => 'inherit',
				'post_parent'  => 0,
				'post_excerpt' => 'Old caption',
			],
			[ '_unsplash_photo_id' => 'photo_77' ]
		);
		$GLOBALS['_bricks_mcp_test_post_cache']                    = [];
		$GLOBALS['_bricks_mcp_test_object_caps']['read_post'][601] = static function (): bool {
			$parent_id = get_post( 601 )->post_parent;
			return 0 === $parent_id || 'private' !== get_post( $parent_id )->post_status;
		};
		$target_status = get_post( 15 )->post_status;
		$api_code      = 429;
		$on_api_fetch  = static function (): void {
			$GLOBALS['_bricks_mcp_test_posts'][601]->post_parent             = 15;
			$GLOBALS['_bricks_mcp_test_posts'][601]->post_excerpt            = 'Private caption';
			$GLOBALS['_bricks_mcp_test_posts'][15]->post_status              = 'private';
			$GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][601] = false;
		};
		$legacy_moved = $import();
		$api_code     = 200;
		$GLOBALS['_bricks_mcp_test_post_cache']             = null;
		$GLOBALS['_bricks_mcp_test_posts'][15]->post_status = $target_status;
		unset( $GLOBALS['_bricks_mcp_test_object_caps']['edit_post'][601], $GLOBALS['_bricks_mcp_test_object_caps']['read_post'][601] );
		$this->assertInstanceOf( \WP_Error::class, $legacy_moved );
		$this->assertSame( 429, $legacy_moved->get_error_data()['status'] );
		$this->assertSame( [ 601 ], $attachment_ids() );
		$clear_attachments();

		// An ordinary upload that shares the import's file name is left alone, and the import uploads its own.
		$clear_attachments();
		bricks_mcp_test_add_post(
			[
				'ID'          => 500,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => 0,
			],
			[ '_wp_attached_file' => '2026/10/unsplash-photo_77.webp' ]
		);
		$fresh = $import();
		$this->assertIsArray( $fresh );
		$this->assertNotSame( 500, $fresh['attachmentId'] );
		$this->assertSame( '', get_post_meta( 500, '_unsplash_photo_id', true ) );
		$this->assertSame( 0, get_post( 500 )->post_parent );

		unset( $GLOBALS['_bricks_mcp_test_posts'][ $fresh['attachmentId'] ] );
		$GLOBALS['_bricks_mcp_test_media_wp_update_post_fail'] = true;
		$attach_error = $import();
		$this->assertInstanceOf( \WP_Error::class, $attach_error );
		$this->assertSame( 'bricks_mcp_unsplash_attach_failed', $attach_error->get_error_code() );
		$this->assertSame( 500, $attach_error->get_error_data()['status'] );
		$this->assertSame( 'photo_77', get_post_meta( $attach_error->get_error_data()['attachmentId'], '_unsplash_photo_id', true ) );
	}

	public function test_import_unsplash_refuses_reentry_during_upload(): void {
		$second = null;
		$import = $this->register_unsplash_import_fixture(
			static function () use ( &$import, &$second ): void {
				$second = $import();
			}
		);

		$first = $import();

		$this->assertIsArray( $first );
		$this->assertInstanceOf( \WP_Error::class, $second );
		$this->assertSame( 'bricks_mcp_unsplash_import_in_progress', $second->get_error_code() );
		$this->assertSame( [ 'status' => 409 ], $second->get_error_data() );
		$this->assertSame( [ $first['attachmentId'] ], array_keys( $GLOBALS['_bricks_mcp_test_posts'] ) );
		$this->assertSame( [], $GLOBALS['_bricks_mcp_test_db_named_locks'] );

		$retry = $import();

		$this->assertIsArray( $retry );
		$this->assertSame( $first['attachmentId'], $retry['attachmentId'] );
		$this->assertTrue( $retry['duplicate'] );
	}

	public function test_import_unsplash_rechecks_for_a_published_photo_after_a_cached_miss(): void {
		$import = $this->register_unsplash_import_fixture();
		$lookup = $GLOBALS['_bricks_mcp_test_get_posts_return'];
		$cached = null;
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = static function ( array $args ) use ( $lookup, &$cached ): array {
			if ( false === ( $args['cache_results'] ?? true ) ) {
				return $lookup( $args );
			}
			return $cached ??= $lookup( $args );
		};
		$respond = $GLOBALS['_bricks_mcp_test_media_http_handler'];
		$first   = null;
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function ( string $url ) use ( $respond, $import, &$first ): array {
			$GLOBALS['_bricks_mcp_test_media_http_handler'] = $respond;
			$first = $import();
			return $respond( $url );
		};

		$second = $import();

		$this->assertIsArray( $first );
		$this->assertInstanceOf( \WP_Error::class, $second );
		$this->assertSame( 'bricks_mcp_unsplash_import_in_progress', $second->get_error_code() );
		$this->assertSame( [ 'status' => 409 ], $second->get_error_data() );
		$this->assertSame( [ $first['attachmentId'] ], array_keys( $GLOBALS['_bricks_mcp_test_posts'] ) );
	}

	public function test_import_unsplash_distinguishes_a_held_lock_from_an_unavailable_lock(): void {
		global $wpdb;

		$import = $this->register_unsplash_import_fixture();
		$other_connection = new \wpdb();
		$lock_name = 'bricks_mcp_unsplash_' . md5( DB_NAME . '|' . $wpdb->options . '|race_347' );
		$this->assertSame( '1', $other_connection->get_var( $other_connection->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock_name ) ) );
		try {
			$contended = $import();
			$this->assertInstanceOf( \WP_Error::class, $contended );
			$this->assertSame( 'bricks_mcp_unsplash_import_in_progress', $contended->get_error_code() );
			$this->assertSame( [ 'status' => 409 ], $contended->get_error_data() );
			$this->assertSame( [], $GLOBALS['_bricks_mcp_test_posts'] );
		} finally {
			$other_connection->get_var( $other_connection->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) );
		}

		$wpdb->named_locks_available = false;
		try {
			$unlocked = $import();
			$this->assertIsArray( $unlocked );
			$this->assertFalse( $unlocked['duplicate'] );
			$this->assertSame( 'race_347', get_post_meta( $unlocked['attachmentId'], '_unsplash_photo_id', true ) );
		} finally {
			$wpdb->named_locks_available = true;
		}
	}

	private function register_unsplash_import_fixture( ?callable $during_upload = null ): \Closure {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'test-key' ];
		$image_url = 'https://images.unsplash.com/race-347';
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function ( string $url ) use ( $image_url ): array {
			if ( $image_url === $url ) {
				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'content-type' => 'image/webp' ],
					'body'     => 'RIFFwebpdata',
				];
			}
			return [
				'response' => [ 'code' => 200 ],
				'body'     => (string) wp_json_encode(
					[
						'id'   => 'race_347',
						'urls' => [ 'regular' => $image_url ],
						'user' => [ 'name' => 'Pat' ],
					]
				),
			];
		};
		$GLOBALS['_bricks_mcp_test_get_posts_return'] = static function ( array $args ): array {
			$ids = [];
			foreach ( $GLOBALS['_bricks_mcp_test_posts'] as $id => $post ) {
				if ( $args['post_type'] === $post->post_type && $args['post_status'] === $post->post_status && $args['meta_value'] === get_post_meta( $id, $args['meta_key'], true ) ) {
					$ids[] = $id;
				}
			}
			return array_slice( array_reverse( $ids ), 0, $args['posts_per_page'] );
		};
		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static function () use ( $during_upload ): array {
					$id = 101 + count( $GLOBALS['_bricks_mcp_test_posts'] );
					bricks_mcp_test_add_post(
						[
							'ID'          => $id,
							'post_type'   => 'attachment',
							'post_status' => 'inherit',
							'post_parent' => 0,
						]
					);
					if ( 101 === $id && null !== $during_upload ) {
						$during_upload();
					}
					return [ 'id' => $id ];
				},
			]
		);

		return static fn(): array|\WP_Error => wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'race_347' ] );
	}

	/**
	 * Import refuses to send the Unsplash API key to a non-Unsplash download_location host.
	 *
	 * @return void
	 */
	public function test_import_unsplash_skips_download_ping_for_untrusted_host(): void {
		\Bricks\Database::$global_settings = [ 'apiKeyUnsplash' => 'secret-unsplash-key' ];

		$image_url                                      = 'https://images.unsplash.com/photo-99?w=1080';
		$GLOBALS['_bricks_mcp_test_media_http_handler'] = static function ( string $url ) use ( $image_url ): array {
			if ( $image_url === $url ) {
				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'content-type' => 'image/png' ],
					'body'     => 'fake-png-bytes',
				];
			}

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode(
					[
						'id'    => 'photo_99',
						'urls'  => [ 'regular' => $image_url ],
						'links' => [ 'download_location' => 'https://evil.example.com/steal-key' ],
						'user'  => [ 'name' => 'Someone' ],
					]
				),
			];
		};

		$captured_filename = null;
		wp_register_ability(
			'bricks/upload-media',
			[
				'execute_callback' => static function ( array $input ) use ( &$captured_filename ): array {
					$captured_filename = $input['filename'] ?? null;
					return [
						'id'  => 91,
						'url' => 'https://example.com/uploads/unsplash-photo_99.png',
					];
				},
			]
		);

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute( [ 'photoId' => 'photo_99' ] );

		$this->assertIsArray( $result );
		$this->assertSame( 'unsplash-photo_99.png', $captured_filename );
		$calls = $GLOBALS['_bricks_mcp_test_wp_safe_remote_get_calls'];
		$this->assertCount( 2, $calls );
		$this->assertSame( 'https://api.unsplash.com/photos/photo_99', $calls[0]['url'] );
		$this->assertSame( $image_url, $calls[1]['url'] );
	}

	/**
	 * Import enforces post edit and builder permissions when postId is supplied.
	 *
	 * @return void
	 */
	public function test_import_unsplash_permission_denies_when_cannot_edit_post(): void {
		bricks_mcp_test_add_post(
			[
				'ID'        => 21,
				'post_type' => 'page',
			]
		);
		$GLOBALS['_bricks_mcp_test_caps']['upload_files'] = true;
		$GLOBALS['_bricks_mcp_test_caps']['edit_post']    = false;

		$result = wp_get_ability( 'bricks-mcp/import-unsplash-photo' )->execute(
			[
				'photoId' => 'photo_42',
				'postId'  => 21,
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	/**
	 * List Adobe Fonts returns cached CSS family names, hides the project ID, and emits valid JSON Schema input_schema.
	 *
	 * @return void
	 */
	public function test_list_adobe_fonts_returns_families_and_hides_project_id(): void {
		$project_id = 'tk_secret_kit_777';
		update_option(
			'bricks_global_settings',
			[
				'adobeFontsProjectId'   => $project_id,
				'disableGoogleFonts'    => true,
				'webfontLoading'        => 'webfontloader',
				'customFontsPreload'    => true,
				'googleFontsFilesystem' => false,
			]
		);
		update_option(
			'bricks_adobe_fonts',
			[
				[
					'name'       => 'Azo Sans',
					'slug'       => 'azo-sans',
					'css_names'  => [ 'azo-sans-web', 'azo-sans-fallback' ],
					'variations' => [ 'n4', 'n7' ],
				],
				[
					'name' => 'Fallback Serif',
					'slug' => 'fallback-serif',
				],
			]
		);

		$ability = wp_get_ability( 'bricks-mcp/list-adobe-fonts' );
		$schema  = $ability->get_args()['input_schema'] ?? [];
		$this->assertSame( '{"type":"object","additionalProperties":false}', wp_json_encode( $schema ) );

		$result = $ability->execute( [] );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['adobeFontsConfigured'] );
		$this->assertSame( 2, $result['count'] );
		$this->assertSame( 'azo-sans-web, azo-sans-fallback', $result['families'][0]['cssFamily'] );
		$this->assertSame( 'fallback-serif', $result['families'][1]['cssFamily'] );
		$this->assertSame(
			[
				'disableGoogleFonts'    => true,
				'webfontLoading'        => 'webfontloader',
				'customFontsPreload'    => true,
				'googleFontsFilesystem' => false,
			],
			$result['fontSettings']
		);
		$this->assertStringNotContainsString( $project_id, (string) wp_json_encode( $result ) );
	}

	/**
	 * Update font settings merges partially, unsets disabled booleans for Bricks isset(), and rejects invalid values.
	 *
	 * @return void
	 */
	public function test_update_font_settings_partial_merge_and_validation(): void {
		update_option(
			'bricks_global_settings',
			[
				'cssLoading'         => 'file',
				'apiKeyUnsplash'     => 'keep-this-key',
				'disableGoogleFonts' => true,
			]
		);

		$result = wp_get_ability( 'bricks-mcp/update-font-settings' )->execute(
			[
				'disableGoogleFonts' => false,
				'webfontLoading'     => 'webfontloader',
				'customFontsPreload' => true,
			]
		);

		$this->assertIsArray( $result );
		$this->assertSame( [ 'disableGoogleFonts', 'customFontsPreload', 'webfontLoading' ], $result['updated'] );
		$this->assertSame( [], $result['unchanged'] );

		$stored = get_option( 'bricks_global_settings', [] );
		$this->assertSame( 'file', $stored['cssLoading'] );
		$this->assertSame( 'keep-this-key', $stored['apiKeyUnsplash'] );
		$this->assertArrayNotHasKey( 'disableGoogleFonts', $stored );
		$this->assertTrue( $stored['customFontsPreload'] );
		$this->assertSame( 'webfontloader', $stored['webfontLoading'] );

		$invalid = wp_get_ability( 'bricks-mcp/update-font-settings' )->execute(
			[ 'webfontLoading' => 'swap' ]
		);
		$this->assertInstanceOf( \WP_Error::class, $invalid );
		$this->assertSame( 'bricks_mcp_invalid_webfont_loading', $invalid->get_error_code() );
		$this->assertSame( 400, $invalid->get_error_data()['status'] );
	}

	/**
	 * Update font settings returns HTTP 500 WP_Error and skips Bricks memory sync when option persistence fails.
	 *
	 * @return void
	 */
	public function test_update_font_settings_returns_error_when_persistence_fails(): void {
		$initial = [ 'cssLoading' => 'file' ];
		update_option( 'bricks_global_settings', $initial );
		\Bricks\Database::$global_settings = $initial;

		$GLOBALS['_bricks_mcp_test_media_update_option_fail'] = true;

		$result = wp_get_ability( 'bricks-mcp/update-font-settings' )->execute(
			[
				'disableGoogleFonts' => true,
				'webfontLoading'     => 'webfontloader',
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_font_settings_persist_failed', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertSame( $initial, \Bricks\Database::$global_settings );
	}

	/**
	 * Both font abilities deny callers lacking manage_options.
	 *
	 * @return void
	 */
	public function test_font_abilities_deny_without_manage_options(): void {
		$GLOBALS['_bricks_mcp_test_caps']['manage_options'] = false;

		$list_result   = wp_get_ability( 'bricks-mcp/list-adobe-fonts' )->execute( [] );
		$update_result = wp_get_ability( 'bricks-mcp/update-font-settings' )->execute( [ 'customFontsPreload' => true ] );

		$this->assertInstanceOf( \WP_Error::class, $list_result );
		$this->assertSame( 403, $list_result->get_error_data()['status'] );

		$this->assertInstanceOf( \WP_Error::class, $update_result );
		$this->assertSame( 403, $update_result->get_error_data()['status'] );
		$this->assertSame( [], get_option( 'bricks_global_settings', [] ) );
	}
}
