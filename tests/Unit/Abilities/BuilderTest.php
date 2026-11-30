<?php
/**
 * Tests for Bricks builder extensions.
 *
 * @package BricksMCP
 */

declare(strict_types=1);

namespace BricksMCP\Tests\Unit\Abilities;

use Bricks\Abilities\Design;
use Bricks\Abilities\Design_Option_Store;
use Bricks\Abilities\Save_Pipeline;
use BricksMCP\Abilities\Builder;
use BricksMCP\Safety\CssGuard;
use BricksMCP\Tests\Support\BuilderDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_Error;

use function BricksMCP\Tests\Support\make_safety_ability;

final class BuilderTest extends TestCase {

	private array $saved_elements;
	private int $save_count;

	protected function setUp(): void {
		parent::setUp();
		bricks_mcp_test_reset();
		bricks_mcp_test_add_post( [ 'ID' => 42 ] );

		foreach ( ( new Builder( BuilderDatabase::class ) )->abilities() as $name => $args ) {
			wp_register_ability( $name, $args );
		}

		$this->save_count     = 0;
		$this->saved_elements = [
			[ 'id' => 'origin', 'name' => 'div', 'parent' => 0, 'children' => [ 'firstt', 'second' ] ],
			[ 'id' => 'firstt', 'name' => 'div', 'parent' => 'origin', 'children' => [ 'deeper' ] ],
			[ 'id' => 'deeper', 'name' => 'text', 'parent' => 'firstt', 'children' => [], 'settings' => [ 'text' => 'Keep this' ] ],
			[ 'id' => 'second', 'name' => 'text', 'parent' => 'origin', 'children' => [] ],
			[ 'id' => 'target', 'name' => 'div', 'parent' => 0, 'children' => [ 'leafxx' ] ],
			[ 'id' => 'leafxx', 'name' => 'text', 'parent' => 'target', 'children' => [] ],
			[ 'id' => 'outsid', 'name' => 'div', 'parent' => 0, 'children' => [ 'lastex', 'firstx' ] ],
			[ 'id' => 'firstx', 'name' => 'text', 'parent' => 'outsid', 'children' => [] ],
			[ 'id' => 'lastex', 'name' => 'text', 'parent' => 'outsid', 'children' => [] ],
		];

		wp_register_ability(
			'bricks/get-page-elements',
			[
				'execute_callback' => fn( array $input ): array => [
					'postId'         => $input['postId'],
					'elements'       => $this->saved_elements,
					'documentDigest' => Save_Pipeline::document_digest( $this->saved_elements ),
				],
			]
		);

		wp_register_ability(
			'bricks/set-page-elements',
			[
				'input_schema'     => [ 'type' => 'object' ],
				'execute_callback' => function ( array $input ): array|WP_Error {
					++$this->save_count;
					$this->assertSame( 42, $input['postId'] );

					if ( ( $input['expectedDocumentDigest'] ?? '' ) !== Save_Pipeline::document_digest( $this->saved_elements ) ) {
						return new WP_Error( 'document_digest_mismatch', 'The document changed.', [ 'status' => 409 ] );
					}

					$order = [];
					foreach ( $input['elements'] as $element ) {
						$order[ $element['parent'] ][] = $element['id'];
					}

					$this->saved_elements = $input['elements'];
					foreach ( $this->saved_elements as $index => $element ) {
						$this->saved_elements[ $index ]['children'] = $order[ $element['id'] ] ?? [];
					}

					return [ 'revisionId' => 97 ];
				},
			]
		);
	}

	protected function tearDown(): void {
		Design::$can_edit_global_classes   = true;
		Design_Option_Store::$before_swap   = null;
		BuilderDatabase::$active_templates = [];
		BuilderDatabase::$header_position  = 'top';
		BuilderDatabase::$template_ids     = [];
		BuilderDatabase::$matches          = [];
		BuilderDatabase::$resolved         = [];
		BuilderDatabase::$query_context    = [];
		unset( $GLOBALS['_bricks_mcp_test_safety_filters'] );
		bricks_mcp_test_reset();
		parent::tearDown();
	}

	public function test_move_within_parent_survives_bricks_flat_order_normalization(): void {
		$result   = $this->move( 'firstt', 'origin', 1 );
		$elements = array_column( $this->saved_elements, null, 'id' );

		$this->assertSame(
			[
				'elementId'   => 'firstt',
				'oldParentId' => 'origin',
				'oldPosition' => 0,
				'newParentId' => 'origin',
				'newPosition' => 1,
				'revisionId'  => 97,
			],
			$result
		);
		$this->assertSame( [ 'second', 'firstt' ], $elements['origin']['children'] );
		$this->assertSame( [ 'lastex', 'firstx' ], $elements['outsid']['children'] );
	}

	public function test_move_to_another_parent_appends_and_keeps_the_subtree(): void {
		$result   = $this->move( 'firstt', 'target' );
		$elements = array_column( $this->saved_elements, null, 'id' );

		$this->assertSame( 'target', $result['newParentId'] );
		$this->assertSame( 1, $result['newPosition'] );
		$this->assertSame( [ 'second' ], $elements['origin']['children'] );
		$this->assertSame( [ 'leafxx', 'firstt' ], $elements['target']['children'] );
		$this->assertSame( 'target', $elements['firstt']['parent'] );
		$this->assertSame( [ 'deeper' ], $elements['firstt']['children'] );
		$this->assertSame( 'firstt', $elements['deeper']['parent'] );
		$this->assertSame( [ 'text' => 'Keep this' ], $elements['deeper']['settings'] );
	}

	public function test_move_saves_unrelated_stored_css_the_guard_blocks(): void {
		$this->saved_elements[3]['settings'] = [ 'text' => '<p style="behavior: url(example.htc)">Stored</p>' ];
		$GLOBALS['_bricks_mcp_test_safety_filters'] = [];
		( new CssGuard() )->init();
		$save = make_safety_ability( 'bricks/set-page-elements', wp_get_ability( 'bricks/set-page-elements' )->get_args() );
		$GLOBALS['_bricks_mcp_test_abilities']['bricks/set-page-elements'] = $save;

		$result   = $this->move( 'firstt', 'target' );
		$elements = array_column( $this->saved_elements, null, 'id' );

		$this->assertNotInstanceOf( WP_Error::class, $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		$this->assertSame( 'target', $result['newParentId'] );
		$this->assertSame( [ 'leafxx', 'firstt' ], $elements['target']['children'] );
		$this->assertSame( '<p style="behavior: url(example.htc)">Stored</p>', $elements['second']['settings']['text'] );

		$direct = $save->execute(
			[
				'postId'                 => 42,
				'elements'               => $this->saved_elements,
				'expectedDocumentDigest' => Save_Pipeline::document_digest( $this->saved_elements ),
			]
		);
		$this->assertInstanceOf( WP_Error::class, $direct );
		$this->assertSame( 'elements.3.settings.text.styleAttribute.0', $direct->get_error_data()['path'] );
		$this->assertSame( 1, $this->save_count );
	}

	public function test_move_to_another_parent_blocks_stored_css_in_the_moved_subtree(): void {
		$this->saved_elements[0]['settings'] = [ '_conditions' => [ [ [ 'key' => 'user_logged_in', 'value' => true ] ] ] ];
		$this->saved_elements[2]['settings'] = [ 'text' => '<style>@import "example.css";</style>Members only' ];
		$stored                              = $this->saved_elements;
		$GLOBALS['_bricks_mcp_test_safety_filters'] = [];
		( new CssGuard() )->init();
		$GLOBALS['_bricks_mcp_test_abilities']['bricks/set-page-elements'] = make_safety_ability( 'bricks/set-page-elements', wp_get_ability( 'bricks/set-page-elements' )->get_args() );

		$result = $this->move( 'firstt', 0 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( [ 'status' => 400, 'path' => 'elements.2.settings.text.style.0', 'pattern' => 'import' ], $result->get_error_data() );
		$this->assertSame( 0, $this->save_count );
		$this->assertSame( $stored, $this->saved_elements );
	}

	public function test_move_out_of_a_component_clears_the_slot_reference(): void {
		$this->saved_elements[0]['cid']          = 'cmpabc';
		$this->saved_elements[0]['slotChildren'] = [ 'slotta' => [ 'firstt', 'second' ] ];

		$result   = $this->move( 'firstt', 'target' );
		$elements = array_column( $this->saved_elements, null, 'id' );

		$this->assertSame( 'target', $result['newParentId'] );
		$this->assertSame( [ 'slotta' => [ 'second' ] ], $elements['origin']['slotChildren'] );
	}

	public static function root_parents(): array {
		return [
			'zero'         => [ 0 ],
			'empty string' => [ '' ],
		];
	}

	#[DataProvider( 'root_parents' )]
	public function test_move_to_root_at_a_sibling_position( int|string $root ): void {
		$result = $this->move( 'firstt', $root, 1 );
		$roots  = array_filter( $this->saved_elements, static fn( array $element ): bool => 0 === $element['parent'] );

		$this->assertSame( 0, $result['newParentId'] );
		$this->assertSame( 1, $result['newPosition'] );
		$this->assertSame( [ 'origin', 'firstt', 'target', 'outsid' ], array_column( $roots, 'id' ) );
		$this->assertSame( [ 'second' ], array_column( $this->saved_elements, null, 'id' )['origin']['children'] );
	}

	public function test_refuses_to_move_into_a_descendant(): void {
		$result = $this->move( 'origin', 'deeper' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_cyclic_move', $result->get_error_code() );
		$this->assertSame( 0, $this->save_count );
	}

	public function test_refuses_to_move_into_a_non_nestable_element(): void {
		$result = $this->move( 'firstt', 'second' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_parent_not_nestable', $result->get_error_code() );
		$this->assertSame( 0, $this->save_count );
	}

	public function test_move_passes_the_read_digest_and_preserves_a_concurrent_edit(): void {
		$snapshot = $this->saved_elements;
		$digest   = Save_Pipeline::document_digest( $snapshot );

		wp_register_ability(
			'bricks/get-page-elements',
			[
				'execute_callback' => function () use ( $snapshot, $digest ): array {
					$this->saved_elements[2]['settings']['text'] = 'Concurrent edit';

					return [
						'postId'         => 42,
						'elements'       => $snapshot,
						'documentDigest' => $digest,
					];
				},
			]
		);

		$result = $this->move( 'firstt', 'target' );
		$calls  = $GLOBALS['_bricks_mcp_test_ability_calls'];
		$save   = end( $calls );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'document_digest_mismatch', $result->get_error_code() );
		$this->assertSame( 'bricks/set-page-elements', $save[0] );
		$this->assertSame( $digest, $save[1]['expectedDocumentDigest'] );
		$this->assertSame( 'Concurrent edit', $this->saved_elements[2]['settings']['text'] );
	}

	public function test_refuses_to_write_a_redacted_tree(): void {
		$redacted                          = $this->saved_elements;
		$redacted[2]['settings']['text']   = '';
		$digest                            = Save_Pipeline::document_digest( $this->saved_elements );

		wp_register_ability(
			'bricks/get-page-elements',
			[
				'execute_callback' => static fn(): array => [
					'postId'         => 42,
					'elements'       => $redacted,
					'documentDigest' => $digest,
				],
			]
		);

		$result = $this->move( 'firstt', 'target' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'bricks_mcp_incomplete_tree', $result->get_error_code() );
		$this->assertSame( 0, $this->save_count );
	}

	public function test_category_creation_rejects_a_case_insensitive_duplicate(): void {
		update_option( 'bricks_global_classes_categories', [ [ 'id' => 'legacy', 'name' => 'Existing' ] ] );
		$ability   = wp_get_ability( 'bricks-mcp/create-global-class-category' );
		$category  = $ability->execute( [ 'name' => '  Șabloane  ' ] );
		$duplicate = $ability->execute( [ 'name' => 'șABLOANE' ] );

		$this->assertSame( 'Șabloane', $category['name'] );
		$this->assertMatchesRegularExpression( '/^[a-z]{6}$/', $category['id'] );
		$this->assertSame( [ [ 'id' => 'legacy', 'name' => 'Existing' ], $category ], get_option( 'bricks_global_classes_categories' ) );
		$this->assertInstanceOf( WP_Error::class, $duplicate );
		$this->assertSame( 'bricks_mcp_duplicate_category', $duplicate->get_error_code() );
	}

	public function test_category_creation_limits_the_name_length(): void {
		$stored = [ [ 'id' => 'legacy', 'name' => 'Existing' ] ];
		update_option( 'bricks_global_classes_categories', $stored );
		$ability = wp_get_ability( 'bricks-mcp/create-global-class-category' );

		$rejected = $ability->execute( [ 'name' => str_repeat( 'ș', 101 ) ] );
		$too_long = $ability->get_args()['execute_callback']( [ 'name' => str_repeat( 'ș', 101 ) ] );

		$this->assertInstanceOf( WP_Error::class, $rejected );
		$this->assertSame( 'ability_invalid_input', $rejected->get_error_code() );
		$this->assertInstanceOf( WP_Error::class, $too_long );
		$this->assertSame( 'bricks_mcp_category_name_too_long', $too_long->get_error_code() );
		$this->assertSame( 400, $too_long->get_error_data()['status'] );
		$this->assertSame( $stored, get_option( 'bricks_global_classes_categories' ) );

		$longest = $ability->execute( [ 'name' => str_repeat( 'ș', 100 ) ] );

		$this->assertSame( [ ...$stored, $longest ], get_option( 'bricks_global_classes_categories' ) );
	}

	public static function runner_encodings(): array {
		return [
			'another default_charset'     => [ '-d default_charset=ISO-8859-1' ],
			'UTF-8 internal_encoding ini' => [ '-d internal_encoding=UTF-8' ],
		];
	}

	#[DataProvider( 'runner_encodings' )]
	public function test_category_name_limit_holds_whatever_encoding_the_runner_ini_sets( string $ini ): void {
		// The bootstrap runs once per process, so use a fresh one; the fixture starts it in ISO-8859-1 whatever the runner's ini says.
		$output = [];
		$status = 1;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . $ini . ' ' . escapeshellarg( __DIR__ . '/fixtures/category-name-boundary.php' ) . ' 2>&1', $output, $status );

		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$this->assertSame(
			[
				'result'     => str_repeat( 'ș', 100 ),
				'categories' => [ str_repeat( 'ș', 100 ) ],
			],
			json_decode( implode( "\n", $output ), true )
		);
	}

	public function test_category_creation_counts_name_length_in_utf8_under_another_internal_encoding(): void {
		// Core's schema check counts in the internal encoding (WordPress sets it to the blog charset), so call the callback directly.
		$create   = wp_get_ability( 'bricks-mcp/create-global-class-category' )->get_args()['execute_callback'];
		$encoding = mb_internal_encoding();
		mb_internal_encoding( 'ISO-8859-1' );
		try {
			$category = $create( [ 'name' => str_repeat( 'é', 100 ) ] );
		} finally {
			mb_internal_encoding( $encoding );
		}

		$this->assertSame( [ $category ], get_option( 'bricks_global_classes_categories' ) );
		$this->assertSame( str_repeat( 'é', 100 ), $category['name'] );
	}

	public function test_category_creation_skips_stored_names_that_are_not_strings(): void {
		$stored = [ [ 'id' => 'broken', 'name' => [ 'Layout' ] ], [ 'id' => 'number', 'name' => 7 ], [ 'id' => 'legacy', 'name' => 'Existing' ] ];
		update_option( 'bricks_global_classes_categories', $stored );
		$ability = wp_get_ability( 'bricks-mcp/create-global-class-category' );

		$duplicate = $ability->execute( [ 'name' => 'EXISTING' ] );
		$category  = $ability->execute( [ 'name' => 'Layout' ] );

		$this->assertInstanceOf( WP_Error::class, $duplicate );
		$this->assertSame( 'bricks_mcp_duplicate_category', $duplicate->get_error_code() );
		$this->assertSame( [ ...$stored, $category ], get_option( 'bricks_global_classes_categories' ) );
	}

	public function test_category_creation_skips_stored_names_that_are_not_valid_utf8(): void {
		$stored = [ [ 'id' => 'broken', 'name' => "Lay\xC3out" ], [ 'id' => 'legacy', 'name' => 'Existing' ] ];
		update_option( 'bricks_global_classes_categories', $stored );
		$ability = wp_get_ability( 'bricks-mcp/create-global-class-category' );

		$duplicate = $ability->execute( [ 'name' => 'EXISTING' ] );
		$category  = $ability->execute( [ 'name' => 'Layout' ] );

		$this->assertInstanceOf( WP_Error::class, $duplicate );
		$this->assertSame( 'bricks_mcp_duplicate_category', $duplicate->get_error_code() );
		$this->assertSame( 'Layout', $category['name'] );
		$this->assertSame( [ ...$stored, $category ], get_option( 'bricks_global_classes_categories' ) );
	}

	/**
	 * Two functions the fixture can call whatever the runner disables.
	 *
	 * The candidates are standard functions, which the fixture's -n keeps, that neither PHPUnit nor
	 * the plugin calls, so a runner can disable them and still run the tests. function_exists() skips
	 * the ones disabled in this process, so the rows that need a callable name never lean on one the
	 * runner disabled.
	 *
	 * @return string[] Two lowercase function names.
	 */
	private static function callable_names(): array {
		return array_slice( array_values( array_filter( [ 'levenshtein', 'metaphone', 'similar_text', 'soundex', 'quoted_printable_encode', 'quoted_printable_decode' ], 'function_exists' ) ), 0, 2 );
	}

	/**
	 * The ini files this process scanned, in load order.
	 *
	 * PHP ends every name but the last with ",\n", so a comma inside a path does not split it.
	 *
	 * @return string[] Absolute paths.
	 */
	private static function scanned_ini_files(): array {
		return array_values( array_filter( explode( ",\n", rtrim( (string) php_ini_scanned_files(), "\n" ) ) ) );
	}

	public static function parent_restrictions(): array {
		[ $first, $second ] = self::callable_names();

		return [
			'only the runner\'s'         => [ [] ],
			'mb_send_mail disabled'      => [ [ 'mb_send_mail' ] ],
			'passthru disabled'          => [ [ 'passthru' ] ],
			'uppercase name PHP keeps'   => [ [ strtoupper( $first ) ] ],
			'environment calls disabled' => [ [ 'getenv', 'putenv' ] ],
			'space-separated names lost' => [ [], $first . ' ' . $second, [ $first, $second ] ],
		];
	}

	#[DataProvider( 'parent_restrictions' )]
	public function test_category_creation_works_without_mbstring( array $disabled, string $lost = '', array $callable = [] ): void {
		// The launcher keeps this process's disabled functions and disables every mbstring one for the fixture, as on a host without it; the fixture defines only core's compat mb_strlen().
		// The fixture reports which of these it can still call, so a lost restriction shows even when -n already drops a shared mbstring.
		// $lost names restrictions the fixture is told about but the child never gets, as if the launcher dropped them.
		// The list goes to the fixture as an argument, so a runner with putenv() or getenv() disabled still launches it.
		// A row only shows something when the fixture can call its names: the ones it expects back, and the lowercase form of an uppercase one.
		foreach ( [ ...$callable, ...array_diff( array_map( 'strtolower', $disabled ), $disabled ) ] as $name ) {
			$this->assertTrue( function_exists( $name ), $name . '() is disabled in the runner.' );
		}
		$case                  = self::category_case( 'mbstring:' . $this->dataName() );
		[ $output, $status ]   = self::category_finish( $case['command'] );

		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$this->assertSame(
			[
				'mbstring'   => [],
				'restricted' => $callable,
				'results'    => [ 'bricks_mcp_duplicate_category', 'Layout' ],
				'categories' => [ bin2hex( "Lay\xC3out" ), bin2hex( 'Existing' ), bin2hex( 'Layout' ) ],
			],
			json_decode( implode( "\n", $output ), true )
		);
	}

	public function test_category_creation_without_mbstring_runs_where_the_runner_lacks_putenv(): void {
		// PHPUnit itself needs getenv(), so only putenv() is taken from the runner here; the dataset covers both in the launched processes.
		// The runner's php.ini goes along, so an extension it loads only through php -c still loads in the launched PHPUnit.
		// The launch is the same for every dataset, so the launched PHPUnit runs only the one that keeps just the runner's restrictions.
		$case                = self::category_case( 'lacks_putenv' );
		[ $output, $status ] = self::category_finish( $case['command'] );

		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$this->assertStringContainsString( 'OK (1 test,', implode( "\n", $output ) );
	}

	public function test_category_creation_without_mbstring_rows_run_where_the_runner_disables_their_names(): void {
		// A runner that disables the names these rows pick makes the launched PHPUnit pick others, so the space-separated row still sees them and the uppercase row still tells them apart from the lowercase one.
		// ucfirst and passthru, the names these rows once used, are disabled too.
		$case                = self::category_case( 'rows' );
		[ $output, $status ] = self::category_finish( $case['command'] );

		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$this->assertStringContainsString( 'OK (2 tests,', implode( "\n", $output ) );
	}

	public function test_category_creation_without_mbstring_runs_where_the_runner_loads_its_extensions_with_c(): void {
		// This process's php.ini and scanned files go into one file that a runner loads with -c and scanning off, so its extensions, PHPUnit's among them, come only from -c.
		// The file also prepends a script that logs each process loading it, so the nested PHPUnit shows it got the file even where the default php.ini loads every extension.
		// This process's disable_functions goes along too, so a function the runner enabled with -d over its php.ini stays enabled.
		$case   = self::category_case( 'loads_c' );
		$ini    = $case['ini'];
		$log    = $case['log'];
		$output = [];
		$status = 1;
		try {
			[ $output, $status ] = self::category_finish( $case['command'] );
			$loaded               = file( $log, FILE_IGNORE_NEW_LINES );
		} finally {
			unlink( $ini ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			unlink( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}

		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$this->assertStringContainsString( 'OK (1 test', implode( "\n", $output ) );
		$this->assertSame( [ '::test_category_creation_without_mbstring_runs_where_the_runner_lacks_putenv', '::test_category_creation_works_without_mbstring@only the runner\'s' ], $loaded );
	}

	public function test_category_creation_without_mbstring_runs_where_the_runner_scans_ini_files_from_a_path_with_a_comma(): void {
		// This process's scanned files are copied, in order, into a directory whose name has a comma, and the launched PHPUnit scans only that one.
		// Its -c test must still copy every scanned file, DOM's among them, into the php.ini it hands its runner.
		// This process's disable_functions goes along too, so a function the runner enabled with -d over its php.ini stays enabled.
		$case   = self::category_case( 'scans' );
		$dir    = $case['dir'];
		$copies = $case['copies'];
		// Only this user can enter the directory, so the copied host configuration stays private; a directory someone else made at that path fails the test instead of being used.
		$this->assertTrue( $case['created'] );
		$output = [];
		$status = 1;
		try {
			[ $output, $status ] = self::category_finish( $case['command'] );
		} finally {
			array_map( 'unlink', $copies );
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}

		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$this->assertStringContainsString( 'OK (1 test', implode( "\n", $output ) );
	}

	public function test_category_creation_without_mbstring_runs_where_the_runner_enables_exec_over_its_php_ini(): void {
		// The launched PHPUnit loads a php.ini that disables exec() and gets it back through -d, as a runner started with -d disable_functions= over a host php.ini does.
		// Its -c and comma tests hand that php.ini on to the PHPUnit they launch, so they must pass the effective list along too, or that PHPUnit cannot start the fixture.
		$case   = self::category_case( 'enables_exec' );
		$ini    = $case['ini'];
		$output = [];
		$status = 1;
		try {
			[ $output, $status ] = self::category_finish( $case['command'] );
		} finally {
			unlink( $ini ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}

		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$this->assertStringContainsString( 'OK (2 tests,', implode( "\n", $output ) );
	}

	public function test_category_deletion_uncategorizes_its_classes(): void {
		$remaining = [ 'id' => 'otherc', 'name' => 'Other' ];
		$classes   = [
			[ 'id' => 'button', 'name' => 'button', 'category' => 'design', 'settings' => [ '_padding' => [ 'top' => '1rem' ] ] ],
			[ 'id' => 'layout', 'name' => 'layout', 'category' => 'otherc' ],
			[ 'id' => 'border', 'name' => 'border' ],
		];

		update_option( 'bricks_global_classes_categories', [ [ 'id' => 'design', 'name' => 'Design' ], $remaining ] );
		update_option( 'bricks_global_classes', $classes );

		$result = wp_get_ability( 'bricks-mcp/delete-global-class-category' )->execute( [ 'categoryId' => 'design' ] );

		unset( $classes[0]['category'] );
		$this->assertSame( [ 'categoryId' => 'design', 'uncategorizedCount' => 1 ], $result );
		$this->assertSame( [ $remaining ], get_option( 'bricks_global_classes_categories' ) );
		$this->assertSame( $classes, get_option( 'bricks_global_classes' ) );
		$this->assertSame( 2, get_option( Design::DESIGN_SYSTEM_VERSION_OPTION ) );
	}

	public function test_category_creation_replaces_a_non_array_stored_option(): void {
		update_option( 'bricks_global_classes_categories', '' );

		$result = wp_get_ability( 'bricks-mcp/create-global-class-category' )->execute( [ 'name' => 'Layout' ] );

		$this->assertIsArray( $result );
		$this->assertSame( [ $result ], get_option( 'bricks_global_classes_categories' ) );
		$this->assertSame( 1, get_option( Design::DESIGN_SYSTEM_VERSION_OPTION ) );
	}

	public function test_category_creation_preserves_a_concurrent_category(): void {
		$concurrent                      = [ [ 'id' => 'layout', 'name' => 'Layout' ] ];
		Design_Option_Store::$before_swap = static function () use ( $concurrent ): void {
			update_option( 'bricks_global_classes_categories', $concurrent );
		};

		$result = wp_get_ability( 'bricks-mcp/create-global-class-category' )->execute( [ 'name' => 'Design' ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $concurrent, get_option( 'bricks_global_classes_categories' ) );
	}

	public function test_category_deletion_restores_classes_when_the_category_changes_during_save(): void {
		$classes    = [ [ 'id' => 'button', 'name' => 'button', 'category' => 'design' ] ];
		$concurrent = [ [ 'id' => 'design', 'name' => 'Renamed' ] ];
		update_option( 'bricks_global_classes_categories', [ [ 'id' => 'design', 'name' => 'Design' ] ] );
		update_option( 'bricks_global_classes', $classes );
		Design_Option_Store::$before_swap = static function ( string $option ) use ( $concurrent ): void {
			if ( 'bricks_global_classes_categories' === $option ) {
				update_option( $option, $concurrent );
			}
		};

		$result = wp_get_ability( 'bricks-mcp/delete-global-class-category' )->execute( [ 'categoryId' => 'design' ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $concurrent, get_option( 'bricks_global_classes_categories' ) );
		$this->assertSame( $classes, get_option( 'bricks_global_classes' ) );
	}

	public function test_resolve_templates_returns_winners_and_eligible_alternates_and_restores_globals(): void {
		bricks_mcp_test_add_post( [ 'ID' => 61, 'post_type' => 'bricks_template' ], [ '_bricks_template_type' => 'content' ] );
		bricks_mcp_test_add_post( [ 'ID' => 62, 'post_type' => 'bricks_template' ], [ '_bricks_template_type' => 'content' ] );
		bricks_mcp_test_add_post( [ 'ID' => 63, 'post_type' => 'bricks_template' ], [ '_bricks_template_type' => 'password_protection' ] );
		BuilderDatabase::$resolved         = [ 'content_type' => '', 'header' => 51, 'content' => 61 ];
		BuilderDatabase::$template_ids     = [ 'header' => [ 51, 52, 53 ], 'body' => [ 61, 62, 63 ] ];
		BuilderDatabase::$matches          = [ 42 => [ 51, 52, 61, 62, 63 ] ];
		$original_templates                = [ 'post_id' => 19, 'content' => 11 ];
		BuilderDatabase::$active_templates = $original_templates;
		BuilderDatabase::$header_position  = 'bottom';

		$original_globals        = array_intersect_key( $GLOBALS, array_flip( [ 'wp_query', 'wp_the_query', 'post' ] ) );
		$query                   = new \WP_Query();
		$main_query              = new \WP_Query();
		$post                    = new \WP_Post( [ 'ID' => 19 ] );
		$GLOBALS['wp_query']     = $query;
		$GLOBALS['wp_the_query'] = $main_query;
		$GLOBALS['post']         = $post;
		try {
			$result = wp_get_ability( 'bricks-mcp/resolve-templates' )->execute( [ 'postId' => 42 ] );

			$this->assertIsArray( $result );
			$this->assertSame( [ 'activeIds' => [ 51 ], 'candidateIds' => [ 52 ] ], $result['slots']['header'] );
			$this->assertSame( [ 'activeIds' => [ 61 ], 'candidateIds' => [ 62 ] ], $result['slots']['content'] );
			$this->assertArrayNotHasKey( '', $result['slots'] );
			[ $temporary_query, $temporary_main_query, $temporary_post ] = BuilderDatabase::$query_context;
			$this->assertSame( $temporary_query, $temporary_main_query );
			$this->assertSame( 42, $temporary_query->queried_object_id );
			$this->assertSame( get_post( 42 ), $temporary_post );
			$this->assertSame( $query, $GLOBALS['wp_query'] );
			$this->assertSame( $main_query, $GLOBALS['wp_the_query'] );
			$this->assertSame( $post, $GLOBALS['post'] );
			$this->assertSame( $original_templates, BuilderDatabase::$active_templates );
			$this->assertSame( 'bottom', BuilderDatabase::$header_position );

			bricks_mcp_test_add_post( [ 'ID' => 64, 'post_type' => 'bricks_template' ], [ '_bricks_template_type' => 'password_protection' ] );
			get_post( 42 )->post_password     = 'required';
			BuilderDatabase::$resolved['content']             = 64;
			BuilderDatabase::$resolved['password_protection'] = 64;
			BuilderDatabase::$template_ids['body'][]          = 64;
			BuilderDatabase::$matches[42][]                    = 64;
			$result = wp_get_ability( 'bricks-mcp/resolve-templates' )->execute( [ 'postId' => 42 ] );
			$this->assertSame( [ 'activeIds' => [ 64 ], 'candidateIds' => [ 61, 62, 63 ] ], $result['slots']['content'] );
		} finally {
			unset( $GLOBALS['wp_query'], $GLOBALS['wp_the_query'], $GLOBALS['post'] );
			foreach ( $original_globals as $key => $value ) {
				$GLOBALS[ $key ] = $value;
			}
		}
	}

	public function test_resolve_templates_handles_a_post_removed_after_permission_check(): void {
		$ability = wp_get_ability( 'bricks-mcp/resolve-templates' );
		$input   = [ 'postId' => 42 ];
		$args    = $ability->get_args();
		$this->assertTrue( $args['permission_callback']( $input ) );
		unset( $GLOBALS['_bricks_mcp_test_posts'][42] );

		$result = $args['execute_callback']( $input );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_move_denied_without_permission_to_edit_post(): void {
		$GLOBALS['_bricks_mcp_test_caps']['edit_post'] = false;

		$result = $this->move( 'firstt', 'target' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( 0, $this->save_count );
	}

	public function test_category_denied_without_bricks_permission_to_edit_classes(): void {
		Design::$can_edit_global_classes = false;

		$result = wp_get_ability( 'bricks-mcp/create-global-class-category' )->execute( [ 'name' => 'Layout' ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( [], get_option( 'bricks_global_classes_categories', [] ) );
	}

	private const CATEGORY_DEADLINE_SECONDS = 60;

	/**
	 * @var array<string, array{command: string, files: list<string>, ini?: string, log?: string}>
	 */
	private static array $category_cases = [];

	/**
	 * @var array<string, array{process: resource, pipes: array<int, resource>, stdout: string, stderr: string, deadline: float}>
	 */
	private static array $category_running = [];

	/**
	 * @var array<string, array{0: list<string>, 1: int}>
	 */
	private static array $category_results = [];

	private static bool $category_cohort_started = false;

	/**
	 * @return array{command: string, files: list<string>, ini?: string, log?: string}
	 */
	private static function category_case( string $id ): array {
		if ( isset( self::$category_cases[ $id ] ) ) {
			return self::$category_cases[ $id ];
		}

		$root = dirname( __DIR__, 3 );
		$case = [
			'command' => '',
			'files'   => [],
			'dirs'    => [],
		];

		if ( str_starts_with( $id, 'mbstring:' ) ) {
			$dataset = substr( $id, strlen( 'mbstring:' ) );
			$row     = self::parent_restrictions()[ $dataset ] ?? null;
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Unknown category dataset ' . $dataset );
			}
			$disabled        = implode( ',', [ ini_get( 'disable_functions' ), ...$row[0] ] );
			$lost            = $row[1] ?? '';
			$case['command'] = escapeshellarg( PHP_BINARY ) . ' -n -d ' . escapeshellarg( 'disable_functions=' . $disabled ) . ' ' . escapeshellarg( __DIR__ . '/fixtures/run-without-mbstring.php' ) . ' ' . escapeshellarg( $disabled . ',' . $lost ) . ' 2>&1';
		} elseif ( 'lacks_putenv' === $id ) {
			$ini             = php_ini_loaded_file();
			$case['command'] = escapeshellarg( PHP_BINARY ) . ( false === $ini ? '' : ' -c ' . escapeshellarg( $ini ) ) . ' -d ' . escapeshellarg( 'disable_functions=' . ini_get( 'disable_functions' ) . ',putenv' ) . ' ' . escapeshellarg( $root . '/vendor/bin/phpunit' ) . ' -c ' . escapeshellarg( $root . '/phpunit-unit.xml' ) . ' --do-not-cache-result --no-progress --filter ' . escapeshellarg( '::test_category_creation_works_without_mbstring@only the runner\'s' ) . ' 2>&1';
		} elseif ( 'rows' === $id ) {
			$ini             = php_ini_loaded_file();
			$case['command'] = escapeshellarg( PHP_BINARY ) . ( false === $ini ? '' : ' -c ' . escapeshellarg( $ini ) ) . ' -d ' . escapeshellarg( 'disable_functions=' . implode( ',', [ ini_get( 'disable_functions' ), 'ucfirst', 'passthru', ...self::callable_names() ] ) ) . ' ' . escapeshellarg( $root . '/vendor/bin/phpunit' ) . ' -c ' . escapeshellarg( $root . '/phpunit-unit.xml' ) . ' --do-not-cache-result --no-progress --filter ' . escapeshellarg( '::test_category_creation_works_without_mbstring@(uppercase name PHP keeps|space-separated names lost)' ) . ' 2>&1';
		} elseif ( 'loads_c' === $id ) {
			$ini   = tempnam( sys_get_temp_dir(), 'bricks_mcp_test_' );
			$log   = tempnam( sys_get_temp_dir(), 'bricks_mcp_test_' );
			$files = array_filter( [ php_ini_loaded_file(), ...self::scanned_ini_files() ] );
			file_put_contents( $ini, implode( "\n", [ ...array_map( 'file_get_contents', $files ), 'auto_prepend_file = "' . __DIR__ . '/fixtures/record-ini-load.php"', 'bricks_mcp_test_log = "' . $log . '"' ] ) );
			$case['ini']     = $ini;
			$case['log']     = $log;
			$case['files']   = [ $ini, $log ];
			$case['command'] = 'PHP_INI_SCAN_DIR= ' . escapeshellarg( PHP_BINARY ) . ' -c ' . escapeshellarg( $ini ) . ' -d ' . escapeshellarg( 'disable_functions=' . ini_get( 'disable_functions' ) ) . ' ' . escapeshellarg( $root . '/vendor/bin/phpunit' ) . ' -c ' . escapeshellarg( $root . '/phpunit-unit.xml' ) . ' --do-not-cache-result --no-progress --filter ' . escapeshellarg( '::test_category_creation_without_mbstring_runs_where_the_runner_lacks_putenv' ) . ' 2>&1';
		} elseif ( 'enables_exec' === $id ) {
			$ini    = tempnam( sys_get_temp_dir(), 'bricks_mcp_test_' );
			$loaded = php_ini_loaded_file();
			file_put_contents( $ini, ( false === $loaded ? '' : file_get_contents( $loaded ) ) . "\ndisable_functions = exec\n" );
			$case['ini']     = $ini;
			$case['files']   = [ $ini ];
			$case['command'] = escapeshellarg( PHP_BINARY ) . ' -c ' . escapeshellarg( $ini ) . ' -d ' . escapeshellarg( 'disable_functions=' . ini_get( 'disable_functions' ) ) . ' ' . escapeshellarg( $root . '/vendor/bin/phpunit' ) . ' -c ' . escapeshellarg( $root . '/phpunit-unit.xml' ) . ' --do-not-cache-result --no-progress --filter ' . escapeshellarg( '::test_category_creation_without_mbstring_runs_where_the_runner_(loads_its_extensions_with_c|scans_ini_files_from_a_path_with_a_comma)' ) . ' 2>&1';
		} elseif ( 'scans' === $id ) {
			$dir = tempnam( sys_get_temp_dir(), 'bricks_mcp_test_' );
			unlink( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			$dir    .= ',qa';
			$created = mkdir( $dir, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			$copies  = [];
			if ( $created ) {
				foreach ( self::scanned_ini_files() as $index => $file ) {
					$copies[] = sprintf( '%s/%03d-%s', $dir, $index, basename( $file ) );
					copy( $file, end( $copies ) );
				}
			}
			$ini               = php_ini_loaded_file();
			$case['dir']       = $dir;
			$case['copies']    = $copies;
			$case['created']   = $created;
			$case['files']     = $copies;
			$case['dirs']      = [ $dir ];
			$case['command']   = $created ? 'PHP_INI_SCAN_DIR=' . escapeshellarg( $dir ) . ' ' . escapeshellarg( PHP_BINARY ) . ( false === $ini ? '' : ' -c ' . escapeshellarg( $ini ) ) . ' -d ' . escapeshellarg( 'disable_functions=' . ini_get( 'disable_functions' ) ) . ' ' . escapeshellarg( $root . '/vendor/bin/phpunit' ) . ' -c ' . escapeshellarg( $root . '/phpunit-unit.xml' ) . ' --do-not-cache-result --no-progress --filter ' . escapeshellarg( '::test_category_creation_without_mbstring_runs_where_the_runner_loads_its_extensions_with_c' ) . ' 2>&1' : '';
		} else {
			throw new \RuntimeException( 'Unknown category case ' . $id );
		}

		self::$category_cases[ $id ] = $case;

		return $case;
	}

	/**
	 * @return list<string>
	 */
	private static function category_prestart_ids(): array {
		$ids = [];
		foreach ( array_keys( self::parent_restrictions() ) as $dataset ) {
			$name = self::class . '::test_category_creation_works_without_mbstring with data set "' . $dataset . '"';
			if ( self::category_filter_allows( $name ) ) {
				$ids[] = 'mbstring:' . $dataset;
			}
		}
		$methods = [
			'lacks_putenv'  => 'test_category_creation_without_mbstring_runs_where_the_runner_lacks_putenv',
			'rows'          => 'test_category_creation_without_mbstring_rows_run_where_the_runner_disables_their_names',
			'loads_c'       => 'test_category_creation_without_mbstring_runs_where_the_runner_loads_its_extensions_with_c',
			'scans'         => 'test_category_creation_without_mbstring_runs_where_the_runner_scans_ini_files_from_a_path_with_a_comma',
			'enables_exec'  => 'test_category_creation_without_mbstring_runs_where_the_runner_enables_exec_over_its_php_ini',
		];
		foreach ( $methods as $id => $method ) {
			if ( self::category_filter_allows( self::class . '::' . $method ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	private static function category_filter_allows( string $name ): bool {
		$regex = self::category_filter_regex();
		if ( null === $regex ) {
			return true;
		}

		return 1 === @preg_match( $regex, $name );
	}

	private static function category_filter_regex(): ?string {
		$argv   = $_SERVER['argv'] ?? [];
		$filter = null;
		foreach ( $argv as $index => $arg ) {
			if ( '--filter' === $arg && isset( $argv[ $index + 1 ] ) ) {
				$filter = (string) $argv[ $index + 1 ];
				break;
			}
			if ( is_string( $arg ) && str_starts_with( $arg, '--filter=' ) ) {
				$filter = substr( $arg, strlen( '--filter=' ) );
				break;
			}
		}
		if ( null === $filter || '' === $filter ) {
			return null;
		}
		if ( 1 === preg_match( '/[a-zA-Z0-9]/', substr( $filter, 0, 1 ) ) || false === @preg_match( $filter, '' ) ) {
			if ( preg_match( '/^(.*?)#(\d+)(?:-(\d+))?$/', $filter, $matches ) ) {
				if ( isset( $matches[3] ) && $matches[2] < $matches[3] ) {
					$filter = sprintf( '%s.*with data set #(\d+)$', $matches[1] );
				} else {
					$filter = sprintf( '%s.*with data set #%s$', $matches[1], $matches[2] );
				}
			} elseif ( preg_match( '/^(.*?)@(.+)$/', $filter, $matches ) ) {
				$filter = sprintf( '%s.*with data set "%s"$', $matches[1], $matches[2] );
			}
			$filter = sprintf( '/%s/i', str_replace( '/', '\\/', $filter ) );
		}

		return $filter;
	}

	private static function category_procs_available(): bool {
		return function_exists( 'proc_open' )
			&& function_exists( 'proc_close' )
			&& function_exists( 'proc_get_status' )
			&& function_exists( 'proc_terminate' );
	}

	/**
	 * @return array{0: list<string>, 1: int}
	 */
	private static function category_finish( string $command ): array {
		if ( isset( self::$category_results[ $command ] ) ) {
			return self::$category_results[ $command ];
		}
		if ( ! self::category_procs_available() ) {
			$output = [];
			$status = 1;
			exec( $command, $output, $status );

			return [ $output, $status ];
		}

		self::category_start_cohort();
		self::category_start( $command );
		if ( isset( self::$category_results[ $command ] ) ) {
			return self::$category_results[ $command ];
		}
		$result                              = self::category_wait( $command );
		self::$category_results[ $command ] = $result;

		return $result;
	}

	private static function category_start_cohort(): void {
		if ( self::$category_cohort_started ) {
			return;
		}
		self::$category_cohort_started = true;
		self::category_register_shutdown();
		foreach ( self::category_prestart_ids() as $id ) {
			$case = self::category_case( $id );
			if ( '' === $case['command'] ) {
				continue;
			}
			self::category_start( $case['command'] );
		}
	}

	private static function category_register_shutdown(): void {
		static $registered = false;
		if ( $registered ) {
			return;
		}
		$registered = true;
		register_shutdown_function( static function (): void {
			foreach ( array_keys( self::$category_running ) as $command ) {
				self::category_kill( $command );
				$process = self::$category_running[ $command ]['process'] ?? null;
				foreach ( self::$category_running[ $command ]['pipes'] ?? [] as $pipe ) {
					if ( is_resource( $pipe ) ) {
						fclose( $pipe );
					}
				}
				if ( is_resource( $process ) ) {
					proc_close( $process );
				}
				unset( self::$category_running[ $command ] );
			}
			foreach ( self::$category_cases as $case ) {
				foreach ( $case['files'] as $file ) {
					if ( is_string( $file ) && is_file( $file ) ) {
						unlink( $file );
					}
				}
				foreach ( $case['dirs'] as $dir ) {
					if ( is_string( $dir ) && is_dir( $dir ) ) {
						rmdir( $dir );
					}
				}
			}
		} );
	}

	private static function category_start( string $command ): void {
		if ( '' === $command || isset( self::$category_running[ $command ] ) || isset( self::$category_results[ $command ] ) ) {
			return;
		}
		$pipes   = [];
		$process = proc_open(
			$command,
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes
		);
		if ( ! is_resource( $process ) ) {
			self::$category_results[ $command ] = [ [ 'proc_open failed' ], 1 ];

			return;
		}
		fclose( $pipes[0] );
		unset( $pipes[0] );
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );
		self::$category_running[ $command ] = [
			'process'  => $process,
			'pipes'    => $pipes,
			'stdout'   => '',
			'stderr'   => '',
			'deadline' => microtime( true ) + self::CATEGORY_DEADLINE_SECONDS,
		];
	}

	/**
	 * @return array{0: list<string>, 1: int}
	 */
	private static function category_wait( string $command ): array {
		while ( true ) {
			self::category_drain();
			$status = proc_get_status( self::$category_running[ $command ]['process'] );
			if ( ! $status['running'] ) {
				if ( ! $status['signaled'] && (int) $status['exitcode'] < 0 ) {
					$status = proc_get_status( self::$category_running[ $command ]['process'] );
				}

				return self::category_reap( $command, $status, false );
			}
			if ( microtime( true ) >= self::$category_running[ $command ]['deadline'] ) {
				self::category_kill( $command );
				$status = proc_get_status( self::$category_running[ $command ]['process'] );

				return self::category_reap( $command, $status, true );
			}
			usleep( 20000 );
		}
	}

	private static function category_drain(): void {
		foreach ( self::$category_running as $key => $running ) {
			foreach ( [ 1 => 'stdout', 2 => 'stderr' ] as $index => $field ) {
				$pipe = $running['pipes'][ $index ] ?? null;
				if ( ! is_resource( $pipe ) ) {
					continue;
				}
				$chunk = '';
				while ( true ) {
					$read = fread( $pipe, 65536 );
					if ( ! is_string( $read ) || '' === $read ) {
						break;
					}
					$chunk .= $read;
				}
				if ( '' !== $chunk ) {
					self::$category_running[ $key ][ $field ] .= $chunk;
				}
			}
		}
	}

	private static function category_kill( string $command ): void {
		$process = self::$category_running[ $command ]['process'] ?? null;
		if ( ! is_resource( $process ) ) {
			return;
		}
		proc_terminate( $process );
		$until = microtime( true ) + 1;
		do {
			$status = proc_get_status( $process );
			if ( ! $status['running'] ) {
				return;
			}
			usleep( 50000 );
		} while ( microtime( true ) < $until );
		proc_terminate( $process, 9 );
	}

	/**
	 * @param array{running: bool, signaled: bool, termsig: int, exitcode: int}|null $status Process status.
	 * @return array{0: list<string>, 1: int}
	 */
	private static function category_reap( string $command, ?array $status, bool $timed_out ): array {
		$running = self::$category_running[ $command ];
		$stdout  = $running['stdout'];
		$stderr  = $running['stderr'];
		foreach ( [ 1 => 'stdout', 2 => 'stderr' ] as $index => $field ) {
			$pipe = $running['pipes'][ $index ] ?? null;
			if ( ! is_resource( $pipe ) ) {
				continue;
			}
			stream_set_blocking( $pipe, true );
			$chunk = stream_get_contents( $pipe );
			fclose( $pipe );
			if ( is_string( $chunk ) && '' !== $chunk ) {
				if ( 1 === $index ) {
					$stdout .= $chunk;
				} else {
					$stderr .= $chunk;
				}
			}
		}
		if ( null === $status && is_resource( $running['process'] ) ) {
			$status = proc_get_status( $running['process'] );
		}
		$closed = is_resource( $running['process'] ) ? proc_close( $running['process'] ) : -1;
		unset( self::$category_running[ $command ] );
		$code = -1;
		if ( is_array( $status ) ) {
			$code = $status['signaled'] ? 128 + (int) $status['termsig'] : (int) $status['exitcode'];
		}
		if ( $code < 0 ) {
			$code = $closed;
		}
		if ( $timed_out ) {
			$stderr .= ( '' === $stderr ? '' : "\n" ) . 'category process exceeded ' . self::CATEGORY_DEADLINE_SECONDS . 's';
			if ( 0 === $code ) {
				$code = 124;
			}
		}
		$text = $stdout;
		if ( '' !== $stderr ) {
			if ( '' !== $text && ! str_ends_with( $text, "\n" ) ) {
				$text .= "\n";
			}
			$text .= $stderr;
		}

		return [ self::category_lines( $text ), $code ];
	}

	/**
	 * @return list<string>
	 */
	private static function category_lines( string $text ): array {
		if ( '' === $text ) {
			return [];
		}
		$text  = str_replace( "\r\n", "\n", $text );
		$text  = str_replace( "\r", "\n", $text );
		$lines = explode( "\n", $text );
		if ( '' === end( $lines ) ) {
			array_pop( $lines );
		}

		return $lines;
	}

	private function move( string $element_id, int|string $parent_id, ?int $position = null ): array|WP_Error {
		$input = [
			'postId'    => 42,
			'elementId' => $element_id,
			'parentId'  => $parent_id,
		];

		if ( null !== $position ) {
			$input['position'] = $position;
		}

		return wp_get_ability( 'bricks-mcp/move-element' )->execute( $input );
	}
}
