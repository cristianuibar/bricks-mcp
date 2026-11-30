<?php
/**
 * Workflow prompt unit tests.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Tests\Unit\Abilities;

use BricksMCP\Abilities\Guide;
use BricksMCP\Abilities\Registrar;
use BricksMCP\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for bricks-mcp/build-section and bricks-mcp/restyle-page.
 */
final class WorkflowsTest extends TestCase {

	/**
	 * Bricks 2.5 abilities the plugin documents (README upgrade table and the Bricks abilities the plugin calls).
	 */
	private const BRICKS_ABILITIES = [
		'bricks/start-here',
		'bricks/get-builder-guide',
		'bricks/get-design-context',
		'bricks/audit-design-system',
		'bricks/get-page-elements',
		'bricks/set-page-elements',
		'bricks/add-element',
		'bricks/update-element',
		'bricks/batch-update-elements',
		'bricks/remove-element',
		'bricks/update-element-interactions',
		'bricks/get-element-interactions',
		'bricks/get-page-settings',
		'bricks/set-page-settings',
		'bricks/list-breakpoints',
		'bricks/list-pseudo-classes',
		'bricks/list-global-classes',
		'bricks/create-global-class',
		'bricks/update-global-class',
		'bricks/delete-global-class',
		'bricks/list-color-palettes',
		'bricks/list-global-variables',
		'bricks/set-global-variables',
		'bricks/list-theme-styles',
		'bricks/get-theme-styles',
		'bricks/list-components',
		'bricks/get-component',
		'bricks/find-media',
		'bricks/upload-media',
		'bricks/restore-revision',
	];

	/**
	 * Register every plugin ability the way the plugin does on a live site.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		bricks_mcp_test_reset();
		\Bricks\Capabilities::$can_use_builder = true;

		if ( class_exists( '\Bricks\Abilities\Manager', false ) ) {
			\Bricks\Abilities\Manager::$disabled = [];
		}
		bricks_mcp_test_add_post(
			[
				'ID'         => 7,
				'post_type'  => 'page',
				'post_title' => 'Home',
			]
		);

		( new Registrar() )->register_abilities();
		$this->register_bricks_abilities();
	}

	/**
	 * Register the Bricks abilities a prompt may name, exposed the way the MCP Adapter lists them.
	 *
	 * @return void
	 */
	private function register_bricks_abilities(): void {
		foreach ( self::BRICKS_ABILITIES as $name ) {
			wp_register_ability(
				$name,
				[
					'label'               => $name,
					'execute_callback'    => static fn() => null,
					'permission_callback' => static fn() => true,
					'meta'                => [
						'public' => true,
					],
				]
			);
		}
	}

	/**
	 * Assert that both snippets occur and the first one is earlier.
	 *
	 * @param string $text    Prompt text.
	 * @param string $earlier Snippet that must come first.
	 * @param string $later   Snippet that must come after it.
	 * @return void
	 */
	private function assert_appears_before( string $text, string $earlier, string $later ): void {
		$earlier_at = strpos( $text, $earlier );
		$later_at   = strpos( $text, $later );

		$this->assertNotFalse( $earlier_at, $earlier );
		$this->assertNotFalse( $later_at, $later );
		$this->assertLessThan( $later_at, $earlier_at );
	}

	/**
	 * Run a registered prompt ability. MCP sends every argument as a string. The MCP Adapter's prompts/list and
	 * prompts/get are covered on the real endpoint by tests/Integration/WorkflowPromptsTest.php.
	 *
	 * @param string                $name      Ability name.
	 * @param array<string, string> $arguments Prompt arguments.
	 * @return mixed
	 */
	private function run_prompt( string $name, array $arguments ): mixed {
		return wp_get_ability( $name )->execute( $arguments );
	}

	/**
	 * Text of the single prompt message.
	 *
	 * @param mixed $result Prompt result.
	 * @return string
	 */
	private function text_of( mixed $result ): string {
		$this->assertIsArray( $result );
		$this->assertCount( 1, $result['messages'] );
		$this->assertSame( 'user', $result['messages'][0]['role'] );
		$this->assertSame( 'text', $result['messages'][0]['content']['type'] );

		return $result['messages'][0]['content']['text'];
	}

	public function test_both_prompts_register_as_public_prompts_with_their_argument_schema(): void {
		$expected = [
			'bricks-mcp/build-section' => [ [ 'page_id', 'description', 'position' ], [ 'page_id', 'description' ] ],
			'bricks-mcp/restyle-page'  => [ [ 'page_id', 'style_changes' ], [ 'page_id', 'style_changes' ] ],
		];

		foreach ( $expected as $name => [ $properties, $required ] ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			$meta     = $ability->get_meta();
			$mcp_meta = $meta['mcp'] ?? null;
			$this->assertIsArray( $mcp_meta, $name );
			$exposed = isset( $mcp_meta['public'] ) ? (bool) $mcp_meta['public'] : true === ( $meta['public'] ?? false );
			$this->assertTrue( $exposed, $name . ' is hidden from the MCP Adapter.' );
			$this->assertSame( 'prompt', $mcp_meta['type'], $name );

			$schema = $ability->get_args()['input_schema'];
			$this->assertSame( $properties, array_keys( $schema['properties'] ), $name );
			$this->assertSame( $required, $schema['required'], $name );

			foreach ( $schema['properties'] as $argument => $property ) {
				$this->assertNotSame( '', trim( $property['description'] ?? '' ), $name . ' ' . $argument );
			}
		}
	}

	public function test_build_section_loads_the_design_context_first_and_interpolates_the_arguments(): void {
		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/build-section',
				[
					'page_id'     => '7',
					'description' => 'Three pricing cards with a highlighted middle plan',
					'position'    => 'after the hero',
				]
			)
		);

		$this->assertStringContainsString( 'page 7.', $text );
		$this->assertStringContainsString( 'postId 7', $text );
		$this->assertStringContainsString( 'Section content: Three pricing cards with a highlighted middle plan', $text );
		$this->assertStringContainsString( 'Position: after the hero.', $text );
		$this->assertStringContainsString( 'No raw HTML', $text );
		$this->assert_appears_before( $text, 'bricks/get-design-context', 'bricks/add-element' );
		$this->assert_appears_before( $text, 'bricks/get-design-context', 'bricks/get-page-elements' );
		$this->assert_appears_before( $text, 'Before you create any elements', 'bricks/add-element' );
	}

	public function test_build_section_appends_to_the_page_without_a_position(): void {
		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/build-section',
				[
					'page_id'     => '7',
					'description' => 'A testimonial slider',
				]
			)
		);

		$this->assertStringContainsString( 'Position: at the end of the page.', $text );
	}

	public function test_restyle_page_reads_the_page_and_design_context_and_asks_for_a_before_after_summary(): void {
		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/restyle-page',
				[
					'page_id'       => '7',
					'style_changes' => 'Darker headings and more spacing on mobile',
				]
			)
		);

		$this->assertStringContainsString( 'Restyle Bricks page 7.', $text );
		$this->assertStringContainsString( 'Requested change: Darker headings and more spacing on mobile', $text );
		$this->assertStringContainsString( 'bricks/get-page-elements with postId 7', $text );
		$this->assertStringContainsString( 'bricks/get-design-context', $text );
		$this->assertStringContainsString( 'bricks/list-breakpoints', $text );
		$this->assertStringContainsString( 'before/after summary', $text );
		$this->assert_appears_before( $text, 'bricks/get-design-context', 'bricks/batch-update-elements' );
	}

	/**
	 * Prompt calls with a required argument missing or empty.
	 *
	 * @return array<string, array{string, array<string, string>, string}>
	 */
	public static function invalid_arguments(): array {
		return [
			'build-section without page_id'     => [ 'bricks-mcp/build-section', [ 'description' => 'Hero' ], 'page_id' ],
			'build-section without description' => [ 'bricks-mcp/build-section', [ 'page_id' => '7' ], 'description' ],
			'build-section empty description'   => [
				'bricks-mcp/build-section',
				[
					'page_id'     => '7',
					'description' => '',
				],
				'description',
			],
			'restyle-page without page_id'      => [ 'bricks-mcp/restyle-page', [ 'style_changes' => 'Bigger' ], 'page_id' ],
			'restyle-page without changes'      => [ 'bricks-mcp/restyle-page', [ 'page_id' => '7' ], 'style_changes' ],
			'restyle-page empty changes'        => [
				'bricks-mcp/restyle-page',
				[
					'page_id'       => '7',
					'style_changes' => '',
				],
				'style_changes',
			],
		];
	}

	/**
	 * @param string                $name      Ability name.
	 * @param array<string, string> $arguments Prompt arguments.
	 * @param string                $missing   Argument the error names.
	 */
	#[DataProvider( 'invalid_arguments' )]
	public function test_missing_required_arguments_return_an_error_naming_the_argument( string $name, array $arguments, string $missing ): void {
		$result = $this->run_prompt( $name, $arguments );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertStringContainsString( $missing, $result->get_error_message() );
	}

	/**
	 * Arguments that pass validation for each prompt.
	 *
	 * @return array<string, array{string, array<string, string>}>
	 */
	public static function valid_arguments(): array {
		return [
			'build-section' => [ 'bricks-mcp/build-section', [ 'description' => 'Hero' ] ],
			'restyle-page'  => [ 'bricks-mcp/restyle-page', [ 'style_changes' => 'Bigger' ] ],
		];
	}

	/**
	 * @param string                $name      Ability name.
	 * @param array<string, string> $arguments Prompt arguments besides page_id.
	 */
	#[DataProvider( 'valid_arguments' )]
	public function test_prompts_require_edit_and_builder_access_to_the_page( string $name, array $arguments ): void {
		$this->assertSame( 'bricks_mcp_post_not_found', $this->run_prompt( $name, [ 'page_id' => '404' ] + $arguments )->get_error_code() );

		\Bricks\Capabilities::$can_use_builder = false;
		$this->assertSame( 'bricks_mcp_forbidden_builder', $this->run_prompt( $name, [ 'page_id' => '7' ] + $arguments )->get_error_code() );

		$GLOBALS['_bricks_mcp_test_caps']['edit_post'] = false;
		$this->assertSame( 'bricks_mcp_forbidden', $this->run_prompt( $name, [ 'page_id' => '7' ] + $arguments )->get_error_code() );
	}

	/**
	 * @param string                $name      Ability name.
	 * @param array<string, string> $arguments Prompt arguments besides page_id.
	 */
	#[DataProvider( 'valid_arguments' )]
	public function test_every_ability_a_prompt_names_exists_in_bricks_or_this_plugin( string $name, array $arguments ): void {
		$text = $this->text_of( $this->run_prompt( $name, [ 'page_id' => '7' ] + $arguments ) );

		preg_match_all( '#\bbricks(?:-mcp)?/[a-z0-9-]+#', $text, $matches );
		$this->assertNotEmpty( $matches[0] );

		$known = array_merge( self::BRICKS_ABILITIES, array_keys( Registrar::definitions() ) );

		foreach ( array_unique( $matches[0] ) as $referenced ) {
			$this->assertContains( $referenced, $known, $name . ' names an ability that does not exist: ' . $referenced );
		}
	}

	public function test_whitespace_only_requests_are_rejected_before_a_prompt_is_built(): void {
		$blanks = [ '   ', " \n\t ", "\u{00A0}", "\u{2000}\u{200B}", "\u{3000}", "\u{00A0}\u{2003} \u{3000}", "\u{202F}", "\u{00A0}\0" ];

		foreach ( $blanks as $blank ) {
			$cases = [
				[ 'bricks-mcp/build-section', [ 'page_id' => '7', 'description' => $blank ], 'bricks_mcp_invalid_description' ],
				[ 'bricks-mcp/restyle-page', [ 'page_id' => '7', 'style_changes' => $blank ], 'bricks_mcp_invalid_style_changes' ],
			];

			foreach ( $cases as [ $name, $arguments, $code ] ) {
				$result = $this->run_prompt( $name, $arguments );

				$this->assertInstanceOf( \WP_Error::class, $result, $name );
				$this->assertSame( $code, $result->get_error_code(), $name );
			}
		}

		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/build-section',
				[
					'page_id'     => '7',
					'description' => 'A hero',
					'position'    => "\u{00A0}\u{3000}",
				]
			)
		);

		$this->assertStringContainsString( 'Position: at the end of the page.', $text );

		$kept = "表示\u{3000}見本";
		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/build-section',
				[
					'page_id'     => '7',
					'description' => $kept,
				]
			)
		);

		$this->assertStringContainsString( 'Section content: ' . $kept, $text );
	}

	public function test_build_section_refuses_a_registered_public_bricks_ability_bricks_has_disabled(): void {
		require_once dirname( __DIR__, 2 ) . '/stubs/lazy/bricks-abilities-manager.php';
		\Bricks\Abilities\Manager::$disabled['bricks/add-element'] = true;

		$ability = wp_get_ability( 'bricks/add-element' );
		$this->assertNotNull( $ability );
		$this->assertTrue( true === ( $ability->get_meta()['public'] ?? false ) );

		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/build-section',
				[
					'page_id'     => '7',
					'description' => 'A hero',
				]
			)
		);

		$this->assertStringContainsString( 'Do not write anything.', $text );
		$this->assertStringContainsString( 'bricks/add-element', $text );
		$this->assertStringNotContainsString( 'Add a section element', $text );
	}

	/**
	 * Bricks abilities the MCP Adapter 0.7.2 default server does not expose.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function hidden_from_mcp(): array {
		return [
			'public flag is not strictly true' => [
				[ 'public' => 1 ],
			],
			'malformed mcp meta fails closed'  => [
				[
					'public' => true,
					'mcp'    => 'prompt',
				],
			],
			'mcp public opts out'              => [
				[
					'public' => true,
					'mcp'    => [ 'public' => false ],
				],
			],
		];
	}

	/**
	 * @param array<string, mixed> $meta Ability meta.
	 */
	#[DataProvider( 'hidden_from_mcp' )]
	public function test_build_section_refuses_a_bricks_ability_the_adapter_does_not_expose( array $meta ): void {
		wp_register_ability(
			'bricks/add-element',
			[
				'label'               => 'bricks/add-element',
				'execute_callback'    => static fn() => null,
				'permission_callback' => static fn() => true,
				'meta'                => $meta,
			]
		);

		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/build-section',
				[
					'page_id'     => '7',
					'description' => 'A hero',
				]
			)
		);

		$this->assertStringContainsString( 'Do not write anything.', $text );
		$this->assertStringContainsString( 'bricks/add-element', $text );
		$this->assertStringNotContainsString( 'Add a section element', $text );
	}

	public function test_build_section_keeps_an_ability_exposed_only_through_mcp_public(): void {
		wp_register_ability(
			'bricks/add-element',
			[
				'label'               => 'bricks/add-element',
				'execute_callback'    => static fn() => null,
				'permission_callback' => static fn() => true,
				'meta'                => [
					'public' => false,
					'mcp'    => [
						'public' => true,
						'type'   => 'tool',
					],
				],
			]
		);

		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/build-section',
				[
					'page_id'     => '7',
					'description' => 'A hero',
				]
			)
		);

		$this->assertStringNotContainsString( 'Do not write anything.', $text );
		$this->assertStringContainsString( 'bricks/add-element', $text );
	}

	public function test_build_section_omits_move_element_when_set_page_elements_is_missing(): void {
		unset( $GLOBALS['_bricks_mcp_test_abilities']['bricks/set-page-elements'] );

		$this->assertTrue( wp_has_ability( 'bricks-mcp/move-element' ) );

		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/build-section',
				[
					'page_id'     => '7',
					'description' => 'A hero',
					'position'    => 'after the hero',
				]
			)
		);

		$this->assertStringNotContainsString( 'bricks-mcp/move-element', $text );
		$this->assertStringContainsString( 'If you cannot, stop and create nothing.', $text );
		$this->assertStringContainsString( 'bricks/add-element', $text );
	}

	public function test_build_section_keeps_move_element_when_its_writer_is_hidden_from_mcp(): void {
		wp_register_ability(
			'bricks/set-page-elements',
			[
				'label'               => 'bricks/set-page-elements',
				'execute_callback'    => static fn() => null,
				'permission_callback' => static fn() => true,
				'meta'                => [ 'mcp' => [ 'public' => false ] ],
			]
		);

		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/build-section',
				[
					'page_id'     => '7',
					'description' => 'A hero',
					'position'    => 'after the hero',
				]
			)
		);

		$this->assertStringContainsString( 'bricks-mcp/move-element', $text );
	}

	public function test_restyle_applies_a_desktop_change_when_list_breakpoints_is_missing(): void {
		unset( $GLOBALS['_bricks_mcp_test_abilities']['bricks/list-breakpoints'] );

		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/restyle-page',
				[
					'page_id'       => '7',
					'style_changes' => 'Darker headings',
				]
			)
		);

		$this->assertStringNotContainsString( 'Do not write anything.', $text );
		$this->assertStringNotContainsString( 'bricks/list-breakpoints', $text );
		$this->assertStringContainsString( 'bricks/get-design-context', $text );
		$this->assertStringContainsString( 'breakpoint data from that context', $text );
		$this->assertStringContainsString( 'Apply the changes with bricks/batch-update-elements', $text );
	}

	public function test_build_section_omits_move_element_when_that_ability_is_disabled(): void {
		update_option( Options::OPTION, [ 'disabled_abilities' => [ 'bricks-mcp/move-element' ] ] );

		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/build-section',
				[
					'page_id'     => '7',
					'description' => 'A hero',
					'position'    => 'after the hero',
				]
			)
		);

		$this->assertStringNotContainsString( 'bricks-mcp/move-element', $text );
		$this->assertStringContainsString( 'Before you create any elements', $text );
		$this->assertStringContainsString( 'If you cannot, stop and create nothing.', $text );
		$this->assert_appears_before( $text, 'Before you create any elements', 'bricks/add-element' );
	}

	public function test_prompts_name_a_missing_bricks_ability_and_write_nothing(): void {
		unset( $GLOBALS['_bricks_mcp_test_abilities']['bricks/get-design-context'] );

		$cases = [
			[ 'bricks-mcp/build-section', [ 'page_id' => '7', 'description' => 'A hero' ], 'Add a section element' ],
			[ 'bricks-mcp/restyle-page', [ 'page_id' => '7', 'style_changes' => 'Darker headings' ], 'Apply the changes' ],
		];

		foreach ( $cases as [ $name, $arguments, $write ] ) {
			$text = $this->text_of( $this->run_prompt( $name, $arguments ) );

			$this->assertStringContainsString( 'Do not write anything.', $text, $name );
			$this->assertStringContainsString( 'bricks/get-design-context', $text, $name );
			$this->assertStringNotContainsString( $write, $text, $name );
		}
	}

	/**
	 * @param string                $name      Ability name.
	 * @param array<string, string> $arguments Prompt arguments besides page_id.
	 */
	#[DataProvider( 'valid_arguments' )]
	public function test_size_variables_are_css_length_strings_and_colors_stay_objects( string $name, array $arguments ): void {
		$text = $this->text_of( $this->run_prompt( $name, [ 'page_id' => '7' ] + $arguments ) );

		$this->assertStringContainsString( '{"raw": "var(--name)"}', $text );
		$this->assertStringContainsString( 'CSS length string', $text );
		$this->assertStringContainsString( '"var(--space-m)"', $text );
		$this->assertStringNotContainsString( 'colors and sizes ({"raw": "var(--name)"})', $text );
	}

	public function test_restyle_uses_grid_gap_on_layout_elements_and_gap_only_on_flex_content(): void {
		$text = $this->text_of(
			$this->run_prompt(
				'bricks-mcp/restyle-page',
				[
					'page_id'       => '7',
					'style_changes' => 'More space between the cards',
				]
			)
		);

		$this->assertStringContainsString( 'section, container, block or div set the gap with _gridGap', $text );
		$this->assertStringContainsString( 'other elements use _gap only for flex', $text );
		$this->assertStringNotContainsString( '_margin, _gap, _typography', $text );
	}

	/**
	 * @param string                $name      Ability name.
	 * @param array<string, string> $arguments Prompt arguments besides page_id.
	 */
	#[DataProvider( 'valid_arguments' )]
	public function test_diagnose_page_is_named_only_when_that_ability_is_enabled( string $name, array $arguments ): void {
		$enabled = $this->text_of( $this->run_prompt( $name, [ 'page_id' => '7' ] + $arguments ) );
		$this->assertStringContainsString( 'bricks-mcp/diagnose-page', $enabled );

		update_option( Options::OPTION, [ 'disabled_abilities' => [ 'bricks-mcp/diagnose-page' ] ] );

		$disabled = $this->text_of( $this->run_prompt( $name, [ 'page_id' => '7' ] + $arguments ) );
		$this->assertStringNotContainsString( 'bricks-mcp/diagnose-page', $disabled );
	}

	public function test_start_here_pointer_includes_build_section_when_it_is_the_only_enabled_ability(): void {
		$disabled = array_values(
			array_filter(
				array_keys( Registrar::definitions() ),
				static fn( string $name ): bool => 'bricks-mcp/build-section' !== $name
			)
		);
		update_option( Options::OPTION, [ 'disabled_abilities' => $disabled ] );

		$text = ( new Guide() )->append_start_here_pointer( '# Start' );

		$this->assertStringContainsString( '`bricks-mcp/build-section`', $text );
		$this->assertStringContainsString( 'bricks-mcp-build-section', $text );
		$this->assertStringNotContainsString( 'bricks-mcp/diagnose-page', $text );
		$this->assertStringNotContainsString( 'adds these abilities', $text );
	}
}
