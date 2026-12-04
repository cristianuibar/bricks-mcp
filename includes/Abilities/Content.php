<?php
/**
 * Content abilities: SEO, post status, featured image and editor mode.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Abilities;

use BricksMCP\Safety\CssGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Post-level content features that Bricks does not cover.
 */
final class Content implements Module {

	private const CATEGORY = 'bricks-mcp-content';

	public const SEO_TEXT_FIELDS = [ 'title', 'description', 'ogTitle', 'ogDescription', 'twitterTitle', 'twitterDescription', 'focusKeyword' ];

	private const SEO_URL_FIELDS = [ 'canonical', 'ogImage', 'twitterImage' ];

	private const SEO_ROBOTS_FIELDS = [ 'noindex', 'nofollow' ];

	private const SEO_META_KEYS = [
		'yoast'    => [
			'title'              => '_yoast_wpseo_title',
			'description'        => '_yoast_wpseo_metadesc',
			'canonical'          => '_yoast_wpseo_canonical',
			'ogTitle'            => '_yoast_wpseo_opengraph-title',
			'ogDescription'      => '_yoast_wpseo_opengraph-description',
			'ogImage'            => '_yoast_wpseo_opengraph-image',
			'twitterTitle'       => '_yoast_wpseo_twitter-title',
			'twitterDescription' => '_yoast_wpseo_twitter-description',
			'twitterImage'       => '_yoast_wpseo_twitter-image',
			'focusKeyword'       => '_yoast_wpseo_focuskw',
		],
		'rankmath' => [
			'title'              => 'rank_math_title',
			'description'        => 'rank_math_description',
			'canonical'          => 'rank_math_canonical_url',
			'focusKeyword'       => 'rank_math_focus_keyword',
			'ogTitle'            => 'rank_math_facebook_title',
			'ogDescription'      => 'rank_math_facebook_description',
			'ogImage'            => 'rank_math_facebook_image',
			'twitterTitle'       => 'rank_math_twitter_title',
			'twitterDescription' => 'rank_math_twitter_description',
			'twitterImage'       => 'rank_math_twitter_image',
		],
		'seopress' => [
			'title'              => '_seopress_titles_title',
			'description'        => '_seopress_titles_desc',
			'canonical'          => '_seopress_robots_canonical',
			'ogTitle'            => '_seopress_social_fb_title',
			'ogDescription'      => '_seopress_social_fb_desc',
			'ogImage'            => '_seopress_social_fb_img',
			'twitterTitle'       => '_seopress_social_twitter_title',
			'twitterDescription' => '_seopress_social_twitter_desc',
			'twitterImage'       => '_seopress_social_twitter_img',
			'focusKeyword'       => '_seopress_analysis_target_kw',
		],
	];

	private const SEO_ROBOTS_META_KEYS = [
		'yoast'    => [
			'noindex'  => '_yoast_wpseo_meta-robots-noindex',
			'nofollow' => '_yoast_wpseo_meta-robots-nofollow',
		],
		'seopress' => [
			'noindex'  => '_seopress_robots_index',
			'nofollow' => '_seopress_robots_follow',
		],
	];

	private const SEO_ROBOTS_ON_VALUE = [
		'yoast'    => '1',
		'seopress' => 'yes',
	];

	private const RANK_MATH_IMAGE_ID_KEYS = [
		'ogImage'      => 'rank_math_facebook_image_id',
		'twitterImage' => 'rank_math_twitter_image_id',
	];

	private const RANK_MATH_POSITIVE_DIRECTIVES = [
		'noindex'  => 'index',
		'nofollow' => 'follow',
	];

	private const SLIM_SEO_FIELDS = [
		'title'        => 'title',
		'description'  => 'description',
		'canonical'    => 'canonical',
		'noindex'      => 'noindex',
		'ogImage'      => 'facebook_image',
		'twitterImage' => 'twitter_image',
	];

	private const BRICKS_SEO_SETTINGS = [
		'title'         => 'documentTitle',
		'description'   => 'metaDescription',
		'ogTitle'       => 'sharingTitle',
		'ogDescription' => 'sharingDescription',
	];

	private const BRICKS_ROBOTS_SETTING = 'metaRobots';

	private const BRICKS_IMAGE_SETTING = 'sharingImage';

	private const TEMPLATE_RESET_ATTEMPTS = 3;

	private const SEO_PLUGIN_NAMES = [
		'yoast'    => 'Yoast SEO',
		'rankmath' => 'Rank Math',
		'seopress' => 'SEOPress',
		'slimseo'  => 'Slim SEO',
	];

	/**
	 * Bricks switches in `bricks_global_settings` that turn its own head tags off, the filter that can also turn them off
	 * on a page request (and so cannot be evaluated from an MCP request), and the page settings Bricks prints while on.
	 */
	private const BRICKS_SEO_OUTPUTS = [
		'disableSeo'       => [
			'type'     => 'seo',
			'kind'     => 'SEO',
			'label'    => 'Disable Bricks SEO meta tags',
			'filter'   => 'bricks/frontend/disable_seo',
			'settings' => [ 'documentTitle', 'metaDescription', 'metaKeywords', 'metaRobots' ],
		],
		'disableOpenGraph' => [
			'type'     => 'opengraph',
			'kind'     => 'Open Graph',
			'label'    => 'Disable Bricks Open Graph meta tags',
			'filter'   => 'bricks/frontend/disable_opengraph',
			'settings' => [ 'sharingTitle', 'sharingDescription', 'sharingImage' ],
		],
	];

	private const ROBOTS_BLOCKING_DIRECTIVES = [ 'noindex', 'nofollow', 'none' ];

	private const ROBOTS_DEINDEXING_DIRECTIVES = [ 'noindex', 'none' ];

	private const SEO_WARNINGS_SCHEMA = [
		'type'  => 'array',
		'items' => [
			'type'       => 'object',
			'properties' => [
				'severity'    => [
					'type' => 'string',
					'enum' => [ 'error', 'warning' ],
				],
				'type'        => [ 'type' => 'string' ],
				'message'     => [ 'type' => 'string' ],
				'fix'         => [ 'type' => 'string' ],
				'staleValues' => [ 'type' => 'object' ],
			],
		],
	];

	private const POST_STATUSES = [ 'publish', 'draft', 'pending', 'private', 'future' ];

	private const POST_STATUSES_NEEDING_PUBLISH_CAP = [ 'publish', 'future', 'private' ];

	/**
	 * Ability definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function abilities(): array {
		return [
			'bricks-mcp/get-seo'            => $this->get_seo_definition(),
			'bricks-mcp/update-seo'         => $this->update_seo_definition(),
			'bricks-mcp/set-post-status'    => $this->set_post_status_definition(),
			'bricks-mcp/set-featured-image' => $this->set_featured_image_definition(),
			'bricks-mcp/set-editor-mode'    => $this->set_editor_mode_definition(),
		];
	}

	/**
	 * Definition of bricks-mcp/get-seo.
	 *
	 * @return array<string, mixed>
	 */
	private function get_seo_definition(): array {
		return [
			'label'               => __( 'Get SEO', 'bricks-mcp' ),
			'description'         => __( 'Read the SEO fields of a post or page from the active SEO plugin (Yoast SEO, Rank Math, SEOPress or Slim SEO), or from the Bricks page settings when none is active. When several SEO plugins are active, the first of Yoast SEO, Rank Math, SEOPress and Slim SEO is the source. Returns title, description, noindex, nofollow, canonical, Open Graph, Twitter and focus keyword fields the source supports, `source`, `supportedFields`, and an audit with title and description length warnings, `activeSeoPlugins` and `warnings`. With an SEO plugin active, `warnings` lists other active SEO plugins, Bricks SEO or Open Graph output that is still on, and the Bricks page settings (such as a stale metaRobots noindex) that indicate possible output. Check the published page head before reporting a directive as live. Use update-seo to change the fields.', 'bricks-mcp' ),
			'category'            => self::CATEGORY,
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [
					'postId' => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Post, page or template ID.', 'bricks-mcp' ),
					],
				],
				'required'             => [ 'postId' ],
				'additionalProperties' => false,
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => [
					'postId'          => [ 'type' => 'integer' ],
					'source'          => [
						'type' => 'string',
						'enum' => [ 'yoast', 'rankmath', 'seopress', 'slimseo', 'bricks' ],
					],
					'supportedFields' => [
						'type'  => 'array',
						'items' => [ 'type' => 'string' ],
					],
					'fields'          => [ 'type' => 'object' ],
					'audit'           => [
						'type'       => 'object',
						'properties' => [
							'activeSeoPlugins' => [
								'type'  => 'array',
								'items' => [ 'type' => 'string' ],
							],
							'warnings'         => self::SEO_WARNINGS_SCHEMA,
						],
					],
				],
			],
			'execute_callback'    => fn( $input ) => $this->get_seo( (int) $input['postId'] ),
			'permission_callback' => fn( $input ) => $this->can_edit( $input ),
			'meta'                => [
				'annotations' => [
					'readonly'   => true,
					'idempotent' => true,
				],
			],
		];
	}

	/**
	 * Definition of bricks-mcp/update-seo.
	 *
	 * @return array<string, mixed>
	 */
	private function update_seo_definition(): array {
		$text = [ 'type' => 'string' ];

		return [
			'label'               => __( 'Update SEO', 'bricks-mcp' ),
			'description'         => __( 'Write SEO fields of a post or page to the active SEO plugin (Yoast SEO, Rank Math, SEOPress or Slim SEO), or to the Bricks page settings when none is active. Send only the fields to change; an empty or whitespace-only string clears a text or URL field, and on a supported URL field, a URL WordPress does not accept (such as a data: or javascript: URL) fails the request and changes nothing. Fields the source cannot store are listed in `unsupported` and ignored. Returns the fields before and after, the same `warnings` as get-seo, and a `post_open_in_editor` warning while the post is open in an editor, as saving that editor without reloading it can overwrite the values just written. Run get-seo first to see which fields the source supports.', 'bricks-mcp' ),
			'category'            => self::CATEGORY,
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [
					'postId' => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Post, page or template ID.', 'bricks-mcp' ),
					],
					'seo'    => [
						'type'                 => 'object',
						'minProperties'        => 1,
						'properties'           => [
							'title'              => $text,
							'description'        => $text,
							'noindex'            => [ 'type' => 'boolean' ],
							'nofollow'           => [ 'type' => 'boolean' ],
							'canonical'          => $text,
							'ogTitle'            => $text,
							'ogDescription'      => $text,
							'ogImage'            => $text,
							'twitterTitle'       => $text,
							'twitterDescription' => $text,
							'twitterImage'       => $text,
							'focusKeyword'       => [
								'type'        => 'string',
								'description' => __( 'Focus keyword. Rank Math and SEOPress keep several keywords in this one string, separated by commas; send the whole list.', 'bricks-mcp' ),
							],
						],
						'additionalProperties' => false,
					],
				],
				'required'             => [ 'postId', 'seo' ],
				'additionalProperties' => false,
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => [
					'postId'      => [ 'type' => 'integer' ],
					'source'      => [ 'type' => 'string' ],
					'updated'     => [
						'type'  => 'array',
						'items' => [ 'type' => 'string' ],
					],
					'unsupported' => [
						'type'  => 'array',
						'items' => [ 'type' => 'string' ],
					],
					'before'      => [ 'type' => 'object' ],
					'after'       => [ 'type' => 'object' ],
					'warnings'    => self::SEO_WARNINGS_SCHEMA,
				],
			],
			'execute_callback'    => fn( $input ) => $this->update_seo( (int) $input['postId'], (array) $input['seo'] ),
			'permission_callback' => fn( $input ) => $this->can_edit( $input ),
			'meta'                => [
				'annotations' => [
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				],
			],
		];
	}

	/**
	 * Definition of bricks-mcp/set-post-status.
	 *
	 * @return array<string, mixed>
	 */
	private function set_post_status_definition(): array {
		return [
			'label'               => __( 'Set post status', 'bricks-mcp' ),
			'description'         => __( 'Change the status of a post, page or Bricks template: publish, draft, pending, private, or future (scheduled, needs `date`). Bricks creates templates as drafts and cannot publish them, so use this to publish a template. Publishing, scheduling and making private need the post type\'s publish capability; templates also need Bricks builder access. Refused while another user is editing the post. Returns the previous and new status. A page template the active theme does not provide is reset to default, as the editor does, and named in `pageTemplateReset`.', 'bricks-mcp' ),
			'category'            => self::CATEGORY,
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [
					'postId' => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Post, page or template ID.', 'bricks-mcp' ),
					],
					'status' => [
						'type' => 'string',
						'enum' => self::POST_STATUSES,
					],
					'date'   => [
						'type'        => 'string',
						'description' => __( 'ISO 8601 publish date with timezone, for example 2026-12-01T09:00:00+02:00. Required for `future`, must be in the future, ignored for other statuses.', 'bricks-mcp' ),
					],
				],
				'required'             => [ 'postId', 'status' ],
				'additionalProperties' => false,
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => [
					'postId'            => [ 'type' => 'integer' ],
					'previousStatus'    => [ 'type' => 'string' ],
					'status'            => [ 'type' => 'string' ],
					'pageTemplateReset' => [
						'type'        => 'string',
						'description' => __( 'Present when the post named a page template the active theme does not provide: that template file, now reset to default so the change could save.', 'bricks-mcp' ),
					],
				],
			],
			'execute_callback'    => fn( $input ) => $this->set_post_status( (int) $input['postId'], (string) $input['status'], isset( $input['date'] ) ? (string) $input['date'] : '' ),
			'permission_callback' => fn( $input ) => $this->can_set_status( $input ),
			'meta'                => [
				'annotations' => [
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => true,
				],
			],
		];
	}

	/**
	 * Definition of bricks-mcp/set-featured-image.
	 *
	 * @return array<string, mixed>
	 */
	private function set_featured_image_definition(): array {
		return [
			'label'               => __( 'Set featured image', 'bricks-mcp' ),
			'description'         => __( 'Set the featured image of a post, page or template to an image from the media library, or remove it with `attachmentId: 0`. The attachment must be an image and the post type must support featured images. Returns the previous and new attachment ID. To add an image to a page layout instead, edit the Bricks elements.', 'bricks-mcp' ),
			'category'            => self::CATEGORY,
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [
					'postId'       => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Post, page or template ID.', 'bricks-mcp' ),
					],
					'attachmentId' => [
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'Media library attachment ID, or 0 to remove the featured image.', 'bricks-mcp' ),
					],
				],
				'required'             => [ 'postId', 'attachmentId' ],
				'additionalProperties' => false,
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => [
					'postId'               => [ 'type' => 'integer' ],
					'attachmentId'         => [ 'type' => 'integer' ],
					'previousAttachmentId' => [ 'type' => 'integer' ],
					'url'                  => [ 'type' => 'string' ],
				],
			],
			'execute_callback'    => fn( $input ) => $this->set_featured_image( (int) $input['postId'], (int) $input['attachmentId'] ),
			'permission_callback' => fn( $input ) => $this->can_edit( $input ),
			'meta'                => [
				'annotations' => [
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				],
			],
		];
	}

	/**
	 * Definition of bricks-mcp/set-editor-mode.
	 *
	 * @return array<string, mixed>
	 */
	private function set_editor_mode_definition(): array {
		return [
			'label'               => __( 'Set editor mode', 'bricks-mcp' ),
			'description'         => __( 'Choose which editor renders a post: `bricks` makes Bricks render the post from its elements, `wordpress` hands rendering back to the WordPress editor content. Bricks element data is kept in both cases, so switching back restores the layout. `previousMode` is `default` when the post never had a mode stored, in which case Bricks decides. Use it to enable Bricks on an existing post or page that was created without it.', 'bricks-mcp' ),
			'category'            => self::CATEGORY,
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [
					'postId' => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Post or page ID.', 'bricks-mcp' ),
					],
					'mode'   => [
						'type' => 'string',
						'enum' => [ 'bricks', 'wordpress' ],
					],
				],
				'required'             => [ 'postId', 'mode' ],
				'additionalProperties' => false,
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => [
					'postId'       => [ 'type' => 'integer' ],
					'mode'         => [ 'type' => 'string' ],
					'previousMode' => [ 'type' => 'string' ],
				],
			],
			'execute_callback'    => fn( $input ) => $this->set_editor_mode( (int) $input['postId'], (string) $input['mode'] ),
			'permission_callback' => fn( $input ) => $this->can_edit( $input, true ),
			'meta'                => [
				'annotations' => [
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				],
			],
		];
	}

	/**
	 * Permission check shared by every ability.
	 *
	 * @param mixed $input         Ability input.
	 * @param bool  $needs_builder Whether Bricks builder access on the post is required too.
	 * @return true|\WP_Error
	 */
	private function can_edit( mixed $input, bool $needs_builder = false ): bool|\WP_Error {
		return Access::edit_post( (int) ( is_array( $input ) ? ( $input['postId'] ?? 0 ) : 0 ), $needs_builder );
	}

	/**
	 * Permission check for status changes, which may need the publish capability.
	 *
	 * Bricks templates also need builder access, since publishing or unpublishing one applies or removes it site-wide.
	 *
	 * @param mixed $input Ability input.
	 * @return true|\WP_Error
	 */
	private function can_set_status( mixed $input ): bool|\WP_Error {
		$post_id = (int) ( is_array( $input ) ? ( $input['postId'] ?? 0 ) : 0 );
		$allowed = $this->can_edit( $input, $post_id > 0 && 'bricks_template' === get_post_type( $post_id ) );

		if ( true !== $allowed ) {
			return $allowed;
		}

		$status = is_array( $input ) ? (string) ( $input['status'] ?? '' ) : '';

		if ( ! in_array( $status, self::POST_STATUSES_NEEDING_PUBLISH_CAP, true ) ) {
			return true;
		}

		$post        = get_post( (int) $input['postId'] );
		$post_type   = get_post_type_object( $post->post_type );
		$publish_cap = $post_type->cap->publish_posts ?? 'publish_posts';

		if ( current_user_can( $publish_cap ) ) {
			return true;
		}

		return new \WP_Error( 'bricks_mcp_forbidden', __( 'You are not allowed to publish, schedule or privatise this post type.', 'bricks-mcp' ), [ 'status' => 403 ] );
	}

	/**
	 * Read SEO data for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>
	 */
	private function get_seo( int $post_id ): array {
		$source = $this->detect_seo_source();
		$fields = $this->read_seo_fields( $post_id, $source );

		return [
			'postId'          => $post_id,
			'source'          => $source,
			'supportedFields' => $this->supported_seo_fields( $source ),
			'fields'          => $fields,
			'audit'           => $this->audit_seo( $fields ) + [
				'activeSeoPlugins' => $this->active_seo_plugins(),
				'warnings'         => $this->seo_output_warnings( $post_id ),
			],
		];
	}

	/**
	 * Write SEO data for a post.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $seo     Requested fields.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function update_seo( int $post_id, array $seo ): array|\WP_Error {
		$source      = $this->detect_seo_source();
		$supported   = $this->supported_seo_fields( $source );
		$known       = array_merge( self::SEO_TEXT_FIELDS, self::SEO_URL_FIELDS, self::SEO_ROBOTS_FIELDS );
		$present     = array_values( array_intersect( array_keys( $seo ), $known ) );
		$unsupported = array_values( array_diff( $present, $supported ) );
		$requested   = $this->sanitize_seo_fields( array_intersect_key( $seo, array_flip( array_diff( $present, $unsupported ) ) ) );

		if ( is_wp_error( $requested ) ) {
			return $requested;
		}

		$writable = $requested;
		$before   = $this->read_seo_fields( $post_id, $source );

		if ( array() !== $writable ) {
			$url_fields = array_intersect_key( $seo, $writable, array_flip( self::SEO_URL_FIELDS ) );

			if ( array() !== $url_fields ) {
				$guarded = ( new CssGuard() )->check(
					true,
					[
						'postId' => $post_id,
						'seo'    => $url_fields,
					],
					'bricks-mcp/update-seo'
				);

				if ( is_wp_error( $guarded ) ) {
					return $guarded;
				}
			}

			$written = $this->write_seo_fields( $post_id, $source, $writable );

			if ( is_wp_error( $written ) ) {
				return $written;
			}
		}

		return [
			'postId'      => $post_id,
			'source'      => $source,
			'updated'     => array_keys( $writable ),
			'unsupported' => $unsupported,
			'before'      => $before,
			'after'       => $this->read_seo_fields( $post_id, $source ),
			'warnings'    => $this->update_seo_warnings( $post_id ),
		];
	}

	/**
	 * The SEO output warnings, plus a warning when the post is open in an editor whose save could overwrite the values.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function update_seo_warnings( int $post_id ): array {
		$warnings = $this->seo_output_warnings( $post_id );

		if ( $this->post_open_in_editor( $post_id ) ) {
			$warnings[] = $this->seo_warning(
				'warning',
				'post_open_in_editor',
				__( 'This post is open in an editor, possibly in your own session. Saving that editor tab without reloading it can overwrite the SEO and Open Graph values just written: Yoast SEO, for one, posts its hidden Open Graph fields empty and deletes the stored values.', 'bricks-mcp' ),
				'Reload the editor before saving it, or keep any unsaved edits elsewhere and close the tab without saving. The edit lock can miss a suspended tab and can outlive a recently closed one.'
			);
		}

		return $warnings;
	}

	/**
	 * Whether a post holds an active edit lock, the current user's lock included.
	 *
	 * WordPress' wp_check_post_lock() skips the current user's lock, so `_edit_lock` (`time:user`) is read directly. A malformed lock is no lock.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function post_open_in_editor( int $post_id ): bool {
		$lock = get_post_meta( $post_id, '_edit_lock', true );

		if ( ! is_string( $lock ) || 1 !== preg_match( '/^(\d+):[1-9]\d*\z/', $lock, $parts ) ) {
			return false;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress' own lock window filter.
		return (int) $parts[1] > time() - (int) apply_filters( 'wp_check_post_lock_window', 150 );
	}

	/**
	 * Keep only known SEO fields, sanitized by type.
	 *
	 * A URL that sanitizes to nothing is refused: written as empty, it would clear the stored URL.
	 * Text that still holds a style after sanitizing is refused, as the CSS guard checks it.
	 *
	 * @param array<string, mixed> $seo Raw fields.
	 * @return array<string, string|bool>|\WP_Error Error when a non-empty URL is not one WordPress accepts or text holds a style.
	 */
	private function sanitize_seo_fields( array $seo ): array|\WP_Error {
		$clean = [];

		foreach ( $seo as $field => $value ) {
			if ( in_array( $field, self::SEO_TEXT_FIELDS, true ) ) {
				$clean[ $field ] = sanitize_text_field( (string) $value );
				$error           = CssGuard::check_seo_text( $clean[ $field ], "seo.$field" );

				if ( null !== $error ) {
					return $error;
				}
			} elseif ( in_array( $field, self::SEO_URL_FIELDS, true ) ) {
				$clean[ $field ] = esc_url_raw( (string) $value );

				if ( '' === $clean[ $field ] && '' !== trim( (string) $value ) ) {
					return new \WP_Error(
						'bricks_mcp_invalid_seo_url',
						/* translators: %s: SEO field name */
						sprintf( __( '%s is not a URL WordPress accepts, so no SEO field was changed. Send an http or https URL, or an empty or whitespace-only string to clear the field.', 'bricks-mcp' ), $field ),
						[ 'status' => 400 ]
					);
				}
			} elseif ( in_array( $field, self::SEO_ROBOTS_FIELDS, true ) ) {
				$clean[ $field ] = (bool) $value;
			}
		}

		return $clean;
	}

	/**
	 * Detect the active SEO plugin, or `bricks` when there is none.
	 *
	 * @return string
	 */
	private function detect_seo_source(): string {
		return $this->active_seo_plugins()[0] ?? 'bricks';
	}

	/**
	 * Active SEO plugins, the one bricks-mcp reads and writes first.
	 *
	 * @return string[]
	 */
	private function active_seo_plugins(): array {
		$active = [
			'yoast'    => class_exists( 'WPSEO_Options' ),
			'rankmath' => class_exists( 'RankMath' ),
			'seopress' => class_exists( 'SeoPress_Seo_Metabox' ) || function_exists( 'seopress_init' ),
			'slimseo'  => class_exists( 'SlimSEO\MetaTags\Title' ),
		];

		return array_keys( array_filter( $active ) );
	}

	/**
	 * Tags the page prints next to the active SEO plugin's own: other active SEO plugins, Bricks SEO or Open Graph
	 * output that is still on, and the Bricks page settings of the post that output prints. Empty without an SEO plugin.
	 *
	 * Global Bricks settings are only reported, never changed.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, array<string, mixed>> Each with `severity`, `type`, `message`, `fix`, and `staleValues` for stale page settings.
	 */
	public function seo_output_warnings( int $post_id ): array {
		$plugins = $this->active_seo_plugins();

		if ( array() === $plugins ) {
			return [];
		}

		$source   = self::SEO_PLUGIN_NAMES[ $plugins[0] ];
		$warnings = [];

		if ( count( $plugins ) > 1 ) {
			$names      = array_map( static fn( string $plugin ): string => self::SEO_PLUGIN_NAMES[ $plugin ], $plugins );
			$warnings[] = $this->seo_warning(
				'warning',
				'multiple_seo_plugins',
				/* translators: 1: active SEO plugins, 2: SEO plugin bricks-mcp uses */
				sprintf( __( 'More than one SEO plugin is active (%1$s). bricks-mcp reads and writes %2$s only; the others may print their own tags.', 'bricks-mcp' ), implode( ', ', $names ), $source ),
				sprintf( 'If the published page head carries more than one set of SEO tags, ask the site owner to deactivate %s.', implode( ', ', array_slice( $names, 1 ) ) )
			);
		}

		if ( 'rankmath' === $plugins[0] && ! $this->rank_math_prints_head() ) {
			$warnings[] = $this->seo_warning(
				'warning',
				'rank_math_setup_unfinished',
				__( 'Rank Math setup is unfinished, so Rank Math prints no SEO tags in the page head. The SEO meta is saved but will not render until the setup is completed or skipped in Rank Math.', 'bricks-mcp' ),
				'Ask the site owner to open the Rank Math setup wizard in WordPress admin and either connect a Rank Math account or skip that step. bricks-mcp never changes Rank Math settings.'
			);
		}

		$global = get_option( 'bricks_global_settings', [] );
		$global = is_array( $global ) ? $global : [];
		$page   = $this->bricks_page_settings( $post_id );

		foreach ( self::BRICKS_SEO_OUTPUTS as $switch => $output ) {
			if ( ! empty( $global[ $switch ] ) ) {
				continue;
			}

			$turn_off   = sprintf( 'turn on "%1$s" (%2$s) in Bricks > Settings > General', $output['label'], $switch );
			$warnings[] = $this->seo_warning(
				'warning',
				'bricks_' . $output['type'] . '_output',
				/* translators: 1: SEO or Open Graph, 2: SEO plugin name */
				sprintf( __( 'Bricks settings allow its own %1$s tags next to %2$s, so the page may carry two sets. The published page head decides what is live.', 'bricks-mcp' ), $output['kind'], $source ),
				sprintf( 'If the published page head shows these tags and no page relies on Bricks for a directive such as nosnippet, ask the site owner to %1$s. bricks-mcp never changes global Bricks settings. A %2$s filter that turns the output off only answers on a page request, so this check reads the setting alone; confirm such a filter in the published page head.', $turn_off, $output['filter'] )
			);

			$stale = $this->bricks_stale_seo_values( $page, $output['settings'] );

			if ( array() === $stale ) {
				continue;
			}

			$keys   = implode( ', ', array_keys( $stale ) );
			$robots = (array) ( $stale[ self::BRICKS_ROBOTS_SETTING ] ?? [] );
			// Crawlers read robots directives case-insensitively, so a stored NOINDEX blocks indexing too.
			$blocking = array_values( array_filter( $robots, static fn( string $directive ): bool => in_array( strtolower( trim( $directive ) ), self::ROBOTS_BLOCKING_DIRECTIVES, true ) ) );
			$kept     = array_values( array_diff( $robots, $blocking ) );
			/* translators: 1: Bricks page setting keys, 2: SEO plugin name */
			$message = sprintf( __( 'The Bricks page settings of this post still hold %1$s. These settings indicate possible output next to %2$s; the published page head decides what is live.', 'bricks-mcp' ), $keys, $source );
			$fix     = sprintf( 'Clear %1$s with bricks/set-page-settings by sending each as null', $keys );

			// Only noindex and none drop the page; nofollow alone keeps it indexed and stops crawlers following its links.
			$deindexing = array_filter( $blocking, static fn( string $directive ): bool => in_array( strtolower( trim( $directive ) ), self::ROBOTS_DEINDEXING_DIRECTIVES, true ) );

			if ( array() !== $deindexing ) {
				/* translators: %s: robots directives */
				$message .= ' ' . sprintf( __( 'If that output is live, its robots tag says %s and crawlers may drop the page.', 'bricks-mcp' ), implode( ', ', $blocking ) );
			} elseif ( array() !== $blocking ) {
				/* translators: %s: robots directives */
				$message .= ' ' . sprintf( __( 'If that output is live, its robots tag says %s and crawlers may not follow the links on the page.', 'bricks-mcp' ), implode( ', ', $blocking ) );
			}

			// Clearing the whole robots setting would also drop directives such as nosnippet that block nothing.
			if ( array() !== $blocking && array() !== $kept ) {
				$clear = array_diff( array_keys( $stale ), [ self::BRICKS_ROBOTS_SETTING ] );
				$fix   = sprintf( 'send %1$s as %2$s with bricks/set-page-settings, which drops %3$s and keeps the other robots directives', self::BRICKS_ROBOTS_SETTING, wp_json_encode( $kept ), implode( ', ', $blocking ) );
				$fix   = array() === $clear ? ucfirst( $fix ) : sprintf( 'Clear %1$s by sending each as null and %2$s', implode( ', ', $clear ), $fix );
			} elseif ( array() !== $robots && array() === $blocking ) {
				$clear = array_diff( array_keys( $stale ), [ self::BRICKS_ROBOTS_SETTING ] );
				$fix   = array() === $clear
					? sprintf( 'Keep %1$s as %2$s', self::BRICKS_ROBOTS_SETTING, wp_json_encode( array_values( $robots ) ) )
					: sprintf( 'Clear %1$s by sending each as null and keep %2$s as %3$s', implode( ', ', $clear ), self::BRICKS_ROBOTS_SETTING, wp_json_encode( array_values( $robots ) ) );
			}

			$fix = array() !== $robots && array() === $blocking
				? sprintf( '%1$s. Suggest disabling Bricks SEO output (%2$s) only when another source already emits the directive; otherwise disabling it removes the stored directive from the page.', $fix, $switch )
				: sprintf( '%1$s, or, if no page relies on Bricks for a directive such as nosnippet, ask the site owner to %2$s.', $fix, $turn_off );

			$warnings[] = $this->seo_warning(
				array() !== $blocking ? 'error' : 'warning',
				'bricks_' . $output['type'] . '_stale_values',
				$message,
				$fix
			) + [ 'staleValues' => $stale ];
		}

		return $warnings;
	}

	/**
	 * Whether Rank Math loads its head output, read from the registration flag its frontend checks.
	 *
	 * @return bool
	 */
	private function rank_math_prints_head(): bool {
		if ( ! function_exists( 'rank_math' ) ) {
			return true;
		}

		$registration = rank_math()->registration ?? null;

		return ! is_object( $registration ) || empty( $registration->invalid );
	}

	/**
	 * One SEO output warning.
	 *
	 * @param string $severity `error` or `warning`.
	 * @param string $type     Warning type.
	 * @param string $message  What the page prints.
	 * @param string $fix      How to stop it.
	 * @return array<string, string>
	 */
	private function seo_warning( string $severity, string $type, string $message, string $fix ): array {
		return [
			'severity' => $severity,
			'type'     => $type,
			'message'  => $message,
			'fix'      => $fix,
		];
	}

	/**
	 * Non-empty Bricks page settings among the given keys, robots as a directive list and the sharing image as its dynamic tag or URL.
	 *
	 * @param array<string, mixed> $page Page settings.
	 * @param string[]             $keys Setting keys.
	 * @return array<string, string|string[]>
	 */
	private function bricks_stale_seo_values( array $page, array $keys ): array {
		$stale = [];

		foreach ( $keys as $key ) {
			$value = $page[ $key ] ?? null;

			if ( self::BRICKS_ROBOTS_SETTING === $key ) {
				$value = $this->bricks_robots( $page );
			} elseif ( self::BRICKS_IMAGE_SETTING === $key ) {
				// Bricks prints the dynamic image first and falls back to the saved URL; a whitespace-only tag names no image.
				$tag   = is_array( $value ) ? ( $value['useDynamicData'] ?? null ) : null;
				$tag   = is_string( $tag ) ? trim( $tag ) : $tag;
				$value = is_array( $value ) ? ( empty( $tag ) ? ( $value['url'] ?? null ) : $tag ) : null;
			}

			if ( ! is_array( $value ) ) {
				$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			}

			if ( '' !== $value && array() !== $value ) {
				$stale[ $key ] = $value;
			}
		}

		return $stale;
	}

	/**
	 * SEO fields the active source stores.
	 *
	 * @return string[]
	 */
	public function stored_seo_fields(): array {
		return $this->supported_seo_fields( $this->detect_seo_source() );
	}

	/**
	 * SEO text fields the active source stores.
	 *
	 * @return string[]
	 */
	public function stored_seo_text_fields(): array {
		return array_values( array_intersect( self::SEO_TEXT_FIELDS, $this->stored_seo_fields() ) );
	}

	/**
	 * Fields a source can store.
	 *
	 * @param string $source SEO source.
	 * @return string[]
	 */
	private function supported_seo_fields( string $source ): array {
		return match ( $source ) {
			'slimseo' => array_keys( self::SLIM_SEO_FIELDS ),
			'bricks'  => array_merge( array_keys( self::BRICKS_SEO_SETTINGS ), [ 'ogImage' ], self::SEO_ROBOTS_FIELDS ),
			default   => array_merge( array_keys( self::SEO_META_KEYS[ $source ] ), self::SEO_ROBOTS_FIELDS ),
		};
	}

	/**
	 * Read the normalized fields a source supports.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $source  SEO source.
	 * @return array<string, string|bool>
	 */
	private function read_seo_fields( int $post_id, string $source ): array {
		if ( 'bricks' === $source ) {
			return $this->read_bricks_seo( $post_id );
		}

		if ( 'slimseo' === $source ) {
			return $this->slim_seo_fields( $this->slim_seo_meta( $post_id ) );
		}

		$fields = [];

		foreach ( self::SEO_META_KEYS[ $source ] as $field => $meta_key ) {
			$fields[ $field ] = (string) get_post_meta( $post_id, $meta_key, true );
		}

		return $fields + $this->read_plugin_robots( $post_id, $source );
	}

	/**
	 * Read noindex and nofollow from a plugin.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $source  SEO plugin.
	 * @return array<string, bool>
	 */
	private function read_plugin_robots( int $post_id, string $source ): array {
		if ( 'rankmath' === $source ) {
			$robots = $this->rank_math_robots( $post_id );

			return [
				'noindex'  => in_array( 'noindex', $robots, true ),
				'nofollow' => in_array( 'nofollow', $robots, true ),
			];
		}

		$robots = [];

		foreach ( self::SEO_ROBOTS_META_KEYS[ $source ] as $field => $meta_key ) {
			$robots[ $field ] = (string) get_post_meta( $post_id, $meta_key, true ) === self::SEO_ROBOTS_ON_VALUE[ $source ];
		}

		if ( 'yoast' === $source && ! in_array( (string) get_post_meta( $post_id, self::SEO_ROBOTS_META_KEYS['yoast']['noindex'], true ), [ '1', '2' ], true ) ) {
			$robots['noindex'] = (bool) \WPSEO_Options::get( 'noindex-' . get_post_type( $post_id ), false );
		}

		return $robots;
	}

	/**
	 * Write already sanitized, supported fields.
	 *
	 * The metadata functions keep a revision's write on the revision it is read from; the post meta ones would redirect it to the parent.
	 *
	 * @param int                        $post_id Post ID.
	 * @param string                     $source  SEO source.
	 * @param array<string, string|bool> $fields  Fields to write.
	 * @return true|\WP_Error Error when the database did not save a field.
	 */
	private function write_seo_fields( int $post_id, string $source, array $fields ): bool|\WP_Error {
		if ( 'bricks' === $source ) {
			return $this->write_bricks_seo( $post_id, $fields );
		}

		if ( 'slimseo' === $source ) {
			return $this->write_slim_seo( $post_id, $fields );
		}

		$failed  = [];
		$ignored = [];
		$kept_on = false;

		foreach ( self::SEO_META_KEYS[ $source ] as $field => $meta_key ) {
			if ( array_key_exists( $field, $fields ) && ! $this->update_seo_meta( $post_id, $meta_key, $fields[ $field ] ) ) {
				$failed[] = $field;
			}
		}

		if ( 'rankmath' === $source ) {
			foreach ( self::RANK_MATH_IMAGE_ID_KEYS as $field => $id_key ) {
				if ( ! array_key_exists( $field, $fields ) ) {
					continue;
				}

				$image_id = '' === $fields[ $field ] ? 0 : attachment_url_to_postid( $fields[ $field ] );

				if ( $image_id > 0 ) {
					if ( ! $this->update_seo_meta( $post_id, $id_key, $image_id ) ) {
						$failed[] = $field;
					}
				} else {
					delete_metadata( 'post', $post_id, $id_key );
				}
			}

			// Rank Math ignores every Twitter override while the use-Facebook toggle is on, so a refused toggle fails them all.
			// With a Twitter field unsaved, a clear included, switching the toggle off would show that field's stale stored value,
			// so it keeps its value.
			$twitter   = array_intersect_key( $fields, array_flip( [ 'twitterTitle', 'twitterDescription', 'twitterImage' ] ) );
			$overrides = array_keys( array_filter( $twitter, static fn( mixed $value ): bool => '' !== $value ) );
			$kept_on   = array() !== array_intersect( array_keys( $twitter ), $failed );
			$toggle_on = $kept_on
				? 'off' !== (string) get_post_meta( $post_id, 'rank_math_twitter_use_facebook', true )
				: array() !== $overrides && ! $this->update_seo_meta( $post_id, 'rank_math_twitter_use_facebook', 'off' );

			if ( $toggle_on ) {
				$ignored = array_values( array_diff( $overrides, $failed ) );
				$failed  = array_merge( $failed, $overrides );
			}
		}

		$failed = array_values( array_unique( array_merge( $failed, $this->write_plugin_robots( $post_id, $source, $fields ) ) ) );

		if ( array() !== $failed ) {
			return $this->seo_write_failed( $failed, $ignored, $kept_on );
		}

		return true;
	}

	/**
	 * Update one SEO meta row.
	 *
	 * WordPress's update_metadata() returns false both for a value already stored and for a write the database refused,
	 * so the stored value decides which it was. That false also keeps the request's meta cache, which is stale when another
	 * request saved the same value after this one read it, so the stored value is read afresh.
	 *
	 * @param int    $post_id  Post ID; a revision keeps its own row.
	 * @param string $meta_key Meta key.
	 * @param mixed  $value    Value to store; slashed here because update_metadata() unslashes, which would drop literal backslashes.
	 * @return bool Whether the row now holds the value.
	 */
	private function update_seo_meta( int $post_id, string $meta_key, mixed $value ): bool {
		if ( false !== update_metadata( 'post', $post_id, $meta_key, wp_slash( $value ) ) ) {
			return true;
		}

		wp_cache_delete( $post_id, 'post_meta' );

		return (string) maybe_serialize( get_post_meta( $post_id, $meta_key, true ) ) === (string) maybe_serialize( $value );
	}

	/**
	 * Error for SEO fields the database did not save.
	 *
	 * @param string[] $fields  Fields not saved, or saved but ignored.
	 * @param string[] $ignored Of those, the Twitter overrides saved but ignored because Rank Math's use-Facebook toggle stayed on.
	 * @param bool     $kept_on Whether the toggle was left on because another Twitter override was not saved, not refused.
	 * @return \WP_Error
	 */
	private function seo_write_failed( array $fields, array $ignored = [], bool $kept_on = false ): \WP_Error {
		$unsaved  = array_values( array_diff( $fields, $ignored ) );
		$messages = [];

		if ( array() !== $unsaved ) {
			/* translators: %s: comma-separated SEO field names */
			$messages[] = sprintf( __( 'The database did not save %s, so those fields keep their stored values.', 'bricks-mcp' ), implode( ', ', $unsaved ) );
		}

		if ( array() !== $ignored && $kept_on ) {
			/* translators: %s: comma-separated SEO field names */
			$messages[] = sprintf( __( 'Rank Math\'s use-Facebook toggle was left on, so inheritance stays enabled. Rank Math ignores the saved %s.', 'bricks-mcp' ), implode( ', ', $ignored ) );
		} elseif ( array() !== $ignored ) {
			/* translators: %s: comma-separated SEO field names */
			$messages[] = sprintf( __( 'The database did not switch off Rank Math\'s use-Facebook toggle, so Rank Math ignores the saved %s.', 'bricks-mcp' ), implode( ', ', $ignored ) );
		}

		$messages[] = __( 'Re-read the SEO before retrying.', 'bricks-mcp' );

		return new \WP_Error(
			'bricks_mcp_seo_write_failed',
			implode( ' ', $messages ),
			[
				'status'       => 500,
				'failedFields' => $fields,
			]
		);
	}

	/**
	 * Write noindex and nofollow to a plugin.
	 *
	 * @param int                        $post_id Post ID.
	 * @param string                     $source  SEO plugin.
	 * @param array<string, string|bool> $fields  Fields being written.
	 * @return string[] Fields the database did not save.
	 */
	private function write_plugin_robots( int $post_id, string $source, array $fields ): array {
		if ( 'rankmath' === $source ) {
			$robots = $this->rank_math_robots( $post_id );

			foreach ( self::SEO_ROBOTS_FIELDS as $field ) {
				if ( array_key_exists( $field, $fields ) ) {
					$robots = $this->toggle_directive( $robots, $field, (bool) $fields[ $field ] );
					$robots = $this->toggle_directive( $robots, self::RANK_MATH_POSITIVE_DIRECTIVES[ $field ], ! $fields[ $field ] );
				}
			}

			$requested = array_values( array_intersect( self::SEO_ROBOTS_FIELDS, array_keys( $fields ) ) );

			if ( array() !== $requested && ! $this->update_seo_meta( $post_id, 'rank_math_robots', $robots ) && ! $this->rank_math_holds_robots( $post_id, $robots ) ) {
				return $requested;
			}

			return [];
		}

		$failed = [];

		foreach ( self::SEO_ROBOTS_META_KEYS[ $source ] as $field => $meta_key ) {
			if ( array_key_exists( $field, $fields ) ) {
				$off_value = 'yoast' === $source && 'noindex' === $field ? '2' : '';

				if ( ! $this->update_seo_meta( $post_id, $meta_key, $fields[ $field ] ? self::SEO_ROBOTS_ON_VALUE[ $source ] : $off_value ) ) {
					$failed[] = $field;
				}
			}
		}

		return $failed;
	}

	/**
	 * Rank Math robots directives of a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	private function rank_math_robots( int $post_id ): array {
		$robots = get_post_meta( $post_id, 'rank_math_robots', true );

		return is_array( $robots ) ? array_values( $robots ) : [];
	}

	/**
	 * Whether a post's Rank Math robots hold the same directives as a list, in any order.
	 *
	 * Called after update_seo_meta() refreshed the meta cache, so the stored row is read afresh.
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $robots  Directives.
	 * @return bool
	 */
	private function rank_math_holds_robots( int $post_id, array $robots ): bool {
		$stored = array_unique( $this->rank_math_robots( $post_id ) );
		$robots = array_unique( $robots );

		sort( $stored );
		sort( $robots );

		return $stored === $robots;
	}

	/**
	 * Slim SEO's per-post settings array.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>
	 */
	private function slim_seo_meta( int $post_id ): array {
		$slim = get_post_meta( $post_id, 'slim_seo', true );

		return is_array( $slim ) ? $slim : [];
	}

	/**
	 * Fields of a Slim SEO settings array.
	 *
	 * @param array<string, mixed> $slim Slim SEO settings.
	 * @return array<string, string|bool>
	 */
	private function slim_seo_fields( array $slim ): array {
		$fields = [];

		foreach ( self::SLIM_SEO_FIELDS as $field => $key ) {
			$fields[ $field ] = in_array( $field, self::SEO_ROBOTS_FIELDS, true ) ? (bool) ( $slim[ $key ] ?? false ) : (string) ( $slim[ $key ] ?? '' );
		}

		return $fields;
	}

	/**
	 * Merge fields into Slim SEO's per-post settings array.
	 *
	 * Like Slim SEO's own editor, a cleared field drops its key, noindex is stored as 1, and an empty array deletes the meta.
	 * The metadata functions keep a revision's write on the revision; the post meta ones would redirect it to the parent.
	 * The delete matches the value read in one statement, so a record saved after the read is kept and the clear fails as not applied.
	 *
	 * @param int                        $post_id Post ID.
	 * @param array<string, string|bool> $fields  Fields to write.
	 * @return true|\WP_Error Error when the database refuses the write or delete, or a newer save keeps the record.
	 */
	private function write_slim_seo( int $post_id, array $fields ): bool|\WP_Error {
		$stored = get_post_meta( $post_id, 'slim_seo', true );
		$slim   = is_array( $stored ) ? $stored : [];

		foreach ( self::SLIM_SEO_FIELDS as $field => $key ) {
			if ( ! array_key_exists( $field, $fields ) ) {
				continue;
			}

			if ( '' === $fields[ $field ] || false === $fields[ $field ] ) {
				unset( $slim[ $key ] );
			} else {
				$slim[ $key ] = true === $fields[ $field ] ? 1 : $fields[ $field ];
			}
		}

		if ( array() !== $slim ) {
			if ( $this->update_seo_meta( $post_id, 'slim_seo', $slim ) ) {
				return true;
			}

			// One row holds every field, so a refused write fails only the fields the record does not already hold.
			$held   = $this->slim_seo_fields( $this->slim_seo_meta( $post_id ) );
			$failed = array_keys( array_diff_key( $fields, array_intersect_assoc( $fields, $held ) ) );

			return array() === $failed ? true : $this->seo_write_failed( $failed );
		}

		if ( ! metadata_exists( 'post', $post_id, 'slim_seo' ) ) {
			wp_cache_delete( $post_id, 'post_meta' );
			if ( ! metadata_exists( 'post', $post_id, 'slim_seo' ) ) {
				return true;
			}
		}

		$deleted = $this->delete_post_meta_if_unchanged( $post_id, 'slim_seo', $stored );

		if ( false === $deleted ) {
			return new \WP_Error( 'bricks_mcp_seo_write_failed', __( 'The database did not delete the cleared Slim SEO record, so its fields are still stored. Re-read the SEO before retrying.', 'bricks-mcp' ), [ 'status' => 500 ] );
		}

		if ( 0 === $deleted ) {
			wp_cache_delete( $post_id, 'post_meta' );
			if ( metadata_exists( 'post', $post_id, 'slim_seo' ) ) {
				return new \WP_Error( 'bricks_mcp_seo_changed', __( 'The Slim SEO record was saved again while it was being cleared, so the newer save was kept and nothing was cleared. Re-read the SEO before retrying.', 'bricks-mcp' ), [ 'status' => 409 ] );
			}
		}

		return true;
	}

	/**
	 * Check the post's page template against the theme this request loaded and reset one it lacks to default, in one transaction.
	 *
	 * @param int    $post_id   Post ID.
	 * @param bool   $may_write Whether an invalid template may be written; false reports it failed.
	 * @param string $original  Template this request read before it saved the status, the only one it may reset.
	 * @return array{status: string, template: string, outcome: string}|\WP_Error Outcome kept, reset, failed, vetoed, unlocked, retry or unknown.
	 * @throws \Throwable A template callback's error, after the transaction commits what callbacks saved, without the reset.
	 */
	private function reset_page_template( int $post_id, bool $may_write, string $original ): array|\WP_Error {
		global $wpdb;

		$errors = count( (array) ( $GLOBALS['EZSQL_ERROR'] ?? [] ) );
		$tables = [ $wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->options ];

		if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control and the storage engine, which WordPress does not cache.
		$token = bin2hex( random_bytes( 16 ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the six table names are spread into the six placeholders.
		$innodb = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' AND TABLE_NAME IN ( %s, %s, %s, %s, %s, %s )", ...$tables ) );

		$wpdb->query( $wpdb->prepare( 'SET @bricks_mcp_template_reset = %s', $token ) );

		if ( count( $tables ) !== $innodb || false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' ) ) {
			$post = get_post( $post_id );

			if ( null === $post ) {
				return new \WP_Error( 'bricks_mcp_post_not_found', __( 'The post was permanently deleted while its status was being changed.', 'bricks-mcp' ), [ 'status' => 404 ] );
			}

			$template = (string) get_page_template_slug( $post );

			return [
				'status'   => $post->post_status,
				'template' => $template,
				'outcome'  => '' === $template || isset( wp_get_theme()->get_page_templates( $post )[ $template ] ) ? 'kept' : 'failed',
			];
		}

		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( 'SAVEPOINT bricks_mcp_template_reset' );

		$writing = false;

		try {
			$result = $this->locked_page_template_reset( $post_id, $token, $may_write, $original, static fn(): bool => count( (array) ( $GLOBALS['EZSQL_ERROR'] ?? [] ) ) !== $errors, $writing );
		} catch ( \Throwable $error ) {
			// Keep what callbacks saved before the error, as WordPress would without this transaction: undo only a reset that was
			// being written, and everything when that undo fails.
			if ( ! $writing || false !== $wpdb->query( 'ROLLBACK TO SAVEPOINT bricks_mcp_template_reset' ) ) {
				$wpdb->query( 'COMMIT' );
			} else {
				$wpdb->query( 'ROLLBACK' );
			}

			throw $error;
		}

		$alive     = false !== $wpdb->query( 'RELEASE SAVEPOINT bricks_mcp_template_reset' );
		$committed = false !== $wpdb->query( 'COMMIT' ) && $alive && $token === $wpdb->get_var( 'SELECT @bricks_mcp_template_reset' );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! $committed && in_array( $result['outcome'], [ 'retry', 'written' ], true ) ) {
			$result['outcome'] = 'unknown';
			wp_cache_delete( $post_id, 'posts' );
		} elseif ( 'written' === $result['outcome'] ) {
			$result['outcome'] = 'reset';
		} else {
			return $result;
		}

		wp_cache_delete( $post_id, 'post_meta' );
		wp_cache_set_posts_last_changed();

		return $result;
	}

	/**
	 * Inside reset_page_template()'s transaction, lock what the template check reads, check it and write the reset.
	 *
	 * @param int      $post_id   Post ID.
	 * @param string   $token     Value of @bricks_mcp_template_reset on this connection.
	 * @param bool     $may_write Whether an invalid template may be written.
	 * @param string   $original  Template this request read before it saved the status, the only one it may reset.
	 * @param callable $failed    Whether a query failed since the transaction began.
	 * @param bool     $writing   Set once the reset UPDATE is sent, after the savepoint that undoes it.
	 * @return array{status: string, template: string, outcome: string}|\WP_Error Outcome kept, failed, vetoed, unlocked, retry or written.
	 */
	private function locked_page_template_reset( int $post_id, string $token, bool $may_write, string $original, callable $failed, bool &$writing ): array|\WP_Error {
		global $wpdb;

		$options     = [ 'stylesheet', 'template', 'show_on_front', 'page_on_front', 'page_for_posts' ];
		$from        = [
			'post'  => $wpdb->prepare( "{$wpdb->posts} WHERE ID = %d", $post_id ),
			'meta'  => $wpdb->prepare( "{$wpdb->postmeta} WHERE post_id = %d", $post_id ),
			'terms' => $wpdb->prepare( "{$wpdb->term_relationships} AS tr INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN {$wpdb->terms} AS t ON t.term_id = tt.term_id WHERE tr.object_id = %d", $post_id ),
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the five option names are spread into the five placeholders.
			'theme' => $wpdb->prepare( "{$wpdb->options} WHERE option_name IN ( %s, %s, %s, %s, %s )", ...$options ),
		];
		$query       = [
			'post'  => "SELECT * FROM {$from['post']}",
			'meta'  => "SELECT meta_id, meta_key, meta_value FROM {$from['meta']} ORDER BY meta_id",
			'terms' => "SELECT t.*, tt.*, tr.term_order FROM {$from['terms']} ORDER BY tt.term_taxonomy_id",
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the five option names are spread into the five placeholders.
			'theme' => $wpdb->prepare( "SELECT ( SELECT option_value FROM {$wpdb->options} WHERE option_name = %s ) AS stylesheet, ( SELECT option_value FROM {$wpdb->options} WHERE option_name = %s ) AS template, ( SELECT option_value FROM {$wpdb->options} WHERE option_name = %s ) AS show_on_front, ( SELECT option_value FROM {$wpdb->options} WHERE option_name = %s ) AS page_on_front, ( SELECT option_value FROM {$wpdb->options} WHERE option_name = %s ) AS page_for_posts", ...$options ),
		];
		$hash        = static fn( string $columns, string $table ): string => "( SELECT CONCAT( COUNT(*), ':', BIT_XOR( CAST( CONV( LEFT( MD5( CONCAT_WS( 0x1f, {$columns} ) ), 16 ), 16, 10 ) AS UNSIGNED ) ) ) FROM {$table} )";
		$fingerprint = 'CONCAT_WS( 0x1f, ' . implode(
			', ',
			[
				$hash( 'ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_password, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, comment_count', $from['post'] ),
				$hash( 'meta_id, ISNULL( meta_key ), meta_key, ISNULL( meta_value ), meta_value', $from['meta'] ),
				$hash( 't.term_id, t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.term_id, tt.taxonomy, tt.description, tt.parent, tt.count, tr.term_order', $from['terms'] ),
				$hash( 'option_name, option_value', $from['theme'] ),
			]
		) . ' )';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- every read must lock its rows in this transaction, which the object cache cannot do; the queries are prepared above.
		$wpdb->get_var( $query['post'] . ' FOR UPDATE' );
		$wpdb->get_results( $query['meta'] . ' FOR UPDATE' );
		$state = [
			'fingerprint' => $wpdb->get_var( "SELECT {$fingerprint}" ),
			'post'        => $wpdb->get_row( $query['post'] ),
			'meta'        => (array) $wpdb->get_results( $query['meta'] ),
			'terms'       => (array) $wpdb->get_results( $query['terms'] ),
			'theme'       => $wpdb->get_row( $query['theme'] ),
		];

		if ( $failed() || null === $state['theme'] ) {
			return [
				'status'   => '',
				'template' => '',
				'outcome'  => 'unlocked',
			];
		}

		if ( null === $state['post'] ) {
			return new \WP_Error( 'bricks_mcp_post_not_found', __( 'The post was permanently deleted while its status was being changed.', 'bricks-mcp' ), [ 'status' => 404 ] );
		}

		$row        = $this->page_template_row( $state['meta'] );
		$stored     = (string) $row?->meta_value;
		$stylesheet = (string) $state['theme']->stylesheet;
		$parent     = (string) $state['theme']->template;
		$loaded     = [ get_theme_root( $stylesheet ) . "/{$stylesheet}", get_theme_root( $parent ) . "/{$parent}" ] === [ $GLOBALS['wp_stylesheet_path'] ?? null, $GLOBALS['wp_template_path'] ?? null ] && get_stylesheet() === $stylesheet && get_template() === $parent && ! did_action( 'switch_theme' ) && ! wp_is_recovery_mode();
		$result     = [
			'status'   => (string) $state['post']->post_status,
			'template' => '',
			'outcome'  => 'kept',
		];

		if ( ! $loaded ) {
			return $result;
		}

		$names  = array_diff( $options, [ 'stylesheet', 'template' ] );
		$locked = array_filter( array_intersect_key( (array) $state['theme'], array_flip( $names ) ), 'is_string' );
		$blog   = get_current_blog_id();
		// The options as get_option() would load them from the locked rows: they pass the alloptions filter, as every load of the
		// options does, and an option no row or filter provides is missing, never this request's cached value.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's filter, run as wp_load_alloptions() does.
		$all = (array) apply_filters( 'alloptions', $locked + array_diff_key( (array) wp_cache_get( 'alloptions', 'options' ), array_flip( $names ) ) );
		$pin = static function ( $pre, string $name, $fallback = false ) use ( $all, $blog ): mixed {
			if ( false !== $pre || get_current_blog_id() !== $blog ) {
				return $pre;
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's filters, run as get_option() does.
			return isset( $all[ $name ] ) ? apply_filters( "option_{$name}", maybe_unserialize( $all[ $name ] ), $name ) : apply_filters( "default_option_{$name}", $fallback, $name, false );
		};
		// A missing option that defaults to false cannot be returned through pre_option, so its cached value is replaced last.
		$missing = static fn( $value, string $name ): mixed => get_current_blog_id() === $blog && ! isset( $all[ $name ] ) ? false : $value;
		$check   = static function () use ( $post_id, $stylesheet, $names, $pin, $missing ): array {
			foreach ( $names as $name ) {
				add_filter( "pre_option_{$name}", $pin, PHP_INT_MAX, 3 );
				add_filter( "option_{$name}", $missing, PHP_INT_MAX, 2 );
			}

			try {
				$now      = get_post( $post_id );
				$template = (string) get_page_template_slug( $now );

				return [ $template, '' === $template || isset( wp_get_theme( $stylesheet )->get_page_templates( $now )[ $template ] ) ];
			} finally {
				foreach ( $names as $name ) {
					remove_filter( "pre_option_{$name}", $pin, PHP_INT_MAX );
					remove_filter( "option_{$name}", $missing, PHP_INT_MAX );
				}
			}
		};

		if ( ! $stored || 'default' === $stored ) {
			[ $result['template'], $valid ] = $check();

			return [ 'outcome' => $valid ? 'kept' : 'failed' ] + $result;
		}

		$post   = sanitize_post( clone $state['post'], 'raw' );
		$cached = [
			[ $post_id, 'posts', $post ],
			[ $post_id, 'post_meta', [] ],
		];

		foreach ( $state['meta'] as $field ) {
			$cached[1][2][ $field->meta_key ][] = $field->meta_value;
		}

		foreach ( $state['terms'] as $term ) {
			$cached[ "term {$term->term_id}" ] = [ (int) $term->term_id, 'terms', sanitize_term( clone $term, $term->taxonomy, 'raw' ) ];
		}

		foreach ( $cached as [ $key, $group, $value ] ) {
			wp_cache_set( $key, $value, $group );
		}

		wp_cache_set_posts_last_changed();
		wp_cache_set_terms_last_changed();
		$taxonomies    = get_object_taxonomies( $post->post_type );
		$relationships = array_fill_keys( $taxonomies, [] );
		$terms         = [] === $taxonomies ? [] : wp_get_object_terms(
			$post_id,
			$taxonomies,
			[
				'fields'                 => 'all_with_object_id',
				'orderby'                => 'name',
				'update_term_meta_cache' => false,
			]
		);

		if ( is_wp_error( $terms ) ) {
			return [ 'outcome' => 'retry' ] + $result;
		}

		foreach ( $terms as $term ) {
			$relationships[ $term->taxonomy ][] = $term->term_id;
		}

		foreach ( $relationships as $taxonomy => $term_ids ) {
			wp_cache_set( $post_id, $term_ids, "{$taxonomy}_relationships" );
			$cached[] = [ $post_id, "{$taxonomy}_relationships", $term_ids ];
		}

		[ $template, $valid ] = $check();
		$result['template']   = $template;
		$retry                = [ 'outcome' => 'retry' ] + $result;

		foreach ( $cached as [ $key, $group, $value ] ) {
			if ( maybe_serialize( wp_cache_get( $key, $group ) ) !== maybe_serialize( $value ) ) {
				return $retry;
			}
		}

		if ( $failed() ) {
			return $retry;
		}

		if ( $valid ) {
			return $result;
		}

		if ( $template !== $original ) {
			return $result;
		}

		if ( ! $may_write || $template !== $stored ) {
			return [ 'outcome' => 'failed' ] + $result;
		}

		$default = sanitize_meta( '_wp_page_template', 'default', 'post', get_object_subtype( 'post', $post_id ) );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's filter, run as update_metadata() does.
		if ( null !== apply_filters( 'update_post_metadata', null, $post_id, '_wp_page_template', $default, $stored ) ) {
			return [ 'outcome' => 'vetoed' ] + $result;
		}

		$write = $wpdb->prepare( "UPDATE {$wpdb->postmeta} AS m INNER JOIN ( SELECT {$fingerprint} AS fingerprint LIMIT 1 ) AS checked ON checked.fingerprint = %s SET m.meta_value = %s WHERE m.meta_id = %d AND CAST( CONVERT( m.meta_value USING utf8mb4 ) AS BINARY ) = CAST( CONVERT( %s USING utf8mb4 ) AS BINARY ) AND @bricks_mcp_template_reset = %s", $state['fingerprint'], (string) maybe_serialize( $default ), $row->meta_id, $stored, $token );

		if ( $failed() || false === $wpdb->query( 'RELEASE SAVEPOINT bricks_mcp_template_reset' ) || false === $wpdb->query( 'SAVEPOINT bricks_mcp_template_reset' ) ) {
			return $retry;
		}

		$writing = true;

		if ( 1 !== $wpdb->query( $write ) ) {
			return $retry;
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$result['outcome'] = 'written';

		return $result;
	}

	/**
	 * The first _wp_page_template row among a post's meta rows, which get_page_template_slug() reads.
	 *
	 * @param object[] $rows Meta rows with meta_key.
	 * @return object|null
	 */
	private function page_template_row( array $rows ): ?object {
		foreach ( $rows as $row ) {
			if ( '_wp_page_template' === $row->meta_key ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Delete a post meta row only while it still holds the given value.
	 *
	 * WordPress's delete_metadata() selects the matching row IDs and then deletes those IDs, so a save between the two is lost.
	 * One DELETE that matches the value cannot remove a newer save. The value is compared as bytes: the column's collation
	 * would match a save that only changed letter case or trailing spaces. Both sides are converted to utf8mb4 first, so a
	 * column in another character set than the connection, such as latin1, still matches its unchanged accented text.
	 *
	 * @param int    $post_id  Post ID; a revision keeps its own row.
	 * @param string $meta_key Meta key.
	 * @param mixed  $value    Value read before the delete.
	 * @return int|false Rows deleted, 0 when the row is gone or a newer save kept it; false when the database refused the DELETE.
	 */
	private function delete_post_meta_if_unchanged( int $post_id, string $meta_key, mixed $value ): int|false {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_metadata() cannot match the value in its DELETE; the meta cache is cleared below.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND CAST( CONVERT( meta_value USING utf8mb4 ) AS BINARY ) = CAST( CONVERT( %s USING utf8mb4 ) AS BINARY )",
				$post_id,
				$meta_key,
				maybe_serialize( $value )
			)
		);
		wp_cache_delete( $post_id, 'post_meta' );
		if ( $deleted > 0 ) {
			wp_cache_set_posts_last_changed();
		}

		return false === $deleted ? false : (int) $deleted;
	}

	/**
	 * Add or remove one robots directive.
	 *
	 * @param string[] $directives Current directives.
	 * @param string   $directive  Directive to change.
	 * @param bool     $enabled    Whether it should be present.
	 * @return string[]
	 */
	private function toggle_directive( array $directives, string $directive, bool $enabled ): array {
		$directives = array_diff( $directives, [ $directive ] );

		if ( $enabled ) {
			$directives[] = $directive;
		}

		return array_values( array_unique( $directives ) );
	}

	/**
	 * Replace the `none` directive with the `noindex` and `nofollow` it stands for.
	 *
	 * @param string[] $directives Current directives.
	 * @return string[]
	 */
	private function expand_none_directive( array $directives ): array {
		if ( ! in_array( 'none', $directives, true ) ) {
			return $directives;
		}

		return array_values( array_unique( array_merge( array_diff( $directives, [ 'none' ] ), self::SEO_ROBOTS_FIELDS ) ) );
	}

	/**
	 * Bricks page settings of a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>
	 */
	private function bricks_page_settings( int $post_id ): array {
		$settings = get_post_meta( $post_id, defined( 'BRICKS_DB_PAGE_SETTINGS' ) ? BRICKS_DB_PAGE_SETTINGS : '_bricks_page_settings', true );

		return is_array( $settings ) ? $settings : [];
	}

	/**
	 * Robots directives stored in Bricks page settings.
	 *
	 * @param array<string, mixed> $settings Page settings.
	 * @return string[]
	 */
	private function bricks_robots( array $settings ): array {
		$robots = $settings[ self::BRICKS_ROBOTS_SETTING ] ?? [];

		if ( is_string( $robots ) ) {
			$robots = preg_split( '/\s*,\s*/', $robots, -1, PREG_SPLIT_NO_EMPTY );
		}

		return is_array( $robots ) ? array_values( array_map( 'strval', $robots ) ) : [];
	}

	/**
	 * Read SEO fields from Bricks page settings.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, string|bool>
	 */
	private function read_bricks_seo( int $post_id ): array {
		$settings = $this->bricks_page_settings( $post_id );
		$robots   = $this->bricks_robots( $settings );
		$fields   = [];

		foreach ( self::BRICKS_SEO_SETTINGS as $field => $setting ) {
			$fields[ $field ] = (string) ( $settings[ $setting ] ?? '' );
		}

		$image             = $settings[ self::BRICKS_IMAGE_SETTING ] ?? [];
		$fields['ogImage'] = is_array( $image ) ? (string) ( $image['url'] ?? '' ) : '';

		foreach ( self::SEO_ROBOTS_FIELDS as $field ) {
			$fields[ $field ] = in_array( $field, $robots, true ) || in_array( 'none', $robots, true );
		}

		return $fields;
	}

	/**
	 * Write SEO fields through bricks/set-page-settings.
	 *
	 * @param int                        $post_id Post ID.
	 * @param array<string, string|bool> $fields  Fields to write.
	 * @return true|\WP_Error
	 */
	private function write_bricks_seo( int $post_id, array $fields ): bool|\WP_Error {
		$settings = [];

		foreach ( self::BRICKS_SEO_SETTINGS as $field => $setting ) {
			if ( array_key_exists( $field, $fields ) ) {
				$settings[ $setting ] = '' === $fields[ $field ] ? null : $fields[ $field ];
			}
		}

		if ( array_key_exists( 'ogImage', $fields ) ) {
			$settings[ self::BRICKS_IMAGE_SETTING ] = '' === $fields['ogImage'] ? null : [
				'url'            => $fields['ogImage'],
				'id'             => null,
				'filename'       => null,
				'useDynamicData' => null,
				'size'           => null,
			];
		}

		if ( array_intersect( self::SEO_ROBOTS_FIELDS, array_keys( $fields ) ) ) {
			$robots = $this->expand_none_directive( $this->bricks_robots( $this->bricks_page_settings( $post_id ) ) );

			foreach ( self::SEO_ROBOTS_FIELDS as $field ) {
				if ( array_key_exists( $field, $fields ) ) {
					$robots = $this->toggle_directive( $robots, $field, (bool) $fields[ $field ] );
				}
			}

			$settings[ self::BRICKS_ROBOTS_SETTING ] = array() === $robots ? null : $robots;
		}

		$result = Access::run_bricks_ability(
			'bricks/set-page-settings',
			[
				'postId'   => $post_id,
				'settings' => $settings,
			]
		);

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Title and description length audit.
	 *
	 * @param array<string, string|bool> $fields Normalized fields.
	 * @return array<string, mixed>
	 */
	private function audit_seo( array $fields ): array {
		$title_length       = mb_strlen( (string) ( $fields['title'] ?? '' ) );
		$description_length = mb_strlen( (string) ( $fields['description'] ?? '' ) );

		return [
			'titleLength'       => $title_length,
			'titleIssue'        => $this->length_issue( $title_length, 30, 60 ),
			'descriptionLength' => $description_length,
			'descriptionIssue'  => $this->length_issue( $description_length, 120, 160 ),
			'hasOgImage'        => '' !== (string) ( $fields['ogImage'] ?? '' ),
		];
	}

	/**
	 * Classify a length against a recommended range.
	 *
	 * @param int $length Length in characters.
	 * @param int $min    Recommended minimum.
	 * @param int $max    Recommended maximum.
	 * @return string|null `missing`, `too_short`, `too_long` or null when fine.
	 */
	private function length_issue( int $length, int $min, int $max ): ?string {
		if ( 0 === $length ) {
			return 'missing';
		}

		if ( $length < $min ) {
			return 'too_short';
		}

		return $length > $max ? 'too_long' : null;
	}

	/**
	 * Change a post's status.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  Target status.
	 * @param string $date    ISO 8601 date, used for `future`.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function set_post_status( int $post_id, string $status, string $date ): array|\WP_Error {
		$post     = get_post( $post_id );
		$previous = $post->post_status;
		$update   = [
			'ID'          => $post_id,
			'post_status' => $status,
		];

		if ( 'future' === $status ) {
			$timestamp = '' === $date ? false : strtotime( $date );

			if ( false === $timestamp || $timestamp < time() + MINUTE_IN_SECONDS ) {
				return new \WP_Error( 'bricks_mcp_invalid_date', __( 'Scheduling needs `date` as an ISO 8601 timestamp at least a minute in the future.', 'bricks-mcp' ), [ 'status' => 400 ] );
			}

			$update['edit_date']     = true;
			$update['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $timestamp );
			$update['post_date']     = get_date_from_gmt( $update['post_date_gmt'] );
		}

		if ( 'publish' === $status && isset( $post->post_date_gmt ) && strtotime( $post->post_date_gmt . ' UTC' ) > time() ) {
			$update['edit_date']     = true;
			$update['post_date_gmt'] = gmdate( 'Y-m-d H:i:s' );
			$update['post_date']     = get_date_from_gmt( $update['post_date_gmt'] );
		}

		if ( false !== $this->post_lock_holder( $post_id ) ) {
			return new \WP_Error( 'bricks_mcp_post_locked', __( 'Another user is editing this post right now.', 'bricks-mcp' ), [ 'status' => 409 ] );
		}

		$template = (string) get_page_template_slug( $post );
		$revision = false !== wp_is_post_revision( $post );

		// WordPress writes a revision's template meta to its parent, so a reset there would change the parent's template.
		if ( $revision && '' !== $template && ! isset( wp_get_theme()->get_page_templates( $post )[ $template ] ) ) {
			return new \WP_Error(
				'bricks_mcp_invalid_page_template',
				/* translators: %s: page template file, quoted */
				sprintf( __( 'This revision names page template %s, which the active theme does not provide. Nothing was changed. Change the status of the parent post instead.', 'bricks-mcp' ), $this->quote_template( $template ) ),
				[ 'status' => 409 ]
			);
		}

		// wp_insert_post() rejects a page template the theme lacks only after it has saved the row, so skip its check and reset one below.
		if ( ! $revision ) {
			$update['page_template'] = '';
		}

		$updated = wp_update_post( $update, true );

		wp_cache_delete( $post_id, 'posts' );
		$current = get_post( $post_id );

		// Another request may delete the post permanently meanwhile, which leaves no stored status to report.
		if ( null === $current ) {
			return new \WP_Error( 'bricks_mcp_post_not_found', __( 'The post was permanently deleted while its status was being changed.', 'bricks-mcp' ), [ 'status' => 404 ] );
		}

		$stored = $current->post_status;

		if ( is_wp_error( $updated ) ) {
			// The row may already be saved when WordPress fails later, so report the stored status too.
			return new \WP_Error(
				'bricks_mcp_status_failed',
				$stored === $previous
					? $updated->get_error_message()
					/* translators: 1: stored post status, 2: WordPress error message */
					: sprintf( __( 'WordPress saved the status as "%1$s" but then failed: %2$s', 'bricks-mcp' ), $stored, $updated->get_error_message() ),
				[
					'status'     => 500,
					'postStatus' => $stored,
				]
			);
		}

		$original  = $template;
		$reset     = false;
		$template  = '';
		$may_write = true;

		for ( $attempt = 1; ! $revision; ++$attempt ) {
			$check = $this->reset_page_template( $post_id, $may_write, $original );

			if ( is_wp_error( $check ) ) {
				return $check;
			}

			$stored    = '' === $check['status'] ? $stored : $check['status'];
			$reset     = 'reset' === $check['outcome'];
			$template  = '' === $check['template'] ? $template : $check['template'];
			$switched  = $may_write && in_array( $check['outcome'], [ 'vetoed', 'unknown' ], true );
			$may_write = $may_write && ! $switched;

			if ( $reset || 'kept' === $check['outcome'] ) {
				break;
			}

			if ( 'failed' === $check['outcome'] || ( self::TEMPLATE_RESET_ATTEMPTS <= $attempt && ! $switched ) ) {
				return new \WP_Error(
					'bricks_mcp_page_template_reset_failed',
					/* translators: 1: stored post status, 2: page template file, quoted */
					sprintf( __( 'WordPress saved the status as "%1$s" but did not reset page template %2$s to default, so later saves of this post fail with invalid_page_template. Ask an administrator to set the _wp_page_template meta to default.', 'bricks-mcp' ), $stored, $this->quote_template( $template ) ),
					[
						'status'       => 500,
						'postStatus'   => $stored,
						'pageTemplate' => $template,
					]
				);
			}
		}

		$result = [
			'postId'         => $post_id,
			'previousStatus' => $previous,
			'status'         => $stored,
		];

		if ( $reset ) {
			$result['pageTemplateReset'] = $template;
		}

		return $result;
	}

	/**
	 * Quote a stored page template for an error message on one line, cut to 100 characters.
	 *
	 * @param string $template Page template meta value.
	 * @return string
	 */
	private function quote_template( string $template ): string {
		if ( mb_strlen( $template ) > 100 ) {
			$template = mb_substr( $template, 0, 99 ) . '…';
		}

		return (string) wp_json_encode( $template, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
	}

	/**
	 * User ID holding the edit lock on a post, or false.
	 *
	 * @param int $post_id Post ID.
	 * @return int|false
	 */
	private function post_lock_holder( int $post_id ): int|false {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}

		return wp_check_post_lock( $post_id );
	}

	/**
	 * Set or remove a post's featured image.
	 *
	 * @param int $post_id       Post ID.
	 * @param int $attachment_id Attachment ID, 0 to remove.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function set_featured_image( int $post_id, int $attachment_id ): array|\WP_Error {
		$previous = (int) get_post_thumbnail_id( $post_id );

		if ( 0 === $attachment_id ) {
			if ( 0 !== $previous ) {
				delete_post_thumbnail( $post_id );
			}

			return $this->featured_image_result( $post_id, 0, $previous );
		}

		$post = get_post( $post_id );

		if ( ! post_type_supports( $post->post_type, 'thumbnail' ) ) {
			return new \WP_Error(
				'bricks_mcp_thumbnails_unsupported',
				/* translators: %s: post type */
				sprintf( __( 'Post type "%s" does not support featured images.', 'bricks-mcp' ), $post->post_type ),
				[ 'status' => 400 ]
			);
		}

		$attachment = get_post( $attachment_id );

		if ( ! $attachment || 'attachment' !== $attachment->post_type || ! wp_attachment_is_image( $attachment_id ) ) {
			return new \WP_Error(
				'bricks_mcp_attachment_invalid',
				/* translators: %d: attachment ID */
				sprintf( __( 'Attachment %d does not exist or is not an image.', 'bricks-mcp' ), $attachment_id ),
				[ 'status' => 400 ]
			);
		}

		if ( $previous !== $attachment_id ) {
			set_post_thumbnail( $post_id, $attachment_id );
		}

		if ( (int) get_post_thumbnail_id( $post_id ) !== $attachment_id ) {
			return new \WP_Error( 'bricks_mcp_featured_image_failed', __( 'WordPress did not accept the featured image.', 'bricks-mcp' ), [ 'status' => 500 ] );
		}

		return $this->featured_image_result( $post_id, $attachment_id, $previous );
	}

	/**
	 * Featured image response.
	 *
	 * @param int $post_id       Post ID.
	 * @param int $attachment_id Current attachment ID, 0 when none.
	 * @param int $previous      Previous attachment ID, 0 when none.
	 * @return array<string, mixed>
	 */
	private function featured_image_result( int $post_id, int $attachment_id, int $previous ): array {
		return [
			'postId'               => $post_id,
			'attachmentId'         => $attachment_id,
			'previousAttachmentId' => $previous,
			'url'                  => 0 === $attachment_id ? '' : (string) wp_get_attachment_url( $attachment_id ),
		];
	}

	/**
	 * Switch the editor that renders a post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $mode    `bricks` or `wordpress`.
	 * @return array<string, mixed>
	 */
	private function set_editor_mode( int $post_id, string $mode ): array {
		$meta_key = defined( 'BRICKS_DB_EDITOR_MODE' ) ? BRICKS_DB_EDITOR_MODE : '_bricks_editor_mode';
		$stored   = (string) get_post_meta( $post_id, $meta_key, true );
		$previous = in_array( $stored, [ 'bricks', 'wordpress' ], true ) ? $stored : 'default'; // phpcs:ignore WordPress.WP.CapitalPDangit -- machine identifier of the editor mode.

		update_post_meta( $post_id, $meta_key, $mode );

		return [
			'postId'       => $post_id,
			'mode'         => $mode,
			'previousMode' => $previous,
		];
	}
}
