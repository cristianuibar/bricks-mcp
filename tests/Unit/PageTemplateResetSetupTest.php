<?php
/**
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageTemplateResetSetupTest extends TestCase {

	public static function adapter_modes(): array {
		return [
			'required' => [ true, 1, 'Failures: 1' ],
			'optional' => [ false, 0, 'Skipped: 1' ],
		];
	}

	#[DataProvider( 'adapter_modes' )]
	public function test_missing_post_status_ability( bool $required, int $exit_code, string $outcome ): void {
		$env = getenv();
		unset( $env['BRICKS_MCP_REQUIRE_MCP_ADAPTER'] );
		if ( $required ) {
			$env['BRICKS_MCP_REQUIRE_MCP_ADAPTER'] = '1';
		}

		// Run one real integration case with the unit bootstrap's empty ability registry.
		$command = [
			PHP_BINARY,
			'vendor/bin/phpunit',
			'-c',
			'phpunit-unit.xml',
			'--do-not-cache-result',
			'--display-skipped',
			'--filter',
			'test_publishing_resets_a_page_template_the_theme_lacks',
			'tests/Integration/PageTemplateResetTest.php',
		];
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'redirect', 1 ] ], $pipes, BRICKS_MCP_PLUGIN_DIR, $env );
		$this->assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );

		$this->assertSame( $exit_code, proc_close( $process ), $output );
		$this->assertStringContainsString( $outcome, $output );
		$this->assertStringContainsString( 'bricks-mcp/set-post-status', $output );
	}
}
