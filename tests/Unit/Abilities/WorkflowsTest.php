<?php
/**
 * Workflow prompt unit tests.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Tests\Unit\Abilities;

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
		bricks_mcp_test_add_post(
			[
				'ID'         => 7,
				'post_type'  => 'page',
				'post_title' => 'Home',
			]
		);

		( new Registrar() )->register_abilities();
	}

	/**
	 * Prompts the MCP Adapter's default server projects from the registered abilities: public abilities with
	 * meta.mcp.type prompt, keyed by the wire name (the ability name with the slash turned into a hyphen).
	 *
	 * @return array<string, \WP_Ability>
	 */
	private function served_prompts(): array {
		$prompts = [];

		foreach ( wp_get_abilities() as $ability ) {
			$meta = $ability->get_meta();
			$mcp  = $meta['mcp'] ?? [];

			if ( ! ( isset( $mcp['public'] ) ? (bool) $mcp['public'] : true === ( $meta['public'] ?? false ) ) || 'prompt' !== ( $mcp['type'] ?? 'tool' ) ) {
				continue;
			}

			$prompts[ str_replace( '/', '-', trim( $ability->get_name() ) ) ] = $ability;
		}

		return $prompts;
	}

	/**
	 * The prompts/list result: arguments converted from each served prompt's input schema, keyed by wire name.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private function prompts_list(): array {
		$prompts = [];

		foreach ( $this->served_prompts() as $wire_name => $ability ) {
			$schema    = $ability->get_args()['input_schema'] ?? [];
			$arguments = [];

			foreach ( $schema['properties'] ?? [] as $name => $property ) {
				$arguments[] = array_filter(
					[
						'name'        => $name,
						'description' => $property['description'] ?? null,
						'required'    => in_array( $name, $schema['required'] ?? [], true ) ? true : null,
					],
					static fn( $value ) => null !== $value
				);
			}

			$prompts[ $wire_name ] = $arguments;
		}

		return $prompts;
	}

	/**
	 * The prompts/get result for a wire name: only a served prompt resolves, then the ability validates the
	 * arguments, checks permission and runs. MCP sends every argument as a string.
	 *
	 * @param string                $wire_name Prompt name as listed by prompts/list.
	 * @param array<string, string> $arguments Prompt arguments.
	 * @return mixed
	 */
	private function prompts_get( string $wire_name, array $arguments ): mixed {
		$prompt = $this->served_prompts()[ trim( $wire_name ) ] ?? null;

		if ( null === $prompt ) {
			return new \WP_Error( 'prompt_not_found', 'Prompt not found: ' . $wire_name );
		}

		return $prompt->execute( $arguments );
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

	public function test_both_prompts_appear_in_prompts_list_with_their_arguments(): void {
		$prompts = $this->prompts_list();

		$this->assertArrayHasKey( 'bricks-mcp-audit-page', $prompts );
		$this->assertSame(
			[
				[ 'page_id', true ],
				[ 'description', true ],
				[ 'position', false ],
			],
			array_map( static fn( array $arg ): array => [ $arg['name'], $arg['required'] ?? false ], $prompts['bricks-mcp-build-section'] )
		);
		$this->assertSame(
			[
				[ 'page_id', true ],
				[ 'style_changes', true ],
			],
			array_map( static fn( array $arg ): array => [ $arg['name'], $arg['required'] ?? false ], $prompts['bricks-mcp-restyle-page'] )
		);

		foreach ( [ 'bricks-mcp-build-section', 'bricks-mcp-restyle-page' ] as $name ) {
			foreach ( $prompts[ $name ] as $argument ) {
				$this->assertNotSame( '', trim( $argument['description'] ?? '' ), $name . ' ' . $argument['name'] );
			}
		}
	}

	public function test_a_disabled_prompt_is_neither_listed_nor_retrievable(): void {
		$GLOBALS['_bricks_mcp_test_abilities'] = [];
		update_option( Options::OPTION, [ 'disabled_abilities' => [ 'bricks-mcp/restyle-page' ] ] );
		( new Registrar() )->register_abilities();

		$this->assertArrayHasKey( 'bricks-mcp-build-section', $this->prompts_list() );
		$this->assertArrayNotHasKey( 'bricks-mcp-restyle-page', $this->prompts_list() );
		$this->assertSame(
			'prompt_not_found',
			$this->prompts_get(
				'bricks-mcp-restyle-page',
				[
					'page_id'       => '7',
					'style_changes' => 'Bigger',
				]
			)->get_error_code()
		);
	}

	public function test_build_section_loads_the_design_context_first_and_interpolates_the_arguments(): void {
		$text = $this->text_of(
			$this->prompts_get(
				'bricks-mcp-build-section',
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
		$this->assertLessThan( strpos( $text, 'bricks/add-element' ), strpos( $text, 'bricks/get-design-context' ) );
		$this->assertLessThan( strpos( $text, 'bricks/get-page-elements' ), strpos( $text, 'bricks/get-design-context' ) );
	}

	public function test_build_section_appends_to_the_page_without_a_position(): void {
		$text = $this->text_of(
			$this->prompts_get(
				'bricks-mcp-build-section',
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
			$this->prompts_get(
				'bricks-mcp-restyle-page',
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
		$this->assertLessThan( strpos( $text, 'bricks/batch-update-elements' ), strpos( $text, 'bricks/get-design-context' ) );
	}

	/**
	 * Prompt calls with a required argument missing or empty.
	 *
	 * @return array<string, array{string, array<string, string>, string}>
	 */
	public static function invalid_arguments(): array {
		return [
			'build-section without page_id'     => [ 'bricks-mcp-build-section', [ 'description' => 'Hero' ], 'page_id' ],
			'build-section without description' => [ 'bricks-mcp-build-section', [ 'page_id' => '7' ], 'description' ],
			'build-section empty description'   => [
				'bricks-mcp-build-section',
				[
					'page_id'     => '7',
					'description' => '',
				],
				'description',
			],
			'restyle-page without page_id'      => [ 'bricks-mcp-restyle-page', [ 'style_changes' => 'Bigger' ], 'page_id' ],
			'restyle-page without changes'      => [ 'bricks-mcp-restyle-page', [ 'page_id' => '7' ], 'style_changes' ],
			'restyle-page empty changes'        => [
				'bricks-mcp-restyle-page',
				[
					'page_id'       => '7',
					'style_changes' => '',
				],
				'style_changes',
			],
		];
	}

	/**
	 * @param string                $name      Prompt wire name.
	 * @param array<string, string> $arguments Prompt arguments.
	 * @param string                $missing   Argument the error names.
	 */
	#[DataProvider( 'invalid_arguments' )]
	public function test_missing_required_arguments_return_an_error_naming_the_argument( string $name, array $arguments, string $missing ): void {
		$result = $this->prompts_get( $name, $arguments );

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
			'build-section' => [ 'bricks-mcp-build-section', [ 'description' => 'Hero' ] ],
			'restyle-page'  => [ 'bricks-mcp-restyle-page', [ 'style_changes' => 'Bigger' ] ],
		];
	}

	/**
	 * @param string                $name      Prompt wire name.
	 * @param array<string, string> $arguments Prompt arguments besides page_id.
	 */
	#[DataProvider( 'valid_arguments' )]
	public function test_prompts_require_edit_and_builder_access_to_the_page( string $name, array $arguments ): void {
		$this->assertSame( 'bricks_mcp_post_not_found', $this->prompts_get( $name, [ 'page_id' => '404' ] + $arguments )->get_error_code() );

		\Bricks\Capabilities::$can_use_builder = false;
		$this->assertSame( 'bricks_mcp_forbidden_builder', $this->prompts_get( $name, [ 'page_id' => '7' ] + $arguments )->get_error_code() );

		$GLOBALS['_bricks_mcp_test_caps']['edit_post'] = false;
		$this->assertSame( 'bricks_mcp_forbidden', $this->prompts_get( $name, [ 'page_id' => '7' ] + $arguments )->get_error_code() );
	}

	/**
	 * @param string                $name      Prompt wire name.
	 * @param array<string, string> $arguments Prompt arguments besides page_id.
	 */
	#[DataProvider( 'valid_arguments' )]
	public function test_every_ability_a_prompt_names_exists_in_bricks_or_this_plugin( string $name, array $arguments ): void {
		$text = $this->text_of( $this->prompts_get( $name, [ 'page_id' => '7' ] + $arguments ) );

		preg_match_all( '#\bbricks(?:-mcp)?/[a-z0-9-]+#', $text, $matches );
		$this->assertNotEmpty( $matches[0] );

		$known = array_merge( self::BRICKS_ABILITIES, array_keys( Registrar::definitions() ) );

		foreach ( array_unique( $matches[0] ) as $referenced ) {
			$this->assertContains( $referenced, $known, $name . ' names an ability that does not exist: ' . $referenced );
		}
	}
}
