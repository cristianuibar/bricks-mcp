<?php
/**
 * Page diagnostics and the page audit prompt.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lints stored Bricks element data and provides the audit workflow prompt.
 *
 * Checks that Bricks enforces on every write (unknown element types, invalid parent references,
 * duplicate ids, image and link shapes, circular references) are not repeated here. The query
 * objectType check is the exception: loops saved before Bricks 2.5 lack it, and Bricks then
 * rejects every write to the page, including writes to other elements.
 */
final class Quality implements Module {

	private const AREAS = [ 'content', 'header', 'footer' ];

	private const FOCUS_VALUES = [ 'all', 'seo', 'accessibility', 'performance', 'design' ];

	private const PAGE_SIZE = 200;

	private const MAX_PAGES = 50;

	private const SCRIPT_KEYS = [ 'customScriptsHeader', 'customScriptsBodyHeader', 'customScriptsBodyFooter' ];

	private const TOKEN_KEYS = [ '_background', '_typography', '_border', '_color', '_gradient' ];

	private const LAYOUT_ELEMENTS = [ 'section', 'container', 'div', 'block' ];

	private const PRINTABLE_ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}\z/';

	private const INVALID_ID = '(invalid id)';

	// A literal link fragment: the URL characters esc_url() keeps, without the "%" of an encoded fragment, the braces of dynamic data or quotes.
	private const LITERAL_FRAGMENT_PATTERN = '/^[A-Za-z0-9_.~+?#=!&;,\/:@$|*()\[\]-]{1,64}\z/';

	// An opening shortcode tag such as [3d-flip-book]; an escaped [[tag]] is literal text and a tag without a letter, such as
	// the footnote [1], is skipped. The tag must close with "]" before any other bracket outside a quoted attribute value, as
	// in [vc_btn title="Press the [ key"], so plain text such as the interval [March 1, April 1) is skipped. Like WordPress,
	// the first "]" ends the tag. The possessive group keeps a quote that is never closed from backtracking. Group 1 is the tag.
	private const SHORTCODE_PATTERN = '/(?<!\[)\[(?=[A-Za-z0-9_-]{0,63}[A-Za-z])([A-Za-z0-9_-]{1,64})(?=\]|[\s\/](?>"[^"\]]*"|\'[^\'\]]*\'|[^\[\]])*+\])/';

	private const MAX_LISTED_SHORTCODES = 10;

	private const PRINTABLE_TEMPLATE_PATTERN = '/^[A-Za-z0-9_.\/-]{1,200}\z/';

	private const LINK_ELEMENTS = [ 'icon', 'image', 'button', 'text-link' ];

	private const LINK_NAME_ATTRIBUTES = [ 'aria-label', 'title' ];

	// A style attribute that leaves an element out of a name: display: none or visibility: hidden.
	private const HIDDEN_STYLE_PATTERN = '/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*hidden)\s*(?:!important\s*)?(?:;|$)/i';

	// Group 1 is the host, so a message prints only domain characters from the stored text.
	private const DOMAIN_PATTERN = '/^(?:https?:\/\/)?((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63})(?::\d{1,5})?(?:[\/?#]\S*)?\z/i';

	private const REPLACED_KEYS = [
		'_maxWidth'          => [ '_widthMax', 'max-width' ],
		'_textAlign'         => [ '_typography["text-align"]', 'text-align' ],
		'_animation'         => [ '_interactions', 'animations' ],
		'_animationDuration' => [ '_interactions', 'animations' ],
		'_animationDelay'    => [ '_interactions', 'animations' ],
	];

	/**
	 * Ability definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function abilities(): array {
		return [
			'bricks-mcp/diagnose-page' => $this->diagnose_page_definition(),
			'bricks-mcp/audit-page'    => $this->audit_page_definition(),
		];
	}

	/**
	 * Definition of the diagnose-page ability.
	 *
	 * @return array<string, mixed>
	 */
	private function diagnose_page_definition(): array {
		return [
			'label'               => __( 'Diagnose Bricks page', 'bricks-mcp' ),
			'description'         => __( 'Lint the stored element data of one page, header or footer template and list problems with the element id, severity, message and the Bricks ability that fixes it. Run it before editing an existing page and again after a large write. Catches %root% in custom CSS, wrong setting keys (_maxWidth, _textAlign, _animation), hex colors that duplicate a palette color or variable, missing script tags, references to global classes that do not exist, unknown breakpoint keys, missing mobile padding, stored Bricks SEO or Open Graph settings that indicate possible output next to the active SEO plugin (including stale Bricks robots values; check the published page head before reporting a directive as live), WP_Query code without wp_reset_postdata(), query loops without query.objectType (Bricks rejects every write to the page with invalid_query_shape until it is set), children that point to missing elements, header or footer content stored in the page content meta, a page template the active theme does not have (WordPress saves then write their changes and fail with invalid_page_template), unregistered legacy shortcodes in the post_content of a Bricks page without a manual excerpt (they show as raw text in search results, excerpts and the REST API), linked icons, images and buttons without an accessible name, buttons and text links to "#" or an empty URL, links to a same-page #fragment that no element on the page has as its id, and a logo text that is another domain. A check whose reference data could not be read completely (global classes, breakpoints) is skipped and reported as an info note instead of guessing. Read-only: apply fixes with bricks/update-element, bricks/update-element-interactions, bricks/create-global-class or bricks/set-page-settings. Other structure errors that Bricks rejects on write (unknown element types, invalid parents, duplicate ids) are not repeated here.', 'bricks-mcp' ),
			'category'            => 'bricks-mcp-qa',
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [
					'postId' => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Page, post or template ID.', 'bricks-mcp' ),
					],
					'area'   => [
						'type'        => 'string',
						'enum'        => self::AREAS,
						'description' => __( 'Optional guard: the area you expect the post to hold. Header and footer templates are detected automatically; a mismatch returns an error.', 'bricks-mcp' ),
					],
				],
				'required'             => [ 'postId' ],
				'additionalProperties' => false,
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => [
					'postId'       => [ 'type' => 'integer' ],
					'title'        => [ 'type' => 'string' ],
					'area'         => [
						'type' => 'string',
						'enum' => self::AREAS,
					],
					'elementCount' => [ 'type' => 'integer' ],
					'issueCount'   => [ 'type' => 'integer' ],
					'errorCount'   => [ 'type' => 'integer' ],
					'warningCount' => [ 'type' => 'integer' ],
					'infoCount'    => [ 'type' => 'integer' ],
					'status'       => [
						'type' => 'string',
						'enum' => [ 'clean', 'warnings', 'errors' ],
					],
					'issues'       => [
						'type'  => 'array',
						'items' => [
							'type'       => 'object',
							'properties' => [
								'elementId'   => [ 'type' => [ 'string', 'null' ] ],
								'severity'    => [
									'type' => 'string',
									'enum' => [ 'error', 'warning', 'info' ],
								],
								'type'        => [ 'type' => 'string' ],
								'message'     => [ 'type' => 'string' ],
								'fix'         => [ 'type' => 'string' ],
								'staleValues' => [ 'type' => 'object' ],
							],
						],
					],
				],
			],
			'execute_callback'    => [ $this, 'diagnose_page' ],
			'permission_callback' => static fn( $input = null ) => Access::edit_post( (int) ( is_array( $input ) ? ( $input['postId'] ?? 0 ) : 0 ) ),
			'meta'                => [
				'annotations' => [
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				],
			],
		];
	}

	/**
	 * Definition of the audit-page prompt.
	 *
	 * @return array<string, mixed>
	 */
	private function audit_page_definition(): array {
		return [
			'label'               => __( 'Audit Bricks page', 'bricks-mcp' ),
			'description'         => __( 'Prompt that walks an agent through a pre-publish audit of one page: diagnostics, structure, SEO, accessibility, performance and design-system consistency. Findings only; nothing is changed.', 'bricks-mcp' ),
			'category'            => 'bricks-mcp-qa',
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [
					'postId' => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Page, post or template ID to audit.', 'bricks-mcp' ),
					],
					'focus'  => [
						'type'        => 'string',
						'enum'        => self::FOCUS_VALUES,
						'default'     => 'all',
						'description' => __( 'Audit focus. Defaults to all.', 'bricks-mcp' ),
					],
				],
				'required'             => [ 'postId' ],
				'additionalProperties' => false,
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => [
					'messages' => [
						'type'  => 'array',
						'items' => [ 'type' => 'object' ],
					],
				],
			],
			'execute_callback'    => [ $this, 'audit_page' ],
			'permission_callback' => static fn( $input = null ) => Access::edit_post( (int) ( is_array( $input ) ? ( $input['postId'] ?? 0 ) : 0 ) ),
			'meta'                => [
				'annotations' => [
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				],
				'mcp'         => [
					'type' => 'prompt',
				],
			],
		];
	}

	/**
	 * Lint one page and return the report.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function diagnose_page( array $input ): array|\WP_Error {
		$post_id = (int) ( $input['postId'] ?? 0 );
		$area    = $this->area_of( $post_id );

		if ( isset( $input['area'] ) && $input['area'] !== $area ) {
			return new \WP_Error(
				'bricks_mcp_area_mismatch',
				/* translators: 1: requested area, 2: detected area */
				sprintf( __( 'Post %1$d holds %2$s content, not %3$s.', 'bricks-mcp' ), $post_id, $area, (string) $input['area'] ),
				[ 'status' => 400 ]
			);
		}

		$read = Access::run_bricks_ability( 'bricks/get-page-elements', [ 'postId' => $post_id ] );

		if ( is_wp_error( $read ) ) {
			return $read;
		}

		$elements = isset( $read['elements'] ) && is_array( $read['elements'] ) ? array_values( array_filter( $read['elements'], 'is_array' ) ) : [];
		$context  = $this->load_context( $elements );
		$issues   = array_merge(
			$this->lint_area_meta( $post_id, $area ),
			$this->lint_page_template( $post_id ),
			$this->lint_fallback_content( $post_id, $area ),
			$this->lint_page_settings( $post_id ),
			$this->lint_seo_output( $post_id, $area ),
			$this->lint_elements( $elements, $context, $this->template_areas( $post_id, $elements ), $area ),
			$this->skipped_checks( $context, $elements )
		);
		$errors   = $this->count_severity( $issues, 'error' );
		$warnings = $this->count_severity( $issues, 'warning' );
		$post     = get_post( $post_id );

		return [
			'postId'       => $post_id,
			'title'        => $post ? (string) $post->post_title : '',
			'area'         => $area,
			'elementCount' => count( $elements ),
			'issueCount'   => count( $issues ),
			'errorCount'   => $errors,
			'warningCount' => $warnings,
			'infoCount'    => count( $issues ) - $errors - $warnings,
			'status'       => $errors > 0 ? 'errors' : ( $warnings > 0 ? 'warnings' : 'clean' ),
			'issues'       => $issues,
		];
	}

	/**
	 * Build the audit prompt messages.
	 *
	 * @param array<string, mixed> $input Prompt arguments.
	 * @return array<string, mixed>
	 */
	public function audit_page( array $input ): array {
		$post_id = (int) ( $input['postId'] ?? 0 );
		$focus   = in_array( $input['focus'] ?? 'all', self::FOCUS_VALUES, true ) ? (string) ( $input['focus'] ?? 'all' ) : 'all';

		$lines = [
			sprintf( 'Audit Bricks page %d before it goes live. Focus: %s.', $post_id, $focus ),
			'',
			'Work through these steps with the abilities named here:',
			sprintf( '1. Call bricks-mcp/diagnose-page with postId %d. Keep every issue with its element id and the fix it names.', $post_id ),
			sprintf( '2. Call bricks/get-page-elements with postId %d and responseFormat "summary" for the structure and heading outline. Request detailed settings only for an element you need to inspect.', $post_id ),
		];

		foreach ( $this->focus_steps( $focus ) as $index => $step ) {
			$lines[] = ( $index + 3 ) . '. ' . $step;
		}

		$lines[] = '';
		$lines[] = 'Return a short report ordered by severity: finding, element id, proposed fix and the ability that applies it. Change nothing unless the user asks for it.';

		return [
			'messages' => [
				[
					'role'    => 'user',
					'content' => [
						'type' => 'text',
						'text' => implode( "\n", $lines ),
					],
				],
			],
		];
	}

	/**
	 * Audit steps for a focus value.
	 *
	 * @param string $focus Focus value.
	 * @return string[]
	 */
	private function focus_steps( string $focus ): array {
		$steps = [
			'seo'           => 'SEO: call bricks-mcp/get-seo. Title should be 30-60 characters, description 120-160, an Open Graph image set, one h1 on the page. Propose changes with bricks-mcp/update-seo.',
			'accessibility' => 'Accessibility: check heading order in the outline, a text or aria-label on every link and button, alt text on images, and low-contrast color pairs. Fix elements with bricks/update-element.',
			'performance'   => 'Performance: look for needless nested containers, oversized images, heavy interactions and query loops without a limit. Use bricks/get-element-interactions for animations.',
			'design'        => 'Design system: call bricks/audit-design-system for site-wide rot, then compare this page with bricks/get-design-context. Replace hardcoded colors and sizes with palette colors, variables and global classes (bricks/create-global-class when one is missing).',
		];

		return 'all' === $focus ? array_values( $steps ) : [ $steps[ $focus ] ];
	}

	/**
	 * Area (content, header or footer) Bricks stores the post's elements in.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function area_of( int $post_id ): string {
		if ( 'bricks_template' !== get_post_type( $post_id ) ) {
			return 'content';
		}

		$type = get_post_meta( $post_id, '_bricks_template_type', true );

		return in_array( $type, [ 'header', 'footer' ], true ) ? $type : 'content';
	}

	/**
	 * Elements of the active header and footer templates Bricks renders around a post, as element lists in render order (header first).
	 *
	 * Each read keeps the permission check of its ability; a template that cannot be resolved or read is left out.
	 * A template post is rendered inside other pages, so it has no header or footer of its own here.
	 * Only a link with aria-labelledby or a #fragment looks up ids, so a page without one resolves no templates.
	 *
	 * @param int                              $post_id  Post ID.
	 * @param array<int, array<string, mixed>> $elements Elements of the page.
	 * @return array{header?: array<int, array<int, array<string, mixed>>|null>, footer?: array<int, array<int, array<string, mixed>>|null>}
	 */
	private function template_areas( int $post_id, array $elements ): array {
		if ( 'bricks_template' === get_post_type( $post_id ) || ! $this->looks_up_ids( $elements ) ) {
			return [];
		}

		$resolved = Access::run_bricks_ability( 'bricks-mcp/resolve-templates', [ 'postId' => $post_id ] );

		if ( is_wp_error( $resolved ) || ! is_array( $resolved['slots'] ?? null ) ) {
			return [];
		}

		$areas = [];

		foreach ( [ 'header', 'footer' ] as $slot ) {
			foreach ( (array) ( $resolved['slots'][ $slot ]['activeIds'] ?? [] ) as $template_id ) {
				$read = is_int( $template_id ) && $template_id > 0 ? Access::run_bricks_ability( 'bricks/get-page-elements', [ 'postId' => $template_id ] ) : null;

				if ( is_array( $read ) && is_array( $read['elements'] ?? null ) ) {
					$areas[ $slot ][] = array_values( array_filter( $read['elements'], 'is_array' ) );
				} else {
					$areas[ $slot ][] = null;
				}
			}
		}

		return $areas;
	}

	/**
	 * Whether a link on the page names an id through aria-labelledby or a #fragment, the only checks that read label_ids().
	 *
	 * @param array<int, array<string, mixed>> $elements Elements of the page.
	 * @return bool
	 */
	private function looks_up_ids( array $elements ): bool {
		foreach ( $elements as $element ) {
			$settings = $this->settings_of( $element );
			$link     = $this->link_of( (string) ( $element['name'] ?? '' ), $settings );

			if ( null !== $link && ( [] !== $this->labelledby_refs( $settings ) || str_starts_with( is_string( $link['url'] ?? null ) ? trim( $link['url'] ) : '', '#' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Reference data the element checks compare against; null entries mean the data is unknown and the checks that need it are skipped.
	 *
	 * @param array<int, array<string, mixed>> $elements Elements of the page.
	 * @return array<string, mixed>
	 */
	private function load_context( array $elements ): array {
		$breakpoints = Access::run_bricks_ability( 'bricks/list-breakpoints', [] );
		$pseudo      = Access::run_bricks_ability( 'bricks/list-pseudo-classes', [] );
		$keys        = [];

		if ( ! is_wp_error( $breakpoints ) && isset( $breakpoints['breakpoints'] ) && is_array( $breakpoints['breakpoints'] ) ) {
			$keys = array_values( array_filter( array_column( $breakpoints['breakpoints'], 'key' ), 'is_string' ) );
		}

		$pseudo_classes = [];

		if ( ! is_wp_error( $pseudo ) && isset( $pseudo['pseudoClasses'] ) && is_array( $pseudo['pseudoClasses'] ) ) {
			$pseudo_classes = array_map( static fn( $value ): string => ltrim( (string) $value, ':' ), array_filter( $pseudo['pseudoClasses'], 'is_string' ) );
		}

		return [
			'classIds'      => $this->load_class_ids( $elements ),
			'breakpoints'   => [] === $keys ? null : $keys,
			'pseudoClasses' => [] === $pseudo_classes ? null : $pseudo_classes,
			'tokens'        => $this->color_tokens( $elements ),
		];
	}

	/**
	 * Ids of every global class, read only when an element references one.
	 *
	 * @param array<int, array<string, mixed>> $elements Elements of the page.
	 * @return array<string, int>|null Null when the full list could not be read.
	 */
	private function load_class_ids( array $elements ): ?array {
		if ( ! $this->uses_global_classes( $elements ) ) {
			return [];
		}

		$classes = $this->read_items( 'bricks/list-global-classes' );

		return $classes['complete'] ? array_flip( array_filter( array_column( $classes['items'], 'id' ), 'is_string' ) ) : null;
	}

	/**
	 * Whether any element references a global class.
	 *
	 * @param array<int, array<string, mixed>> $elements Elements of the page.
	 * @return bool
	 */
	private function uses_global_classes( array $elements ): bool {
		foreach ( $elements as $element ) {
			if ( ! empty( $this->settings_of( $element )['_cssGlobalClasses'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Info notes for checks that were skipped because their reference data is unknown.
	 *
	 * @param array<string, mixed>             $context  Reference data.
	 * @param array<int, array<string, mixed>> $elements Elements of the page.
	 * @return array<int, array<string, mixed>>
	 */
	private function skipped_checks( array $context, array $elements ): array {
		$notes = [];

		if ( null === $context['classIds'] ) {
			$notes[] = $this->issue(
				null,
				'info',
				'class_check_skipped',
				__( 'The global class list could not be read completely, so references to missing global classes were not checked.', 'bricks-mcp' ),
				'Run bricks-mcp/diagnose-page again; if it persists, check bricks/list-global-classes.'
			);
		}

		if ( null === $context['breakpoints'] || null === $context['pseudoClasses'] ) {
			$notes[] = $this->issue(
				null,
				'info',
				'breakpoint_check_skipped',
				__( 'The breakpoint or pseudo-class list could not be read, so unknown breakpoint keys and missing mobile padding were not checked.', 'bricks-mcp' ),
				'Run bricks-mcp/diagnose-page again; if it persists, check bricks/list-breakpoints and bricks/list-pseudo-classes.'
			);
		}

		return $notes;
	}

	/**
	 * Number of issues with a severity.
	 *
	 * @param array<int, array<string, mixed>> $issues   Issues.
	 * @param string                           $severity Severity.
	 * @return int
	 */
	private function count_severity( array $issues, string $severity ): int {
		return count( array_filter( $issues, static fn( array $issue ): bool => $severity === $issue['severity'] ) );
	}

	/**
	 * Map of normalized hex colors to the palette color or variable that already holds them.
	 *
	 * @param array<int, array<string, mixed>> $elements Elements of the page.
	 * @return array<string, string>
	 */
	private function color_tokens( array $elements ): array {
		if ( ! $this->uses_token_keys( $elements ) ) {
			return [];
		}

		$tokens = [];

		foreach ( $this->read_items( 'bricks/list-color-palettes' )['items'] as $palette ) {
			foreach ( (array) ( $palette['colors'] ?? [] ) as $color ) {
				$raw = $this->css_variable( (string) ( $color['raw'] ?? '' ) );
				$hex = $this->normalize_hex( (string) ( $color['light'] ?? '' ) );

				if ( '' !== $raw && '' !== $hex ) {
					$tokens[ $hex ] ??= $raw;
				}
			}
		}

		foreach ( $this->read_items( 'bricks/list-global-variables' )['items'] as $variable ) {
			$hex  = $this->normalize_hex( (string) ( $variable['value'] ?? '' ) );
			$name = ltrim( (string) ( $variable['name'] ?? '' ), '-' );

			if ( '' !== $hex && '' !== $name ) {
				$tokens[ $hex ] ??= 'var(--' . $name . ')';
			}
		}

		return $tokens;
	}

	/**
	 * Whether any element carries a setting the token check inspects.
	 *
	 * @param array<int, array<string, mixed>> $elements Elements of the page.
	 * @return bool
	 */
	private function uses_token_keys( array $elements ): bool {
		foreach ( $elements as $element ) {
			if ( array_intersect( self::TOKEN_KEYS, array_keys( $this->settings_of( $element ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Read every item of a paginated Bricks list ability.
	 *
	 * @param string $ability Ability name.
	 * @return array{items: array<int, array<string, mixed>>, complete: bool} Complete is false when a page failed or the page cap was reached.
	 */
	private function read_items( string $ability ): array {
		$items    = [];
		$complete = false;

		for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
			$result = Access::run_bricks_ability(
				$ability,
				[
					'page'    => $page,
					'perPage' => self::PAGE_SIZE,
				]
			);

			if ( is_wp_error( $result ) || ! is_array( $result ) || ! isset( $result['items'] ) || ! is_array( $result['items'] ) ) {
				break;
			}

			$items = array_merge( $items, array_values( array_filter( $result['items'], 'is_array' ) ) );

			if ( empty( $result['hasMore'] ) ) {
				$complete = true;
				break;
			}
		}

		return [
			'items'    => $items,
			'complete' => $complete,
		];
	}

	/**
	 * Problems with where a header or footer stores its content.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $area    Area of the post.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_area_meta( int $post_id, string $area ): array {
		if ( 'content' === $area || empty( get_post_meta( $post_id, '_bricks_page_content_2', true ) ) ) {
			return [];
		}

		return [
			$this->issue(
				null,
				'error',
				'phantom_content',
				/* translators: %s: header or footer */
				sprintf( __( 'This %s template also has content stored in the page content meta; Bricks ignores it.', 'bricks-mcp' ), $area ),
				sprintf( 'Re-save the %s elements with bricks/set-page-elements so they live in the %s area, and ask an administrator to delete the stale _bricks_page_content_2 meta.', $area, $area )
			),
		];
	}

	/**
	 * A stored page template the theme does not have; wp_update_post() then writes each save and fails with invalid_page_template.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_page_template( int $post_id ): array {
		$template = get_post_meta( $post_id, '_wp_page_template', true );

		if ( ! is_string( $template ) || '' === $template || 'default' === $template ) {
			return [];
		}

		if ( isset( wp_get_theme()->get_page_templates( get_post( $post_id ) )[ $template ] ) ) {
			return [];
		}

		return [
			$this->issue(
				null,
				'error',
				'invalid_page_template',
				/* translators: %s: page template file */
				sprintf( __( 'The page template %s is not in the active theme. WordPress saves of this post write their changes and then fail with invalid_page_template.', 'bricks-mcp' ), 1 === preg_match( self::PRINTABLE_TEMPLATE_PATTERN, $template ) ? $template : '(invalid template)' ),
				sprintf( 'Ask an administrator to set the _wp_page_template meta to default (for example wp post meta update %d _wp_page_template default). bricks-mcp/set-post-status resets it to default and reports pageTemplateReset only when the theme also lacks it for the new status; a template the theme offers for that status, such as one for published pages only, is kept. Any other save that fails with invalid_page_template has still changed the post.', $post_id )
			),
		];
	}

	/**
	 * Unregistered shortcodes in the post_content of a Bricks page without a manual excerpt. Bricks renders the
	 * page from its own data, but search results, excerpts and the REST API still show the fallback content,
	 * and strip_shortcodes() cannot remove shortcodes that no plugin registers.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $area    Area of the post.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_fallback_content( int $post_id, string $area ): array {
		$post     = get_post( $post_id );
		$mode_key = defined( 'BRICKS_DB_EDITOR_MODE' ) ? BRICKS_DB_EDITOR_MODE : '_bricks_editor_mode';

		if ( 'content' !== $area || ! $post || 'bricks' !== get_post_meta( $post_id, $mode_key, true ) || '' !== trim( (string) $post->post_excerpt ) ) {
			return [];
		}

		// Excerpts strip HTML tags, so a bracket inside a tag, such as <input pattern="[0-9A-F]{6}">, never shows as text.
		preg_match_all( self::SHORTCODE_PATTERN, wp_strip_all_tags( (string) $post->post_content ), $matches );
		$tags = array_values( array_filter( array_unique( $matches[1] ), static fn( string $tag ): bool => ! shortcode_exists( $tag ) ) );

		if ( [] === $tags ) {
			return [];
		}

		$listed = implode( ', ', array_map( static fn( string $tag ): string => '[' . $tag . ']', array_slice( $tags, 0, self::MAX_LISTED_SHORTCODES ) ) );

		return [
			$this->issue(
				null,
				'warning',
				'legacy_fallback_shortcodes',
				/* translators: %s: list of shortcode tags */
				sprintf( __( 'Bricks renders this page, but its post_content still holds shortcodes that no plugin registers (%s) and the post has no manual excerpt. Search results, post excerpts and the REST API show them as raw text, including any outdated content they wrap.', 'bricks-mcp' ), $listed . ( count( $tags ) > self::MAX_LISTED_SHORTCODES ? ', ...' : '' ) ),
				'Ask the user to set a manual excerpt in the WordPress editor (for example the meta description from bricks-mcp/get-seo), or to clear the legacy post_content after a backup. No ability here changes either.'
			),
		];
	}

	/**
	 * Script settings of the page itself that lack script tags.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_page_settings( int $post_id ): array {
		$result = Access::run_bricks_ability( 'bricks/get-page-settings', [ 'postId' => $post_id ] );

		if ( is_wp_error( $result ) || ! isset( $result['settings'] ) || ! is_array( $result['settings'] ) ) {
			return [];
		}

		$issues = [];

		foreach ( self::SCRIPT_KEYS as $key ) {
			if ( $this->lacks_script_tag( $result['settings'][ $key ] ?? null ) ) {
				$issues[] = $this->issue(
					null,
					'error',
					'script_missing_tags',
					/* translators: %s: setting key */
					sprintf( __( 'Page setting %s holds JavaScript without <script> tags.', 'bricks-mcp' ), $key ),
					sprintf( 'Wrap the code in <script>...</script> and save it with bricks/set-page-settings (needs the unfiltered_html capability): %s.', $key )
				);
			}
		}

		return $issues;
	}

	/**
	 * SEO and Open Graph tags a page prints next to the active SEO plugin's own, as reported by bricks-mcp/get-seo.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $area    Area of the post.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_seo_output( int $post_id, string $area ): array {
		if ( 'content' !== $area ) {
			return [];
		}

		return array_map(
			fn( array $warning ): array => $this->issue( null, $warning['severity'], $warning['type'], $warning['message'], $warning['fix'] ) + array_intersect_key( $warning, [ 'staleValues' => true ] ),
			( new Content() )->seo_output_warnings( $post_id )
		);
	}

	/**
	 * Run every element check.
	 *
	 * @param array<int, array<string, mixed>>      $elements  Elements of the page.
	 * @param array<string, mixed>                  $context   Reference data.
	 * @param array<string, array<int, array|null>> $templates Header and footer elements rendered around the page, from template_areas().
	 * @param string                                $area      Area of the post.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_elements( array $elements, array $context, array $templates, string $area ): array {
		$ids    = array_flip( array_map( 'strval', array_filter( array_column( $elements, 'id' ), 'is_scalar' ) ) );
		$issues = [];

		$this->prime_image_alts( $elements );

		// The header renders before the page and the footer after it, so a label id resolves in that order.
		$header = $templates['header'] ?? [];
		$labels = $this->label_ids( [ ...$header, $elements, ...$templates['footer'] ?? [] ], count( $header ) );

		foreach ( $elements as $element ) {
			$id       = $this->printable_id( $element['id'] ?? null );
			$name     = (string) ( $element['name'] ?? '' );
			$settings = $this->settings_of( $element );
			$issues   = array_merge(
				$issues,
				$this->lint_children( $id, $element, $ids ),
				$this->lint_keys( $id, $settings ),
				$this->lint_query_shape( $id, $settings ),
				$this->lint_css_and_scripts( $id, $name, $settings ),
				$this->lint_colors( $id, $settings, $context['tokens'] ),
				$this->lint_class_references( $id, $settings, $context['classIds'] ),
				$this->lint_breakpoint_keys( $id, $settings, $context ),
				$this->lint_mobile_padding( $id, $name, $settings, $context['breakpoints'] ),
				$this->lint_link_name( $id, $name, $settings, $labels ),
				$this->lint_placeholder_link( $id, $name, $settings ),
				'content' === $area ? $this->lint_dangling_fragment( $id, $name, $settings, $labels ) : [],
				$this->lint_logo_text( $id, $name, $settings )
			);
		}

		return $issues;
	}

	/**
	 * Children that point to elements that do not exist.
	 *
	 * @param string                    $id       Element ID.
	 * @param array<string, mixed>      $element  Element row.
	 * @param array<string, int|string> $ids      Known element IDs as keys.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_children( string $id, array $element, array $ids ): array {
		$issues   = [];
		$numbered = [];

		foreach ( array_values( (array) ( $element['children'] ?? [] ) ) as $position => $child ) {
			if ( ! is_scalar( $child ) || ! isset( $ids[ (string) $child ] ) ) {
				$child = $this->printable_id( $child );
				// The placeholder is not in the tree, so the fix names the entry by its position instead.
				$entry = self::INVALID_ID === $child ? sprintf( 'entry %d', $position + 1 ) : sprintf( '"%s"', $child );
				$issue = $this->issue(
					$id,
					'error',
					'orphaned_child',
					sprintf( 'Element %s lists child "%s" that does not exist.', $id, $child ),
					sprintf( 'Read the complete tree with bricks/get-page-elements and keep its documentDigest. In that tree remove %2$s from the children of %1$s and change nothing else. Send the complete tree back to bricks/set-page-elements with expectedDocumentDigest set to that digest. set-page-elements replaces the whole page, so never send only the repaired section.', $id, $entry )
				);

				if ( self::INVALID_ID === $child ) {
					$numbered[] = $issue;
				} else {
					$issues[] = $issue;
				}
			}
		}

		// Each removal renumbers the entries after it, so numbered fixes come first and last entry first.
		return array_merge( array_reverse( $numbered ), $issues );
	}

	/**
	 * Setting keys that do not exist or are deprecated.
	 *
	 * @param string               $id       Element ID.
	 * @param array<string, mixed> $settings Element settings.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_keys( string $id, array $settings ): array {
		$issues = [];

		foreach ( self::REPLACED_KEYS as $wrong => [ $right, $purpose ] ) {
			if ( ! array_key_exists( $wrong, $settings ) ) {
				continue;
			}

			$issues[] = $this->issue(
				$id,
				'error',
				'wrong_setting_key',
				sprintf( 'Element %s uses %s, which does not produce %s.', $id, $wrong, $purpose ),
				'_animation' === substr( $wrong, 0, 10 )
					? sprintf( 'Move the animation into _interactions with bricks/update-element-interactions for element %s and remove %s.', $id, $wrong )
					: sprintf( 'Call bricks/update-element for %s: set %s and remove %s.', $id, $right, $wrong )
			);
		}

		return $issues;
	}

	/**
	 * A query without objectType, which Bricks 2.5 rejects on every write to the page.
	 *
	 * @param string               $id       Element ID.
	 * @param array<string, mixed> $settings Element settings.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_query_shape( string $id, array $settings ): array {
		$query = $settings['query'] ?? null;

		if ( ! is_array( $query ) || ( is_string( $query['objectType'] ?? null ) && '' !== trim( $query['objectType'] ) ) ) {
			return [];
		}

		return [
			$this->issue(
				$id,
				'error',
				'invalid_query_shape',
				sprintf( 'Element %s has a query without objectType. Bricks rejects every write to this page with invalid_query_shape until it is set, even writes to other elements.', $id ),
				sprintf( 'Call bricks/update-element for %s and set query.objectType to "post", "term" or "user". Send the complete current query from bricks/get-page-elements with objectType added, not objectType alone. A query saved without objectType ran as a post query, so "post" keeps its output.', $id )
			),
		];
	}

	/**
	 * Custom CSS, script and query code problems.
	 *
	 * @param string               $id       Element ID.
	 * @param string               $name     Element type.
	 * @param array<string, mixed> $settings Element settings.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_css_and_scripts( string $id, string $name, array $settings ): array {
		$issues = [];

		if ( is_string( $settings['_cssCustom'] ?? null ) && str_contains( $settings['_cssCustom'], '%root%' ) ) {
			$issues[] = $this->issue(
				$id,
				'error',
				'root_placeholder',
				sprintf( 'Element %s: _cssCustom still contains %%root%%.', $id ),
				sprintf( 'Resend the same _cssCustom through bricks/update-element for %s. The Bricks style normalizer resolves %%root%% to the real selector on save; do not write a selector by hand.', $id )
			);
		}

		foreach ( self::SCRIPT_KEYS as $key ) {
			if ( $this->lacks_script_tag( $settings[ $key ] ?? null ) ) {
				$issues[] = $this->issue(
					$id,
					'error',
					'script_missing_tags',
					sprintf( 'Element %1$s: %2$s has JavaScript without <script> tags.', $id, $key ),
					sprintf( 'Wrap the code in <script>...</script> with bricks/update-element for %s.', $id )
				);
			}
		}

		$code = $this->code_of( $settings );

		if ( 'code' === $name && str_contains( $code, 'WP_Query' ) && ! str_contains( $code, 'wp_reset_postdata' ) ) {
			$issues[] = $this->issue(
				$id,
				'warning',
				'missing_wp_reset_postdata',
				sprintf( 'Element %s runs a WP_Query without wp_reset_postdata().', $id ),
				'Add wp_reset_postdata() after the loop in the builder. Code changes need an administrator with code execution rights; Bricks abilities reject code writes from agents.'
			);
		}

		return $issues;
	}

	/**
	 * Colors stored as plain strings and hex values that duplicate a palette color or variable.
	 *
	 * @param string                $id       Element ID.
	 * @param array<string, mixed>  $settings Element settings.
	 * @param array<string, string> $tokens   Hex to CSS variable map.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_colors( string $id, array $settings, array $tokens ): array {
		$issues = [];

		foreach ( [ 'color', 'iconColor' ] as $key ) {
			if ( is_string( $settings[ $key ] ?? null ) && '' !== $this->normalize_hex( $settings[ $key ] ) ) {
				$issues[] = $this->issue(
					$id,
					'warning',
					'plain_string_color',
					sprintf( 'Element %1$s: %2$s is the plain string %3$s.', $id, $key, $settings[ $key ] ),
					sprintf( 'Call bricks/update-element for %1$s and set %2$s to {"hex":"%3$s"}, or to a palette color {"raw":"var(--...)"} from bricks/list-color-palettes.', $id, $key, $settings[ $key ] )
				);
			}
		}

		$json = '';

		foreach ( self::TOKEN_KEYS as $key ) {
			if ( isset( $settings[ $key ] ) ) {
				$json .= (string) wp_json_encode( $settings[ $key ] );
			}
		}

		if ( [] === $tokens || '' === $json ) {
			return $issues;
		}

		preg_match_all( '/#(?:[0-9a-fA-F]{6}|[0-9a-fA-F]{3})(?![0-9a-fA-F])/', $json, $matches );

		foreach ( array_unique( $matches[0] ) as $found ) {
			$variable = $tokens[ $this->normalize_hex( $found ) ] ?? null;

			if ( null !== $variable ) {
				$issues[] = $this->issue(
					$id,
					'warning',
					'hardcoded_design_token',
					sprintf( 'Element %1$s: %2$s duplicates %3$s.', $id, $found, $variable ),
					sprintf( 'Call bricks/update-element for %1$s and replace %2$s with {"raw":"%3$s"}.', $id, $found, $variable )
				);
			}
		}

		return $issues;
	}

	/**
	 * Global class ids that no longer exist.
	 *
	 * @param string                  $id        Element ID.
	 * @param array<string, mixed>    $settings  Element settings.
	 * @param array<string, int>|null $class_ids Known class ids as keys; null when unknown.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_class_references( string $id, array $settings, ?array $class_ids ): array {
		if ( null === $class_ids || empty( $settings['_cssGlobalClasses'] ) ) {
			return [];
		}

		$used     = is_array( $settings['_cssGlobalClasses'] ) ? $settings['_cssGlobalClasses'] : array_filter( explode( ' ', (string) $settings['_cssGlobalClasses'] ), 'strlen' );
		$issues   = [];
		$numbered = [];

		foreach ( array_values( $used ) as $position => $stored ) {
			$class_id = is_scalar( $stored ) ? trim( (string) $stored ) : $stored;

			if ( '' !== $class_id && ( ! is_string( $class_id ) || ! isset( $class_ids[ $class_id ] ) ) ) {
				// Print the stored value, not the trimmed one, so the message names the id that is really there.
				$class_id = $this->printable_id( $stored );
				$issue    = $this->issue(
					$id,
					'warning',
					'missing_global_class',
					sprintf( 'Element %1$s references global class "%2$s" that does not exist.', $id, $class_id ),
					self::INVALID_ID === $class_id
						? sprintf( 'Remove entry %1$d of _cssGlobalClasses with bricks/update-element for %2$s. It is not a plain id, so no global class can be created for it.', $position + 1, $id )
						: sprintf( 'Create it with bricks/create-global-class, or remove "%1$s" from _cssGlobalClasses with bricks/update-element for %2$s.', $class_id, $id )
				);

				if ( self::INVALID_ID === $class_id ) {
					$numbered[] = $issue;
				} else {
					$issues[] = $issue;
				}
			}
		}

		// Each removal renumbers the entries after it, so numbered fixes come first and last entry first.
		return array_merge( array_reverse( $numbered ), $issues );
	}

	/**
	 * Responsive suffixes that are not a breakpoint, pseudo-class or variant.
	 *
	 * @param string               $id       Element ID.
	 * @param array<string, mixed> $settings Element settings.
	 * @param array<string, mixed> $context  Reference data.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_breakpoint_keys( string $id, array $settings, array $context ): array {
		if ( null === $context['breakpoints'] || null === $context['pseudoClasses'] ) {
			return [];
		}

		$issues = [];

		foreach ( array_keys( $settings ) as $key ) {
			$key = (string) $key;

			if ( ! str_contains( $key, ':' ) || str_contains( $key, '(' ) ) {
				continue;
			}

			$segments = explode( ':', $key );
			array_shift( $segments );

			foreach ( $segments as $segment ) {
				if ( '' === $segment || in_array( $segment, $context['pseudoClasses'], true ) || str_starts_with( $segment, 'variant-' ) || in_array( $segment, $context['breakpoints'], true ) ) {
					continue;
				}

				$issues[] = $this->issue(
					$id,
					'warning',
					'invalid_breakpoint',
					sprintf( 'Element %1$s: key "%2$s" has the unknown segment "%3$s".', $id, $key, $segment ),
					sprintf( 'Rename the key with bricks/update-element for %1$s. Valid breakpoints: %2$s (bricks/list-breakpoints).', $id, implode( ', ', $context['breakpoints'] ) )
				);
				break;
			}
		}

		return $issues;
	}

	/**
	 * Layout elements with desktop padding and no mobile override.
	 *
	 * @param string               $id          Element ID.
	 * @param string               $name        Element type.
	 * @param array<string, mixed> $settings    Element settings.
	 * @param string[]|null        $breakpoints Breakpoint keys; null when unknown.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_mobile_padding( string $id, string $name, array $settings, ?array $breakpoints ): array {
		$mobile = array_values( array_filter( $breakpoints ?? [], static fn( string $key ): bool => str_starts_with( $key, 'mobile' ) ) );

		if ( ! in_array( $name, self::LAYOUT_ELEMENTS, true ) || empty( $settings['_padding'] ) || [] === $mobile ) {
			return [];
		}

		foreach ( $mobile as $key ) {
			if ( ! empty( $settings[ '_padding:' . $key ] ) ) {
				return [];
			}
		}

		$target = end( $mobile );

		return [
			$this->issue(
				$id,
				'warning',
				'missing_mobile_padding',
				sprintf( 'Element %1$s (%2$s) has desktop _padding and no mobile override.', $id, $name ),
				sprintf( 'Call bricks/update-element for %1$s and add _padding:%2$s.', $id, $target )
			),
		];
	}

	/**
	 * Linked icons, images, buttons and text links that render no accessible name.
	 *
	 * @param string               $id       Element ID.
	 * @param string               $name     Element type.
	 * @param array<string, mixed> $settings Element settings.
	 * @param array<string, mixed> $labels   Label ids of the page, from label_ids().
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_link_name( string $id, string $name, array $settings, array $labels ): array {
		$link = $this->link_of( $name, $settings );

		if ( null === $link ) {
			return [];
		}

		$targets = $this->labelledby_targets( $id, $settings, $labels );
		if ( $this->has_link_name( $settings, $link, $targets ) ) {
			return [];
		}

		if ( [] !== $targets ) {
			$message = in_array( null, $targets, true )
				? 'Element %1$s (%2$s) is a link whose aria-labelledby points to an image alt from dynamic data or text HTML that could not be checked (the PHP DOM extension is missing or the HTML does not parse completely), to an id that may appear first in an unreadable template, or to an element Bricks renders only when its conditions match, so diagnose-page cannot confirm the link has a name. aria-labelledby overrides the text, aria-label and image alt of the link.'
				: 'Element %1$s (%2$s) is a link whose aria-labelledby points only to elements without text. aria-labelledby overrides the text, aria-label and image alt of the link, so screen readers announce it without a name.';

			if ( 'image' === $name && 'url' !== $settings['link'] ) {
				$fix = sprintf( 'Call bricks/update-element for %s, remove the aria-labelledby entry from _attributes and set altText to describe the link destination. Send the complete remaining _attributes.', $id );
			} else {
				$setting = 'image' === $name ? 'url' : 'link';
				$fix     = sprintf( 'Give the element that aria-labelledby points to visible text, or call bricks/update-element for %1$s, remove the aria-labelledby entry from _attributes and set %2$s.ariaLabel to the link destination, for example "My account". Send the complete current _attributes and %2$s.', $id, $setting );
			}

			return [
				$this->issue(
					$id,
					'warning',
					'link_without_accessible_name',
					sprintf( $message, $id, $name ),
					$fix
				),
			];
		}

		if ( 'image' === $name ) {
			$alt = $this->image_alt( $settings );

			if ( null === $alt || '' !== $alt ) {
				return [];
			}

			$attachment = (int) ( $settings['image']['id'] ?? 0 );
			$fix        = $attachment > 0
				? sprintf( 'Give attachment %2$d alt text in the media library, or call bricks/update-element for %1$s and set altText.', $id, $attachment )
				: sprintf( 'Call bricks/update-element for %s and set altText.', $id );
		} elseif ( 'icon' === $name || '' === $this->visible_text( $settings['text'] ?? null ) ) {
			$fix = sprintf( 'Call bricks/update-element for %s and set link.ariaLabel to the link destination, for example "My account". Send the complete current link with ariaLabel added.', $id );
		} else {
			return [];
		}

		return [
			$this->issue(
				$id,
				'warning',
				'link_without_accessible_name',
				sprintf( 'Element %1$s (%2$s) is a link without text, aria-label or image alt, so screen readers announce it without a name.', $id, $name ),
				$fix
			),
		];
	}

	/**
	 * Buttons and text links whose link goes nowhere.
	 *
	 * @param string               $id       Element ID.
	 * @param string               $name     Element type.
	 * @param array<string, mixed> $settings Element settings.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_placeholder_link( string $id, string $name, array $settings ): array {
		$link = in_array( $name, [ 'button', 'text-link' ], true ) ? $this->link_of( $name, $settings ) : null;

		if ( null === $link || ! in_array( $link['type'] ?? 'external', [ '', 'external' ], true ) || $this->has_click_interaction( $settings ) ) {
			return [];
		}

		$url = is_string( $link['url'] ?? null ) ? trim( $link['url'] ) : '';

		if ( '' !== $url && '#' !== $url ) {
			return [];
		}

		return [
			$this->issue(
				$id,
				'warning',
				'placeholder_link',
				sprintf( 'Element %1$s (%2$s) links to "%3$s", which goes nowhere.', $id, $name, $url ),
				sprintf( 'Call bricks/update-element for %s and set link.url to the real destination, or link.type "internal" with a postId. Send the complete current link with the change.', $id )
			),
		];
	}

	/**
	 * Links to a same-page fragment that no element on the page, nor the HTML in its text, renders as an id.
	 *
	 * @param string               $id       Element ID.
	 * @param string               $name     Element type.
	 * @param array<string, mixed> $settings Element settings.
	 * @param array<string, mixed> $labels   Label ids of the page, from label_ids().
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_dangling_fragment( string $id, string $name, array $settings, array $labels ): array {
		$link = 'image' !== $name || 'url' === ( $settings['link'] ?? null ) ? $this->link_of( $name, $settings ) : null;

		if ( null === $link || ! in_array( $link['type'] ?? 'external', [ '', 'external' ], true ) || $this->has_click_interaction( $settings ) ) {
			return [];
		}

		$url = is_string( $link['url'] ?? null ) ? trim( $link['url'] ) : '';
		// A fragment directive such as ":~:text=Billing" is not part of the id, and "#:~:text=Billing" only scrolls to the text, so its empty id is skipped below.
		$fragment = explode( ':~:', substr( $url, 1 ), 2 )[0];

		// Only a literal fragment is checked, so dynamic data and encoded fragments are skipped and the message prints safe text. "#top" scrolls to the top without a target.
		if ( ! str_starts_with( $url, '#' ) || 1 !== preg_match( self::LITERAL_FRAGMENT_PATTERN, $fragment ) || 'top' === strtolower( $fragment ) || array_key_exists( $fragment, $labels['ids'] ?? [] ) ) {
			return [];
		}

		// Text HTML that could not be parsed may hold the target, so a fragment that is a whole id value in it is not reported; data-id, id="faq-old", id="faq " or id="FAQ" does not hold #faq.
		if ( [] !== array_filter( $labels['unchecked'] ?? [], fn( string $html ): bool => $this->unparsed_holds( $html, $fragment, 'id' ) ) ) {
			return [];
		}

		// Without a matching id the browser scrolls to the first <a> whose name is the fragment, as in <a name="faq.v2"></a>; input name="faq" or data-name="faq" is no target.
		if ( array_key_exists( $fragment, $labels['names'] ?? [] ) || [] !== array_filter( $labels['uncheckedNames'] ?? [], fn( string $html ): bool => $this->unparsed_holds( $html, $fragment, 'name', 'a' ) ) ) {
			return [];
		}

		// An image keeps its link URL in url, see link_of().
		$setting = 'image' === $name ? 'url' : 'link';

		return [
			$this->issue(
				$id,
				'warning',
				'dangling_fragment',
				sprintf( 'Element %1$s (%2$s) links to "#%3$s", but no element on this page has the id "%3$s", so the link scrolls nowhere. Ignore this when the target is in the header or footer template.', $id, $name, $fragment ),
				sprintf( 'Call bricks/update-element for %1$s and set %2$s.url to "#" plus the _cssId of the target element when it has one, for example "#pricing", else to "#brxe-" plus its element id. Send the complete current %2$s with the change.', $id, $setting )
			),
		];
	}

	/**
	 * Whether a tag in text HTML that could not be parsed has the attribute with exactly this value, after decoding its entities as the browser does.
	 *
	 * Only real tags count, so a tag shown as text, such as &lt;h2 id="faq"&gt;, or id="faq" in plain text holds no target. A quote left open runs to the end of the HTML,
	 * and HTML too large to scan may hold the value. The tag and attribute names match case-insensitively; a tag that repeats the attribute keeps the first, like the browser.
	 *
	 * @param string $html      Stored text setting.
	 * @param string $value     Attribute value.
	 * @param string $attribute Attribute name.
	 * @param string $tag       Tag name the attribute must be on; any tag when empty.
	 * @return bool
	 */
	private function unparsed_holds( string $html, string $value, string $attribute, string $tag = '' ): bool {
		$pair = '([^\s\/>=][^\s\/>=]*+)(?:\s*+=\s*+(?:"([^"]*+)(?:"|\z)|\'([^\']*+)(?:\'|\z)|([^\s>]*+)))?+';

		// Every tag is read, so a tag inside the quoted value of another is skipped with it.
		if ( false === preg_match_all( '/<([A-Za-z][^\s\/>]*+)((?:[\s\/]++|' . $pair . ')*+)/', $html, $tags, PREG_SET_ORDER ) ) {
			return true;
		}

		foreach ( $tags as $found_tag ) {
			if ( '' !== $tag && 0 !== strcasecmp( $found_tag[1], $tag ) ) {
				continue;
			}

			if ( false === preg_match_all( '/' . $pair . '/', $found_tag[2], $pairs, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL ) ) {
				return true;
			}

			foreach ( $pairs as $found ) {
				if ( 0 === strcasecmp( $found[1], $attribute ) ) {
					if ( html_entity_decode( $found[2] ?? $found[3] ?? $found[4] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === $value ) {
						return true;
					}

					break;
				}
			}
		}

		return false;
	}

	/**
	 * A logo text that is a domain other than the site's own, printed as the logo's alt text.
	 *
	 * @param string               $id       Element ID.
	 * @param string               $name     Element type.
	 * @param array<string, mixed> $settings Element settings.
	 * @return array<int, array<string, mixed>>
	 */
	private function lint_logo_text( string $id, string $name, array $settings ): array {
		if ( 'logo' !== $name || ! is_string( $settings['logoText'] ?? null ) || ! preg_match( self::DOMAIN_PATTERN, trim( $settings['logoText'] ), $match ) ) {
			return [];
		}

		$host = strtolower( $match[1] );
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		if ( preg_replace( '/^www\./', '', $host ) === preg_replace( '/^www\./', '', $home ) ) {
			return [];
		}

		return [
			$this->issue(
				$id,
				'info',
				'logo_text_mismatch',
				sprintf( 'Element %1$s: logoText is the domain %2$s, not this site (%3$s). Bricks prints it as the logo alt text.', $id, $host, $home ),
				sprintf( 'Call bricks/update-element for %s and set logoText to the site or brand name.', $id )
			),
		];
	}

	/**
	 * HTML ids the elements render: _cssId when set, else brxe-{id}, plus an id in _attributes.
	 *
	 * @param array<int, array<string, mixed>> $elements Elements of the page.
	 * @return array<string, int>
	 */
	private function anchor_ids( array $elements ): array {
		$anchors = [];

		foreach ( $elements as $element ) {
			$settings = $this->settings_of( $element );
			$css_id   = is_string( $settings['_cssId'] ?? null ) ? trim( $settings['_cssId'] ) : '';

			if ( '' !== $css_id ) {
				$anchors[] = $css_id;
			} elseif ( is_scalar( $element['id'] ?? null ) ) {
				$anchors[] = 'brxe-' . $element['id'];
			}

			foreach ( (array) ( $settings['_attributes'] ?? [] ) as $attribute ) {
				if ( is_array( $attribute ) && 'id' === strtolower( trim( (string) ( $attribute['name'] ?? '' ) ) ) && is_scalar( $attribute['value'] ?? null ) ) {
					$anchors[] = trim( (string) $attribute['value'] );
				}
			}
		}

		return array_flip( $anchors );
	}

	/**
	 * Whether the element with each HTML id renders a name through its text, image alt, aria-label, title or a descendant; null when its text HTML could not be checked, an image alt comes from dynamic data or the name shows only when element conditions match.
	 *
	 * Only ids an aria-labelledby on the page references are checked, so an image no label points to reads no attachment meta; other ids hold null.
	 * Text HTML that could not be parsed is kept whole under unchecked, so an id in it is found without guessing where its attributes end.
	 * The names of <a> elements in text HTML are kept apart under names, as a fragment scrolls to them but aria-labelledby does not; text HTML with a name that could not be parsed is under uncheckedNames.
	 *
	 * @param array<int, array<int, array<string, mixed>>|null> $areas Element lists of the rendered page (header, page, footer) in render order.
	 * @param int                                               $page Page index.
	 * @return array{page: array, ids: array<string, bool|array|null>, unchecked: array<int, string>, names: array<string, bool>, uncheckedNames: array<int, string>}
	 */
	private function label_ids( array $areas, int $page ): array {
		$referenced = [];

		foreach ( $areas as $elements ) {
			foreach ( $elements ?? [] as $element ) {
				$referenced += array_flip( $this->labelledby_refs( $this->settings_of( $element ) ) );
			}
		}

		$labels    = [];
		$unchecked = [];
		$names     = [];
		$unnamed   = [];

		$unreadable_before = false;
		$page_elements     = [];

		foreach ( $areas as $area => $elements ) {
			if ( null === $elements ) {
				$unreadable_before = true;
				continue;
			}

			// Element ids are unique only within one template, so children resolve within their own area.
			$by_id = [];
			$named = [];

			foreach ( $elements as $element ) {
				if ( is_scalar( $element['id'] ?? null ) ) {
					$by_id[ (string) $element['id'] ] = $element;
				}
			}

			if ( $area === $page ) {
				$page_elements = $by_id;
			}

			// The first element with an id is the one the browser resolves, and an element renders before the HTML in its text.
			foreach ( $elements as $element ) {
				$text    = $this->settings_of( $element )['text'] ?? null;
				$anchors = array_fill_keys( array_map( 'strval', array_keys( $this->anchor_ids( [ $element ] ) ) ), null );
				$checked = [] !== array_intersect_key( $anchors, $referenced );
				$name    = $checked ? $this->renders_name( $element, $by_id, $named ) : null;
				$inline  = $this->inline_label_ids( $text );

				// A label can also point directly into the element's text HTML.
				$target     = $checked || ( $inline && [] !== array_intersect_key( $inline, $referenced ) );
				$conditions = $target ? $this->conditional_ids( $element, $by_id ) : [];
				$confirmed  = $conditions ? $conditions : true;
				if ( $unreadable_before || ( $conditions && $area !== $page ) ) {
					$confirmed = null;
				}

				$labels += array_fill_keys( array_keys( $anchors ), true === $name ? $confirmed : $name );

				if ( null === $inline ) {
					$unchecked[] = $text;

					foreach ( array_diff_key( $referenced, $labels ) as $ref => $index ) {
						if ( $this->unparsed_holds( $text, (string) $ref, 'id' ) ) {
							$labels[ $ref ] = null;
						}
					}
				} else {
					$labels += true === $confirmed ? $inline : array_map( static fn( bool $inline_name ) => $inline_name ? $confirmed : false, $inline );
				}

				$anchors = $this->inline_anchor_names( $text );

				if ( null === $anchors ) {
					$unnamed[] = $text;
				} else {
					$names += $anchors;
				}
			}
		}

		return [
			'page'           => $page_elements,
			'ids'            => $labels,
			'unchecked'      => $unchecked,
			'names'          => $names,
			'uncheckedNames' => $unnamed,
		];
	}

	/**
	 * Names of the <a> elements in the HTML of a text setting, which a fragment scrolls to when no element has it as id; null when the HTML holds a name but could not be parsed.
	 *
	 * @param mixed $html Stored text setting.
	 * @return array<string, bool>|null
	 */
	private function inline_anchor_names( mixed $html ): ?array {
		if ( ! is_string( $html ) || 1 !== preg_match( '/\sname\s*=/i', $html ) ) {
			return [];
		}

		$body = $this->parse_html( $html );

		if ( null === $body ) {
			return null;
		}

		$names = [];

		// Like an id, a name inside template content is no target, and the browser matches it with its spaces.
		foreach ( ( new \DOMXPath( $body->ownerDocument ) )->query( './/a[@name][not(ancestor::template)]', $body ) as $node ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property name.
			$names[ $node->getAttribute( 'name' ) ] = true;
		}

		unset( $names[''] );

		return $names;
	}

	/**
	 * Whether each element with an id in the HTML of a text setting renders a name; null when the HTML holds an id but could not be parsed.
	 *
	 * @param mixed $html Stored text setting.
	 * @return array<string, bool>|null
	 */
	private function inline_label_ids( mixed $html ): ?array {
		if ( ! is_string( $html ) || 1 !== preg_match( '/\sid\s*=/i', $html ) ) {
			return [];
		}

		$body = $this->parse_html( $html );

		if ( null === $body ) {
			return null;
		}

		$labels = [];

		// Content of a template element is not in the document, so an id inside it is no target.
		foreach ( ( new \DOMXPath( $body->ownerDocument ) )->query( './/*[@id][not(ancestor::template)]', $body ) as $node ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property name.
			// The browser matches the id with its spaces, so id="faq " is no target for #faq.
			$labels += [ $node->getAttribute( 'id' ) => $this->node_named( $node ) ];
		}

		unset( $labels[''] );

		return $labels;
	}

	/**
	 * Body of a text setting parsed as HTML; null without the DOM extension or when the HTML cannot be parsed completely.
	 *
	 * @param string $html Stored text setting.
	 * @return \DOMElement|null
	 */
	private function parse_html( string $html ): ?\DOMElement {
		if ( ! class_exists( \DOMDocument::class ) ) {
			return null;
		}

		// libxml 2.9 knows only the HTML 4 entities and keeps &NewLine; as text, so named entities become their characters first; markup characters stay encoded.
		// A tab or line break would end an unquoted attribute value, as in data-note=&Tab; id=caption, so it becomes a numeric reference, which libxml reads.
		$html = (string) preg_replace_callback(
			'/&[A-Za-z][A-Za-z0-9]{1,31};/',
			static function ( array $entity ): string {
				$decoded = html_entity_decode( $entity[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );

				return false === strpbrk( $decoded, '<>&"\'' ) ? str_replace( [ "\t", "\n" ], [ '&#9;', '&#10;' ], $decoded ) : $entity[0];
			},
			$html
		);

		// libxml stops reading at a NUL byte without an error, so replace NUL like browsers do.
		$document = new \DOMDocument();
		$wrapped  = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . str_replace( "\0", "\u{FFFD}", $html ) . '</body></html>';
		libxml_clear_errors();
		$loaded = $document->loadHTML( $wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		$error  = libxml_get_last_error();

		// A fatal error, such as nesting deeper than libxml allows, halts parsing and drops the rest.
		if ( ! $loaded || ( false !== $error && LIBXML_ERR_FATAL === $error->level ) ) {
			return null;
		}

		$body = $document->getElementsByTagName( 'body' )->item( 0 );

		return $body instanceof \DOMElement ? $body : null;
	}

	/**
	 * Whether a parsed node names an aria-labelledby: its aria-label, title or image alt, or text, aria-label, title or alt of a descendant that is not hidden.
	 *
	 * The referenced node itself counts even when hidden, as in the browser. An image is an img or an input of type image; the browser does not trim the type, so type=" image " is a text input.
	 *
	 * @param \DOMElement $node Parsed element.
	 * @return bool
	 */
	private function node_named( \DOMElement $node ): bool {
		$tag   = strtolower( $node->nodeName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property name.
		$image = 'img' === $tag || ( 'input' === $tag && 'image' === strtolower( $node->getAttribute( 'type' ) ) );

		foreach ( $image ? [ 'aria-label', 'title', 'alt' ] : [ 'aria-label', 'title' ] as $attribute ) {
			if ( '' !== $this->trim_space( $node->getAttribute( $attribute ) ) ) {
				return true;
			}
		}

		foreach ( $node->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property name.
			if ( $child instanceof \DOMText ? '' !== $this->trim_space( $child->data ) : $child instanceof \DOMElement && ! $this->node_hidden( $child ) && $this->node_named( $child ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a parsed element is left out of a name: aria-hidden, hidden, display: none, visibility: hidden or content that never shows.
	 *
	 * @param \DOMElement $node Parsed element.
	 * @return bool
	 */
	private function node_hidden( \DOMElement $node ): bool {
		return in_array( strtolower( $node->nodeName ), [ 'script', 'style', 'template', 'noscript' ], true ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property name.
			|| 'true' === strtolower( trim( $node->getAttribute( 'aria-hidden' ) ) )
			|| $node->hasAttribute( 'hidden' )
			|| 1 === preg_match( self::HIDDEN_STYLE_PATTERN, $node->getAttribute( 'style' ) );
	}

	/**
	 * Whether a text setting shows a name; null when it holds HTML that could not be checked.
	 *
	 * @param mixed $text Stored text setting.
	 * @return bool|null
	 */
	private function text_named( mixed $text ): ?bool {
		if ( ! is_string( $text ) || ! str_contains( $text, '<' ) ) {
			return '' !== $this->visible_text( $text );
		}

		$body = $this->parse_html( $text );

		return null === $body ? null : $this->node_named( $body );
	}

	/**
	 * Whether an element is left out of a name it is part of: _display none, _visibility hidden, or aria-hidden="true", hidden or a hiding style in _attributes.
	 *
	 * @param array<string, mixed> $settings Element settings.
	 * @return bool
	 */
	private function element_hidden( array $settings ): bool {
		if ( 'none' === strtolower( trim( (string) ( is_scalar( $settings['_display'] ?? null ) ? $settings['_display'] : '' ) ) ) || 'hidden' === strtolower( trim( (string) ( is_scalar( $settings['_visibility'] ?? null ) ? $settings['_visibility'] : '' ) ) ) ) {
			return true;
		}

		foreach ( (array) ( $settings['_attributes'] ?? [] ) as $attribute ) {
			$name = is_array( $attribute ) ? strtolower( trim( (string) ( $attribute['name'] ?? '' ) ) ) : '';

			$value = is_array( $attribute ) && is_scalar( $attribute['value'] ?? null ) ? (string) $attribute['value'] : '';

			if ( 'hidden' === $name || ( 'aria-hidden' === $name && 'true' === strtolower( trim( $value ) ) ) || ( 'style' === $name && 1 === preg_match( self::HIDDEN_STYLE_PATTERN, $value ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Ids in an aria-labelledby attribute that an element on the page renders, with whether that element renders a name.
	 *
	 * An id that occurs anywhere in text HTML that could not be parsed is unknown (null).
	 *
	 * @param string               $id Link id.
	 * @param array<string, mixed> $settings Element settings.
	 * @param array<string, mixed> $labels   Label ids of the page, from label_ids().
	 * @return array<string, bool|null>
	 */
	private function labelledby_targets( string $id, array $settings, array $labels ): array {
		$known     = $labels['ids'] ?? [];
		$unchecked = $labels['unchecked'] ?? [];
		$targets   = [];

		foreach ( $this->labelledby_refs( $settings ) as $ref ) {
			if ( array_key_exists( $ref, $known ) ) {
				$name = $known[ $ref ];
				if ( is_array( $name ) ) {
					$conditions ??= $this->conditional_ids( $labels['page'][ $id ] ?? [], $labels['page'] );
					$name = [] === array_diff_key( $name, $conditions ) ? true : null;
				}
				$targets += [ $ref => $name ];
			} elseif ( [] !== array_filter( $unchecked, static fn( string $html ): bool => str_contains( html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $ref ) ) ) {
				$targets += [ $ref => null ];
			}
		}

		return $targets;
	}

	/**
	 * Ids listed in the aria-labelledby attributes of an element.
	 *
	 * @param array<string, mixed> $settings Element settings.
	 * @return array<int, string>
	 */
	private function labelledby_refs( array $settings ): array {
		$refs = [];

		foreach ( (array) ( $settings['_attributes'] ?? [] ) as $attribute ) {
			if ( is_array( $attribute ) && 'aria-labelledby' === strtolower( trim( (string) ( $attribute['name'] ?? '' ) ) ) && is_scalar( $attribute['value'] ?? null ) ) {
				$refs = array_merge( $refs, preg_split( '/\s+/', trim( (string) $attribute['value'] ), -1, PREG_SPLIT_NO_EMPTY ) );
			}
		}

		return $refs;
	}

	/**
	 * Whether an element or one of its descendants that is not hidden renders text an aria-labelledby can use; null when text HTML could not be checked, an image alt comes from dynamic data or only a descendant shown under element conditions names it.
	 *
	 * @param array<string, mixed>                $element Element row.
	 * @param array<string, array<string, mixed>> $by_id   Elements by ID.
	 * @param array<string, bool|null>            $named   Results by element ID, false while a check is running.
	 * @return bool|null
	 */
	private function renders_name( array $element, array $by_id, array &$named ): ?bool {
		$key = is_scalar( $element['id'] ?? null ) ? (string) $element['id'] : null;

		if ( null !== $key && array_key_exists( $key, $named ) ) {
			return $named[ $key ];
		}

		if ( null !== $key ) {
			$named[ $key ] = false;
		}

		$settings = $this->settings_of( $element );
		$type     = is_string( $element['name'] ?? null ) ? $element['name'] : '';
		$alt      = 'image' === $type ? $this->image_alt( $settings ) : '';
		// A logo prints logoText as its image alt, or as its text without an image; the browser decodes entities, so &#32; shows no name.
		$own_name = ( null !== $alt && '' !== $alt ) || ( 'logo' === $type && is_string( $settings['logoText'] ?? null ) && '' !== $this->trim_space( html_entity_decode( $settings['logoText'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		$result   = $own_name || $this->has_link_name( $settings, $this->link_of( $type, $settings ) ?? [], [] ) ? true : $this->text_named( $settings['text'] ?? null );
		// An image alt from dynamic data is known only when the page renders, so it leaves the name unknown.
		$result = false === $result && null === $alt ? null : $result;

		foreach ( (array) ( $element['children'] ?? [] ) as $child ) {
			if ( true === $result ) {
				break;
			}

			if ( ! is_scalar( $child ) || ! isset( $by_id[ (string) $child ] ) || $this->element_hidden( $this->settings_of( $by_id[ (string) $child ] ) ) ) {
				continue;
			}

			// A named child names the element, unless it shows only when its conditions match; otherwise one unchecked child leaves it unknown.
			$child_named = $this->renders_name( $by_id[ (string) $child ], $by_id, $named );
			$child_named = true === $child_named && $this->conditional_ids( $by_id[ (string) $child ], [] ) ? null : $child_named;
			$result      = true === $child_named ? true : ( null === $child_named ? null : $result );
		}

		if ( null !== $key ) {
			$named[ $key ] = $result;
		}

		return $result;
	}

	/**
	 * Whether Bricks renders an element only when its element conditions match: _conditions on the element or on an ancestor in by_id.
	 *
	 * @param array<string, mixed>                $element Element row.
	 * @param array<string, array<string, mixed>> $by_id   Elements by ID; empty to check the element alone.
	 * @return array<string, true>
	 */
	private function conditional_ids( array $element, array $by_id ): array {
		$seen = [];
		$ids  = [];

		while ( true ) {
			if ( ! empty( $this->settings_of( $element )['_conditions'] ) ) {
				$ids[ is_scalar( $element['id'] ?? null ) ? (string) $element['id'] : '' ] = true;
			}

			$parent = is_scalar( $element['parent'] ?? null ) ? (string) $element['parent'] : '';

			if ( isset( $seen[ $parent ] ) || ! isset( $by_id[ $parent ] ) ) {
				return $ids;
			}

			$seen[ $parent ] = true;
			$element         = $by_id[ $parent ];
		}
	}

	/**
	 * Text a text setting shows: tags removed, entities decoded and whitespace, including &nbsp; and &#32;, trimmed.
	 *
	 * @param mixed $text Stored text setting.
	 * @return string
	 */
	private function visible_text( mixed $text ): string {
		return $this->trim_space( is_string( $text ) ? html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '' );
	}

	/**
	 * Text with leading and trailing whitespace, including no-break spaces, removed.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function trim_space( string $text ): string {
		$trimmed = preg_replace( '/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $text );

		// Text that is not valid UTF-8 still shows its bytes, so it keeps a plain trim.
		return null === $trimmed ? trim( $text ) : $trimmed;
	}

	/**
	 * Link settings of an element that renders a link; null when it renders none.
	 *
	 * An image stores the link target in link (lightbox, media, attachment or url) and the URL in url, which it renders only for link "url".
	 *
	 * @param string               $name     Element type.
	 * @param array<string, mixed> $settings Element settings.
	 * @return array<string, mixed>|null
	 */
	private function link_of( string $name, array $settings ): ?array {
		if ( ! in_array( $name, self::LINK_ELEMENTS, true ) ) {
			return null;
		}

		if ( 'image' === $name ) {
			return is_string( $settings['link'] ?? null ) && '' !== $settings['link'] ? ( 'url' === $settings['link'] && is_array( $settings['url'] ?? null ) ? $settings['url'] : [] ) : null;
		}

		return is_array( $settings['link'] ?? null ) && [] !== $settings['link'] ? $settings['link'] : null;
	}

	/**
	 * Whether an aria-label or title names the element or its link.
	 *
	 * An aria-labelledby that points to an element on the page decides the name instead, so it names the link only when one of those elements renders a name.
	 * Ids the page does not render are ignored, as the browser does.
	 *
	 * @param array<string, mixed>     $settings Element settings.
	 * @param array<string, mixed>     $link     Link settings.
	 * @param array<string, bool|null> $targets  Label ids of the page, from label_ids().
	 * @return bool
	 */
	private function has_link_name( array $settings, array $link, array $targets ): bool {
		if ( [] !== $targets ) {
			return in_array( true, $targets, true );
		}

		foreach ( [ $settings, $link ] as $source ) {
			foreach ( [ 'ariaLabel', 'title' ] as $key ) {
				if ( is_string( $source[ $key ] ?? null ) && '' !== trim( $source[ $key ] ) ) {
					return true;
				}
			}
		}

		foreach ( (array) ( $settings['_attributes'] ?? [] ) as $attribute ) {
			if ( is_array( $attribute ) && in_array( strtolower( trim( (string) ( $attribute['name'] ?? '' ) ) ), self::LINK_NAME_ATTRIBUTES, true ) && is_scalar( $attribute['value'] ?? null ) && '' !== trim( (string) $attribute['value'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Load the meta of every attachment a linked image reads its alt text from in one query, so image_alt() reads the cache.
	 *
	 * @param array<int, array<string, mixed>> $elements Elements of the page.
	 * @return void
	 */
	private function prime_image_alts( array $elements ): void {
		$attachments = [];

		foreach ( $elements as $element ) {
			$settings = $this->settings_of( $element );
			$image    = is_array( $settings['image'] ?? null ) ? $settings['image'] : [];
			$has_alt  = is_string( $settings['altText'] ?? null ) && '' !== trim( $settings['altText'] );

			if ( 'image' === ( $element['name'] ?? null ) && null !== $this->link_of( 'image', $settings ) && ! $has_alt && empty( $image['useDynamicData'] ) && (int) ( $image['id'] ?? 0 ) > 0 ) {
				$attachments[] = (int) $image['id'];
			}
		}

		if ( [] !== $attachments ) {
			update_postmeta_cache( array_values( array_unique( $attachments ) ) );
		}
	}

	/**
	 * Alt text an image element renders: altText, else the attachment alt; null when it comes from dynamic data.
	 *
	 * @param array<string, mixed> $settings Element settings.
	 * @return string|null
	 */
	private function image_alt( array $settings ): ?string {
		if ( is_string( $settings['altText'] ?? null ) && '' !== trim( $settings['altText'] ) ) {
			return trim( $settings['altText'] );
		}

		$image = is_array( $settings['image'] ?? null ) ? $settings['image'] : [];

		if ( ! empty( $image['useDynamicData'] ) ) {
			return null;
		}

		$attachment = (int) ( $image['id'] ?? 0 );
		$alt        = $attachment > 0 ? get_post_meta( $attachment, '_wp_attachment_image_alt', true ) : '';

		return is_string( $alt ) ? trim( $alt ) : '';
	}

	/**
	 * Whether an interaction runs on click, so a "#" link may only be the trigger of a popup or toggle.
	 *
	 * @param array<string, mixed> $settings Element settings.
	 * @return bool
	 */
	private function has_click_interaction( array $settings ): bool {
		foreach ( (array) ( $settings['_interactions'] ?? [] ) as $interaction ) {
			if ( is_array( $interaction ) && 'click' === ( $interaction['trigger'] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * One diagnostic entry.
	 *
	 * @param string|null $element_id Element ID, null for page level issues.
	 * @param string      $severity   error, warning or info.
	 * @param string      $type       Issue type.
	 * @param string      $message    What is wrong.
	 * @param string      $fix        How to fix it.
	 * @return array<string, mixed>
	 */
	private function issue( ?string $element_id, string $severity, string $type, string $message, string $fix ): array {
		return [
			'elementId' => $element_id,
			'severity'  => $severity,
			'type'      => $type,
			'message'   => $message,
			'fix'       => $fix,
		];
	}

	/**
	 * Stored id as it may appear in a message or fix hint. Diagnostics are read
	 * by an agent as guidance, so anything other than a plain id is replaced.
	 *
	 * @param mixed $value Stored id.
	 * @return string
	 */
	private function printable_id( mixed $value ): string {
		return is_scalar( $value ) && 1 === preg_match( self::PRINTABLE_ID_PATTERN, (string) $value ) ? (string) $value : self::INVALID_ID;
	}

	/**
	 * Settings array of an element row.
	 *
	 * @param array<string, mixed> $element Element row.
	 * @return array<string, mixed>
	 */
	private function settings_of( array $element ): array {
		return isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : [];
	}

	/**
	 * Code string of a code element, whether stored plain or as an object.
	 *
	 * @param array<string, mixed> $settings Element settings.
	 * @return string
	 */
	private function code_of( array $settings ): string {
		$code = $settings['code'] ?? '';
		$code = is_array( $code ) ? ( $code['code'] ?? '' ) : $code;

		return is_string( $code ) ? $code : '';
	}

	/**
	 * Whether a script setting holds code without a script tag.
	 *
	 * @param mixed $value Setting value.
	 * @return bool
	 */
	private function lacks_script_tag( mixed $value ): bool {
		return is_string( $value ) && '' !== trim( $value ) && ! str_contains( $value, '<script' );
	}

	/**
	 * Lower case six digit hex, or an empty string when the value is not a hex color.
	 *
	 * @param string $value Color value.
	 * @return string
	 */
	private function normalize_hex( string $value ): string {
		$value = strtolower( trim( $value ) );

		if ( ! preg_match( '/^#(?:[0-9a-f]{6}|[0-9a-f]{3})$/', $value ) ) {
			return '';
		}

		return 4 === strlen( $value ) ? '#' . $value[1] . $value[1] . $value[2] . $value[2] . $value[3] . $value[3] : $value;
	}

	/**
	 * A palette raw value as var(--name).
	 *
	 * @param string $raw Raw palette value.
	 * @return string
	 */
	private function css_variable( string $raw ): string {
		$raw = trim( $raw );

		if ( preg_match( '/^var\(\s*--[\w-]+\s*\)$/', $raw ) ) {
			return $raw;
		}

		return str_starts_with( $raw, '--' ) ? 'var(' . $raw . ')' : '';
	}
}
