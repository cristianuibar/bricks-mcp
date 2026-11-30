<?php
/**
 * Page-building workflow prompts.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Abilities;

use BricksMCP\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * MCP prompts that chain the Bricks abilities for building and restyling a page with the site's design system.
 */
final class Workflows implements Module {

	private const MAX_REQUEST_LENGTH = 2000;

	private const MAX_POSITION_LENGTH = 200;

	/**
	 * Ability definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function abilities(): array {
		return [
			'bricks-mcp/build-section' => $this->prompt_definition(
				__( 'Build Bricks section', 'bricks-mcp' ),
				__( 'Prompt that walks an agent through adding one section to a page with Bricks elements and the site\'s existing global classes and CSS variables: design context first, then the insertion point, the elements and responsive overrides. A move or a diagnostics check is included only when that ability is available. No raw HTML.', 'bricks-mcp' ),
				[
					'description' => [
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => self::MAX_REQUEST_LENGTH,
						'description' => __( 'What the section should contain, for example "three feature cards with an icon, a title and a short text".', 'bricks-mcp' ),
					],
					'position'    => [
						'type'        => 'string',
						'maxLength'   => self::MAX_POSITION_LENGTH,
						'description' => __( 'Optional insertion hint, for example "after the hero" or "before the footer CTA". Defaults to the end of the page.', 'bricks-mcp' ),
					],
				],
				[ 'description' ],
				'build_section'
			),
			'bricks-mcp/restyle-page'  => $this->prompt_definition(
				__( 'Restyle Bricks page', 'bricks-mcp' ),
				__( 'Prompt that walks an agent through restyling one page: read its elements and the design context, map the requested change onto existing global classes, variables and Bricks settings per breakpoint, apply it and report a before/after summary.', 'bricks-mcp' ),
				[
					'style_changes' => [
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => self::MAX_REQUEST_LENGTH,
						'description' => __( 'The change in plain language, for example "more spacing between sections and darker headings on mobile".', 'bricks-mcp' ),
					],
				],
				[ 'style_changes' ],
				'restyle_page'
			),
		];
	}

	/**
	 * Definition of a page prompt with a required page_id and the given extra arguments.
	 *
	 * @param string                              $label      Label.
	 * @param string                              $summary    Description.
	 * @param array<string, array<string, mixed>> $properties Arguments besides page_id.
	 * @param string[]                            $required   Required arguments besides page_id.
	 * @param string                              $callback   Method that builds the messages.
	 * @return array<string, mixed>
	 */
	private function prompt_definition( string $label, string $summary, array $properties, array $required, string $callback ): array {
		return [
			'label'               => $label,
			'description'         => $summary,
			'category'            => 'bricks-mcp-builder',
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [
					'page_id' => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Page, post or template ID.', 'bricks-mcp' ),
					],
				] + $properties,
				'required'             => array_merge( [ 'page_id' ], $required ),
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
			'execute_callback'    => [ $this, $callback ],
			'permission_callback' => static fn( $input = null ) => Access::edit_post( (int) ( is_array( $input ) ? ( $input['page_id'] ?? 0 ) : 0 ) ),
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
	 * Build the build-section prompt messages.
	 *
	 * @param array<string, mixed> $input Prompt arguments.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function build_section( array $input ): array|\WP_Error {
		$post_id  = (int) ( $input['page_id'] ?? 0 );
		$request  = $this->trimmed( (string) ( $input['description'] ?? '' ) );
		$position = $this->trimmed( (string) ( $input['position'] ?? '' ) );

		if ( '' === $request ) {
			return new \WP_Error(
				'bricks_mcp_invalid_description',
				__( 'A non-empty description is required.', 'bricks-mcp' ),
				[ 'status' => 400 ]
			);
		}

		$position = '' === $position ? 'at the end of the page' : $position;
		$add      = 'Add a section element with a container inside, then the content elements as its children, with bricks/add-element. Assign existing global classes through _cssGlobalClasses. Use a color as {"raw": "var(--name)"} and a size, including each padding side, as a CSS length string such as "var(--space-m)".';

		if ( $this->ability_available( 'bricks/create-global-class' ) ) {
			$add .= ' Create a global class with bricks/create-global-class only when the design context has none that fits and the style repeats.';
		}

		$place = sprintf( 'Call bricks/get-page-elements with postId %d and responseFormat "summary". Find the parent and the position that match "%s". Before you create any elements, confirm you can honor that position.', $post_id, $position );

		if ( $this->ability_available( 'bricks-mcp/move-element' ) ) {
			$place .= ' If the new section would not land there, move it with bricks-mcp/move-element, and do not add elements until that move can run.';
		} else {
			$place .= ' If you cannot, stop and create nothing.';
		}

		$diagnose = sprintf( 'Run bricks-mcp/diagnose-page with postId %d', $post_id );

		if ( $this->ability_available( 'bricks/update-element' ) ) {
			$diagnose .= ' and fix every error and warning on the new elements with bricks/update-element.';
		} else {
			$diagnose .= '. Report every error and warning. Do not change elements to fix them.';
		}

		$plan = $this->available_steps(
			[
				$this->step( 'Call bricks/get-design-context first. Note the global classes, palette colors, CSS variables, typography and spacing the site already uses; build with those, not with hardcoded values.', [ 'bricks/get-design-context' ], true ),
				$this->step( $place, [ 'bricks/get-page-elements' ], true ),
				$this->step( $add, [ 'bricks/add-element' ], true ),
				$this->step( 'Add tablet and mobile overrides with the breakpoint keys from bricks/list-breakpoints (for example _padding:mobile_portrait), at least mobile padding on the section and container.', [ 'bricks/list-breakpoints' ], false ),
				$this->step( 'If the section did not land at the requested position, move it with bricks-mcp/move-element.', [ 'bricks-mcp/move-element' ], false ),
				$this->step( $diagnose, [ 'bricks-mcp/diagnose-page' ], false ),
			]
		);

		$lines = [
			sprintf( 'Build a new section on Bricks page %d.', $post_id ),
			'Section content: ' . $request,
			'Position: ' . $position . '.',
			'',
		];

		if ( [] !== $plan['missing'] ) {
			$lines[] = $this->refusal_line( $plan['missing'] );

			return $this->messages( $lines );
		}

		$lines[] = 'Build it from Bricks elements (section, container, block, heading, text, button, image, icon). No raw HTML: never put markup in a code, HTML or text element to get a layout.';
		$lines[] = '';
		$lines[] = 'Work through these steps with the abilities named here:';

		foreach ( $plan['lines'] as $line ) {
			$lines[] = $line;
		}

		$lines[] = '';
		$lines[] = 'Return the element tree of the new section (id, element name, global classes) and any design token you needed but did not find.';

		return $this->messages( $lines );
	}

	/**
	 * Build the restyle-page prompt messages.
	 *
	 * @param array<string, mixed> $input Prompt arguments.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function restyle_page( array $input ): array|\WP_Error {
		$post_id = (int) ( $input['page_id'] ?? 0 );
		$request = $this->trimmed( (string) ( $input['style_changes'] ?? '' ) );

		if ( '' === $request ) {
			return new \WP_Error(
				'bricks_mcp_invalid_style_changes',
				__( 'A non-empty style change is required.', 'bricks-mcp' ),
				[ 'status' => 400 ]
			);
		}

		$classes = 'Map the change onto existing global classes and variables first.';

		if ( $this->ability_available( 'bricks/update-global-class' ) ) {
			$classes .= ' Changing a global class with bricks/update-global-class restyles every page that uses it: do that only when the user asked for a site-wide change, otherwise change this page\'s elements.';
		} else {
			$classes .= ' Change this page\'s elements.';
		}

		$writers = array_values(
			array_filter(
				[ 'bricks/batch-update-elements', 'bricks/update-element' ],
				fn( string $name ): bool => $this->ability_available( $name )
			)
		);

		if ( [ 'bricks/batch-update-elements', 'bricks/update-element' ] === $writers ) {
			$apply = $this->step( 'Apply the changes with bricks/batch-update-elements, or bricks/update-element for a single element.', $writers, true );
		} elseif ( [ 'bricks/batch-update-elements' ] === $writers ) {
			$apply = $this->step( 'Apply the changes with bricks/batch-update-elements.', $writers, true );
		} elseif ( [ 'bricks/update-element' ] === $writers ) {
			$apply = $this->step( 'Apply the changes with bricks/update-element.', $writers, true );
		} else {
			$apply = $this->step( 'Apply the changes.', [ 'bricks/batch-update-elements', 'bricks/update-element' ], true );
		}

		$plan = $this->available_steps(
			[
				$this->step( sprintf( 'Call bricks/get-page-elements with postId %d and responseFormat "summary", then request detailed settings for the elements the change affects. Keep their current settings as the "before" state.', $post_id ), [ 'bricks/get-page-elements' ], true ),
				$this->step( 'Call bricks/get-design-context for the global classes, palette colors and CSS variables of this site. Use breakpoint data from that context when it includes it.', [ 'bricks/get-design-context' ], true ),
				$this->step( 'When the change needs a per-breakpoint edit, call bricks/list-breakpoints for the breakpoint keys. Put tablet and mobile values on those keys (for example _typography:mobile_portrait) and leave desktop values alone unless the change targets them.', [ 'bricks/list-breakpoints' ], false ),
				$this->step( $classes, [], false ),
				$this->step( 'Map the rest onto native Bricks settings (_padding, _margin, _typography, _background, _border). On a section, container, block or div set the gap with _gridGap (flex and grid alike), plus _columnGap and _rowGap; other elements use _gap only for flex. Colors are palette colors or {"raw": "var(--name)"}. Sizes, including each padding side, are CSS length strings such as "var(--space-m)". Use _cssCustom only when no setting exists.', [], false ),
				$apply,
				$this->step( sprintf( 'Run bricks-mcp/diagnose-page with postId %d and fix every error and warning the change introduced.', $post_id ), [ 'bricks-mcp/diagnose-page' ], false ),
			]
		);

		$lines = [
			sprintf( 'Restyle Bricks page %d.', $post_id ),
			'Requested change: ' . $request,
			'',
		];

		if ( [] !== $plan['missing'] ) {
			$lines[] = $this->refusal_line( $plan['missing'] );

			return $this->messages( $lines );
		}

		$lines[] = 'Work through these steps with the abilities named here:';

		foreach ( $plan['lines'] as $line ) {
			$lines[] = $line;
		}

		$lines[] = '';
		$lines[] = 'Return a before/after summary: for each element id, the setting key, the breakpoint, the old value and the new value, plus any global class or variable you changed.';

		return $this->messages( $lines );
	}

	/**
	 * Whether an ability is enabled and exposed over MCP.
	 *
	 * @param string $name Ability name.
	 * @return bool
	 */
	private function ability_available( string $name ): bool {
		if ( ! $this->ability_callable( $name ) ) {
			return false;
		}

		$ability = wp_get_ability( $name );

		if ( null === $ability || ! $this->exposed_over_mcp( $ability ) ) {
			return false;
		}

		if ( 'bricks-mcp/move-element' === $name ) {
			return $this->ability_callable( 'bricks/set-page-elements' );
		}

		return true;
	}

	/**
	 * Whether an ability is registered and switched on, regardless of MCP exposure.
	 *
	 * @param string $name Ability name.
	 * @return bool
	 */
	private function ability_callable( string $name ): bool {
		if ( str_starts_with( $name, 'bricks-mcp/' ) && ! Options::is_ability_enabled( $name ) ) {
			return false;
		}

		if (
			str_starts_with( $name, 'bricks/' )
			&& class_exists( '\Bricks\Abilities\Manager' )
			&& method_exists( '\Bricks\Abilities\Manager', 'is_ability_disabled' )
			&& \Bricks\Abilities\Manager::is_ability_disabled( $name )
		) {
			return false;
		}

		if ( ! function_exists( 'wp_get_ability' ) ) {
			return false;
		}

		if ( function_exists( 'wp_has_ability' ) && ! wp_has_ability( $name ) ) {
			return false;
		}

		return null !== wp_get_ability( $name );
	}

	/**
	 * Whether the MCP Adapter default server exposes this ability.
	 *
	 * @param \WP_Ability $ability Registered ability.
	 * @return bool
	 */
	private function exposed_over_mcp( \WP_Ability $ability ): bool {
		if ( class_exists( '\WP\MCP\Abilities\McpAbilityExposure' ) && method_exists( '\WP\MCP\Abilities\McpAbilityExposure', 'is_public' ) ) {
			return \WP\MCP\Abilities\McpAbilityExposure::is_public( $ability );
		}

		$meta     = $ability->get_meta();
		$mcp_meta = $meta['mcp'] ?? [];

		if ( ! is_array( $mcp_meta ) ) {
			return false;
		}

		if ( isset( $mcp_meta['public'] ) ) {
			return (bool) $mcp_meta['public'];
		}

		return true === ( $meta['public'] ?? false );
	}

	/**
	 * One prompt step.
	 *
	 * @param string   $text     Instruction, without a number.
	 * @param string[] $needs    Abilities the step uses.
	 * @param bool     $required Whether a missing ability blocks the prompt.
	 * @return array{text: string, needs: string[], required: bool}
	 */
	private function step( string $text, array $needs, bool $required ): array {
		return [
			'text'     => $text,
			'needs'    => $needs,
			'required' => $required,
		];
	}

	/**
	 * Number the steps whose abilities are available.
	 *
	 * A missing required ability drops every step. A missing optional ability drops only that step.
	 *
	 * @param array<int, array{text: string, needs: string[], required: bool}> $steps Steps.
	 * @return array{lines: string[], missing: string[]}
	 */
	private function available_steps( array $steps ): array {
		$missing = [];
		$kept    = [];

		foreach ( $steps as $step ) {
			$absent = [];

			foreach ( $step['needs'] as $name ) {
				if ( ! $this->ability_available( $name ) ) {
					$absent[] = $name;
				}
			}

			if ( [] !== $absent ) {
				if ( $step['required'] ) {
					$missing = array_merge( $missing, $absent );
				}
				continue;
			}

			$kept[] = $step;
		}

		$missing = array_values( array_unique( $missing ) );

		if ( [] !== $missing ) {
			return [
				'lines'   => [],
				'missing' => $missing,
			];
		}

		$lines  = [];
		$number = 1;

		foreach ( $kept as $step ) {
			$lines[] = $number . '. ' . $step['text'];
			++$number;
		}

		return [
			'lines'   => $lines,
			'missing' => [],
		];
	}

	/**
	 * Sentence that names the abilities the agent must not work around.
	 *
	 * @param string[] $missing Ability names.
	 * @return string
	 */
	private function refusal_line( array $missing ): string {
		return sprintf( 'Do not write anything. Missing prerequisites: %s.', implode( ', ', $missing ) );
	}

	/**
	 * Reject whitespace-only text and trim the rest without rewriting it.
	 *
	 * @param string $value Raw text.
	 * @return string
	 */
	private function trimmed( string $value ): string {
		$value = trim( $value );

		if ( 1 === preg_match( '/^[\p{Z}\s\x{200B}-\x{200D}\x{2060}\x{FEFF}]*$/u', $value ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * Wrap prompt lines in one user message.
	 *
	 * @param string[] $lines Lines of the message.
	 * @return array<string, mixed>
	 */
	private function messages( array $lines ): array {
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
}
