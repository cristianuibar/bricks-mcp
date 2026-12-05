<?php
/**
 * Tests that the wp-env debug log is not served over HTTP.
 *
 * Runs in wp-env (`npm run test:integration`) against both sites' Apache.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace BricksMCP\Tests\Integration;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\SkippedTest;
use PHPUnit\Framework\TestCase;

/**
 * Anonymous requests for the debug log.
 */
final class DebugLogAccessTest extends TestCase {

	/**
	 * The tests site's web server, by its wp-env service name.
	 */
	private const SERVER = 'tests-wordpress';

	/**
	 * Seconds a request may wait for its response or for the next part of its body.
	 */
	private const TIMEOUT = 10;

	/**
	 * Seconds the stalled response test waits for the next part of its body, so its run does not wait for TIMEOUT.
	 */
	private const STALL_TIMEOUT = 1;

	private const EARLIER_TARGET = 'bricks-mcp-access-test.log';

	/**
	 * @var list<array{string, string, int}>
	 */
	private array $requests = [];

	/**
	 * What each page whose response a case lost printed, in order, so the case can tell what the server did.
	 *
	 * @var list<string>
	 */
	private array $lost_replies = [];

	/**
	 * Logs a canary through the requesting site's WordPress and reports where it went.
	 *
	 * Both sites serve the plugin checkout, so each one runs it with its own wp-config.php.
	 * It deletes itself before doing anything, so it runs once, and stops with a 500 when
	 * it cannot, so a probe left behind logs and reports nothing. It only appends to the
	 * log: the canary line stays there like any other notice. A non-empty LOG_PATH
	 * replaces the site's error_log the way wp_debug_mode() applies a WP_DEBUG_LOG path.
	 */
	private const PROBE = <<<'PHP'
<?php
if ( ! @unlink( __FILE__ ) ) {
	http_response_code( 500 );
	exit( 'The probe could not delete itself.' );
}
require $_SERVER['DOCUMENT_ROOT'] . '/wp-load.php';

if ( '' !== LOG_PATH ) {
	ini_set( 'error_log', LOG_PATH );
}

// A relative error_log resolves against the working directory: the web root for a root request.
chdir( ABSPATH );
$log     = (string) ini_get( 'error_log' );
$written = error_log( CANARY );
clearstatcache();

// Drop . and .. by name without following symlinks: a URL maps to the path, not to where a link points.
$normalize = static function ( string $path ): string {
	$parts = [];
	foreach ( explode( '/', $path ) as $part ) {
		if ( '..' === $part ) {
			array_pop( $parts );
		} elseif ( '' !== $part && '.' !== $part ) {
			$parts[] = $part;
		}
	}
	return '/' . implode( '/', $parts );
};

// '' is stderr.
$root   = rtrim( $normalize( ABSPATH ), '/' ) . '/';
$target = $log;
$opened = $log;
if ( '' !== $log && 'syslog' !== $log ) {
	// The OS opens the path as given: a missing folder before .. fails the write even when the normalized path exists.
	$opened = str_starts_with( $log, '/' ) ? $log : getcwd() . '/' . $log;
	$log    = $normalize( $opened );
	// The file a symlinked log writes to has a URL of its own, at its path under the real web root.
	$real      = realpath( $opened );
	$real_root = realpath( ABSPATH ) . '/';
	$target    = false === $real ? $log : ( str_starts_with( $real, $real_root ) ? $root . substr( $real, strlen( $real_root ) ) : $real );
}

echo PHP_EOL, wp_json_encode(
	[
		'log'     => $log,
		'target'  => $target,
		'root'    => $root,
		'file'    => is_file( $opened ),
		'written' => $written,
	]
);
PHP;

	protected function setUp(): void {
		if ( 'test_fixtures_left_in_the_checkout_are_ignored_by_git' !== $this->name() && gethostbyname( self::SERVER ) === self::SERVER ) {
			$this->markTestSkipped( 'Needs the wp-env tests site: run npm run test:integration.' );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function sites(): array {
		return [
			'development site' => [ 'wordpress' ],
			'tests site'       => [ self::SERVER ],
		];
	}

	/**
	 * The file a site's WordPress logs to under its WP_DEBUG_LOG, at its web root URL on that site.
	 *
	 * @dataProvider sites
	 */
	public function test_visitor_cannot_read_configured_debug_log( string $server ): void {
		[ $site, $canary ] = $this->probe( $server );

		$this->assert_configured_log_denied( $server, $site, $canary );
	}

	/**
	 * A relative WP_DEBUG_LOG is the file under the web root that root requests write, not a skip.
	 */
	public function test_visitor_cannot_read_relative_debug_log(): void {
		[ $site, $canary ] = $this->probe( self::SERVER, 'wp-content/logs/debug.log' );

		$this->assertSame( $site['root'] . 'wp-content/logs/debug.log', $site['log'] );
		$this->assert_logged( self::SERVER, $site );
		$this->assert_denied( self::SERVER, '/wp-content/logs/debug.log', $canary );
	}

	/**
	 * A log under the web root that is a symlink to a file outside it is checked at its URL, not skipped.
	 *
	 * The file Apache creates at the target is in a private /tmp folder the case removes, so no run leaves it behind.
	 */
	public function test_visitor_cannot_read_debug_log_symlinked_outside_the_web_root(): void {
		$before = $this->list_tmp_fixtures();
		$dir    = $this->make_private_tmp();
		try {
			$this->assert_symlinked_outside_log_denied( $dir );
		} finally {
			$this->remove_private_tmp( $dir );
		}
		$this->assertSame( $before, $this->list_tmp_fixtures(), 'The check left its target in the tests site\'s /tmp.' );
	}

	public function test_regular_file_at_the_earlier_target_does_not_stop_the_symlink_check(): void {
		$this->check_beside_earlier_target( 'file', 'earlier target ' . bin2hex( random_bytes( 8 ) ) );
	}

	public function test_directory_at_an_earlier_target_does_not_stop_the_symlink_check(): void {
		$this->check_beside_earlier_target( 'directory' );
	}

	/**
	 * A setup reply lost after Apache placed the fixture fails the case, which still removes its private /tmp folder.
	 *
	 * The reply is lost only once the setup page answered 200, so Apache placed the file. The case
	 * goes through check_beside_earlier_target(), the caller that owns the cleanup, so a setup
	 * moved out of that caller's try leaves the folder and fails here. A retry then reaches the denial.
	 */
	public function test_lost_setup_response_is_reported_and_the_retry_reaches_denial(): void {
		$bytes    = 'sentinel ' . bin2hex( random_bytes( 8 ) );
		$dir      = '/tmp/bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) );
		$reported = null;

		try {
			$this->check_beside_earlier_target( 'file', $bytes, $dir, true );
		} catch ( AssertionFailedError $failure ) {
			$reported = $failure->getMessage();
		}
		$this->assertSame( 'The response was lost.', $reported );
		$this->assertSame( 'gone', $this->run_on_server( self::SERVER, '$dir = ' . var_export( $dir, true ) . ";\necho file_exists( \$dir ) ? 'left' : 'gone';" ), 'The failed case left its private /tmp folder.' );
		foreach ( $this->requests as [ , $path ] ) {
			if ( preg_match( '#^/wp-content/plugins/bricks-mcp/(bricks-mcp-access-test-[0-9a-f]+\.php)$#', $path, $page ) ) {
				$this->assertFileDoesNotExist( dirname( __DIR__, 2 ) . '/' . $page[1], 'The failed case left a page in the checkout.' );
			}
		}

		$this->check_beside_earlier_target( 'file', $bytes );
	}

	public function test_lost_reply_to_making_the_private_tmp_removes_only_a_folder_this_case_made(): void {
		$mine  = '/tmp/bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) );
		$other = $this->make_private_tmp();
		$bytes = 'other run ' . bin2hex( random_bytes( 8 ) );

		try {
			$this->place_earlier_target( $other, 'file', $bytes );
			foreach ( [ $mine, $other ] as $dir ) {
				$reported = null;
				try {
					$this->make_private_tmp( $dir, true );
				} catch ( AssertionFailedError $failure ) {
					$reported = $failure->getMessage();
				}
				$this->assertSame( 'The response was lost.', $reported );
				// A setup refused for its own folder, as by a /tmp out of inodes, would leave nothing for the cleanup to remove.
				$this->assertSame( $mine === $dir ? 'ready' : 'refused', end( $this->lost_replies ), "The setup's lost reply for {$dir}." );
			}
			$this->assertSame( 'gone', $this->run_on_server( self::SERVER, '$dir = ' . var_export( $mine, true ) . ";\necho file_exists( \$dir ) ? 'left' : 'gone';" ), 'The lost reply left the folder this case made.' );
			$this->assertSame( $bytes, $this->read_earlier_target( $other ), 'The lost reply removed a folder another run made.' );
			$this->assertSame( 'kept', $this->run_on_server( self::SERVER, '$dir = ' . var_export( $other, true ) . ";\necho is_file( \$dir . '/owner' ) ? 'kept' : 'gone';" ), 'The lost reply removed the owner marker of another run.' );
		} finally {
			$this->remove_private_tmp( $other );
		}
	}

	/**
	 * A setup that outlives its request's timeout fails the case, and its folder and owner marker do not stay behind.
	 *
	 * The setup stalls between making the folder and writing its marker for longer than the
	 * setup's and the cleanup's requests together, so the cleanup comes while the folder has no
	 * marker yet, or never runs when the server queues it behind the setup until its request gives up.
	 */
	public function test_setup_that_outlives_its_timeout_leaves_no_private_tmp(): void {
		$dir      = '/tmp/bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) );
		$stall    = 2 * self::TIMEOUT + 1;
		$reported = null;
		$start    = time();

		try {
			try {
				$this->make_private_tmp( $dir, false, $stall );
			} catch ( AssertionFailedError $failure ) {
				$reported = $failure->getMessage();
			}
			$this->assertStringStartsWith( self::SERVER . ' did not answer.', (string) $reported );
			// The setup may still be stalled: check a request at a time, each well within its timeout, until a timeout after the stall.
			do {
				$state = $this->run_on_server( self::SERVER, '$dir = ' . var_export( $dir, true ) . ";\nfor ( \$i = 0; \$i < 50 && file_exists( \$dir ); \$i++ ) {\n\tusleep( 100000 );\n}\necho file_exists( \$dir ) ? 'left' : 'gone';" );
			} while ( 'left' === $state && time() - $start <= $stall + self::TIMEOUT );
			$this->assertSame( 'gone', $state, 'The setup left its private /tmp folder after the cleanup.' );
		} finally {
			$this->remove_private_tmp( $dir );
		}
	}

	/**
	 * A cleanup that cannot delete its private /tmp folder fails the case instead of passing with the folder left.
	 *
	 * A file inside a folder at the earlier target makes the cleanup's deletions fail, as a read-only /tmp would.
	 */
	public function test_cleanup_that_cannot_delete_the_private_tmp_fails(): void {
		$dir      = $this->make_private_tmp();
		$stuck    = var_export( "{$dir}/" . self::EARLIER_TARGET . '/stuck', true );
		$reported = null;

		try {
			$this->place_earlier_target( $dir, 'directory' );
			$this->assertSame( 'ready', $this->run_on_server( self::SERVER, "exit( false !== file_put_contents( {$stuck}, 'stuck' ) ? 'ready' : 'refused' );" ) );
			try {
				$this->remove_private_tmp( $dir );
			} catch ( AssertionFailedError $failure ) {
				$reported = $failure->getMessage();
			}
			$this->assertStringStartsWith( "Could not delete {$dir} on the tests site.", (string) $reported );
			$this->assertSame( 'directory', $this->read_earlier_target( $dir ), 'The failed cleanup did not leave the folder it reported.' );
		} finally {
			$this->run_on_server( self::SERVER, "@unlink( {$stuck} );" );
			$this->remove_private_tmp( $dir );
		}
	}

	/**
	 * A denied log that is a symlink to a served file under the web root fails the configured check at the file's URL.
	 *
	 * The link sits in the denied logs folder and points to a fresh folder of the checkout that
	 * Apache serves, so only the check of the target's URL can catch its 200.
	 */
	public function test_denied_debug_log_symlinked_to_a_served_file_fails_the_check(): void {
		$folder = 'bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) );
		$dir    = dirname( __DIR__, 2 ) . '/' . $folder;
		$name   = $folder . '.log';
		$link   = dirname( __DIR__, 2 ) . '/logs/' . $name;
		mkdir( $dir );

		try {
			$this->create_symlink( "{$dir}/debug.log", $link );
			[ $site, $canary ] = $this->probe( self::SERVER, "wp-content/logs/{$name}" );
			$this->assertSame( "{$site['root']}wp-content/plugins/bricks-mcp/{$folder}/debug.log", $site['target'] );

			try {
				$this->assert_configured_log_denied( self::SERVER, $site, $canary );
			} catch ( AssertionFailedError $e ) {
				$this->assertStringContainsString( "/wp-content/plugins/bricks-mcp/{$folder}/debug.log\nFailed asserting that 200 is identical to 403", $e->getMessage() );
				return;
			}
		} finally {
			if ( is_link( $link ) || file_exists( $link ) ) {
				unlink( $link );
			}
			if ( file_exists( "{$dir}/debug.log" ) ) {
				unlink( "{$dir}/debug.log" );
			}
			rmdir( $dir );
		}

		$this->fail( "The configured check passed for {$site['log']}, which writes to the served {$site['target']}." );
	}

	/**
	 * A log path through a symlinked folder and .. fails the configured check at the URL of the file PHP writes.
	 *
	 * The OS follows the link before .., so the write lands in a served folder of the checkout
	 * while the normalized path names a file in the denied logs folder.
	 */
	public function test_debug_log_through_a_symlinked_folder_and_dot_dot_fails_the_check(): void {
		$folder = 'bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) );
		$dir    = dirname( __DIR__, 2 ) . '/' . $folder;
		$name   = $folder . '.log';
		$link   = dirname( __DIR__, 2 ) . '/logs/' . $folder;
		mkdir( $dir );
		mkdir( "{$dir}/linked" );

		try {
			$this->create_symlink( "{$dir}/linked", $link );
			[ $site, $canary ] = $this->probe( self::SERVER, "wp-content/logs/{$folder}/../{$name}" );
			$this->assertSame( "{$site['root']}wp-content/logs/{$name}", $site['log'] );
			$this->assertSame( "{$site['root']}wp-content/plugins/bricks-mcp/{$folder}/{$name}", $site['target'] );

			try {
				$this->assert_configured_log_denied( self::SERVER, $site, $canary );
			} catch ( AssertionFailedError $e ) {
				$this->assertStringContainsString( "/wp-content/plugins/bricks-mcp/{$folder}/{$name}\nFailed asserting that 200 is identical to 403", $e->getMessage() );
				return;
			}
		} finally {
			if ( is_link( $link ) || file_exists( $link ) ) {
				unlink( $link );
			}
			if ( file_exists( "{$dir}/{$name}" ) ) {
				unlink( "{$dir}/{$name}" );
			}
			rmdir( "{$dir}/linked" );
			rmdir( $dir );
		}

		$this->fail( "The configured check passed for {$site['log']}, which writes to the served {$site['target']}." );
	}

	/**
	 * A symlink the mount rejects fails before the probe runs, instead of letting it log to a regular file at the link's path.
	 *
	 * The regular file already at the link's path makes symlink() fail here, as such a mount would.
	 */
	public function test_symlink_the_mount_rejects_fails(): void {
		$link = dirname( __DIR__, 2 ) . '/logs/bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) ) . '.log';
		file_put_contents( $link, '' );

		try {
			$this->create_symlink( '/tmp/bricks-mcp-access-test.log', $link );
		} catch ( AssertionFailedError $e ) {
			$this->assertStringContainsString( "Could not create the symlink {$link}", $e->getMessage() );
			return;
		} finally {
			unlink( $link );
		}

		$this->fail( "The symlink check passed for the regular file {$link}." );
	}

	/**
	 * A probe the web server cannot delete stops on every request: it logs no canary and reports no paths.
	 */
	public function test_probe_stops_when_it_cannot_delete_itself(): void {
		$folder = 'bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) );
		$dir    = dirname( __DIR__, 2 ) . '/' . $folder;
		mkdir( $dir );
		mkdir( "{$dir}/logs" );
		[ $probe ] = $this->write_probe( $folder, "wp-content/plugins/bricks-mcp/{$folder}/logs/debug.log" );
		chmod( $dir, 0555 );

		try {
			foreach ( [ 1, 2 ] as $request ) {
				[ $status, $body ] = $this->get( self::SERVER, '/wp-content/plugins/bricks-mcp/' . $probe );
				$this->assertSame( [ 500, 'The probe could not delete itself.' ], [ $status, $body ], "Request {$request}." );
			}
			$this->assertFileDoesNotExist( "{$dir}/logs/debug.log" );
		} finally {
			chmod( $dir, 0755 );
			foreach ( [ "{$dir}/logs/debug.log", dirname( __DIR__, 2 ) . '/' . $probe ] as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			rmdir( "{$dir}/logs" );
			rmdir( $dir );
		}
	}

	/**
	 * A configured log under the web root that WordPress cannot create fails the configured check, not a skip.
	 *
	 * The skip is an AssertionFailedError too, so only the creation failure's message passes.
	 */
	public function test_uncreatable_configured_debug_log_fails_the_check(): void {
		$path              = 'wp-content/logs/bricks-mcp-missing-' . bin2hex( random_bytes( 8 ) ) . '/debug.log';
		[ $site, $canary ] = $this->probe( self::SERVER, $path );

		try {
			$this->assert_configured_log_denied( self::SERVER, $site, $canary );
		} catch ( AssertionFailedError $e ) {
			$this->assertStringContainsString( "could not create {$site['root']}{$path}.", $e->getMessage() );
			return;
		}

		$this->fail( "The configured check passed for {$site['log']}, which was never created." );
	}

	/**
	 * A configured log whose missing folder before .. names an existing denied log fails the configured check.
	 *
	 * The OS cannot open the path, so error_log() falls back to stderr while the normalized
	 * path is the existing log, which the denial check alone would pass.
	 */
	public function test_debug_log_behind_a_missing_folder_fails_the_check(): void {
		$name = 'bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) ) . '.log';
		$file = dirname( __DIR__, 2 ) . '/logs/' . $name;
		file_put_contents( $file, '' );

		try {
			[ $site, $canary ] = $this->probe( self::SERVER, 'wp-content/logs/bricks-mcp-missing-' . bin2hex( random_bytes( 8 ) ) . "/../{$name}" );
			$this->assertSame( "{$site['root']}wp-content/logs/{$name}", $site['log'] );

			try {
				$this->assert_configured_log_denied( self::SERVER, $site, $canary );
			} catch ( AssertionFailedError $e ) {
				$this->assertStringContainsString( "could not create {$site['log']}.", $e->getMessage() );
				return;
			}
		} finally {
			unlink( $file );
		}

		$this->fail( "The configured check passed for {$site['log']}, which the probe's write never reached." );
	}

	/**
	 * The mapping "wp-content/logs" and the plugin mount "." serve the checkout's logs/ folder whatever WP_DEBUG_LOG says.
	 *
	 * The tests site's configured check skips while wp-env keeps its logging off, but the
	 * development site's notices still land in that shared folder, so both URLs are checked here.
	 *
	 * @dataProvider logs_folder_urls
	 */
	public function test_visitor_cannot_read_shared_logs_folder( string $path ): void {
		$canary = 'diagnostic canary ' . bin2hex( random_bytes( 8 ) );
		$name   = 'bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) ) . '.log';
		$file   = dirname( __DIR__, 2 ) . '/logs/' . $name;
		file_put_contents( $file, $canary . "\n" );

		try {
			$this->assert_denied( self::SERVER, $path . '/' . $name, $canary );
		} finally {
			unlink( $file );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function logs_folder_urls(): array {
		return [
			'wp-content/logs mapping'     => [ '/wp-content/logs' ],
			'plugin checkout logs folder' => [ '/wp-content/plugins/bricks-mcp/logs' ],
		];
	}

	/**
	 * A log name with URL syntax in it is requested as that file, not the part before the syntax.
	 *
	 * Only the file is denied, so a request that loses the rest of its name finds nothing (404).
	 *
	 * @dataProvider log_names
	 */
	public function test_visitor_cannot_read_log_named_with_url_syntax( string $name ): void {
		$canary = 'diagnostic canary ' . bin2hex( random_bytes( 8 ) );
		$folder = 'bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) );
		$dir    = dirname( __DIR__, 2 ) . '/' . $folder;
		mkdir( $dir );
		file_put_contents( "{$dir}/.htaccess", "<Files \"{$name}\">\nRequire all denied\n</Files>\n" );
		file_put_contents( "{$dir}/{$name}", $canary . "\n" );

		try {
			$this->assert_denied( self::SERVER, "/wp-content/plugins/bricks-mcp/{$folder}/{$name}", $canary );
		} finally {
			unlink( "{$dir}/{$name}" );
			unlink( "{$dir}/.htaccess" );
			rmdir( $dir );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function log_names(): array {
		return [
			'fragment' => [ 'debug#local.log' ],
			'query'    => [ 'debug?local.log' ],
			'percent'  => [ 'debug%41.log' ],
			'space'    => [ 'debug local.log' ],
		];
	}

	/**
	 * A response larger than the memory left fails the check instead of ending the run before cleanup.
	 *
	 * @dataProvider large_responses
	 */
	public function test_large_response_fails_the_check_within_memory( string $htaccess, string $served, string $failure ): void {
		$canary = 'diagnostic canary ' . bin2hex( random_bytes( 8 ) );
		$folder = 'bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) );
		$dir    = dirname( __DIR__, 2 ) . '/' . $folder;
		mkdir( $dir );
		file_put_contents( "{$dir}/.htaccess", str_replace( 'FOLDER', $folder, $htaccess ) );
		// Only the file the response sends is large: a denied log is never sent, so it holds the canary alone.
		file_put_contents( "{$dir}/debug.log", $canary . "\n" );
		$limit = ini_get( 'memory_limit' );

		try {
			$this->write_large_file( "{$dir}/{$served}", $canary );
			$this->assertNotFalse( ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 16 * 1024 * 1024 ) ) );
			$this->assert_denied( self::SERVER, "/wp-content/plugins/bricks-mcp/{$folder}/debug.log", $canary );
		} catch ( AssertionFailedError $e ) {
			$this->assertStringContainsString( $failure, $e->getMessage() );
			return;
		} finally {
			ini_set( 'memory_limit', $limit );
			foreach ( [ 'debug.log', 'denied.txt' ] as $file ) {
				if ( file_exists( "{$dir}/{$file}" ) ) {
					unlink( "{$dir}/{$file}" );
				}
			}
			unlink( "{$dir}/.htaccess" );
			rmdir( $dir );
		}

		$this->fail( 'The check passed for a log served with its canary.' );
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function large_responses(): array {
		return [
			'served log'  => [ "Require all granted\n", 'debug.log', 'Failed asserting that 200 is identical to 403' ],
			'denial page' => [
				"<Files \"debug.log\">\nRequire all denied\n</Files>\nErrorDocument 403 /wp-content/plugins/bricks-mcp/FOLDER/denied.txt\n",
				'denied.txt',
				'served the canary',
			],
		];
	}

	/**
	 * A large fixture the disk fills before its canary fails, instead of leaving a log the check finds clean.
	 */
	public function test_large_fixture_cut_short_by_a_full_disk_fails(): void {
		try {
			$this->write_large_file( '/dev/full', 'diagnostic canary ' . bin2hex( random_bytes( 8 ) ) );
		} catch ( AssertionFailedError $e ) {
			$this->assertStringContainsString( 'Could not write the whole fixture /dev/full', $e->getMessage() );
			return;
		}

		$this->fail( 'The fixture writer passed on a disk with no space left.' );
	}

	/**
	 * A 403 response that stalls before its trailing canary fails the check instead of passing on the part it sent.
	 *
	 * The page is gone from the checkout while it stalls, so a run stopped during the wait leaves nothing behind.
	 *
	 * @dataProvider read_pauses
	 */
	public function test_stalled_response_fails_the_check( int $pause ): void {
		$canary = 'diagnostic canary ' . bin2hex( random_bytes( 8 ) );
		// Longer than the body's timeout, and shorter than a 3 s one or TIMEOUT.
		$gap   = self::STALL_TIMEOUT + 1;
		$parts = intdiv( self::TIMEOUT, $gap );
		// A length, like a static file's, so the body is not chunked and a read that times out returns nothing.
		// Output buffers ended, as php.ini can start one (php -S does), so each part goes out when it is flushed.
		// Headers one gap late, so only the body is held to its timeout.
		// The rest of the body a byte a gap, then the canary: a read held to its own timeout gives up on the first gap
		// it waits through, however late it starts, while a read held to a longer one gets through them all to the canary.
		$code = "while ( ob_get_level() > 0 && ob_end_flush() ) {\n}\nsleep( %1\$d );\nhttp_response_code( 403 );\nheader( 'Content-Length: %2\$d' );\necho str_repeat( 'x', 65536 );\nflush();\n"
			. "for ( \$i = 1; \$i < %3\$d; \$i++ ) {\n\tsleep( %1\$d );\n\techo 'x';\n\tflush();\n}\nsleep( %1\$d );\necho %4\$s;";
		$page = $this->write_page( sprintf( $code, $gap, 65536 + $parts - 1 + strlen( $canary ), $parts, var_export( $canary, true ) ) );
		$file = dirname( __DIR__, 2 ) . '/' . $page;

		try {
			$this->assert_denied( self::SERVER, '/wp-content/plugins/bricks-mcp/' . $page, $canary, self::STALL_TIMEOUT, $pause );
		} catch ( AssertionFailedError $e ) {
			// Not 'served the canary': the read gave up before the canary came, so the body was held to its own timeout.
			$this->assertStringContainsString( 'timed out before the end of its body', $e->getMessage() );
			$this->assertFileDoesNotExist( $file, 'The stalled page was still in the checkout during its wait.' );
			return;
		} finally {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}

		$this->fail( 'The check passed for a response that stalled before its canary.' );
	}

	/**
	 * Seconds the check waits between the headers and reading the body, as a busy runner may.
	 *
	 * @return array<string, array{int}>
	 */
	public static function read_pauses(): array {
		return [
			'read at once'       => [ 0 ],
			'read after a pause' => [ 2 ],
		];
	}

	/**
	 * A probe or page a run stopped before its request leaves at the checkout's root is ignored, so git add -A does not stage it.
	 *
	 * Needs no web server: it only writes each fixture and asks git what it would do with it.
	 */
	public function test_fixtures_left_in_the_checkout_are_ignored_by_git(): void {
		$checkout = dirname( __DIR__, 2 );
		exec( 'git --version 2>&1', $output, $code );
		if ( 0 !== $code || ! file_exists( "{$checkout}/.git" ) ) {
			$this->markTestSkipped( 'Needs git and the checkout\'s .git folder.' );
		}

		$fixtures = [
			'probe' => $this->write_probe( '', '' )[0],
			'page'  => $this->write_page( 'echo 1;' ),
		];

		try {
			foreach ( $fixtures as $kind => $fixture ) {
				// The checkout may belong to another user than the one running the tests, as in wp-env.
				$status = (string) shell_exec( 'git -c safe.directory=' . escapeshellarg( $checkout ) . ' -C ' . escapeshellarg( $checkout ) . ' status --porcelain --untracked-files=all --ignored -- ' . escapeshellarg( $fixture ) . ' 2>&1' );
				$this->assertSame( "!! {$fixture}\n", $status, "git add -A would stage the {$kind} {$fixture}." );
			}
		} finally {
			foreach ( $fixtures as $fixture ) {
				unlink( "{$checkout}/{$fixture}" );
			}
		}
	}

	/**
	 * Runs the probe on a site.
	 *
	 * @return array{array{log: string, target: string, root: string, file: bool, written: bool}, string} What it reports, and its canary.
	 */
	private function probe( string $server, string $log_path = '' ): array {
		[ $probe, $canary ] = $this->write_probe( '', $log_path );
		$file               = dirname( __DIR__, 2 ) . '/' . $probe;

		try {
			[ $status, $body ] = $this->get( $server, '/wp-content/plugins/bricks-mcp/' . $probe );
			$this->assertSame( 200, $status, "The probe failed on {$server}:\n{$body}" );

			$lines = explode( "\n", trim( $body ) );
			$site  = json_decode( (string) end( $lines ), true );
			$this->assertIsArray( $site, "Unexpected probe output on {$server}:\n{$body}" );

			return [ $site, $canary ];
		} finally {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
	}

	/**
	 * Writes the probe into a folder of the plugin checkout, '' for its root.
	 *
	 * @return array{string, string} Its path in the checkout, and its canary.
	 */
	private function write_probe( string $folder, string $log_path ): array {
		$canary = 'DebugLogAccessTest diagnostic canary ' . bin2hex( random_bytes( 8 ) );
		$probe  = ltrim( $folder . '/bricks-mcp-log-probe-' . bin2hex( random_bytes( 8 ) ) . '.php', '/' );
		$code   = str_replace( [ 'CANARY', 'LOG_PATH' ], [ var_export( $canary, true ), var_export( $log_path, true ) ], self::PROBE );
		file_put_contents( dirname( __DIR__, 2 ) . '/' . $probe, $code );

		return [ $probe, $canary ];
	}

	/**
	 * Writes a page of PHP code to the plugin checkout's root.
	 *
	 * The page deletes itself before running the code, like the probe, so it runs once and a
	 * run stopped while the server runs it leaves nothing in the checkout.
	 *
	 * @param bool $delete_first Whether the page deletes itself first; when not, the code deletes it.
	 * @return string Its path in the checkout.
	 */
	private function write_page( string $code, bool $delete_first = true ): string {
		$page   = 'bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) ) . '.php';
		$delete = $delete_first ? "if ( ! @unlink( __FILE__ ) ) {\n\thttp_response_code( 500 );\n\texit( 'The page could not delete itself.' );\n}\n" : '';
		file_put_contents( dirname( __DIR__, 2 ) . '/' . $page, "<?php\n{$delete}{$code}\n" );

		return $page;
	}

	/**
	 * Runs PHP code on a site's web server and returns what it prints.
	 *
	 * @param bool $delete_first Whether the page deletes itself first; when not, the code deletes it.
	 */
	private function run_on_server( string $server, string $code, bool $lose_response = false, bool $delete_first = true ): string {
		$page = $this->write_page( $code, $delete_first );
		$file = dirname( __DIR__, 2 ) . '/' . $page;

		try {
			[ $status, $body ] = $this->get( $server, '/wp-content/plugins/bricks-mcp/' . $page );
			$this->assertSame( 200, $status, "The page failed on {$server}:\n{$body}" );
			if ( $lose_response ) {
				$this->lost_replies[] = trim( $body );
				$this->fail( 'The response was lost.' );
			}

			return $body;
		} finally {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
	}

	/**
	 * Places the earlier target in a private /tmp folder of its own, runs the symlink check beside it, and removes the folder.
	 *
	 * @param string $dir                 The private folder, '' for a fresh name.
	 * @param bool   $lose_setup_response Whether the reply to placing the target is lost.
	 */
	private function check_beside_earlier_target( string $kind, string $bytes = '', string $dir = '', bool $lose_setup_response = false ): void {
		$dir = $this->make_private_tmp( $dir );

		try {
			$this->place_earlier_target( $dir, $kind, $bytes, $lose_setup_response );
			$this->run_symlink_check( $dir );
			$this->assertSame( 'file' === $kind ? $bytes : 'directory', $this->read_earlier_target( $dir ) );
		} finally {
			$this->remove_private_tmp( $dir );
		}
	}

	/**
	 * Makes a private /tmp folder on the tests site with an owner marker, and removes it again when the setup fails.
	 *
	 * The setup deletes its page last, once the folder has its marker. A request that gives up
	 * removes the page first, so the setup cannot delete it and removes the folder itself,
	 * however late it resumes; its cleanup, which may run first or never, only has to remove
	 * a folder whose setup finished.
	 *
	 * @param int $stall Seconds the setup waits between making the folder and writing its owner marker.
	 */
	private function make_private_tmp( string $dir = '', bool $lose_response = false, int $stall = 0 ): string {
		$dir    = '' === $dir ? '/tmp/bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) ) : $dir;
		$path   = var_export( $dir, true );
		$owner  = var_export( bin2hex( random_bytes( 16 ) ), true );
		$remove = "if ( {$owner} === @file_get_contents( \$dir . '/owner' ) ) {\n\tunlink( \$dir . '/owner' );\n\t@rmdir( \$dir );\n}\n";

		try {
			$this->assertSame( 'ready', trim( $this->run_on_server( self::SERVER, "\$dir = {$path};\nif ( ! @mkdir( \$dir, 0700 ) ) {\n\texit( 'refused' );\n}\nsleep( {$stall} );\nif ( false === file_put_contents( \$dir . '/owner', {$owner} ) ) {\n\t@unlink( \$dir . '/owner' );\n\t@rmdir( \$dir );\n\texit( 'refused' );\n}\nif ( ! @unlink( __FILE__ ) ) {\n{$remove}\thttp_response_code( 500 );\n\texit( 'The page could not delete itself.' );\n}\nexit( 'ready' );", $lose_response, false ) ), "Could not create {$dir} on the tests site." );
		} catch ( \Throwable $lost ) {
			try {
				$this->run_on_server( self::SERVER, "\$dir = {$path};\n{$remove}" );
			} finally {
				throw $lost;
			}
		}

		return $dir;
	}

	private function place_earlier_target( string $dir, string $kind, string $bytes = '', bool $lose_response = false ): void {
		$path = var_export( $dir . '/' . self::EARLIER_TARGET, true );
		$make = 'file' === $kind ? 'false !== file_put_contents( $path, ' . var_export( $bytes, true ) . ' )' : 'is_dir( $path ) || mkdir( $path )';
		$code = "\$path = {$path};\nexit( {$make} ? 'ready' : 'refused' );";

		$this->assertSame( 'ready', trim( $this->run_on_server( self::SERVER, $code ) ) );
		if ( $lose_response ) {
			$this->assertSame( 'file' === $kind ? $bytes : 'directory', $this->read_earlier_target( $dir ), 'The setup did not plant the earlier target.' );
			$this->fail( 'The response was lost.' );
		}
	}

	private function read_earlier_target( string $dir ): string {
		$path = var_export( $dir . '/' . self::EARLIER_TARGET, true );

		return $this->run_on_server( self::SERVER, "\$path = {$path};\necho is_link( \$path ) ? 'link' : ( is_dir( \$path ) ? 'directory' : ( is_file( \$path ) ? file_get_contents( \$path ) : 'gone' ) );" );
	}

	/**
	 * Removes a private /tmp folder from the tests site, failing when it is still there: a read-only /tmp would leave it.
	 */
	private function remove_private_tmp( string $dir ): void {
		$path = var_export( $dir, true );
		$this->assertSame( 'gone', $this->run_on_server( self::SERVER, "\$dir = {$path};\nforeach ( glob( \$dir . '/*' ) ?: [] as \$entry ) {\n\tis_dir( \$entry ) && ! is_link( \$entry ) ? @rmdir( \$entry ) : @unlink( \$entry );\n}\n@rmdir( \$dir );\nclearstatcache();\necho file_exists( \$dir ) || is_link( \$dir ) ? 'left' : 'gone';" ), "Could not delete {$dir} on the tests site." );
	}

	/**
	 * The fixtures in the tests site's /tmp, sorted, so a run that leaves one changes the list.
	 */
	private function list_tmp_fixtures(): string {
		return $this->run_on_server( self::SERVER, "\$entries = glob( '/tmp/bricks-mcp-access-test-*' ) ?: [];\nsort( \$entries );\necho implode( \"\\n\", \$entries );" );
	}

	/**
	 * Runs the symlink check in a private /tmp folder and confirms its log was created there, beside the earlier target.
	 *
	 * A check that logged anywhere else, such as the shared /tmp path the earlier target once was,
	 * would also get its 403 and leave the earlier target untouched without ever meeting it.
	 */
	private function run_symlink_check( string $dir ): void {
		try {
			$log = $this->assert_symlinked_outside_log_denied( $dir );
		} catch ( SkippedTest $skipped ) {
			$this->fail( "The check skipped beside {$dir}/" . self::EARLIER_TARGET . ' instead of running: ' . $skipped->getMessage() );
		}
		$this->assertContains( [ self::SERVER, $log, 403 ], $this->requests, "The check never requested {$log}." );
		$path = var_export( $dir, true );
		$this->assertSame( "{$dir}/" . basename( $log ), $this->run_on_server( self::SERVER, "\$logs = glob( {$path} . '/bricks-mcp-access-test-*.log' ) ?: [];\necho implode( \"\\n\", array_filter( \$logs, 'is_file' ) );" ), "The check did not log beside {$dir}/" . self::EARLIER_TARGET . '.' );
	}

	/**
	 * Links a log in the denied logs folder to a file in a private /tmp folder of the tests site and runs the configured check on it.
	 *
	 * @param string $dir The private folder, which the caller removes with the file Apache creates there.
	 * @return string The log's URL path.
	 */
	private function assert_symlinked_outside_log_denied( string $dir ): string {
		$name   = 'bricks-mcp-access-test-' . bin2hex( random_bytes( 8 ) ) . '.log';
		$link   = dirname( __DIR__, 2 ) . '/logs/' . $name;
		$target = "{$dir}/{$name}";

		try {
			$this->create_symlink( $target, $link );
			[ $site, $canary ] = $this->probe( self::SERVER, "wp-content/logs/{$name}" );

			$this->assertSame( "{$site['root']}wp-content/logs/{$name}", $site['log'] );
			// The site sees the link: a regular file left in its place would report itself as its target.
			$this->assertSame( $target, $site['target'] );
			$this->assert_configured_log_denied( self::SERVER, $site, $canary );

			return "/wp-content/logs/{$name}";
		} finally {
			if ( is_link( $link ) || file_exists( $link ) ) {
				unlink( $link );
			}
		}
	}

	/**
	 * The configured check: a log, or the file a symlinked log points to, under the web root is
	 * written, created and denied at each of their URLs; any other log skips.
	 *
	 * @param array{log: string, target: string, root: string, file: bool, written: bool} $site What the probe reports.
	 */
	private function assert_configured_log_denied( string $server, array $site, string $canary ): void {
		$paths = [];
		foreach ( array_unique( [ $site['log'], $site['target'] ] ) as $file ) {
			if ( str_starts_with( $file, $site['root'] ) ) {
				$paths[] = '/' . substr( $file, strlen( $site['root'] ) );
			}
		}
		if ( [] === $paths ) {
			$this->markTestSkipped( "{$server} logs to {$site['log']} ({$site['target']}), not a file under its web root {$site['root']}." );
		}

		$this->assert_logged( $server, $site );
		foreach ( $paths as $path ) {
			$this->assert_denied( $server, $path, $canary );
		}
	}

	/**
	 * The probe's log exists: error_log() still returns true when it cannot create the file.
	 *
	 * @param array{log: string, target: string, root: string, file: bool, written: bool} $site What the probe reports.
	 */
	private function assert_logged( string $server, array $site ): void {
		$this->assertTrue( $site['written'], "WordPress on {$server} could not write {$site['log']}." );
		$this->assertTrue( $site['file'], "WordPress on {$server} could not create {$site['log']}." );
	}

	/**
	 * The request is refused and its whole body, read in chunks so a large log fits in memory, holds no canary.
	 *
	 * @param int $timeout Seconds to wait for each part of its body.
	 * @param int $pause   Seconds to wait before reading its body.
	 */
	private function assert_denied( string $server, string $path, string $canary, int $timeout = self::TIMEOUT, int $pause = 0 ): void {
		[ $status, $stream ] = $this->open( $server, $path, $timeout );

		try {
			$this->assertSame( 403, $status, $server . $path );
			sleep( $pause );

			// Keep the end of each chunk, so a canary split across two chunks is still found.
			$tail = '';
			do {
				$read  = (string) fread( $stream, 65536 );
				$chunk = $tail . $read;
				$found = str_contains( $chunk, $canary );
				$tail  = substr( $chunk, -( strlen( $canary ) - 1 ) );
			} while ( ! $found && '' !== $read );
			$this->assertFalse( $found, "{$server}{$path} served the canary." );
			// A read that times out also returns '', leaving the rest of the body unchecked.
			$this->assertFalse( stream_get_meta_data( $stream )['timed_out'], "{$server}{$path} timed out before the end of its body." );
		} finally {
			fclose( $stream );
		}
	}

	/**
	 * Requests a file by its path under the web root and reads the whole body.
	 *
	 * @return array{int, string}
	 */
	private function get( string $server, string $path ): array {
		[ $status, $stream ] = $this->open( $server, $path );

		try {
			return [ $status, (string) stream_get_contents( $stream ) ];
		} finally {
			fclose( $stream );
		}
	}

	/**
	 * Requests a file by its path under the web root, each segment URL-encoded, without reading its body.
	 *
	 * The response always gets TIMEOUT seconds to arrive.
	 *
	 * @param int $timeout Seconds to wait for each part of its body.
	 * @return array{int, resource}
	 */
	private function open( string $server, string $path, int $timeout = self::TIMEOUT ): array {
		$url     = 'http://' . $server . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
		$context = stream_context_create( [ 'http' => [ 'ignore_errors' => true, 'timeout' => self::TIMEOUT ] ] );
		$stream  = fopen( $url, 'rb', false, $context );
		$this->assertNotFalse( $stream, "{$server} did not answer." );
		stream_set_timeout( $stream, $timeout );

		preg_match( '#^HTTP/\S+ (\d{3})#', stream_get_meta_data( $stream )['wrapper_data'][0], $matches );
		$this->requests[] = [ $server, $path, (int) $matches[1] ];

		return [ (int) $matches[1], $stream ];
	}

	/**
	 * Links a log to its target, failing when the mount rejects symlinks: the probe would log to a regular file there instead.
	 */
	private function create_symlink( string $target, string $link ): void {
		$this->assertTrue( @symlink( $target, $link ) && is_link( $link ), "Could not create the symlink {$link}: does its mount allow symlinks?" );
	}

	/**
	 * Writes a 64 MiB file that ends with the canary, without holding it in memory.
	 *
	 * A short disk fails here: a file cut off before its canary would pass the check it exists to fail.
	 */
	private function write_large_file( string $file, string $canary ): void {
		$handle = fopen( $file, 'wb' );
		$line   = str_repeat( 'x', 1023 ) . "\n";
		$size   = 0;
		for ( $i = 0; $i < 64 * 1024; $i++ ) {
			$size += (int) @fwrite( $handle, $line );
		}
		$size += (int) @fwrite( $handle, $canary . "\n" );
		fclose( $handle );
		$this->assertSame( 64 * 1024 * 1024 + strlen( $canary ) + 1, $size, "Could not write the whole fixture {$file}: is the disk full?" );
	}
}
