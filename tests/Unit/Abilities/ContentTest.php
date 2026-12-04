<?php
/**
 * Tests for the content abilities.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Tests\Unit\Abilities;

use BricksMCP\Abilities\Content;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Covers SEO, post status, featured image and editor mode behaviour.
 */
final class ContentTest extends TestCase {

	private const POST_ID = 10;

	private const YOAST_FAKE = "final class WPSEO_Options { public static function get( string \$key, mixed \$default = null ): mixed { return \$GLOBALS['_bricks_mcp_test_yoast_options'][ \$key ] ?? \$default; } }";

	/**
	 * Reset in-memory WordPress state and register the content abilities.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		bricks_mcp_test_reset();
		\Bricks\Capabilities::$can_use_builder          = true;
		$GLOBALS['_bricks_mcp_test_post_locks']         = [];
		$GLOBALS['_bricks_mcp_test_no_thumbnail_types'] = [];

		bricks_mcp_test_add_post(
			[
				'ID'          => self::POST_ID,
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'             => 20,
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'             => 21,
				'post_type'      => 'attachment',
				'post_mime_type' => 'application/pdf',
			]
		);

		foreach ( ( new Content() )->abilities() as $name => $args ) {
			wp_register_ability( $name, $args );
		}
	}

	/**
	 * Drop the test globals that are not part of the shared reset.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['_bricks_mcp_test_post_locks'], $GLOBALS['_bricks_mcp_test_no_thumbnail_types'], $GLOBALS['_bricks_mcp_test_run_filters'], $GLOBALS['_bricks_mcp_test_hooks']['theme_page_templates'], $GLOBALS['_bricks_mcp_test_hooks']['update_post_metadata'], $GLOBALS['_bricks_mcp_test_hooks']['get_post_metadata'], $GLOBALS['_bricks_mcp_test_hooks']['sanitize_post_meta__wp_page_template_for_page'], $GLOBALS['_bricks_mcp_test_hooks']['pre_wp_load_alloptions'], $GLOBALS['_bricks_mcp_test_hooks']['pre_option_page_on_front'], $GLOBALS['_bricks_mcp_test_hooks']['alloptions'], $GLOBALS['_bricks_mcp_test_hooks']['wp_check_post_lock_window'] );
	}

	/**
	 * Run an ability by name.
	 *
	 * @param string               $name  Ability name.
	 * @param array<string, mixed> $input Ability input.
	 * @return mixed
	 */
	private function call( string $name, array $input ): mixed {
		return wp_get_ability( $name )->execute( $input );
	}

	/**
	 * Register a fake bricks/set-page-settings that merges into the page settings meta.
	 *
	 * @return void
	 */
	private function fake_bricks_page_settings(): void {
		wp_register_ability(
			'bricks/set-page-settings',
			[
				'execute_callback' => static function ( array $input ): array {
					$existing = get_post_meta( $input['postId'], '_bricks_page_settings', true );
					$merged   = is_array( $existing ) ? $existing : [];

					foreach ( $input['settings'] as $key => $value ) {
						if ( null === $value ) {
							unset( $merged[ $key ] );
						} else {
							$merged[ $key ] = $value;
						}
					}

					update_post_meta( $input['postId'], '_bricks_page_settings', $merged );

					return [
						'settings' => $merged,
						'postId'   => $input['postId'],
					];
				},
			]
		);
	}

	/**
	 * Without an SEO plugin the Bricks page settings are read and written through the Bricks ability.
	 *
	 * @return void
	 */
	public function test_seo_falls_back_to_bricks_page_settings(): void {
		$this->fake_bricks_page_settings();
		update_post_meta( self::POST_ID, '_bricks_page_settings', [ 'metaRobots' => [ 'noarchive' ] ] );

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'title'    => 'Roofing in Cluj',
					'ogImage'  => 'https://example.test/og.jpg',
					'noindex'  => true,
					'canonical' => 'https://example.test/roofing',
				],
			]
		);

		$settings = get_post_meta( self::POST_ID, '_bricks_page_settings', true );

		$this->assertSame( 'bricks', $result['source'] );
		$this->assertSame( [ 'title', 'ogImage', 'noindex' ], $result['updated'] );
		$this->assertSame( [ 'canonical' ], $result['unsupported'] );
		$this->assertSame( 'Roofing in Cluj', $settings['documentTitle'] );
		$this->assertSame( 'https://example.test/og.jpg', $settings['sharingImage']['url'] );
		$this->assertSame( [ 'noarchive', 'noindex' ], $settings['metaRobots'] );
		$this->assertTrue( $result['after']['noindex'] );
		$this->assertFalse( $result['before']['noindex'] );
		$this->assertSame( [], $result['warnings'] );
	}

	/**
	 * Clearing robots removes the directive and keeps unrelated ones.
	 *
	 * @return void
	 */
	public function test_bricks_fallback_clears_noindex_and_keeps_other_directives(): void {
		$this->fake_bricks_page_settings();
		update_post_meta( self::POST_ID, '_bricks_page_settings', [ 'metaRobots' => [ 'noindex', 'nosnippet' ] ] );

		$this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'noindex' => false ],
			]
		);

		$settings = get_post_meta( self::POST_ID, '_bricks_page_settings', true );

		$this->assertSame( [ 'nosnippet' ], $settings['metaRobots'] );
	}

	/**
	 * A missing Bricks ability is reported instead of writing page settings directly.
	 *
	 * @return void
	 */
	public function test_bricks_fallback_errors_when_bricks_ability_is_missing(): void {
		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'title' => 'Hello' ],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_bricks_ability_missing', $result->get_error_code() );
		$this->assertSame( '', get_post_meta( self::POST_ID, '_bricks_page_settings', true ) );
	}

	/**
	 * Yoast meta is written, sanitized and read back with an audit.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_yoast_seo_round_trip_with_audit(): void {
		eval( self::YOAST_FAKE ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.

		$write = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'title'        => '  Short <b>title</b>  ',
					'description'  => str_repeat( 'a', 170 ),
					'nofollow'     => true,
					'focusKeyword' => 'roofing',
				],
			]
		);
		$read  = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );

		$this->assertSame( 'yoast', $write['source'] );
		$this->assertSame( 'Short title', get_post_meta( self::POST_ID, '_yoast_wpseo_title', true ) );
		$this->assertSame( '1', get_post_meta( self::POST_ID, '_yoast_wpseo_meta-robots-nofollow', true ) );
		$this->assertSame( 'roofing', $read['fields']['focusKeyword'] );
		$this->assertTrue( $read['fields']['nofollow'] );
		$this->assertFalse( $read['fields']['noindex'] );
		$this->assertSame( 'too_short', $read['audit']['titleIssue'] );
		$this->assertSame( 'too_long', $read['audit']['descriptionIssue'] );
		$this->assertFalse( $read['audit']['hasOgImage'] );
	}

	/**
	 * Yoast keeps noindex in three states: 1 noindex, 2 index, anything else the post type default. noindex:false must
	 * force index, and get-seo reports what the page serves.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_yoast_noindex_false_forces_index_over_a_noindex_post_type_default(): void {
		eval( self::YOAST_FAKE ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		$GLOBALS['_bricks_mcp_test_yoast_options'] = [ 'noindex-page' => true ];
		$noindex                                  = static fn( array $read ): bool => $read['fields']['noindex'];

		$inherited = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );

		$this->call( 'bricks-mcp/update-seo', [ 'postId' => self::POST_ID, 'seo' => [ 'noindex' => false ] ] );
		$forced_index = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );
		$stored_index = get_post_meta( self::POST_ID, '_yoast_wpseo_meta-robots-noindex', true );

		$this->call( 'bricks-mcp/update-seo', [ 'postId' => self::POST_ID, 'seo' => [ 'nofollow' => false ] ] );
		$stored_follow = get_post_meta( self::POST_ID, '_yoast_wpseo_meta-robots-nofollow', true );

		$this->call( 'bricks-mcp/update-seo', [ 'postId' => self::POST_ID, 'seo' => [ 'noindex' => true ] ] );
		$forced_noindex = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );

		$this->assertTrue( $noindex( $inherited ) );
		$this->assertSame( '2', $stored_index );
		$this->assertSame( '', $stored_follow );
		$this->assertFalse( $noindex( $forced_index ) );
		$this->assertSame( '1', get_post_meta( self::POST_ID, '_yoast_wpseo_meta-robots-noindex', true ) );
		$this->assertTrue( $noindex( $forced_noindex ) );
	}

	/**
	 * Rank Math ignores its Twitter fields while the use-Facebook toggle is on, so writing one must switch it off.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_rank_math_twitter_write_switches_off_the_use_facebook_toggle(): void {
		eval( 'final class RankMath {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		$toggle = static fn(): mixed => get_post_meta( self::POST_ID, 'rank_math_twitter_use_facebook', true );

		$this->call( 'bricks-mcp/update-seo', [ 'postId' => self::POST_ID, 'seo' => [ 'ogTitle' => 'Share title' ] ] );
		$after_og = $toggle();

		$this->call( 'bricks-mcp/update-seo', [ 'postId' => self::POST_ID, 'seo' => [ 'twitterTitle' => 'Tweet title' ] ] );

		$this->assertSame( '', $after_og );
		$this->assertSame( 'off', $toggle() );
	}

	/**
	 * Stored Twitter titles, the rows the database refuses to update, the error the write then gives and the Twitter title sent.
	 *
	 * @return array<string, array{0: array<string, string>, 1: string[], 2: string, 3?: string}>
	 */
	public static function refused_use_facebook_toggle_writes(): array {
		return [
			'both Twitter rows saved'                  => [
				[],
				[ 'rank_math_twitter_use_facebook' ],
				"The database did not switch off Rank Math's use-Facebook toggle, so Rank Math ignores the saved twitterTitle, twitterDescription. Re-read the SEO before retrying.",
			],
			'Twitter title and toggle updates refused' => [
				[ 'rank_math_twitter_title' => 'Old tweet' ],
				[ 'rank_math_twitter_use_facebook', 'rank_math_twitter_title' ],
				"The database did not save twitterTitle, so those fields keep their stored values. Rank Math's use-Facebook toggle was left on, so inheritance stays enabled. Rank Math ignores the saved twitterDescription. Re-read the SEO before retrying.",
			],
			// Switching the toggle off here would make Rank Math show the stale "Old tweet" for a title the write refused.
			'only the Twitter title update refused'    => [
				[ 'rank_math_twitter_title' => 'Old tweet' ],
				[ 'rank_math_twitter_title' ],
				"The database did not save twitterTitle, so those fields keep their stored values. Rank Math's use-Facebook toggle was left on, so inheritance stays enabled. Rank Math ignores the saved twitterDescription. Re-read the SEO before retrying.",
			],
			// A refused clear leaves "Old tweet" stored too, so it must keep the toggle on like a refused title.
			'Twitter title clear refused'              => [
				[ 'rank_math_twitter_title' => 'Old tweet' ],
				[ 'rank_math_twitter_title' ],
				"The database did not save twitterTitle, so those fields keep their stored values. Rank Math's use-Facebook toggle was left on, so inheritance stays enabled. Rank Math ignores the saved twitterDescription. Re-read the SEO before retrying.",
				'',
			],
		];
	}

	/**
	 * Rank Math ignores every Twitter override while the use-Facebook toggle is on, so a toggle the database refuses to
	 * switch off fails every Twitter override sent, not only the first. A Twitter override the database refuses keeps the
	 * toggle on, so Rank Math does not show that field's stale stored value. The error tells saved overrides from unsaved.
	 *
	 * @param array<string, string> $stored  Meta stored before the write.
	 * @param string[]              $refused Meta keys whose existing row the fake database refuses to update.
	 * @param string                $message Expected error message.
	 * @param string                $title   Twitter title sent; empty clears it.
	 * @return void
	 */
	#[DataProvider( 'refused_use_facebook_toggle_writes' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_rank_math_refused_use_facebook_toggle_fails_every_twitter_override( array $stored, array $refused, string $message, string $title = 'Tweet title' ): void {
		eval( 'final class RankMath {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, 'rank_math_twitter_use_facebook', 'on' );
		foreach ( $stored as $meta_key => $value ) {
			update_post_meta( self::POST_ID, $meta_key, $value );
		}
		// Like wpdb when MySQL accepts the new Twitter rows but refuses the UPDATE of some existing rows.
		$GLOBALS['wpdb'] = new class( $refused ) extends \wpdb {
			/**
			 * @param string[] $refused Meta keys whose UPDATE fails.
			 */
			public function __construct( private array $refused ) {}

			/**
			 * @param string               $table        Table name.
			 * @param array<string, mixed> $data         Column values.
			 * @param array<string, mixed> $where        Column values to match.
			 * @param string[]|string|null $format       Formats.
			 * @param string[]|string|null $where_format Where formats.
			 * @return int|false
			 */
			public function update( string $table, array $data, array $where, array|string|null $format = null, array|string|null $where_format = null ): int|false {
				return in_array( $where['meta_key'], $this->refused, true ) ? false : parent::update( $table, $data, $where, $format, $where_format );
			}
		};

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'ogTitle'            => 'Share title',
					'twitterTitle'       => $title,
					'twitterDescription' => 'Tweet description',
				],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_seo_write_failed', $result->get_error_code() );
		$this->assertSame( [ 'twitterTitle', 'twitterDescription' ], $result->get_error_data()['failedFields'] );
		$this->assertSame( $message, $result->get_error_message() );
		$this->assertSame( $stored['rank_math_twitter_title'] ?? $title, get_post_meta( self::POST_ID, 'rank_math_twitter_title', true ) );
		$this->assertSame( 'Tweet description', get_post_meta( self::POST_ID, 'rank_math_twitter_description', true ) );
		$this->assertSame( 'on', get_post_meta( self::POST_ID, 'rank_math_twitter_use_facebook', true ) );
	}

	/**
	 * When the Facebook title and the Twitter title both fail and the Twitter description saves, inheritance stays enabled and the error names that saved override.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_rank_math_kept_inheritance_names_the_saved_twitter_override(): void {
		eval( 'final class RankMath {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, 'rank_math_twitter_use_facebook', 'on' );
		update_post_meta( self::POST_ID, 'rank_math_facebook_title', 'Old share' );
		update_post_meta( self::POST_ID, 'rank_math_twitter_title', 'Old tweet' );
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			/**
			 * @param string               $table        Table name.
			 * @param array<string, mixed> $data         Column values.
			 * @param array<string, mixed> $where        Where values.
			 * @param string[]|string|null $format       Formats.
			 * @param string[]|string|null $where_format Where formats.
			 * @return int|false
			 */
			public function update( string $table, array $data, array $where, array|string|null $format = null, array|string|null $where_format = null ): int|false {
				return in_array( $where['meta_key'], [ 'rank_math_facebook_title', 'rank_math_twitter_title' ], true ) ? false : parent::update( $table, $data, $where, $format, $where_format );
			}
		};

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'ogTitle'            => 'New share',
					'twitterTitle'       => 'New tweet',
					'twitterDescription' => 'Tweet description',
				],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'Old share', get_post_meta( self::POST_ID, 'rank_math_facebook_title', true ) );
		$this->assertSame( 'Tweet description', get_post_meta( self::POST_ID, 'rank_math_twitter_description', true ) );
		$this->assertSame( 'on', get_post_meta( self::POST_ID, 'rank_math_twitter_use_facebook', true ) );
		$this->assertStringContainsString( 'inheritance stays enabled', $result->get_error_message() );
		$this->assertStringContainsString( 'twitterDescription', $result->get_error_message() );
		$this->assertStringNotContainsString( 'Facebook title', $result->get_error_message() );
		$this->assertStringNotContainsString( 'does not show those stored values', $result->get_error_message() );
	}

	/**
	 * Rank Math prefers the stored image ID, so writing or clearing a social image must keep the ID in step with the URL.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_rank_math_social_image_write_keeps_the_image_id_in_sync(): void {
		eval( 'final class RankMath {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, 'rank_math_facebook_image_id', 99 );
		update_post_meta( self::POST_ID, 'rank_math_twitter_image_id', 99 );

		$library = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'ogImage'      => 'https://example.test/uploads/20.jpg',
					'twitterImage' => 'https://cdn.example.com/outside.jpg',
					'ogTitle'      => 'Share title',
				],
			]
		);
		$stored  = [
			get_post_meta( self::POST_ID, 'rank_math_facebook_image_id', true ),
			get_post_meta( self::POST_ID, 'rank_math_twitter_image_id', true ),
		];

		$this->call( 'bricks-mcp/update-seo', [ 'postId' => self::POST_ID, 'seo' => [ 'ogImage' => '' ] ] );
		$read = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );

		$this->assertSame( [ 'ogImage', 'twitterImage', 'ogTitle' ], $library['updated'] );
		$this->assertSame( [], $library['unsupported'] );
		$this->assertSame( [ 20, '' ], $stored );
		$this->assertSame( '', get_post_meta( self::POST_ID, 'rank_math_facebook_image_id', true ) );
		$this->assertSame( '', $read['fields']['ogImage'] );
		$this->assertSame( 'https://cdn.example.com/outside.jpg', $read['fields']['twitterImage'] );
		$this->assertSame( 'Share title', $read['fields']['ogTitle'] );
	}

	/**
	 * SEO plugins with a stored image, and a write whose image URL WordPress rejects.
	 *
	 * @return array<string, array{0: string, 1: string, 2: mixed, 3: array<string, string>}>
	 */
	public static function rejected_image_urls(): array {
		return [
			'Slim SEO image as a data URL'  => [
				'namespace SlimSEO\\MetaTags; final class Title {}',
				'slim_seo',
				[ 'facebook_image' => 'https://example.com/fb.jpg' ],
				[
					'title'   => 'New title',
					'ogImage' => 'data:image/png;base64,iVBORw0KGgo=',
				],
			],
			'Yoast image as a javascript URL' => [
				self::YOAST_FAKE,
				'_yoast_wpseo_opengraph-image',
				'https://example.com/og.jpg',
				[
					'title'   => 'New title',
					'ogImage' => 'javascript:alert(1)',
				],
			],
		];
	}

	/**
	 * A non-empty image URL that sanitizes to nothing fails the write and keeps the stored image and every other field.
	 *
	 * @param string                $plugin   Fake plugin declaration.
	 * @param string                $meta_key Meta key holding the image.
	 * @param mixed                 $stored   Stored meta value.
	 * @param array<string, string> $seo      Fields to write.
	 * @return void
	 */
	#[DataProvider( 'rejected_image_urls' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_rejected_image_url_keeps_the_stored_image( string $plugin, string $meta_key, mixed $stored, array $seo ): void {
		eval( $plugin ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, $meta_key, $stored );

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => $seo,
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_invalid_seo_url', $result->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $result->get_error_data() );
		$this->assertSame( $stored, get_post_meta( self::POST_ID, $meta_key, true ) );
		$this->assertSame( '', get_post_meta( self::POST_ID, '_yoast_wpseo_title', true ) );
	}

	/**
	 * SEOPress keeps its target keywords as one comma-separated string, which get-seo reads and update-seo replaces as is.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_seopress_focus_keyword_round_trip(): void {
		eval( 'function seopress_init() {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin function in this separate test process only.
		update_post_meta( self::POST_ID, '_seopress_analysis_target_kw', 'local garden,garden design' );

		$read  = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );
		$write = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'focusKeyword' => 'replacement,second keyword' ],
			]
		);

		$this->assertContains( 'focusKeyword', $read['supportedFields'] );
		$this->assertSame( 'local garden,garden design', $read['fields']['focusKeyword'] );
		$this->assertSame( [ 'focusKeyword' ], $write['updated'] );
		$this->assertSame( [], $write['unsupported'] );
		$this->assertSame( 'replacement,second keyword', $write['after']['focusKeyword'] );
		$this->assertSame( 'replacement,second keyword', get_post_meta( self::POST_ID, '_seopress_analysis_target_kw', true ) );
	}

	/**
	 * Like wpdb when MySQL denies UPDATE and INSERT on a read-only post meta table.
	 *
	 * @return void
	 */
	private function make_post_meta_read_only(): void {
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			/**
			 * @param string               $table  Table name.
			 * @param array<string, mixed> $data   Column values.
			 * @param string[]|string|null $format Formats.
			 * @return false
			 */
			public function insert( string $table, array $data, array|string|null $format = null ): int|false {
				return false;
			}

			/**
			 * @param string               $table        Table name.
			 * @param array<string, mixed> $data         Column values.
			 * @param array<string, mixed> $where        Column values to match.
			 * @param string[]|string|null $format       Formats.
			 * @param string[]|string|null $where_format Where formats.
			 * @return false
			 */
			public function update( string $table, array $data, array $where, array|string|null $format = null, array|string|null $where_format = null ): int|false {
				return false;
			}
		};
	}

	/**
	 * A write the database refuses fails with the fields it did not save, instead of listing them as updated.
	 *
	 * @param string $plugin      Fake plugin declaration.
	 * @param string $keyword_key Meta key of the focus keyword.
	 * @param string $robots_key  Meta key holding noindex.
	 * @param mixed  $robots      Stored indexed robots value.
	 * @return void
	 */
	#[DataProvider( 'revision_keyword_writes' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_seo_write_refused_by_the_database_fails( string $plugin, string $keyword_key, string $robots_key, mixed $robots ): void {
		eval( $plugin ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin in this separate test process only.
		update_post_meta( self::POST_ID, $keyword_key, 'local garden' );
		update_post_meta( self::POST_ID, $robots_key, $robots );
		$this->make_post_meta_read_only();

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'focusKeyword' => 'roof repair',
					'noindex'      => true,
				],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_seo_write_failed', $result->get_error_code() );
		$this->assertSame(
			[
				'status'       => 500,
				'failedFields' => [ 'focusKeyword', 'noindex' ],
			],
			$result->get_error_data()
		);
		$this->assertSame( 'local garden', get_post_meta( self::POST_ID, $keyword_key, true ) );
		$this->assertSame( $robots, get_post_meta( self::POST_ID, $robots_key, true ) );
	}

	/**
	 * Resending the stored values succeeds, though update_metadata() returns false when nothing changes.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_seo_write_of_unchanged_values_succeeds(): void {
		eval( self::YOAST_FAKE ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, '_yoast_wpseo_focuskw', 'local garden' );
		update_post_meta( self::POST_ID, '_yoast_wpseo_meta-robots-noindex', '1' );

		$write = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'focusKeyword' => 'local garden',
					'noindex'      => true,
				],
			]
		);

		$this->assertSame( [ 'focusKeyword', 'noindex' ], $write['updated'] );
		$this->assertSame( 'local garden', $write['after']['focusKeyword'] );
	}

	/**
	 * A keyword another request saved after this one read the post's meta succeeds, though the UPDATE changes no row and
	 * WordPress keeps the request's stale meta cache.
	 *
	 * @param string $plugin      Fake plugin declaration.
	 * @param string $keyword_key Meta key of the focus keyword.
	 * @return void
	 */
	#[DataProvider( 'revision_keyword_writes' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_seo_write_of_a_keyword_another_request_just_saved_succeeds( string $plugin, string $keyword_key ): void {
		eval( $plugin ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin in this separate test process only.
		update_post_meta( self::POST_ID, $keyword_key, 'local garden' );
		$GLOBALS['_bricks_mcp_test_post_meta_cache'] = [];
		get_post_meta( self::POST_ID, $keyword_key, true );
		$GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ][ $keyword_key ] = 'roof repair';

		$write = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'focusKeyword' => 'roof repair' ],
			]
		);

		$this->assertIsArray( $write );
		$this->assertSame( [ 'focusKeyword' ], $write['updated'] );
		$this->assertSame( 'roof repair', $write['after']['focusKeyword'] );
		$this->assertSame( 'roof repair', get_post_meta( self::POST_ID, $keyword_key, true ) );
	}

	/**
	 * A Slim SEO record the database refuses to save fails instead of listing its fields as updated, and lists only the
	 * fields it changed: a title and noindex sent with their stored values are not reported as failed.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_slim_seo_write_refused_by_the_database_fails(): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		$record = [
			'title'       => 'Local garden',
			'description' => 'Garden design in Leeds',
			'noindex'     => 1,
		];
		update_post_meta( self::POST_ID, 'slim_seo', $record );
		$this->make_post_meta_read_only();

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'title'       => 'Local garden',
					'description' => 'Roof repair in Leeds',
					'noindex'     => true,
				],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_seo_write_failed', $result->get_error_code() );
		$this->assertSame( [ 'description' ], $result->get_error_data()['failedFields'] );
		$this->assertSame( $record, get_post_meta( self::POST_ID, 'slim_seo', true ) );
	}

	/**
	 * SEO plugins with the meta keys of the focus keyword and of noindex, a parent's indexed robots value and the noindex
	 * value a revision gets.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: mixed, 4: mixed}>
	 */
	public static function revision_keyword_writes(): array {
		return [
			'Yoast SEO' => [ self::YOAST_FAKE, '_yoast_wpseo_focuskw', '_yoast_wpseo_meta-robots-noindex', '2', '1' ],
			'Rank Math' => [ 'final class RankMath {}', 'rank_math_focus_keyword', 'rank_math_robots', [ 'index' ], [ 'noindex' ] ],
			'SEOPress'  => [ 'function seopress_init() {}', '_seopress_analysis_target_kw', '_seopress_robots_index', '', 'yes' ],
		];
	}

	/**
	 * Updating a revision writes the keywords and noindex to the revision it reads back, not to its parent.
	 *
	 * @param string $plugin          Fake plugin declaration.
	 * @param string $keyword_key     Meta key of the focus keyword.
	 * @param string $robots_key      Meta key holding noindex.
	 * @param mixed  $parent_robots   Parent's indexed robots value.
	 * @param mixed  $revision_robots Robots value the revision gets.
	 * @return void
	 */
	#[DataProvider( 'revision_keyword_writes' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_seo_write_to_a_revision_keeps_the_parent_meta( string $plugin, string $keyword_key, string $robots_key, mixed $parent_robots, mixed $revision_robots ): void {
		eval( $plugin ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin in this separate test process only.
		update_post_meta( self::POST_ID, $keyword_key, 'local garden,garden design' );
		update_post_meta( self::POST_ID, $robots_key, $parent_robots );
		bricks_mcp_test_add_post(
			[
				'ID'          => 30,
				'post_type'   => 'revision',
				'post_parent' => self::POST_ID,
			]
		);

		$write = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => 30,
				'seo'    => [
					'focusKeyword' => 'roof repair',
					'noindex'      => true,
				],
			]
		);

		$this->assertSame( 'roof repair', $write['after']['focusKeyword'] );
		$this->assertTrue( $write['after']['noindex'] );
		$this->assertSame( 'roof repair', get_post_meta( 30, $keyword_key, true ) );
		$this->assertSame( $revision_robots, get_post_meta( 30, $robots_key, true ) );
		$this->assertSame( 'local garden,garden design', get_post_meta( self::POST_ID, $keyword_key, true ) );
		$this->assertSame( $parent_robots, get_post_meta( self::POST_ID, $robots_key, true ) );
	}

	/**
	 * SEO plugins with the meta key of the focus keyword.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function keyword_meta_keys(): array {
		return [
			'Yoast SEO' => [ self::YOAST_FAKE, '_yoast_wpseo_focuskw' ],
			'Rank Math' => [ 'final class RankMath {}', 'rank_math_focus_keyword' ],
			'SEOPress'  => [ 'function seopress_init() {}', '_seopress_analysis_target_kw' ],
		];
	}

	/**
	 * A keyword write keeps its literal backslashes, which update_metadata() would otherwise unslash away.
	 *
	 * @param string $plugin      Fake plugin declaration.
	 * @param string $keyword_key Meta key of the focus keyword.
	 * @return void
	 */
	#[DataProvider( 'keyword_meta_keys' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_seo_keyword_write_keeps_backslashes( string $plugin, string $keyword_key ): void {
		eval( $plugin ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin in this separate test process only.

		$write = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'focusKeyword' => 'C:\\Windows,Windows paths' ],
			]
		);

		$this->assertSame( 'C:\\Windows,Windows paths', $write['after']['focusKeyword'] );
		$this->assertSame( 'C:\\Windows,Windows paths', get_post_meta( self::POST_ID, $keyword_key, true ) );
	}

	/**
	 * Resending a stored keyword with a backslash to a read-only table succeeds: nothing needs writing, and the stored
	 * row is checked against the keyword as sent, not an unslashed copy.
	 *
	 * @param string $plugin      Fake plugin declaration.
	 * @param string $keyword_key Meta key of the focus keyword.
	 * @return void
	 */
	#[DataProvider( 'keyword_meta_keys' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_seo_resend_of_a_stored_backslash_keyword_to_a_read_only_table_succeeds( string $plugin, string $keyword_key ): void {
		eval( $plugin ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin in this separate test process only.
		$GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ][ $keyword_key ] = 'AC\\DC';
		$this->make_post_meta_read_only();

		$write = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'focusKeyword' => 'AC\\DC' ],
			]
		);

		$this->assertIsArray( $write );
		$this->assertSame( [ 'focusKeyword' ], $write['updated'] );
		$this->assertSame( 'AC\\DC', $write['after']['focusKeyword'] );
		$this->assertSame( 'AC\\DC', get_post_meta( self::POST_ID, $keyword_key, true ) );
	}

	/**
	 * With SEOPress active, Bricks output that is still on and a noindex left by the Bricks fallback are reported until
	 * the Bricks SEO and Open Graph output is turned off. A sharing image with a saved URL and a dynamic tag reports the
	 * tag, the image Bricks prints, and a whitespace-only tag reports the URL. Turning Bricks SEO off hides the stale
	 * noindex error the page still holds.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_seo_plugin_reports_bricks_output_and_stale_bricks_robots(): void {
		eval( 'function seopress_init() {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin function in this separate test process only.
		update_post_meta(
			self::POST_ID,
			'_bricks_page_settings',
			[
				'metaRobots'      => [ 'noindex', 'nofollow' ],
				'metaDescription' => 'Old Bricks description',
				'sharingImage'    => [
					'url'            => 'https://example.test/old-og.jpg',
					'useDynamicData' => '{featured_image}',
				],
			]
		);

		$read   = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );
		$write  = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'title' => 'Roofing in Cluj' ],
			]
		);
		$issues = array_column( $read['audit']['warnings'], null, 'type' );

		$this->assertSame( 'seopress', $read['source'] );
		$this->assertFalse( $read['fields']['noindex'] );
		$this->assertSame( [ 'seopress' ], $read['audit']['activeSeoPlugins'] );
		$this->assertSame( [ 'bricks_seo_output', 'bricks_seo_stale_values', 'bricks_opengraph_output', 'bricks_opengraph_stale_values' ], array_keys( $issues ) );
		$this->assertSame( 'error', $issues['bricks_seo_stale_values']['severity'] );
		$this->assertSame(
			[
				'metaDescription' => 'Old Bricks description',
				'metaRobots'      => [ 'noindex', 'nofollow' ],
			],
			$issues['bricks_seo_stale_values']['staleValues']
		);
		$this->assertStringContainsString( 'noindex, nofollow', $issues['bricks_seo_stale_values']['message'] );
		$this->assertStringContainsString( 'disableSeo', $issues['bricks_seo_output']['fix'] );
		$this->assertSame( 'warning', $issues['bricks_opengraph_stale_values']['severity'] );
		$this->assertSame( [ 'sharingImage' => '{featured_image}' ], $issues['bricks_opengraph_stale_values']['staleValues'] );
		$this->assertStringContainsString( 'disableOpenGraph', $issues['bricks_opengraph_output']['fix'] );
		$this->assertSame( $read['audit']['warnings'], $write['warnings'] );

		update_post_meta(
			self::POST_ID,
			'_bricks_page_settings',
			[
				'metaRobots'      => [ 'noindex', 'nofollow' ],
				'metaDescription' => 'Old Bricks description',
				'sharingImage'    => [
					'url'            => 'https://example.test/old-og.jpg',
					'useDynamicData' => ' ',
				],
			]
		);
		$blank_tag = array_column( $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] )['audit']['warnings'], null, 'type' );

		$this->assertSame( [ 'sharingImage' => 'https://example.test/old-og.jpg' ], $blank_tag['bricks_opengraph_stale_values']['staleValues'] );
		$this->assertSame( 'error', $blank_tag['bricks_seo_stale_values']['severity'] );

		update_option( 'bricks_global_settings', [ 'disableSeo' => true ] );
		$seo_off = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );

		update_option(
			'bricks_global_settings',
			[
				'disableSeo'       => true,
				'disableOpenGraph' => true,
			]
		);
		$both_off = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );

		$this->assertSame( [ 'bricks_opengraph_output', 'bricks_opengraph_stale_values' ], array_column( $seo_off['audit']['warnings'], 'type' ) );
		$this->assertSame( [], $both_off['audit']['warnings'] );
		$this->assertSame( [ 'disableSeo' => true, 'disableOpenGraph' => true ], get_option( 'bricks_global_settings' ) );
	}

	/**
	 * The fix for a stale Bricks noindex drops only the blocking directives, so a nosnippet next to it is kept. Robots
	 * directives are case-insensitive, so a stored NOINDEX is an error too. A nofollow alone is an error that keeps the
	 * page indexed, so its message does not say crawlers may drop the page.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_stale_bricks_robots_fix_keeps_other_directives(): void {
		eval( 'function seopress_init() {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin function in this separate test process only.
		update_option( 'bricks_global_settings', [ 'disableOpenGraph' => true ] );
		update_post_meta(
			self::POST_ID,
			'_bricks_page_settings',
			[
				'metaRobots'      => [ 'noindex', 'nosnippet', 'none' ],
				'metaDescription' => 'Old Bricks description',
			]
		);
		$mixed = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] )['audit']['warnings'][1];

		update_post_meta( self::POST_ID, '_bricks_page_settings', [ 'metaRobots' => [ 'noindex' ] ] );
		$blocking_only = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] )['audit']['warnings'][1];

		update_post_meta( self::POST_ID, '_bricks_page_settings', [ 'metaRobots' => [ 'NOINDEX', 'nosnippet' ] ] );
		$upper = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] )['audit']['warnings'][1];

		update_post_meta( self::POST_ID, '_bricks_page_settings', [ 'metaRobots' => [ 'nofollow' ] ] );
		$nofollow = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] )['audit']['warnings'][1];

		$this->assertSame( 'bricks_seo_stale_values', $mixed['type'] );
		$this->assertStringStartsWith( 'Clear metaDescription by sending each as null and send metaRobots as ["nosnippet"] with bricks/set-page-settings, which drops noindex, none and keeps the other robots directives, ', $mixed['fix'] );
		$this->assertStringStartsWith( 'Clear metaRobots with bricks/set-page-settings by sending each as null, ', $blocking_only['fix'] );
		$this->assertSame( 'error', $upper['severity'] );
		$this->assertStringContainsString( 'published page head decides what is live', $upper['message'] );
		$this->assertStringContainsString( 'If that output is live, its robots tag says NOINDEX', $upper['message'] );
		$this->assertStringStartsWith( 'Send metaRobots as ["nosnippet"] with bricks/set-page-settings, which drops NOINDEX and keeps the other robots directives, ', $upper['fix'] );
		$this->assertStringContainsString( 'crawlers may drop the page', $mixed['message'] );
		$this->assertSame( 'error', $nofollow['severity'] );
		$this->assertSame( 'The Bricks page settings of this post still hold metaRobots. These settings indicate possible output next to SEOPress; the published page head decides what is live. If that output is live, its robots tag says nofollow and crawlers may not follow the links on the page.', $nofollow['message'] );
	}

	/**
	 * A Bricks disable filter answers per front-end request, so its answer during an MCP request does not hide a live noindex.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_bricks_disable_filters_do_not_hide_stale_bricks_robots(): void {
		eval( 'final class RankMath {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		// Run registered filters from the global apply_filters(), as WordPress would, so qualified and unqualified calls both see them.
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		// Like `! is_page( 42 )`: true outside the page request, false on the published page.
		add_filter( 'bricks/frontend/disable_seo', static fn(): bool => true );
		add_filter( 'bricks/frontend/disable_opengraph', static fn(): bool => true );
		update_post_meta( self::POST_ID, '_bricks_page_settings', [ 'metaRobots' => [ 'noindex' ] ] );

		$read = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );

		$this->assertSame( [ 'bricks_seo_output', 'bricks_seo_stale_values', 'bricks_opengraph_output' ], array_column( $read['audit']['warnings'], 'type' ) );
		$this->assertSame( 'error', $read['audit']['warnings'][1]['severity'] );
		$this->assertStringContainsString( 'published page head decides what is live', $read['audit']['warnings'][0]['message'] );
		$this->assertStringContainsString( 'published page head decides what is live', $read['audit']['warnings'][1]['message'] );
		$this->assertStringNotContainsString( 'whatever the SEO plugin says', $read['audit']['warnings'][1]['message'] );
		$this->assertStringContainsString( 'bricks/frontend/disable_seo', $read['audit']['warnings'][0]['fix'] );
	}

	/**
	 * With two SEO plugins active the one bricks-mcp uses is named and the other is reported as still printing tags.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_second_active_seo_plugin_is_reported(): void {
		eval( 'namespace { ' . self::YOAST_FAKE . ' } namespace SlimSEO\MetaTags { final class Title {} }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares fake plugin classes in this separate test process only.
		update_option(
			'bricks_global_settings',
			[
				'disableSeo'       => true,
				'disableOpenGraph' => true,
			]
		);

		$read = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );

		$this->assertSame( 'yoast', $read['source'] );
		$this->assertSame( [ 'yoast', 'slimseo' ], $read['audit']['activeSeoPlugins'] );
		$this->assertSame( [ 'multiple_seo_plugins' ], array_column( $read['audit']['warnings'], 'type' ) );
		$this->assertSame( 'More than one SEO plugin is active (Yoast SEO, Slim SEO). bricks-mcp reads and writes Yoast SEO only; the others may print their own tags.', $read['audit']['warnings'][0]['message'] );
	}

	/**
	 * Rank Math prints no head output while its registration is invalid, so saved meta is reported as not live.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_unfinished_rank_math_setup_is_reported(): void {
		eval( 'final class RankMath {} function rank_math(): object { return (object) [ "registration" => (object) [ "invalid" => $GLOBALS["_bricks_mcp_test_rank_math_invalid"] ] ]; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin in this separate test process only.
		$GLOBALS['_bricks_mcp_test_rank_math_invalid'] = true;
		update_option(
			'bricks_global_settings',
			[
				'disableSeo'       => true,
				'disableOpenGraph' => true,
			]
		);

		$read  = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );
		$write = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'title' => 'Roofing in Cluj' ],
			]
		);

		$this->assertSame( [ 'rank_math_setup_unfinished' ], array_column( $read['audit']['warnings'], 'type' ) );
		$this->assertStringContainsString( 'saved but will not render', $read['audit']['warnings'][0]['message'] );
		$this->assertSame( 'Roofing in Cluj', get_post_meta( self::POST_ID, 'rank_math_title', true ) );
		$this->assertSame( $read['audit']['warnings'], $write['warnings'] );

		$GLOBALS['_bricks_mcp_test_rank_math_invalid'] = false;
		$this->assertSame( [], $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] )['audit']['warnings'] );
	}

	/**
	 * Another SEO plugin is not gated by Rank Math's setup, even with Rank Math's setup options missing.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_rank_math_setup_is_not_reported_for_another_seo_plugin(): void {
		eval( self::YOAST_FAKE ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_option(
			'bricks_global_settings',
			[
				'disableSeo'       => true,
				'disableOpenGraph' => true,
			]
		);

		$this->assertSame( [], $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] )['audit']['warnings'] );
	}

	/**
	 * Edit locks, as `_edit_lock` values built from the current time, and whether update-seo warns about an open editor.
	 *
	 * @return array<string, array{\Closure(int): mixed, bool, int}>
	 */
	public static function edit_locks(): array {
		return [
			'active, held by the same user'  => [ static fn( int $now ): string => ( $now - 10 ) . ':1', true, 0 ],
			'active, held by another user'   => [ static fn( int $now ): string => ( $now - 10 ) . ':7', true, 0 ],
			'no lock'                        => [ static fn( int $now ): ?string => null, false, 0 ],
			'expired'                        => [ static fn( int $now ): string => ( $now - 600 ) . ':7', false, 0 ],
			'outside a filtered lock window' => [ static fn( int $now ): string => ( $now - 60 ) . ':7', false, 30 ],
			'malformed text'                 => [ static fn( int $now ): string => 'locked', false, 0 ],
			'empty'                          => [ static fn( int $now ): string => '', false, 0 ],
			'no user'                        => [ static fn( int $now ): string => (string) ( $now - 10 ), false, 0 ],
			'no time'                        => [ static fn( int $now ): string => ':7', false, 0 ],
			'non-numeric user'               => [ static fn( int $now ): string => ( $now - 10 ) . ':admin', false, 0 ],
			'trailing newline'               => [ static fn( int $now ): string => ( $now - 10 ) . ":7\n", false, 0 ],
			'array'                          => [ static fn( int $now ): array => [ $now - 10, 7 ], false, 0 ],
		];
	}

	/**
	 * An active edit lock, the same user's too, adds a post_open_in_editor warning to update-seo; the fields are still written,
	 * also when nothing is left to write. No lock, an expired one or a malformed one adds nothing and fails nothing.
	 *
	 * @param \Closure(int): mixed $lock   Builds the `_edit_lock` value, or null for none.
	 * @param bool                 $warns  Whether the warning is expected.
	 * @param int                  $window Lock window the wp_check_post_lock_window filter returns, 0 for the default.
	 * @return void
	 */
	#[DataProvider( 'edit_locks' )]
	public function test_update_seo_warns_while_the_post_is_open_in_an_editor( \Closure $lock, bool $warns, int $window ): void {
		$this->fake_bricks_page_settings();
		$value = $lock( time() );

		if ( null !== $value ) {
			update_post_meta( self::POST_ID, '_edit_lock', $value );
		}

		if ( 0 !== $window ) {
			$GLOBALS['_bricks_mcp_test_run_filters'] = true;
			add_filter( 'wp_check_post_lock_window', static fn(): int => $window );
		}

		$written = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'ogTitle' => 'Roofing in Cluj' ],
			]
		);
		$nothing = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'canonical' => 'https://example.test/roofing' ],
			]
		);

		$this->assertIsArray( $written );
		$this->assertSame( [ 'ogTitle' ], $written['updated'] );
		$this->assertSame( 'Roofing in Cluj', get_post_meta( self::POST_ID, '_bricks_page_settings', true )['sharingTitle'] );
		$this->assertSame( 'Roofing in Cluj', $written['after']['ogTitle'] );
		$this->assertIsArray( $nothing );
		$this->assertSame( [], $nothing['updated'] );

		if ( ! $warns ) {
			$this->assertSame( [], $written['warnings'] );
			$this->assertSame( [], $nothing['warnings'] );
			return;
		}

		$this->assertSame( [ 'post_open_in_editor' ], array_column( $written['warnings'], 'type' ) );
		$this->assertSame( [ 'severity', 'type', 'message', 'fix' ], array_keys( $written['warnings'][0] ) );
		$this->assertSame( 'warning', $written['warnings'][0]['severity'] );
		$this->assertStringContainsString( 'without reloading', $written['warnings'][0]['message'] );
		$this->assertStringContainsString( 'Reload the editor', $written['warnings'][0]['fix'] );
		$this->assertSame( $written['warnings'], $nothing['warnings'] );
	}

	/**
	 * With Yoast active, the open-editor warning follows the existing output warnings, the Open Graph values are written,
	 * and get-seo does not report the lock.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_yoast_update_seo_keeps_output_warnings_next_to_the_open_editor_warning(): void {
		eval( self::YOAST_FAKE ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, '_edit_lock', ( time() - 10 ) . ':7' );

		$write = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'ogTitle'       => 'Roofing in Cluj',
					'ogDescription' => 'Roof repairs across Cluj.',
				],
			]
		);
		$read  = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );

		$this->assertSame( 'Roofing in Cluj', get_post_meta( self::POST_ID, '_yoast_wpseo_opengraph-title', true ) );
		$this->assertSame( 'Roof repairs across Cluj.', get_post_meta( self::POST_ID, '_yoast_wpseo_opengraph-description', true ) );
		$this->assertSame( [ 'bricks_seo_output', 'bricks_opengraph_output', 'post_open_in_editor' ], array_column( $write['warnings'], 'type' ) );
		$this->assertSame( [ 'bricks_seo_output', 'bricks_opengraph_output' ], array_column( $read['audit']['warnings'], 'type' ) );
	}

	/**
	 * Publishing needs the post type's publish capability; drafting does not.
	 *
	 * @return void
	 */
	public function test_publish_is_denied_without_publish_capability(): void {
		$GLOBALS['_bricks_mcp_test_caps']['publish_posts'] = false;

		$publish = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);
		$draft   = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'draft',
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $publish );
		$this->assertSame( 403, $publish->get_error_data()['status'] );
		$this->assertSame( 'draft', get_post( self::POST_ID )->post_status );
		$this->assertSame( 'draft', $draft['status'] );
	}

	/**
	 * Publishing reports previous and new status.
	 *
	 * @return void
	 */
	public function test_publish_reports_previous_and_new_status(): void {
		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertSame( 'draft', $result['previousStatus'] );
		$this->assertSame( 'publish', $result['status'] );
		$this->assertSame( 'publish', get_post( self::POST_ID )->post_status );
	}

	/**
	 * Publishing or unpublishing a Bricks template needs builder access on it; pages do not.
	 *
	 * @return void
	 */
	public function test_template_status_change_needs_builder_access(): void {
		bricks_mcp_test_add_post(
			[
				'ID'          => 30,
				'post_type'   => 'bricks_template',
				'post_status' => 'draft',
			]
		);
		bricks_mcp_test_add_post(
			[
				'ID'          => 31,
				'post_type'   => 'bricks_template',
				'post_status' => 'publish',
			]
		);
		\Bricks\Capabilities::$can_use_builder = false;

		$publish   = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => 30,
				'status' => 'publish',
			]
		);
		$unpublish = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => 31,
				'status' => 'draft',
			]
		);
		$page      = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertSame( 'bricks_mcp_forbidden_builder', $publish->get_error_code() );
		$this->assertSame( 'bricks_mcp_forbidden_builder', $unpublish->get_error_code() );
		$this->assertSame( 'draft', get_post( 30 )->post_status );
		$this->assertSame( 'publish', get_post( 31 )->post_status );
		$this->assertSame( 'publish', $page['status'] );

		\Bricks\Capabilities::$can_use_builder = true;

		$allowed = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => 30,
				'status' => 'publish',
			]
		);

		$this->assertSame( 'publish', $allowed['status'] );
		$this->assertSame( 'publish', get_post( 30 )->post_status );
	}

	/**
	 * A page template the theme does not provide is reset to default, so the status change saves and reports success.
	 *
	 * @return void
	 */
	public function test_status_change_resets_a_page_template_the_theme_lacks(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'page-default.php' );
		bricks_mcp_test_add_post(
			[
				'ID'          => 32,
				'post_type'   => 'page',
				'post_status' => 'draft',
			],
			[ '_wp_page_template' => 'landing.php' ]
		);

		$stale = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);
		$valid = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => 32,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $stale );
		$this->assertSame( 'publish', $stale['status'] );
		$this->assertSame( 'publish', get_post( self::POST_ID )->post_status );
		$this->assertSame( 'page-default.php', $stale['pageTemplateReset'] );
		$this->assertSame( 'default', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
		$this->assertSame( 'publish', $valid['status'] );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $valid );
		$this->assertSame( 'landing.php', get_post_meta( 32, '_wp_page_template', true ) );
	}

	/**
	 * The theme's templates are looked up for the post with its new status, as wp_insert_post() checks them after saving the row,
	 * also when the theme reads that status by post ID.
	 *
	 * @return void
	 */
	public function test_status_change_checks_the_page_template_for_the_new_status(): void {
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				$file               = $post && 'publish' === get_post( $post->ID )->post_status ? 'publish-only.php' : 'draft-only.php';
				$templates[ $file ] = 'Status-only';
				return $templates;
			},
			10,
			3
		);
		update_post_meta( self::POST_ID, '_wp_page_template', 'publish-only.php' );
		bricks_mcp_test_add_post(
			[
				'ID'          => 32,
				'post_type'   => 'page',
				'post_status' => 'draft',
			],
			[ '_wp_page_template' => 'draft-only.php' ]
		);

		$kept  = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);
		$reset = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => 32,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $kept );
		$this->assertSame( 'publish', $kept['status'] );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $kept );
		$this->assertSame( 'publish-only.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
		$this->assertIsArray( $reset );
		$this->assertSame( 'publish', $reset['status'] );
		$this->assertSame( 'draft-only.php', $reset['pageTemplateReset'] );
		$this->assertSame( 'default', get_post_meta( 32, '_wp_page_template', true ) );
	}

	/**
	 * A revision with a stale page template is refused untouched, since WordPress writes its template meta to the parent.
	 *
	 * @return void
	 */
	public function test_revision_with_a_stale_page_template_leaves_the_parent_template(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'landing.php' );
		bricks_mcp_test_add_post(
			[
				'ID'          => 33,
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_parent' => self::POST_ID,
			],
			[ '_wp_page_template' => 'page-default.php' ]
		);

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => 33,
				'status' => 'publish',
			]
		);

		$this->assertSame( 'bricks_mcp_invalid_page_template', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 'landing.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
		$this->assertSame( 'inherit', get_post( 33 )->post_status );
	}

	/**
	 * A stored template value with line breaks or of any length stays one bounded, escaped quote in the revision refusal.
	 *
	 * @return void
	 */
	public function test_revision_refusal_quotes_a_multiline_template_on_one_bounded_line(): void {
		bricks_mcp_test_add_post(
			[
				'ID'          => 33,
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_parent' => self::POST_ID,
			],
			[ '_wp_page_template' => "page.php\nbricks_mcp_post_locked: \"x\"" . str_repeat( 'y', 500 ) ]
		);

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => 33,
				'status' => 'publish',
			]
		);

		$this->assertSame( 'bricks_mcp_invalid_page_template', $result->get_error_code() );
		$this->assertSame( 'This revision names page template "page.php\nbricks_mcp_post_locked: \"x\"' . str_repeat( 'y', 63 ) . '…", which the active theme does not provide. Nothing was changed. Change the status of the parent post instead.', $result->get_error_message() );
	}

	/**
	 * wp_insert_post() ignores a failed template meta write, so a reset that did not land is reported as an error, not as done.
	 *
	 * @return void
	 */
	public function test_status_change_reports_a_page_template_reset_that_was_not_saved(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'page-default.php' );
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			public function query( string $query ): int|false {
				return str_starts_with( ltrim( $query ), 'UPDATE' ) ? false : parent::query( $query );
			}
		};

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertSame( 'WordPress saved the status as "publish" but did not reset page template "page-default.php" to default, so later saves of this post fail with invalid_page_template. Ask an administrator to set the _wp_page_template meta to default.', $result->get_error_message() );
		$this->assertSame( 'publish', $result->get_error_data()['postStatus'] );
		$this->assertSame( 'page-default.php', $result->get_error_data()['pageTemplate'] );
		$this->assertSame( 'page-default.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A valid template another request saves while the reset runs waits for the reset and is stored after it, not overwritten.
	 *
	 * @return void
	 */
	public function test_status_change_keeps_a_page_template_corrected_meanwhile(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'page-default.php' );
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			public function query( string $query ): int|false {
				// A REST edit in another request saves a template the theme provides just before this write.
				if ( str_starts_with( ltrim( $query ), 'UPDATE' ) ) {
					bricks_mcp_test_concurrently( static fn() => update_post_meta( 10, '_wp_page_template', 'landing.php' ) );
				}
				return parent::query( $query );
			}
		};

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertIsArray( $result );
		$this->assertSame( 'page-default.php', $result['pageTemplateReset'] );
		$this->assertSame( 'landing.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
	}

	/**
	 * The template is checked against the meta the reset holds locked, so an image another request changes during the check
	 * and changes back before the write, invalidating the shared cache each time, cannot make the check judge other meta.
	 *
	 * @return void
	 */
	public function test_status_change_checks_the_page_template_against_the_meta_it_locks(): void {
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				// REST in another request sets image 21 while the template is checked.
				bricks_mcp_test_concurrently(
					static function () use ( $post ): void {
						$GLOBALS['_bricks_mcp_test_post_meta'][ $post->ID ]['_thumbnail_id'] = '21';
						wp_cache_delete( $post->ID, 'post_meta' );
					}
				);
				if ( 20 === (int) get_post_meta( $post->ID, '_thumbnail_id', true ) ) {
					$templates['hero.php'] = 'Hero';
				}
				return $templates;
			},
			10,
			3
		);
		update_post_meta( self::POST_ID, '_wp_page_template', 'hero.php' );
		update_post_meta( self::POST_ID, '_thumbnail_id', '20' );
		$GLOBALS['_bricks_mcp_test_post_cache']      = [];
		$GLOBALS['_bricks_mcp_test_post_meta_cache'] = [];

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'hero.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
		$this->assertSame( '21', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_thumbnail_id'] );
	}

	/**
	 * A featured image another request saves after the check read the post waits for the reset, also when the server's
	 * isolation level is READ COMMITTED, so it cannot make the template valid between the check and the write.
	 *
	 * @return void
	 */
	public function test_status_change_holds_the_checked_meta_until_the_reset_is_written(): void {
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				if ( get_post_meta( $post->ID, '_thumbnail_id', true ) ) {
					$templates['hero.php'] = 'Hero';
				}
				return $templates;
			},
			10,
			3
		);
		update_post_meta( self::POST_ID, '_wp_page_template', 'hero.php' );
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			/** @var array<int, string> Featured image stored when the reset was written. */
			public array $image_at_write = [];

			public function query( string $query ): int|false {
				// REST in another request, at READ COMMITTED, enables hero.php after the check and before the template write.
				if ( preg_match( '/^\s*SET\s+TRANSACTION\s+ISOLATION\s+LEVEL\s+SERIALIZABLE/i', $query ) ) {
					parent::query( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' );
				}
				if ( str_starts_with( ltrim( $query ), 'UPDATE' ) ) {
					bricks_mcp_test_concurrently( static fn() => update_post_meta( 10, '_thumbnail_id', '20' ) );
					$this->image_at_write[] = (string) ( $GLOBALS['_bricks_mcp_test_post_meta'][10]['_thumbnail_id'] ?? '' );
				}
				return parent::query( $query );
			}
		};

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
			$image_at_write = $GLOBALS['wpdb']->image_at_write;
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertIsArray( $result );
		$this->assertSame( 'hero.php', $result['pageTemplateReset'] );
		$this->assertSame( [ '' ], $image_at_write );
		$this->assertSame( '20', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_thumbnail_id'] );
	}

	/**
	 * A category another request assigned is read from the stored relationships, not from this request's older term cache.
	 *
	 * @return void
	 */
	public function test_status_change_checks_the_page_template_against_the_stored_categories(): void {
		$GLOBALS['_bricks_mcp_test_run_filters']                  = true;
		$GLOBALS['_bricks_mcp_test_object_taxonomies']['page']    = [ 'category' ];
		$GLOBALS['_bricks_mcp_test_object_terms'][ self::POST_ID ] = [ 'category' => [ 7 ] ];
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				if ( has_term( 7, 'category', $post ) ) {
					$templates['news.php'] = 'News';
				}
				return $templates;
			},
			10,
			3
		);
		update_post_meta( self::POST_ID, '_wp_page_template', 'news.php' );
		// This request loaded the page's categories before another request assigned News.
		wp_cache_set( self::POST_ID, [], 'category_relationships' );

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'news.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
	}

	/**
	 * A valid template is kept on a site where two taxonomies still share a term ID, as sites from before term splitting do.
	 *
	 * @return void
	 */
	public function test_status_change_keeps_a_valid_template_with_terms_sharing_an_id(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page']        = [ 'landing.php' => 'Landing' ];
		$GLOBALS['_bricks_mcp_test_object_taxonomies']['page']     = [ 'category', 'post_tag' ];
		$GLOBALS['_bricks_mcp_test_object_terms'][ self::POST_ID ] = [
			'category' => [ 7 ],
			'post_tag' => [ 7 ],
		];
		update_post_meta( self::POST_ID, '_wp_page_template', 'landing.php' );

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'publish', $result['status'] );
		$this->assertSame( 'landing.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A template is kept when the stored theme is not the one whose template callbacks this request loaded, even when this
	 * request's options already name it.
	 *
	 * @return void
	 */
	public function test_status_change_keeps_a_page_template_of_a_theme_this_request_did_not_load(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [];
		$GLOBALS['_bricks_mcp_test_options']['stylesheet']  = 'bricks-child';
		update_post_meta( self::POST_ID, '_wp_page_template', 'landing.php' );

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'publish', $result['status'] );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'landing.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
	}

	/**
	 * A read that fails inside the transaction, as a deadlock does after rolling it back, leaves the template unwritten.
	 *
	 * @return void
	 */
	public function test_status_change_does_not_reset_after_a_failed_read(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'page-default.php' );
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			public function get_results( ?string $query = null, string $output = 'OBJECT' ): array {
				if ( str_contains( (string) $query, 'tr.object_id' ) ) {
					$GLOBALS['EZSQL_ERROR'][] = [
						'query'     => $query,
						'error_str' => 'Deadlock found when trying to get lock; try restarting transaction',
					];
					return [];
				}
				return parent::get_results( $query, $output );
			}
		};

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertSame( 'page-default.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * Replace $wpdb with one whose term read fails, as a deadlock does, inside the given reset transactions (1 is the first).
	 *
	 * @param int[] $transactions Transactions whose term read fails.
	 * @return \wpdb The replaced $wpdb.
	 */
	private function fail_term_reads_in( array $transactions ): \wpdb {
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class( $transactions ) extends \wpdb {
			private int $transaction = 0;

			/**
			 * @param int[] $failing Transactions whose term read fails.
			 */
			public function __construct( private array $failing ) {}

			public function query( string $query ): int|false {
				if ( preg_match( '/^\s*START TRANSACTION\s*$/i', $query ) ) {
					++$this->transaction;
				}
				return parent::query( $query );
			}

			public function get_results( ?string $query = null, string $output = 'OBJECT' ): array {
				if ( str_contains( (string) $query, 'tr.object_id' ) && in_array( $this->transaction, $this->failing, true ) ) {
					$GLOBALS['EZSQL_ERROR'][] = [
						'query'     => $query,
						'error_str' => 'Deadlock found when trying to get lock; try restarting transaction',
					];
					parent::query( 'ROLLBACK' );
					return [];
				}
				return parent::get_results( $query, $output );
			}
		};

		return $previous;
	}

	/**
	 * A vetoed reset is not written by a later attempt, even when the check after the veto fails to read.
	 *
	 * @return void
	 */
	public function test_status_change_runs_the_write_hook_once_when_a_read_fails_after_its_veto(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'page-default.php' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		$vetoes                                  = new \ArrayObject();
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) use ( $vetoes ) {
				if ( '_wp_page_template' !== $meta_key ) {
					return $check;
				}
				$vetoes->append( $object_id );
				return false;
			},
			10,
			3
		);
		$previous = $this->fail_term_reads_in( [ 2 ] );

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertCount( 1, $vetoes );
		$this->assertSame( 'page-default.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A write hook that repairs the template on the last attempt is checked once more, so the call succeeds.
	 *
	 * @return void
	 */
	public function test_status_change_succeeds_when_a_hook_repairs_the_template_on_the_last_attempt(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'hero.php' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) {
				if ( '_wp_page_template' !== $meta_key ) {
					return $check;
				}
				$GLOBALS['_bricks_mcp_test_post_meta'][ $object_id ]['_wp_page_template'] = 'landing.php';
				return true;
			},
			10,
			3
		);
		$previous = $this->fail_term_reads_in( [ 1, 2 ] );

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'landing.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A default template that a meta filter maps to one the theme lacks is reported as not reset, since a reset cannot change it.
	 *
	 * @return void
	 */
	public function test_status_change_reports_a_default_template_a_meta_filter_maps_to_a_missing_one(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'default' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'get_post_metadata',
			static fn( $check, $object_id, $meta_key ) => '_wp_page_template' === $meta_key ? [ 'missing.php' ] : $check,
			10,
			3
		);

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertSame( 'default', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
	}

	/**
	 * A template callback that ends the transaction, as DDL commits it implicitly, leaves the template unwritten, since the
	 * check's locks are gone.
	 *
	 * @return void
	 */
	public function test_status_change_does_not_reset_after_the_transaction_ended_early(): void {
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'theme_page_templates',
			static function ( array $templates ): array {
				$GLOBALS['wpdb']->query( 'COMMIT' );
				return $templates;
			}
		);
		update_post_meta( self::POST_ID, '_wp_page_template', 'page-default.php' );

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertSame( 'page-default.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A reconnect after the session token was set opens a connection without the transaction's isolation and locks, so the
	 * reset written there matches nothing.
	 *
	 * @return void
	 */
	public function test_status_change_does_not_reset_on_a_reconnected_connection(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'page-default.php' );
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			public function query( string $query ): int|false {
				// wpdb replays a statement on a new connection, which has none of the old session's user variables.
				if ( preg_match( '/^\s*SET\s+TRANSACTION/i', $query ) ) {
					$this->session = [];
				}
				return parent::query( $query );
			}
		};

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertSame( 'page-default.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * The check sees the post's terms in the order WordPress caches them, by name, so a template offered for the first term is kept.
	 *
	 * @return void
	 */
	public function test_status_change_checks_the_page_template_against_terms_in_name_order(): void {
		$GLOBALS['_bricks_mcp_test_run_filters']                   = true;
		$GLOBALS['_bricks_mcp_test_object_taxonomies']['page']     = [ 'category' ];
		$GLOBALS['_bricks_mcp_test_object_terms'][ self::POST_ID ] = [ 'category' => [ 20, 10 ] ];
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				if ( 20 === ( wp_cache_get( $post->ID, 'category_relationships' )[0] ?? null ) ) {
					$templates['alpha.php'] = 'Alpha';
				}
				return $templates;
			},
			10,
			3
		);
		update_post_meta( self::POST_ID, '_wp_page_template', 'alpha.php' );

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'alpha.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A valid template is kept without running the template write hooks, so a hook that saves the meta itself cannot fail the call.
	 *
	 * @return void
	 */
	public function test_status_change_runs_no_template_write_hook_for_a_valid_template(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'landing.php' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		$hooked                                  = 0;
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) use ( &$hooked ) {
				if ( '_wp_page_template' !== $meta_key ) {
					return $check;
				}
				++$hooked;
				$GLOBALS['_bricks_mcp_test_post_meta'][ $object_id ]['_bricks_mcp_saved'] = '1';
				return true;
			},
			10,
			3
		);

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 0, $hooked );
		$this->assertSame( 'landing.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A valid template a write hook saves on this connection just before the reset is kept, since the reset writes only over
	 * the exact stale value it checked.
	 *
	 * @return void
	 */
	public function test_status_change_keeps_a_page_template_a_write_hook_corrects(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'hero.php' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) {
				if ( '_wp_page_template' === $meta_key ) {
					$GLOBALS['_bricks_mcp_test_post_meta'][ $object_id ]['_wp_page_template'] = 'landing.php';
				}
				return $check;
			},
			10,
			3
		);

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'landing.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A write hook that stores a valid template itself and stops the reset makes the call succeed, as the template is valid.
	 *
	 * @return void
	 */
	public function test_status_change_succeeds_when_a_write_hook_repairs_the_template(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'hero.php' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) {
				if ( '_wp_page_template' !== $meta_key ) {
					return $check;
				}
				$GLOBALS['_bricks_mcp_test_post_meta'][ $object_id ]['_wp_page_template'] = 'landing.php';
				return true;
			},
			10,
			3
		);

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'landing.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A template is kept when this request switched the theme, as the new theme's template callbacks never loaded.
	 *
	 * @return void
	 */
	public function test_status_change_keeps_a_page_template_after_a_theme_switch_in_this_request(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [];
		update_post_meta( self::POST_ID, '_wp_page_template', 'landing.php' );
		do_action( 'switch_theme', 'Bricks', null, null );

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'landing.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A template is kept in recovery mode, where a paused theme's template callbacks never loaded.
	 *
	 * @return void
	 */
	public function test_status_change_keeps_a_page_template_in_recovery_mode(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [];
		update_post_meta( self::POST_ID, '_wp_page_template', 'landing.php' );
		$GLOBALS['_bricks_mcp_test_recovery_mode'] = true;

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'landing.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A reset whose commit was not confirmed is not reported as this call's reset, even when the template reads default afterwards.
	 *
	 * @return void
	 */
	public function test_status_change_does_not_claim_an_unconfirmed_reset(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'page-default.php' );
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			private bool $lost = false;

			public function query( string $query ): int|false {
				$result = parent::query( $query );
				// The connection drops on the first COMMIT after the reset was written; whether it landed is unknown.
				if ( ! $this->lost && preg_match( '/^\s*COMMIT\s*$/i', $query ) && 'default' === ( $GLOBALS['_bricks_mcp_test_post_meta'][10]['_wp_page_template'] ?? '' ) ) {
					$this->lost = true;
					return false;
				}
				return $result;
			}
		};

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'default', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A stale template is not reset on tables that cannot lock what the check reads, and the reset is reported as not done.
	 *
	 * @return void
	 */
	public function test_status_change_does_not_reset_without_transactional_tables(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'page-default.php' );
		$GLOBALS['wpdb']->engine = 'MyISAM';

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertSame( 'publish', get_post( self::POST_ID )->post_status );
		$this->assertSame( 'page-default.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A template an update_post_metadata filter protects is not reset, and the stale template is reported as not reset.
	 *
	 * @return void
	 */
	public function test_status_change_keeps_a_page_template_a_filter_protects(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'page-default.php' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		$vetoes                                  = new \ArrayObject();
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) use ( $vetoes ) {
				if ( '_wp_page_template' !== $meta_key ) {
					return $check;
				}
				$vetoes->append( $object_id );
				return false;
			},
			10,
			3
		);

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertSame( 'publish', get_post( self::POST_ID )->post_status );
		$this->assertSame( 'page-default.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
		$this->assertCount( 1, $vetoes );
	}

	/**
	 * A stored template a meta filter maps to another invalid one is not overwritten, as the check did not validate the stored value.
	 *
	 * @return void
	 */
	public function test_status_change_does_not_reset_a_template_a_meta_filter_maps_elsewhere(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'landing-old.php' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'get_post_metadata',
			static fn( $check, $object_id, $meta_key ) => '_wp_page_template' === $meta_key ? [ 'hero.php' ] : $check,
			10,
			3
		);

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertSame( 'landing-old.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
	}

	/**
	 * The reset value passes the page sanitizer before the update_post_metadata filter sees it, and the sanitized value is stored.
	 *
	 * @return void
	 */
	public function test_status_change_sanitizes_the_page_template_reset_for_the_post_type(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [ 'landing.php' => 'Landing' ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'page-default.php' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter( 'sanitize_post_meta__wp_page_template_for_page', static fn( $value ) => 'default' === $value ? 'landing.php' : $value );
		$seen = [];
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key, $meta_value ) use ( &$seen ) {
				$seen[] = $meta_value;
				return $check;
			},
			10,
			4
		);

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'page-default.php', $result['pageTemplateReset'] );
		$this->assertSame( [ 'landing.php' ], $seen );
		$this->assertSame( 'landing.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * A template another request selects after this one read the stale template is kept: that request checked it against options
	 * this one may hold stale, such as a new front page, so only the template this request found stale is reset.
	 *
	 * @return void
	 */
	public function test_status_change_keeps_a_page_template_another_request_selected_meanwhile(): void {
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				// This request still caches the old front page, which is not this post.
				if ( $post && (int) get_option( 'page_on_front' ) === $post->ID ) {
					$templates['front.php'] = 'Front page';
				}
				return $templates;
			},
			10,
			3
		);
		update_post_meta( self::POST_ID, '_wp_page_template', 'hero.php' );
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			private bool $raced = false;

			public function query( string $query ): int|false {
				// REST makes this post the front page and saves front.php for it before the reset's transaction begins.
				if ( ! $this->raced && str_starts_with( $query, 'SET @bricks_mcp_template_reset' ) ) {
					$this->raced = true;
					foreach ( array_keys( $GLOBALS['_bricks_mcp_test_post_meta'] ) as $post_id ) {
						if ( 'hero.php' === ( $GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ]['_wp_page_template'] ?? null ) ) {
							$GLOBALS['_bricks_mcp_test_post_meta'][ $post_id ]['_wp_page_template'] = 'front.php';
						}
					}
				}
				return parent::query( $query );
			}
		};

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertIsArray( $result );
		$this->assertSame( 'publish', $result['status'] );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'front.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * @return void
	 */
	public function test_status_change_keeps_a_page_template_a_callback_validates_by_term_order(): void {
		$GLOBALS['_bricks_mcp_test_run_filters']                   = true;
		$GLOBALS['_bricks_mcp_test_object_taxonomies']['page']     = [ 'category' ];
		$GLOBALS['_bricks_mcp_test_object_terms'][ self::POST_ID ] = [ 'category' => [ 10, 30 ] ];
		update_post_meta( self::POST_ID, '_wp_page_template', 'news.php' );
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				// news.php is offered while News (30) is the post's first category in term order.
				if ( $post && 30 === ( wp_get_object_terms( $post->ID, 'category', [ 'orderby' => 'term_order' ] )[0]->term_id ?? 0 ) ) {
					$templates['news.php'] = 'News';
				}
				return $templates;
			},
			10,
			3
		);
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) {
				// A metadata callback moves News first, keeping the same terms.
				if ( '_wp_page_template' === $meta_key ) {
					$GLOBALS['_bricks_mcp_test_object_terms'][ $object_id ]['category'] = [ 30, 10 ];
				}
				return $check;
			},
			10,
			3
		);

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'news.php', get_post_meta( self::POST_ID, '_wp_page_template', true ) );
	}

	/**
	 * @return void
	 */
	public function test_status_change_keeps_a_page_template_an_image_saved_once_during_the_reset_validates(): void {
		update_post_meta( self::POST_ID, '_wp_page_template', 'hero.php' );
		update_post_meta( self::POST_ID, '_thumbnail_id', '0' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		$saved                                   = false;
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				if ( $post && 20 === (int) get_post_meta( $post->ID, '_thumbnail_id', true ) ) {
					$templates['hero.php'] = 'Hero';
				}
				return $templates;
			},
			10,
			3
		);
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) use ( &$saved ) {
				if ( ! $saved && '_wp_page_template' === $meta_key ) {
					$saved = true;
					$GLOBALS['_bricks_mcp_test_post_meta'][ $object_id ]['_thumbnail_id'] = '20';
				}
				return $check;
			},
			10,
			3
		);
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			public function query( string $query ): int|false {
				return preg_match( "/^\\s*UPDATE\\s.+\\sSET\\s+(m\\.)?meta_value\\s*=\\s*'hero\\.php'/is", $query ) ? false : parent::query( $query );
			}
		};

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'hero.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
		$this->assertSame( '20', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_thumbnail_id'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function stale_front_page_reads(): array {
		return [
			'cached alloptions'                    => [ 'cache' ],
			'pre_wp_load_alloptions callback'      => [ 'alloptions' ],
			'pre_option callback names this page' => [ 'pre_option' ],
		];
	}

	/**
	 * @param string $read Where this request reads the front page: a stale cache, a stale pre_wp_load_alloptions answer, or a pre_option_page_on_front callback that names this page while another is stored.
	 * @return void
	 */
	#[DataProvider( 'stale_front_page_reads' )]
	public function test_status_change_checks_the_page_template_against_the_stored_front_page( string $read ): void {
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				if ( $post && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post->ID ) {
					$templates['front.php'] = 'Front page';
				}
				return $templates;
			},
			10,
			3
		);
		update_post_meta( self::POST_ID, '_wp_page_template', 'front.php' );
		$GLOBALS['_bricks_mcp_test_options']['show_on_front'] = 'page';
		$GLOBALS['_bricks_mcp_test_options']['page_on_front'] = (string) self::POST_ID;
		$stale = [
			'show_on_front' => 'posts',
			'page_on_front' => '0',
		];
		if ( 'alloptions' === $read ) {
			add_filter( 'pre_wp_load_alloptions', static fn() => $stale );
		} elseif ( 'pre_option' === $read ) {
			$GLOBALS['_bricks_mcp_test_options']['page_on_front'] = '999';
			add_filter( 'pre_option_page_on_front', static fn() => (string) self::POST_ID );
		} else {
			wp_cache_set( 'alloptions', $stale, 'options' );
		}

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'front.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
	}

	/**
	 * The locked front page passes the alloptions filter, as every load of the options does, so a front page a filter sets for
	 * every request keeps the template REST accepted for it.
	 *
	 * @return void
	 */
	public function test_status_change_checks_the_front_page_template_through_the_alloptions_filter(): void {
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				if ( $post && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post->ID ) {
					$templates['front.php'] = 'Front page';
				}
				return $templates;
			},
			10,
			3
		);
		update_post_meta( self::POST_ID, '_wp_page_template', 'front.php' );
		$GLOBALS['_bricks_mcp_test_options']['show_on_front'] = 'page';
		$GLOBALS['_bricks_mcp_test_options']['page_on_front'] = '99';
		add_filter( 'alloptions', static fn( array $alloptions ): array => [ 'page_on_front' => (string) self::POST_ID ] + $alloptions );

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'front.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
	}

	/**
	 * A front page option deleted after this request cached it is checked as missing, not as the cached former front page.
	 *
	 * @return void
	 */
	public function test_status_change_checks_the_page_template_against_a_deleted_front_page(): void {
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ): array {
				if ( $post && ! ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post->ID ) ) {
					$templates['interior.php'] = 'Interior page';
				}
				return $templates;
			},
			10,
			3
		);
		update_post_meta( self::POST_ID, '_wp_page_template', 'interior.php' );
		$GLOBALS['_bricks_mcp_test_options']['show_on_front'] = 'page';
		unset( $GLOBALS['_bricks_mcp_test_options']['page_on_front'] );
		wp_cache_set(
			'alloptions',
			[
				'show_on_front' => 'page',
				'page_on_front' => (string) self::POST_ID,
			],
			'options'
		);

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'interior.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
	}

	/**
	 * A callback that throws before the reset is written does not undo what an earlier callback saved in the transaction.
	 *
	 * @return void
	 */
	public function test_status_change_keeps_a_callback_save_when_a_later_callback_throws(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [];
		update_post_meta( self::POST_ID, '_wp_page_template', 'hero.php' );
		update_post_meta( self::POST_ID, '_thumbnail_id', '0' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) {
				if ( '_wp_page_template' === $meta_key ) {
					$GLOBALS['_bricks_mcp_test_post_meta'][ $object_id ]['_thumbnail_id'] = '20';
				}
				return $check;
			},
			10,
			3
		);
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) {
				if ( '_wp_page_template' === $meta_key ) {
					throw new \RuntimeException( 'Callback failed.' );
				}
				return $check;
			},
			20,
			3
		);

		try {
			$this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
			$this->fail( 'The callback error was not passed on.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Callback failed.', $error->getMessage() );
		}

		$this->assertSame( '20', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_thumbnail_id'] );
		$this->assertSame( 'hero.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
	}

	/**
	 * An error while the reset is written undoes only the reset, keeping what a callback saved before it.
	 *
	 * @return void
	 */
	public function test_status_change_undoes_only_the_reset_when_its_write_throws(): void {
		$GLOBALS['_bricks_mcp_test_page_templates']['page'] = [];
		update_post_meta( self::POST_ID, '_wp_page_template', 'hero.php' );
		bricks_mcp_test_add_post(
			[
				'ID'          => 32,
				'post_type'   => 'page',
				'post_status' => 'draft',
			],
			[ '_thumbnail_id' => '0' ]
		);
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $meta_key ) {
				// A callback syncs an image to another post as the reset is about to be written.
				if ( '_wp_page_template' === $meta_key ) {
					$GLOBALS['_bricks_mcp_test_post_meta'][32]['_thumbnail_id'] = '20';
				}
				return $check;
			},
			10,
			3
		);
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			public function query( string $query ): int|false {
				$result = parent::query( $query );
				// A query filter fails after the reset UPDATE ran.
				if ( preg_match( '/^\\s*UPDATE\\s.+\\sAS\\s+checked\\s/is', $query ) ) {
					throw new \RuntimeException( 'Query failed.' );
				}
				return $result;
			}
		};

		try {
			$this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
			$this->fail( 'The query error was not passed on.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Query failed.', $error->getMessage() );
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertSame( 'hero.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
		$this->assertSame( '20', $GLOBALS['_bricks_mcp_test_post_meta'][32]['_thumbnail_id'] );
	}

	/**
	 * A theme that reads another site's front page while it checks this one sees that site's option, not this site's locked one.
	 *
	 * @return void
	 */
	public function test_status_change_checks_the_page_template_against_another_sites_front_page(): void {
		$GLOBALS['_bricks_mcp_test_run_filters']             = true;
		$GLOBALS['_bricks_mcp_test_options']['show_on_front'] = 'posts';
		$GLOBALS['_bricks_mcp_test_blog_options'][2]          = [ 'show_on_front' => 'page' ];
		add_filter(
			'theme_page_templates',
			static function ( array $templates ): array {
				$GLOBALS['_bricks_mcp_test_blog_id'] = 2;
				$main                                = get_option( 'show_on_front' );
				$GLOBALS['_bricks_mcp_test_blog_id'] = 1;
				if ( 'page' === $main ) {
					$templates['front.php'] = 'Front page';
				}
				return $templates;
			}
		);
		update_post_meta( self::POST_ID, '_wp_page_template', 'front.php' );

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			unset( $GLOBALS['_bricks_mcp_test_blog_options'], $GLOBALS['_bricks_mcp_test_blog_id'] );
		}

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'pageTemplateReset', $result );
		$this->assertSame( 'front.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function lost_transactions(): array {
		return [
			'COMMIT fails'                   => [ '/^\s*COMMIT\s*$/i' ],
			'deadlock before a no-op COMMIT' => [ '/^\s*UPDATE\s/i' ],
		];
	}

	/**
	 * @param string $aborting Pattern of the query whose failure rolls back the whole transaction.
	 * @return void
	 */
	#[DataProvider( 'lost_transactions' )]
	public function test_status_change_only_checks_the_page_template_after_losing_an_image_saved_during_the_check( string $aborting ): void {
		update_post_meta( self::POST_ID, '_wp_page_template', 'hero.php' );
		update_post_meta( self::POST_ID, '_thumbnail_id', '0' );
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		$saved                                   = false;
		add_filter(
			'theme_page_templates',
			static function ( array $templates, $theme, $post ) use ( &$saved ): array {
				if ( $post && 20 === (int) get_post_meta( $post->ID, '_thumbnail_id', true ) ) {
					$templates['hero.php'] = 'Hero';
				}
				if ( $post && ! $saved ) {
					$saved = true;
					$GLOBALS['_bricks_mcp_test_post_meta'][ $post->ID ]['_thumbnail_id'] = '20';
				}
				return $templates;
			},
			10,
			3
		);
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class( $aborting ) extends \wpdb {
			private bool $aborted = false;

			public function __construct( private string $aborting ) {}

			public function query( string $query ): int|false {
				if ( ! $this->aborted && preg_match( $this->aborting, $query ) ) {
					$this->aborted            = true;
					$GLOBALS['EZSQL_ERROR'][] = [
						'query'     => $query,
						'error_str' => 'Deadlock found when trying to get lock; try restarting transaction',
					];
					parent::query( 'ROLLBACK' );
					return false;
				}
				return parent::query( $query );
			}
		};

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertSame( 'hero.php', $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['_wp_page_template'] );
	}

	/**
	 * A multiline template that could not be reset stays one escaped quote in the error, with the raw value in its data.
	 *
	 * @return void
	 */
	public function test_reset_failure_quotes_a_multiline_template_on_one_line(): void {
		$template = "page.php\r\nextra";
		update_post_meta( self::POST_ID, '_wp_page_template', $template );
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			public function query( string $query ): int|false {
				return str_starts_with( ltrim( $query ), 'UPDATE' ) ? false : parent::query( $query );
			}
		};

		try {
			$result = $this->call(
				'bricks-mcp/set-post-status',
				[
					'postId' => self::POST_ID,
					'status' => 'publish',
				]
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$this->assertSame( 'bricks_mcp_page_template_reset_failed', $result->get_error_code() );
		$this->assertSame( 'WordPress saved the status as "publish" but did not reset page template "page.php\r\nextra" to default, so later saves of this post fail with invalid_page_template. Ask an administrator to set the _wp_page_template meta to default.', $result->get_error_message() );
		$this->assertSame( $template, $result->get_error_data()['pageTemplate'] );
	}

	/**
	 * When WordPress fails after saving the row, the error reports the status it stored.
	 *
	 * @return void
	 */
	public function test_failure_after_save_reports_the_stored_status(): void {
		$GLOBALS['_bricks_mcp_test_wp_update_post_error_after_save'] = true;

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertSame( 'bricks_mcp_status_failed', $result->get_error_code() );
		$this->assertSame( 'WordPress saved the status as "publish" but then failed: Late failure.', $result->get_error_message() );
		$this->assertSame( 'publish', $result->get_error_data()['postStatus'] );
	}

	/**
	 * A post permanently deleted by another request before the update is reported as gone, with no stored status claimed.
	 *
	 * @return void
	 */
	public function test_post_deleted_before_the_update_is_reported_as_not_found(): void {
		$GLOBALS['_bricks_mcp_test_wp_update_post_deleted'] = true;

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertSame( 'bricks_mcp_post_not_found', $result->get_error_code() );
		$this->assertSame( 'The post was permanently deleted while its status was being changed.', $result->get_error_message() );
		$this->assertSame( [ 'status' => 404 ], $result->get_error_data() );
	}

	/**
	 * A post locked by another user is not changed.
	 *
	 * @return void
	 */
	public function test_status_change_is_refused_while_another_user_holds_the_lock(): void {
		$GLOBALS['_bricks_mcp_test_post_locks'][ self::POST_ID ] = 7;

		$result = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertSame( 'bricks_mcp_post_locked', $result->get_error_code() );
		$this->assertSame( 'draft', get_post( self::POST_ID )->post_status );
	}

	/**
	 * Scheduling needs a future date and stores it.
	 *
	 * @return void
	 */
	public function test_future_status_requires_a_future_date(): void {
		$missing = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'future',
			]
		);
		$past    = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'future',
				'date'   => '2020-01-01T09:00:00+00:00',
			]
		);
		$ok      = $this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'future',
				'date'   => gmdate( 'c', time() + 86400 ),
			]
		);

		$this->assertSame( 'bricks_mcp_invalid_date', $missing->get_error_code() );
		$this->assertSame( 'bricks_mcp_invalid_date', $past->get_error_code() );
		$this->assertSame( 'future', $ok['status'] );
	}

	/**
	 * The featured image can be set, repeated without error and removed.
	 *
	 * @return void
	 */
	public function test_featured_image_set_repeat_and_remove(): void {
		$set    = $this->call(
			'bricks-mcp/set-featured-image',
			[
				'postId'       => self::POST_ID,
				'attachmentId' => 20,
			]
		);
		$repeat = $this->call(
			'bricks-mcp/set-featured-image',
			[
				'postId'       => self::POST_ID,
				'attachmentId' => 20,
			]
		);
		$remove = $this->call(
			'bricks-mcp/set-featured-image',
			[
				'postId'       => self::POST_ID,
				'attachmentId' => 0,
			]
		);

		$this->assertSame( 20, $set['attachmentId'] );
		$this->assertSame( 20, $repeat['attachmentId'] );
		$this->assertSame( 20, $remove['previousAttachmentId'] );
		$this->assertSame( 0, $remove['attachmentId'] );
		$this->assertFalse( get_post_thumbnail_id( self::POST_ID ) );
	}

	/**
	 * Non-image attachments and post types without thumbnail support are rejected.
	 *
	 * @return void
	 */
	public function test_featured_image_rejects_non_images_and_unsupported_post_types(): void {
		$pdf = $this->call(
			'bricks-mcp/set-featured-image',
			[
				'postId'       => self::POST_ID,
				'attachmentId' => 21,
			]
		);

		$GLOBALS['_bricks_mcp_test_no_thumbnail_types'] = [ 'page' ];
		$unsupported                                    = $this->call(
			'bricks-mcp/set-featured-image',
			[
				'postId'       => self::POST_ID,
				'attachmentId' => 20,
			]
		);

		$this->assertSame( 'bricks_mcp_attachment_invalid', $pdf->get_error_code() );
		$this->assertSame( 'bricks_mcp_thumbnails_unsupported', $unsupported->get_error_code() );
		$this->assertFalse( get_post_thumbnail_id( self::POST_ID ) );
	}

	/**
	 * Editor mode stores the chosen mode, so `wordpress` stops Bricks rendering, and keeps element data.
	 *
	 * @return void
	 */
	public function test_editor_mode_stores_each_mode_and_keeps_element_data(): void {
		update_post_meta( self::POST_ID, '_bricks_page_content_2', [ [ 'id' => 'abc123' ] ] );

		$on      = $this->call(
			'bricks-mcp/set-editor-mode',
			[
				'postId' => self::POST_ID,
				'mode'   => 'bricks',
			]
		);
		$meta_on = get_post_meta( self::POST_ID, '_bricks_editor_mode', true );
		$off     = $this->call(
			'bricks-mcp/set-editor-mode',
			[
				'postId' => self::POST_ID,
				'mode'   => 'wordpress',
			]
		);

		$this->assertSame( 'default', $on['previousMode'] );
		$this->assertSame( 'bricks', $meta_on );
		$this->assertSame( 'bricks', $off['previousMode'] );
		$this->assertSame( 'wordpress', get_post_meta( self::POST_ID, '_bricks_editor_mode', true ) );
		$this->assertSame( [ [ 'id' => 'abc123' ] ], get_post_meta( self::POST_ID, '_bricks_page_content_2', true ) );
	}

	/**
	 * A stored `wordpress` mode is reported as the previous mode.
	 *
	 * @return void
	 */
	public function test_editor_mode_reports_stored_wordpress_mode(): void {
		update_post_meta( self::POST_ID, '_bricks_editor_mode', 'wordpress' );

		$result = $this->call(
			'bricks-mcp/set-editor-mode',
			[
				'postId' => self::POST_ID,
				'mode'   => 'bricks',
			]
		);

		$this->assertSame( 'wordpress', $result['previousMode'] );
	}

	/**
	 * Scheduling asks WordPress to keep the given date instead of resetting it to now.
	 *
	 * @return void
	 */
	public function test_future_status_asks_wordpress_to_keep_the_date(): void {
		$timestamp = time() + 86400;

		$this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'future',
				'date'   => gmdate( 'c', $timestamp ),
			]
		);
		$post = get_post( self::POST_ID );

		$this->assertTrue( $post->edit_date );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $timestamp ), $post->post_date_gmt );
	}

	/**
	 * Status changes leave the date alone when no date is being scheduled.
	 *
	 * @return void
	 */
	public function test_publish_does_not_force_a_date(): void {
		$this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);

		$this->assertObjectNotHasProperty( 'edit_date', get_post( self::POST_ID ) );
	}

	/**
	 * Publishing a scheduled post moves its date to now so it goes live.
	 *
	 * @return void
	 */
	public function test_publish_of_a_scheduled_post_goes_live_now(): void {
		$post                = get_post( self::POST_ID );
		$post->post_status   = 'future';
		$post->post_date_gmt = gmdate( 'Y-m-d H:i:s', time() + 86400 );

		$this->call(
			'bricks-mcp/set-post-status',
			[
				'postId' => self::POST_ID,
				'status' => 'publish',
			]
		);
		$post = get_post( self::POST_ID );

		$this->assertTrue( $post->edit_date );
		$this->assertLessThanOrEqual( time(), strtotime( $post->post_date_gmt . ' UTC' ) );
	}

	/**
	 * Clearing noindex while Bricks stores `none` keeps nofollow and drops `none`.
	 *
	 * @return void
	 */
	public function test_bricks_fallback_expands_none_when_clearing_noindex(): void {
		$this->fake_bricks_page_settings();
		update_post_meta( self::POST_ID, '_bricks_page_settings', [ 'metaRobots' => [ 'none' ] ] );

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'noindex' => false ],
			]
		);

		$settings = get_post_meta( self::POST_ID, '_bricks_page_settings', true );

		$this->assertSame( [ 'nofollow' ], $settings['metaRobots'] );
		$this->assertTrue( $result['before']['noindex'] );
		$this->assertFalse( $result['after']['noindex'] );
		$this->assertTrue( $result['after']['nofollow'] );
	}

	/**
	 * Writing the Open Graph image resets the dynamic data and size that would override it.
	 *
	 * @return void
	 */
	public function test_bricks_fallback_resets_dynamic_sharing_image(): void {
		$sent = [];

		wp_register_ability(
			'bricks/set-page-settings',
			[
				'execute_callback' => static function ( array $input ) use ( &$sent ): array {
					$sent = $input['settings'];

					return [ 'postId' => $input['postId'] ];
				},
			]
		);

		$this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'ogImage' => 'https://example.test/og.jpg' ],
			]
		);

		$this->assertSame( 'https://example.test/og.jpg', $sent['sharingImage']['url'] );
		$this->assertArrayHasKey( 'useDynamicData', $sent['sharingImage'] );
		$this->assertNull( $sent['sharingImage']['useDynamicData'] );
		$this->assertArrayHasKey( 'size', $sent['sharingImage'] );
		$this->assertNull( $sent['sharingImage']['size'] );
	}

	/**
	 * Rank Math robots swap index/noindex and follow/nofollow instead of holding both.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_rank_math_robots_swap_opposite_directives(): void {
		eval( 'final class RankMath {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, 'rank_math_robots', [ 'index', 'follow', 'noarchive' ] );

		$this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'noindex'  => true,
					'nofollow' => true,
				],
			]
		);
		$blocked = get_post_meta( self::POST_ID, 'rank_math_robots', true );

		$this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'noindex' => false ],
			]
		);
		$reopened = get_post_meta( self::POST_ID, 'rank_math_robots', true );

		$this->assertEqualsCanonicalizing( [ 'noarchive', 'noindex', 'nofollow' ], $blocked );
		$this->assertEqualsCanonicalizing( [ 'noarchive', 'nofollow', 'index' ], $reopened );
	}

	/**
	 * Resending a stored Rank Math noindex to a read-only table succeeds: the row already holds those directives, though
	 * in another order than the rebuilt list.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_rank_math_resend_of_stored_robots_in_another_order_to_a_read_only_table_succeeds(): void {
		eval( 'final class RankMath {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, 'rank_math_robots', [ 'noindex', 'nofollow' ] );
		$this->make_post_meta_read_only();

		$write = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'noindex' => true ],
			]
		);

		$this->assertIsArray( $write );
		$this->assertSame( [ 'noindex' ], $write['updated'] );
		$this->assertTrue( $write['after']['noindex'] );
		$this->assertSame( [ 'noindex', 'nofollow' ], get_post_meta( self::POST_ID, 'rank_math_robots', true ) );
	}

	/**
	 * Slim SEO noindex, Facebook image and Twitter image are read, set and cleared in its settings array.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_slim_seo_reads_sets_and_clears_noindex_and_images(): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta(
			self::POST_ID,
			'slim_seo',
			[
				'title'          => 'Roofing',
				'noindex'        => 1,
				'facebook_image' => 'https://example.com/fb.jpg',
				'twitter_image'  => 'https://example.com/tw.jpg',
			]
		);

		$read = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] );

		$this->assertSame( 'slimseo', $read['source'] );
		$this->assertEqualsCanonicalizing( [ 'title', 'description', 'canonical', 'noindex', 'ogImage', 'twitterImage' ], $read['supportedFields'] );
		$this->assertTrue( $read['fields']['noindex'] );
		$this->assertSame( 'https://example.com/fb.jpg', $read['fields']['ogImage'] );
		$this->assertSame( 'https://example.com/tw.jpg', $read['fields']['twitterImage'] );
		$this->assertTrue( $read['audit']['hasOgImage'] );

		$cleared = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'noindex'      => false,
					'ogImage'      => '',
					'twitterImage' => '',
				],
			]
		);

		$this->assertSame( [], $cleared['unsupported'] );
		$this->assertSame( [ 'title' => 'Roofing' ], get_post_meta( self::POST_ID, 'slim_seo', true ) );
		$this->assertFalse( $cleared['after']['noindex'] );

		$this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'title'        => '',
					'noindex'      => true,
					'twitterImage' => 'https://example.com/new.jpg',
				],
			]
		);

		$this->assertSame(
			[
				'noindex'       => 1,
				'twitter_image' => 'https://example.com/new.jpg',
			],
			get_post_meta( self::POST_ID, 'slim_seo', true )
		);

		$this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'noindex'      => false,
					'twitterImage' => '',
				],
			]
		);

		$this->assertSame( '', get_post_meta( self::POST_ID, 'slim_seo', true ) );
	}

	/**
	 * Slim SEO records an editor saves while a clear empties the record, and the clear's fields.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, string|bool>, 3: bool}>
	 */
	public static function slim_seo_saves_during_a_clear(): array {
		return [
			'a new image'                     => [ [ 'noindex' => 1 ], [ 'noindex' => 1, 'facebook_image' => 'https://example.com/fb.jpg' ], [ 'noindex' => false ], false ],
			'an image that only changes case' => [ [ 'facebook_image' => 'https://example.com/Hero.jpg' ], [ 'facebook_image' => 'https://example.com/hero.jpg' ], [ 'ogImage' => '' ], false ],
			'an image that only changes case, in SQL without spaces inside parentheses' => [ [ 'facebook_image' => 'https://example.com/Hero.jpg' ], [ 'facebook_image' => 'https://example.com/hero.jpg' ], [ 'ogImage' => '' ], true ],
		];
	}

	/**
	 * Clearing the last Slim SEO field keeps a record saved after the clear read it, up to the delete itself, and fails instead of reporting the clear.
	 *
	 * @param array<string, mixed>       $record Record the clear reads.
	 * @param array<string, mixed>       $saved  Record the editor saves.
	 * @param array<string, string|bool> $seo    Fields the clear empties.
	 * @param bool                       $compact Whether the DELETE is sent without spaces inside its parentheses, as equivalent SQL.
	 * @return void
	 */
	#[DataProvider( 'slim_seo_saves_during_a_clear' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_slim_seo_clear_keeps_a_record_saved_after_it_was_read( array $record, array $saved, array $seo, bool $compact ): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, 'slim_seo', $record );
		// Slim SEO's editor saves the post after the clear has read and matched the row, just before the row is deleted.
		$GLOBALS['wpdb'] = new class( $saved, $compact ) extends \wpdb {
			/**
			 * @param array<string, mixed> $saved   Record the editor saves.
			 * @param bool                 $compact Whether to remove the spaces inside the query's parentheses.
			 */
			public function __construct( private array $saved, private bool $compact ) {}

			/**
			 * @param string $query Prepared query.
			 * @return int|false
			 */
			public function query( string $query ): int|false {
				return parent::query( $this->compact ? (string) preg_replace( [ '/\(\s+/', '/\s+\)/' ], [ '(', ')' ], $query ) : $query );
			}

			/**
			 * @param int         $post_id  Post ID.
			 * @param string      $meta_key Meta key.
			 * @param string|null $value    Serialized value to match, or null for any.
			 * @param bool        $binary   Whether the value is compared byte for byte.
			 * @return int
			 */
			protected function delete_post_meta_row( int $post_id, string $meta_key, ?string $value, bool $binary ): int {
				update_metadata( 'post', $post_id, 'slim_seo', $this->saved );
				return parent::delete_post_meta_row( $post_id, $meta_key, $value, $binary );
			}
		};

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => $seo,
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_seo_changed', $result->get_error_code() );
		$this->assertSame( $saved, get_post_meta( self::POST_ID, 'slim_seo', true ) );
	}

	/**
	 * Clearing the last Slim SEO field fails, instead of reporting it updated, when the database refuses the delete.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_slim_seo_clear_fails_when_the_delete_is_denied(): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, 'slim_seo', [ 'noindex' => 1 ] );
		// Like wpdb when MySQL denies DELETE on the post meta table.
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			/**
			 * @param string $query Prepared query.
			 * @return false
			 */
			public function query( string $query ): int|false {
				return false;
			}
		};

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'noindex' => false ],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_seo_write_failed', $result->get_error_code() );
		$this->assertSame( [ 'noindex' => 1 ], get_post_meta( self::POST_ID, 'slim_seo', true ) );
	}

	/**
	 * Clearing the last Slim SEO fields deletes a record whose values hold a backslash.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_slim_seo_clear_deletes_a_record_with_a_backslash(): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		$GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['slim_seo'] = [
			'title'   => 'AC\\DC tribute',
			'noindex' => 1,
		];

		$this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [
					'title'   => '',
					'noindex' => false,
				],
			]
		);

		$this->assertSame( '', get_post_meta( self::POST_ID, 'slim_seo', true ) );
	}

	/**
	 * Clearing the last Slim SEO field deletes an unchanged record with an accented letter from a latin1 column on a utf8mb4 connection.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_slim_seo_clear_deletes_an_accented_record_from_a_latin1_column(): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		$GLOBALS['wpdb']->meta_value_charset = 'latin1';
		update_post_meta( self::POST_ID, 'slim_seo', [ 'title' => 'Café' ] );

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'title' => '' ],
			]
		);

		$this->assertNotInstanceOf( \WP_Error::class, $result );
		$this->assertSame( '', get_post_meta( self::POST_ID, 'slim_seo', true ) );
	}

	/**
	 * Clearing a Slim SEO field deletes a stored empty-string record, so a later unique insert of the meta is not blocked.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_slim_seo_clear_deletes_an_empty_string_record(): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, 'slim_seo', '' );

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'title' => '' ],
			]
		);

		$this->assertNotInstanceOf( \WP_Error::class, $result );
		$this->assertFalse( metadata_exists( 'post', self::POST_ID, 'slim_seo' ) );
	}

	/**
	 * Changing one Slim SEO field keeps the literal backslashes of the fields it leaves alone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_slim_seo_write_keeps_backslashes_in_untouched_fields(): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		$GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['slim_seo'] = [ 'title' => 'C:\\Docs' ];

		$this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'noindex' => true ],
			]
		);

		$this->assertSame(
			[
				'title'   => 'C:\\Docs',
				'noindex' => 1,
			],
			get_post_meta( self::POST_ID, 'slim_seo', true )
		);
	}

	/**
	 * Clearing Slim SEO fields on a revision changes the revision's own record, not its parent's.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_slim_seo_write_to_a_revision_keeps_the_parent_record(): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		$parent = [
			'title'   => 'Roofing',
			'noindex' => 1,
		];
		update_post_meta( self::POST_ID, 'slim_seo', $parent );
		bricks_mcp_test_add_post(
			[
				'ID'          => 30,
				'post_type'   => 'revision',
				'post_parent' => self::POST_ID,
			]
		);

		$this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => 30,
				'seo'    => [ 'noindex' => false ],
			]
		);
		$this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => 30,
				'seo'    => [ 'twitterImage' => 'https://example.com/tw.jpg' ],
			]
		);

		$this->assertSame( $parent, get_post_meta( self::POST_ID, 'slim_seo', true ) );
		$this->assertSame( [ 'twitter_image' => 'https://example.com/tw.jpg' ], get_post_meta( 30, 'slim_seo', true ) );
	}

	/**
	 * Without Bricks builder access an editor can still change status and featured image, but not the editor mode.
	 *
	 * @return void
	 */
	public function test_plain_wordpress_abilities_do_not_need_builder_access(): void {
		\Bricks\Capabilities::$can_use_builder = false;
		$abilities                              = ( new Content() )->abilities();
		$input                                  = [
			'postId'       => self::POST_ID,
			'status'       => 'draft',
			'attachmentId' => 20,
			'mode'         => 'bricks',
		];

		foreach ( [ 'bricks-mcp/get-seo', 'bricks-mcp/update-seo', 'bricks-mcp/set-post-status', 'bricks-mcp/set-featured-image' ] as $name ) {
			$this->assertTrue( call_user_func( $abilities[ $name ]['permission_callback'], $input ), $name );
		}

		$editor_mode = call_user_func( $abilities['bricks-mcp/set-editor-mode']['permission_callback'], $input );

		$this->assertInstanceOf( \WP_Error::class, $editor_mode );
		$this->assertSame( 'bricks_mcp_forbidden_builder', $editor_mode->get_error_code() );
	}

	/**
	 * Every ability refuses users who cannot edit the post; editor mode also needs builder access.
	 *
	 * @return void
	 */
	public function test_every_ability_requires_edit_access(): void {
		$GLOBALS['_bricks_mcp_test_caps']['edit_post'] = false;

		foreach ( ( new Content() )->abilities() as $name => $args ) {
			$allowed = call_user_func(
				$args['permission_callback'],
				[
					'postId' => self::POST_ID,
					'status' => 'draft',
				]
			);

			$this->assertInstanceOf( \WP_Error::class, $allowed, $name );
		}

		$GLOBALS['_bricks_mcp_test_caps']['edit_post'] = true;
		\Bricks\Capabilities::$can_use_builder         = false;
		$allowed                                       = call_user_func( ( new Content() )->abilities()['bricks-mcp/set-editor-mode']['permission_callback'], [ 'postId' => self::POST_ID ] );

		$this->assertSame( 'bricks_mcp_forbidden_builder', $allowed->get_error_code() );
	}
	/**
	 * A whitespace-only image URL clears the stored Slim SEO image and leaves the title.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_whitespace_only_slim_seo_image_clears_the_stored_image(): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta(
			self::POST_ID,
			'slim_seo',
			[
				'title'          => 'Roofing',
				'facebook_image' => 'https://example.com/fb.jpg',
			]
		);

		$result = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'ogImage' => ' ' ],
			]
		);

		$this->assertIsArray( $result );
		$this->assertSame( [ 'title' => 'Roofing' ], get_post_meta( self::POST_ID, 'slim_seo', true ) );
	}

	/**
	 * A Slim SEO delete that removes a row advances the posts cache generation, so a query cached on the old generation misses it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_slim_seo_delete_advances_the_posts_cache_generation(): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		update_post_meta( self::POST_ID, 'slim_seo', [ 'title' => 'Roofing' ] );
		wp_cache_set( 'last_changed', 'generation-1', 'posts' );
		$posts_with_slim_seo = static function (): array {
			$generation = (string) wp_cache_get( 'last_changed', 'posts' );
			$found      = false;
			$cached     = wp_cache_get( 'has_slim_seo:' . $generation, 'posts', false, $found );
			if ( $found ) {
				return $cached;
			}

			$ids = [];
			foreach ( $GLOBALS['_bricks_mcp_test_post_meta'] as $post_id => $meta ) {
				if ( array_key_exists( 'slim_seo', $meta ) ) {
					$ids[] = (int) $post_id;
				}
			}
			wp_cache_set( 'has_slim_seo:' . $generation, $ids, 'posts' );

			return $ids;
		};

		$this->assertSame( [ self::POST_ID ], $posts_with_slim_seo() );

		$wpdb            = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \wpdb {
			/**
			 * @param string $query Prepared query.
			 * @return int
			 */
			public function query( string $query ): int|false {
				return 0;
			}
		};
		$unchanged = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'title' => '' ],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $unchanged );
		$this->assertSame( 'bricks_mcp_seo_changed', $unchanged->get_error_code() );
		$this->assertSame( 'generation-1', wp_cache_get( 'last_changed', 'posts' ) );

		$GLOBALS['wpdb'] = new class() extends \wpdb {
			/**
			 * @param string $query Prepared query.
			 * @return false
			 */
			public function query( string $query ): int|false {
				return false;
			}
		};
		$denied = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'title' => '' ],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $denied );
		$this->assertSame( 'bricks_mcp_seo_write_failed', $denied->get_error_code() );
		$this->assertSame( 'generation-1', wp_cache_get( 'last_changed', 'posts' ) );
		$this->assertSame( [ self::POST_ID ], $posts_with_slim_seo() );

		$GLOBALS['wpdb'] = $wpdb;
		$cleared         = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'title' => '' ],
			]
		);

		$this->assertIsArray( $cleared );
		$this->assertNotSame( 'generation-1', wp_cache_get( 'last_changed', 'posts' ) );
		$this->assertSame( [], $posts_with_slim_seo() );
		$this->assertSame( [ self::POST_ID ], wp_cache_get( 'has_slim_seo:generation-1', 'posts' ) );
		$this->assertFalse( metadata_exists( 'post', self::POST_ID, 'slim_seo' ) );
	}

	/**
	 * Clearing Slim SEO when the meta default is an empty array and no row exists succeeds on every retry.
	 * A concurrent empty-string row the conditional delete misses is a conflict, and that row stays.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_slim_seo_clear_succeeds_when_the_missing_row_defaults_to_an_empty_array(): void {
		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		$plant                                   = null;
		add_filter(
			'default_post_metadata',
			static function ( mixed $value, int $object_id, string $meta_key, bool $single ) use ( &$plant ): mixed {
				if ( 'slim_seo' !== $meta_key || ! $single ) {
					return $value;
				}
				if ( null !== $plant ) {
					$GLOBALS['_bricks_mcp_test_post_meta'][ $object_id ]['slim_seo'] = $plant;
					$plant = null;
				}

				return [];
			},
			10,
			4
		);

		foreach ( [ 1, 2 ] as $try ) {
			$result = $this->call(
				'bricks-mcp/update-seo',
				[
					'postId' => self::POST_ID,
					'seo'    => [ 'noindex' => false ],
				]
			);

			$this->assertIsArray( $result, (string) $try );
		}

		$this->assertFalse( metadata_exists( 'post', self::POST_ID, 'slim_seo' ) );

		update_post_meta( self::POST_ID, '_edit_lock', '1' );
		$GLOBALS['_bricks_mcp_test_post_meta_cache'] = [];
		$plant                                       = [ 'noindex' => 1 ];
		$raced                                       = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'noindex' => false ],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $raced );
		$this->assertSame( 'bricks_mcp_seo_changed', $raced->get_error_code() );
		$this->assertSame( [ 'noindex' => 1 ], get_post_meta( self::POST_ID, 'slim_seo', true ) );

		unset( $GLOBALS['_bricks_mcp_test_post_meta'][ self::POST_ID ]['slim_seo'] );
		$GLOBALS['_bricks_mcp_test_post_meta_cache'] = [];
		$plant                                       = '';
		$empty                                       = $this->call(
			'bricks-mcp/update-seo',
			[
				'postId' => self::POST_ID,
				'seo'    => [ 'noindex' => false ],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $empty );
		$this->assertSame( 'bricks_mcp_seo_changed', $empty->get_error_code() );
		$this->assertSame( '', get_post_meta( self::POST_ID, 'slim_seo', true ) );
		$this->assertTrue( metadata_exists( 'post', self::POST_ID, 'slim_seo' ) );
	}

	/**
	 * A second audit keeps a nosnippet that blocks nothing, and suggests disabling Bricks SEO only when another source already emits it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_stale_nosnippet_only_is_kept(): void {
		eval( 'function seopress_init() {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin function in this separate test process only.
		update_option( 'bricks_global_settings', [ 'disableOpenGraph' => true ] );
		update_post_meta( self::POST_ID, '_bricks_page_settings', [ 'metaRobots' => [ 'nosnippet' ] ] );

		$stale = $this->call( 'bricks-mcp/get-seo', [ 'postId' => self::POST_ID ] )['audit']['warnings'][1];

		$this->assertSame( 'bricks_seo_stale_values', $stale['type'] );
		$this->assertSame( 'warning', $stale['severity'] );
		$this->assertStringStartsWith( 'Keep metaRobots as ["nosnippet"]', $stale['fix'] );
		$this->assertStringContainsString( 'disableSeo', $stale['fix'] );
		$this->assertStringNotContainsString( 'null', $stale['fix'] );
	}

	/**
	 * An unsupported Twitter title that a later sanitizer turns into a style does not block a Slim SEO description.
	 * Oversized styled HTML in Bricks' unsupported canonical field does not block a valid title.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_unsupported_twitter_title_does_not_block_a_slim_seo_description(): void {
		$this->fake_bricks_page_settings();
		$canonical = '<p style="color: red">' . str_repeat( 'x', 1048577 ) . '</p>';
		$bricks    = [
			'postId' => self::POST_ID,
			'seo'    => [
				'title'     => 'A roof that lasts',
				'canonical' => $canonical,
			],
		];

		$this->assertTrue( ( new \BricksMCP\Safety\CssGuard() )->check( true, $bricks, 'bricks-mcp/update-seo' ) );

		$bricks_result = $this->call( 'bricks-mcp/update-seo', $bricks );

		$this->assertIsArray( $bricks_result );
		$this->assertSame( 'bricks', $bricks_result['source'] );
		$this->assertSame( [ 'canonical' ], $bricks_result['unsupported'] );
		$this->assertSame( [ 'title' ], $bricks_result['updated'] );
		$this->assertSame( 'A roof that lasts', get_post_meta( self::POST_ID, '_bricks_page_settings', true )['documentTitle'] );

		eval( 'namespace SlimSEO\MetaTags; final class Title {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Declares a fake plugin class in this separate test process only.
		$GLOBALS['_bricks_mcp_test_run_filters'] = true;
		add_filter( 'sanitize_text_field', static fn( string $text ): string => html_entity_decode( $text, ENT_QUOTES | ENT_HTML5 ) );
		$input = [
			'postId' => self::POST_ID,
			'seo'    => [
				'twitterTitle' => '&lt;span style=&quot;color:red&quot;&gt;T&lt;/span&gt;',
				'description'  => 'A roof that lasts',
			],
		];

		$this->assertSame( true, ( new \BricksMCP\Safety\CssGuard() )->check( true, $input, 'bricks-mcp/update-seo' ) );

		$result = $this->call( 'bricks-mcp/update-seo', $input );

		$this->assertIsArray( $result );
		$this->assertSame( [ 'twitterTitle' ], $result['unsupported'] );
		$this->assertSame( [ 'description' ], $result['updated'] );
		$this->assertSame( [ 'description' => 'A roof that lasts' ], get_post_meta( self::POST_ID, 'slim_seo', true ) );
	}

}
