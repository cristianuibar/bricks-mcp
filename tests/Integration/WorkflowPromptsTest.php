<?php
/**
 * Tests the workflow prompts on the MCP Adapter endpoint.
 *
 * Runs in wp-env (`npm run test:integration`), which installs the MCP Adapter.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * prompts/list and prompts/get for bricks-mcp/build-section and bricks-mcp/restyle-page.
 */
final class WorkflowPromptsTest extends TestCase {

	private const ROUTE = '/mcp/mcp-adapter-default-server';

	private const PROTOCOL_VERSION = '2025-11-25';

	/**
	 * Session id from initialize.
	 *
	 * @var string
	 */
	private string $session = '';

	/**
	 * Page the prompts target.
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
	 * Log in an editor and open an MCP session.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if ( ! function_exists( 'wp_get_ability' ) || ! class_exists( '\WP\MCP\Core\McpAdapter' ) ) {
			$required = getenv( 'BRICKS_MCP_REQUIRE_MCP_ADAPTER' );

			if ( is_string( $required ) && '' !== $required && '0' !== $required ) {
				$this->fail( 'The MCP Adapter must be loaded for the CI integration run.' );
			}

			$this->markTestSkipped( 'Needs the Abilities API and the MCP Adapter (wp-env).' );
		}

		// Bricks is proprietary and absent: stand in for its builder access check.
		require_once dirname( __DIR__ ) . '/stubs/lazy/bricks-capabilities.php';
		\Bricks\Capabilities::$can_use_builder = true;

		$this->user_id = (int) wp_insert_user(
			[
				'user_login' => 'bricks-mcp-prompts-' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'editor',
			]
		);
		wp_set_current_user( $this->user_id );
		$this->page_id = (int) wp_insert_post(
			[
				'post_type'   => 'page',
				'post_title'  => 'Prompt target',
				'post_status' => 'draft',
			]
		);

		$response = $this->post(
			[
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'initialize',
				'params'  => [
					'protocolVersion' => self::PROTOCOL_VERSION,
					'capabilities'    => new \stdClass(),
					'clientInfo'      => [
						'name'    => 'bricks-mcp-tests',
						'version' => '1.0.0',
					],
				],
			]
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->session = (string) ( $response->get_headers()['Mcp-Session-Id'] ?? '' );
		$this->assertNotSame( '', $this->session );

		$this->post(
			[
				'jsonrpc' => '2.0',
				'method'  => 'notifications/initialized',
			]
		);

		$this->register_bricks_abilities();
	}

	/**
	 * Register the Bricks abilities the prompts require. Bricks itself is not installed.
	 *
	 * @return void
	 */
	private function register_bricks_abilities(): void {
		$registry = \WP_Abilities_Registry::get_instance();

		if ( null === $registry ) {
			return;
		}

		$names = [
			'bricks/get-design-context',
			'bricks/get-page-elements',
			'bricks/add-element',
			'bricks/list-breakpoints',
			'bricks/create-global-class',
			'bricks/update-element',
			'bricks/batch-update-elements',
			'bricks/update-global-class',
		];

		foreach ( $names as $name ) {
			if ( null !== wp_get_ability( $name ) ) {
				continue;
			}

			$registry->register(
				$name,
				[
					'label'               => $name,
					'description'         => $name,
					'category'            => 'bricks-mcp-builder',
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
	 * Remove the page and the user.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ( $this->page_id > 0 ) {
			wp_delete_post( $this->page_id, true );
		}

		if ( $this->user_id > 0 ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $this->user_id );
		}

		wp_set_current_user( 0 );
		\Bricks\Capabilities::$can_use_builder = true;
	}

	/**
	 * POST one JSON-RPC message to the adapter endpoint.
	 *
	 * @param array<string, mixed> $message JSON-RPC message.
	 * @return \WP_REST_Response
	 */
	private function post( array $message ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Accept', 'application/json, text/event-stream' );
		$request->set_header( 'MCP-Protocol-Version', self::PROTOCOL_VERSION );

		if ( '' !== $this->session ) {
			$request->set_header( 'Mcp-Session-Id', $this->session );
		}

		$request->set_body( (string) wp_json_encode( $message ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Call an MCP method and return its JSON-RPC response body.
	 *
	 * @param string               $method Method.
	 * @param array<string, mixed> $params Params.
	 * @return array<string, mixed>
	 */
	private function call( string $method, array $params = [] ): array {
		$message = [
			'jsonrpc' => '2.0',
			'id'      => 2,
			'method'  => $method,
		];

		if ( [] !== $params ) {
			$message['params'] = $params;
		}

		$data = $this->post( $message )->get_data();

		return json_decode( (string) wp_json_encode( $data ), true );
	}

	/**
	 * Listed prompts keyed by name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function listed_prompts(): array {
		$result = $this->call( 'prompts/list' );
		$this->assertArrayHasKey( 'result', $result, wp_json_encode( $result ) );

		return array_column( $result['result']['prompts'], null, 'name' );
	}

	/**
	 * Text of the single message prompts/get returns.
	 *
	 * @param string                $name      Listed prompt name.
	 * @param array<string, string> $arguments Arguments.
	 * @return string
	 */
	private function prompt_text( string $name, array $arguments ): string {
		$result = $this->call(
			'prompts/get',
			[
				'name'      => $name,
				'arguments' => $arguments,
			]
		);

		$this->assertArrayHasKey( 'result', $result, wp_json_encode( $result ) );
		$this->assertCount( 1, $result['result']['messages'] );
		$this->assertSame( 'user', $result['result']['messages'][0]['role'] );
		$this->assertSame( 'text', $result['result']['messages'][0]['content']['type'] );

		return $result['result']['messages'][0]['content']['text'];
	}

	public function test_both_prompts_are_listed_with_their_arguments(): void {
		$prompts = $this->listed_prompts();

		$this->assertArrayHasKey( 'bricks-mcp-audit-page', $prompts );

		$expected = [
			'bricks-mcp-build-section' => [
				[ 'page_id', true ],
				[ 'description', true ],
				[ 'position', false ],
			],
			'bricks-mcp-restyle-page'  => [
				[ 'page_id', true ],
				[ 'style_changes', true ],
			],
		];

		foreach ( $expected as $name => $arguments ) {
			$this->assertArrayHasKey( $name, $prompts );
			$this->assertSame(
				$arguments,
				array_map( static fn( array $arg ): array => [ $arg['name'], $arg['required'] ?? false ], $prompts[ $name ]['arguments'] ),
				$name
			);
		}
	}

	public function test_build_section_is_retrieved_by_its_listed_name_with_the_arguments_interpolated(): void {
		$this->assertArrayHasKey( 'bricks-mcp-build-section', $this->listed_prompts() );

		$text = $this->prompt_text(
			'bricks-mcp-build-section',
			[
				'page_id'     => (string) $this->page_id,
				'description' => 'Three pricing cards with a highlighted middle plan',
				'position'    => 'after the hero',
			]
		);

		$this->assertStringContainsString( sprintf( 'Build a new section on Bricks page %d.', $this->page_id ), $text );
		$this->assertStringContainsString( 'Section content: Three pricing cards with a highlighted middle plan', $text );
		$this->assertStringContainsString( 'Position: after the hero.', $text );
		$this->assertStringContainsString( 'No raw HTML', $text );
		$this->assert_appears_before( $text, 'Before you create any elements', 'bricks/add-element' );
		$this->assert_appears_before( $text, 'bricks/get-design-context', 'bricks/add-element' );
	}

	public function test_restyle_page_is_retrieved_by_its_listed_name_with_the_arguments_interpolated(): void {
		$this->assertArrayHasKey( 'bricks-mcp-restyle-page', $this->listed_prompts() );

		$text = $this->prompt_text(
			'bricks-mcp-restyle-page',
			[
				'page_id'       => (string) $this->page_id,
				'style_changes' => 'Darker headings and more spacing on mobile',
			]
		);

		$this->assertStringContainsString( sprintf( 'Restyle Bricks page %d.', $this->page_id ), $text );
		$this->assertStringContainsString( 'Requested change: Darker headings and more spacing on mobile', $text );
		$this->assertStringContainsString( 'before/after summary', $text );
	}

	public function test_a_missing_required_argument_returns_an_error_naming_it(): void {
		$result = $this->call(
			'prompts/get',
			[
				'name'      => 'bricks-mcp-restyle-page',
				'arguments' => [ 'page_id' => (string) $this->page_id ],
			]
		);

		$this->assertArrayNotHasKey( 'result', $result );
		$this->assertStringContainsString( 'style_changes', $result['error']['message'] );
	}

	public function test_a_user_who_cannot_edit_the_page_gets_an_error(): void {
		\Bricks\Capabilities::$can_use_builder = false;

		$result = $this->call(
			'prompts/get',
			[
				'name'      => 'bricks-mcp-build-section',
				'arguments' => [
					'page_id'     => (string) $this->page_id,
					'description' => 'Hero',
				],
			]
		);

		$this->assertArrayNotHasKey( 'result', $result );
		$this->assertStringContainsString( 'Bricks builder', $result['error']['message'] );
	}
}
