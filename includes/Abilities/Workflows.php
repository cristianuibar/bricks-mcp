<?php
/**
 * Page-building workflow prompts.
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
				__( 'Prompt that walks an agent through adding one section to a page with Bricks elements and the site\'s existing global classes and CSS variables: design context first, then the insertion point, the elements, responsive overrides and a diagnostics check. No raw HTML.', 'bricks-mcp' ),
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
	 * @return array<string, mixed>
	 */
	public function build_section( array $input ): array {
		$post_id  = (int) ( $input['page_id'] ?? 0 );
		$request  = trim( (string) ( $input['description'] ?? '' ) );
		$position = trim( (string) ( $input['position'] ?? '' ) );
		$position = '' === $position ? 'at the end of the page' : $position;

		return $this->messages(
			[
				sprintf( 'Build a new section on Bricks page %d.', $post_id ),
				'Section content: ' . $request,
				'Position: ' . $position . '.',
				'',
				'Build it from Bricks elements (section, container, block, heading, text, button, image, icon). No raw HTML: never put markup in a code, HTML or text element to get a layout.',
				'',
				'Work through these steps with the abilities named here:',
				'1. Call bricks/get-design-context first. Note the global classes, palette colors, CSS variables, typography and spacing the site already uses; build with those, not with hardcoded values.',
				sprintf( '2. Call bricks/get-page-elements with postId %d and responseFormat "summary". Find the parent and the position that match "%s".', $post_id, $position ),
				'3. Add a section element with a container inside, then the content elements as its children, with bricks/add-element. Assign existing global classes through _cssGlobalClasses and use variables for colors and sizes ({"raw": "var(--name)"}). Create a global class with bricks/create-global-class only when the design context has none that fits and the style repeats.',
				'4. Add tablet and mobile overrides with the breakpoint keys from bricks/list-breakpoints (for example _padding:mobile_portrait), at least mobile padding on the section and container.',
				'5. If the section did not land at the requested position, move it with bricks-mcp/move-element.',
				sprintf( '6. Run bricks-mcp/diagnose-page with postId %d and fix every error and warning on the new elements with bricks/update-element.', $post_id ),
				'',
				'Return the element tree of the new section (id, element name, global classes) and any design token you needed but did not find.',
			]
		);
	}

	/**
	 * Build the restyle-page prompt messages.
	 *
	 * @param array<string, mixed> $input Prompt arguments.
	 * @return array<string, mixed>
	 */
	public function restyle_page( array $input ): array {
		$post_id = (int) ( $input['page_id'] ?? 0 );
		$request = trim( (string) ( $input['style_changes'] ?? '' ) );

		return $this->messages(
			[
				sprintf( 'Restyle Bricks page %d.', $post_id ),
				'Requested change: ' . $request,
				'',
				'Work through these steps with the abilities named here:',
				sprintf( '1. Call bricks/get-page-elements with postId %d and responseFormat "summary", then request detailed settings for the elements the change affects. Keep their current settings as the "before" state.', $post_id ),
				'2. Call bricks/get-design-context and bricks/list-breakpoints for the global classes, palette colors, CSS variables and breakpoint keys of this site.',
				'3. Map the change onto existing global classes and variables first. Changing a global class with bricks/update-global-class restyles every page that uses it: do that only when the user asked for a site-wide change, otherwise change this page\'s elements.',
				'4. Map the rest onto native Bricks settings (_padding, _margin, _gap, _typography, _background, _border), colors as palette colors or {"raw": "var(--name)"}. Put tablet and mobile values on breakpoint keys (for example _typography:mobile_portrait) and leave desktop values alone unless the change targets them. Use _cssCustom only when no setting exists.',
				'5. Apply the changes with bricks/batch-update-elements, or bricks/update-element for a single element.',
				sprintf( '6. Run bricks-mcp/diagnose-page with postId %d and fix every error and warning the change introduced.', $post_id ),
				'',
				'Return a before/after summary: for each element id, the setting key, the breakpoint, the old value and the new value, plus any global class or variable you changed.',
			]
		);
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
