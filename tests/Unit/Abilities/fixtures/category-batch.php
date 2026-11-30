<?php
/**
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

/**
 * @return string[]
 */
function bricks_mcp_callable_names(): array {
	return array_slice( array_values( array_filter( [ 'levenshtein', 'metaphone', 'similar_text', 'soundex', 'quoted_printable_encode', 'quoted_printable_decode' ], 'function_exists' ) ), 0, 2 );
}

/**
 * @return string[]
 */
function bricks_mcp_scanned_ini_files(): array {
	return array_values( array_filter( explode( ",\n", rtrim( (string) php_ini_scanned_files(), "\n" ) ) ) );
}

/**
 * @return array{status: int, output: string, json: array<string, mixed>|null}
 */
function bricks_mcp_exec( string $command ): array {
	$output = [];
	$status = 1;
	exec( $command . ' 2>&1', $output, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
	$text = implode( "\n", $output );
	$json = json_decode( $text, true );

	return [
		'status' => $status,
		'output' => $text,
		'json'   => is_array( $json ) ? $json : null,
	];
}

/**
 * @param array<string, array{extra: string[], lost: string}> $cases Cases.
 * @return array<string, array{status: int, output: string, result: mixed}>
 */
function bricks_mcp_mbstring_via_clean_process( array $cases ): array {
	$command = escapeshellarg( PHP_BINARY ) . ' -n -d ' . escapeshellarg( 'disable_functions=' . (string) ini_get( 'disable_functions' ) ) . ' ' . escapeshellarg( __FILE__ ) . ' mbstring-batch ' . escapeshellarg( (string) wp_json_encode( $cases ) );
	$run     = bricks_mcp_exec( $command );
	if ( is_array( $run['json'] ) ) {
		return $run['json'];
	}

	$failed = [];
	foreach ( $cases as $label => $case ) {
		$failed[ $label ] = [
			'status' => 1,
			'output' => $run['output'],
			'result' => null,
		];
	}

	return $failed;
}

/**
 * @param array<string, array{extra: string[], lost: string}> $cases Cases.
 */
function bricks_mcp_mbstring_batch_mode( array $cases ): void {
	$mbstring = get_extension_funcs( 'mbstring' ) ?: [];
	$base     = (string) ini_get( 'disable_functions' );
	$out      = [];

	foreach ( $cases as $label => $case ) {
		$disabled = implode( ',', array_merge( '' === $base ? [] : [ $base ], $case['extra'], $mbstring ) );
		$output   = [];
		$status   = 1;
		exec( escapeshellarg( PHP_BINARY ) . ' -n -d ' . escapeshellarg( 'disable_functions=' . $disabled ) . ' ' . escapeshellarg( __DIR__ . '/category-without-mbstring.php' ) . ' ' . escapeshellarg( $disabled . ',' . $case['lost'] ) . ' 2>&1', $output, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		$text    = implode( "\n", $output );
		$decoded = json_decode( $text, true );
		if ( ! is_array( $decoded ) ) {
			$status = 1;
		}
		$out[ $label ] = [
			'status' => $status,
			'output' => $text,
			'result' => $decoded,
		];
	}

	echo wp_json_encode( $out );
	exit( 0 );
}

/**
 * @return array{status: int, output: string, result: mixed}
 */
function bricks_mcp_encoding( string $directive, string $value ): array {
	$output = [];
	$status = 1;
	exec( escapeshellarg( PHP_BINARY ) . ' -d ' . escapeshellarg( $directive . '=' . $value ) . ' ' . escapeshellarg( __DIR__ . '/category-name-boundary.php' ) . ' 2>&1', $output, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
	$text = implode( "\n", $output );

	return [
		'status' => $status,
		'output' => $text,
		'result' => json_decode( $text, true ),
	];
}

function bricks_mcp_case_mode(): void {
	$extensions = get_loaded_extensions();
	sort( $extensions );
	$cases = bricks_mcp_mbstring_via_clean_process(
		[
			'only' => [
				'extra' => [],
				'lost'  => '',
			],
		]
	);
	$case  = $cases['only'];
	echo wp_json_encode(
		[
			'status'     => $case['status'],
			'output'     => $case['output'],
			'result'     => $case['result'],
			'extensions' => $extensions,
		]
	);
	exit( 0 === $case['status'] ? 0 : 1 );
}

function bricks_mcp_lacks_putenv_mode(): void {
	$ini     = php_ini_loaded_file();
	$command = 'PHP_INI_SCAN_DIR= ' . escapeshellarg( PHP_BINARY ) . ( false === $ini ? '' : ' -c ' . escapeshellarg( $ini ) ) . ' -d ' . escapeshellarg( 'disable_functions=' . (string) ini_get( 'disable_functions' ) . ',putenv' ) . ' ' . escapeshellarg( __FILE__ ) . ' case ' . escapeshellarg( "only the runner's" );
	$run     = bricks_mcp_exec( $command );
	echo $run['output'];
	exit( $run['status'] );
}

function bricks_mcp_rows_mode(): void {
	$names = bricks_mcp_callable_names();
	if ( count( $names ) < 2 ) {
		echo wp_json_encode(
			[
				'status'     => 1,
				'output'     => 'not enough callable names',
				'space_names' => $names,
			]
		);
		exit( 1 );
	}

	[ $first, $second ] = $names;
	$cases              = bricks_mcp_mbstring_via_clean_process(
		[
			'uppercase' => [
				'extra' => [ strtoupper( $first ) ],
				'lost'  => '',
			],
			'space'     => [
				'extra' => [],
				'lost'  => $first . ' ' . $second,
			],
		]
	);
	$ok                 = 0 === ( $cases['uppercase']['status'] ?? 1 ) && 0 === ( $cases['space']['status'] ?? 1 );
	echo wp_json_encode(
		[
			'status'              => $ok ? 0 : 1,
			'uppercase_disabled'  => strtoupper( $first ),
			'lowercase_callable'  => function_exists( $first ),
			'space_names'         => [ $first, $second ],
			'uppercase'           => $cases['uppercase']['result'] ?? null,
			'space'               => $cases['space']['result'] ?? null,
			'output'              => ( $cases['uppercase']['output'] ?? '' ) . "\n" . ( $cases['space']['output'] ?? '' ),
		]
	);
	exit( $ok ? 0 : 1 );
}

/**
 * @return string[]
 */
function bricks_mcp_loaded_extensions(): array {
	$extensions = get_loaded_extensions();
	sort( $extensions );

	return $extensions;
}

/**
 * @return array{status: int, output: string, loaded: string[], extensions: string[], expected_extensions: string[], result: mixed}
 */
function bricks_mcp_loads_c(): array {
	$ini   = tempnam( sys_get_temp_dir(), 'bricks_mcp_test_' );
	$log   = tempnam( sys_get_temp_dir(), 'bricks_mcp_test_' );
	$files = array_filter( [ php_ini_loaded_file(), ...bricks_mcp_scanned_ini_files() ] );
	$lines = [];
	foreach ( $files as $file ) {
		$lines[] = rtrim( (string) file_get_contents( $file ), "\r\n" );
	}
	$lines[] = 'auto_prepend_file = "' . __DIR__ . '/record-ini-load.php"';
	$lines[] = 'bricks_mcp_test_log = "' . $log . '"';
	file_put_contents( $ini, implode( "\n", $lines ) . "\n" );
	$expected = bricks_mcp_loaded_extensions();
	$command  = 'PHP_INI_SCAN_DIR= ' . escapeshellarg( PHP_BINARY ) . ' -c ' . escapeshellarg( (string) $ini ) . ' -d ' . escapeshellarg( 'disable_functions=' . (string) ini_get( 'disable_functions' ) ) . ' ' . escapeshellarg( __FILE__ ) . ' lacks-putenv';

	try {
		$run    = bricks_mcp_exec( $command );
		$loaded = file( (string) $log, FILE_IGNORE_NEW_LINES );
	} finally {
		unlink( $ini );
		unlink( $log );
	}

	$loaded     = is_array( $loaded ) ? $loaded : [];
	$json       = $run['json'] ?? [];
	$extensions = $json['extensions'] ?? [];
	$sentinels  = [ 'lacks-putenv', "only the runner's" ];
	$status     = 0 === $run['status'] && $sentinels === $loaded && $extensions === $expected ? 0 : 1;

	return [
		'status'               => $status,
		'output'               => $run['output'],
		'loaded'               => $loaded,
		'extensions'           => $extensions,
		'expected_extensions'  => $expected,
		'result'               => $json['result'] ?? null,
	];
}

/**
 * @return array{status: int, output: string, copied: int, scanned: int, extensions: string[], expected_extensions: string[]}
 */
function bricks_mcp_scans(): array {
	$dir = tempnam( sys_get_temp_dir(), 'bricks_mcp_test_' );
	unlink( $dir );
	$dir .= ',qa';
	if ( ! mkdir( $dir, 0700 ) ) {
		return [
			'status'              => 1,
			'output'              => 'mkdir failed',
			'copied'              => 0,
			'scanned'             => 0,
			'extensions'          => [],
			'expected_extensions' => [],
		];
	}

	$copies  = [];
	$scanned = bricks_mcp_scanned_ini_files();
	foreach ( $scanned as $index => $file ) {
		$copies[] = sprintf( '%s/%03d-%s', $dir, $index, basename( $file ) );
		copy( $file, (string) end( $copies ) );
	}
	$ini     = php_ini_loaded_file();
	$command = 'PHP_INI_SCAN_DIR=' . escapeshellarg( $dir ) . ' ' . escapeshellarg( PHP_BINARY ) . ( false === $ini ? '' : ' -c ' . escapeshellarg( $ini ) ) . ' -d ' . escapeshellarg( 'disable_functions=' . (string) ini_get( 'disable_functions' ) ) . ' ' . escapeshellarg( __FILE__ ) . ' loads-c';

	try {
		$run = bricks_mcp_exec( $command );
	} finally {
		array_map( 'unlink', $copies );
		rmdir( $dir );
	}

	$json = $run['json'] ?? [];

	return [
		'status'              => $run['status'],
		'output'              => $run['output'],
		'copied'              => count( $copies ),
		'scanned'             => count( $scanned ),
		'extensions'          => $json['extensions'] ?? [],
		'expected_extensions' => $json['expected_extensions'] ?? [],
	];
}

/**
 * @param string $first  First callable name chosen by the parent runner.
 * @param string $second Second callable name chosen by the parent runner.
 * @return array<string, array{status: int, output: string, result: mixed}>
 */
function bricks_mcp_direct_cases( string $first, string $second ): array {
	return bricks_mcp_mbstring_via_clean_process(
		[
			'only the runner\'s'         => [
				'extra' => [],
				'lost'  => '',
			],
			'mb_send_mail disabled'      => [
				'extra' => [ 'mb_send_mail' ],
				'lost'  => '',
			],
			'passthru disabled'          => [
				'extra' => [ 'passthru' ],
				'lost'  => '',
			],
			'uppercase name PHP keeps'   => [
				'extra' => [ strtoupper( $first ) ],
				'lost'  => '',
			],
			'environment calls disabled' => [
				'extra' => [ 'getenv', 'putenv' ],
				'lost'  => '',
			],
			'space-separated names lost' => [
				'extra' => [],
				'lost'  => $first . ' ' . $second,
			],
		]
	);
}

function bricks_mcp_lacks_putenv_command(): string {
	$ini = php_ini_loaded_file();

	return escapeshellarg( PHP_BINARY ) . ( false === $ini ? '' : ' -c ' . escapeshellarg( $ini ) ) . ' -d ' . escapeshellarg( 'disable_functions=' . (string) ini_get( 'disable_functions' ) . ',putenv' ) . ' ' . escapeshellarg( __FILE__ ) . ' lacks-putenv';
}

function bricks_mcp_rows_command( string $first, string $second ): string {
	$ini      = php_ini_loaded_file();
	$disabled = implode( ',', [ (string) ini_get( 'disable_functions' ), 'ucfirst', 'passthru', $first, $second ] );

	return escapeshellarg( PHP_BINARY ) . ( false === $ini ? '' : ' -c ' . escapeshellarg( $ini ) ) . ' -d ' . escapeshellarg( 'disable_functions=' . $disabled ) . ' ' . escapeshellarg( __FILE__ ) . ' rows';
}

function bricks_mcp_script_command( string $mode, string $first = '', string $second = '' ): string {
	$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $mode );
	if ( '' !== $first ) {
		$command .= ' ' . escapeshellarg( $first );
	}
	if ( '' !== $second ) {
		$command .= ' ' . escapeshellarg( $second );
	}

	return $command;
}

/**
 * @param array<string, string> $commands Shell commands.
 * @return array<string, array{status: int, output: string, json: array<string, mixed>|null}>
 */
function bricks_mcp_parallel( array $commands ): array {
	$jobs = [];
	foreach ( $commands as $key => $command ) {
		$file    = tempnam( sys_get_temp_dir(), 'bricks_mcp_test_' );
		$pipes   = [];
		$process = proc_open( $command . ' > ' . escapeshellarg( (string) $file ) . ' 2>&1', [], $pipes );
		$jobs[ $key ] = [ $process, $file ];
	}

	$results = [];
	foreach ( $jobs as $key => $job ) {
		$status = is_resource( $job[0] ) ? proc_close( $job[0] ) : 1;
		$text   = (string) file_get_contents( (string) $job[1] );
		unlink( (string) $job[1] );
		$json              = json_decode( $text, true );
		$results[ $key ] = [
			'status' => $status,
			'output' => $text,
			'json'   => is_array( $json ) ? $json : null,
		];
	}

	return $results;
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * @param mixed $data Value to encode.
	 */
	function wp_json_encode( mixed $data ): string|false {
		return json_encode( $data );
	}
}

$bricks_mcp_mode = (string) ( $argv[1] ?? 'all' );

if ( 'mbstring-batch' === $bricks_mcp_mode ) {
	bricks_mcp_mbstring_batch_mode( json_decode( (string) ( $argv[2] ?? '' ), true ) ?: [] );
}

if ( 'case' === $bricks_mcp_mode ) {
	bricks_mcp_case_mode();
}

if ( 'lacks-putenv' === $bricks_mcp_mode ) {
	bricks_mcp_lacks_putenv_mode();
}

if ( 'rows' === $bricks_mcp_mode ) {
	bricks_mcp_rows_mode();
}

if ( 'loads-c' === $bricks_mcp_mode ) {
	$bricks_mcp_loads_c = bricks_mcp_loads_c();
	echo wp_json_encode( $bricks_mcp_loads_c );
	exit( 0 === $bricks_mcp_loads_c['status'] ? 0 : 1 );
}

if ( 'enables-exec' === $bricks_mcp_mode ) {
	$bricks_mcp_loads_c = bricks_mcp_loads_c();
	$bricks_mcp_scans   = bricks_mcp_scans();
	$bricks_mcp_ok      = 0 === $bricks_mcp_loads_c['status'] && 0 === $bricks_mcp_scans['status'];
	echo wp_json_encode(
		[
			'status'         => $bricks_mcp_ok ? 0 : 1,
			'output'         => $bricks_mcp_loads_c['output'] . "\n" . $bricks_mcp_scans['output'],
			'loads_c_status' => $bricks_mcp_loads_c['status'],
			'scans_status'   => $bricks_mcp_scans['status'],
		]
	);
	exit( $bricks_mcp_ok ? 0 : 1 );
}

if ( 'direct' === $bricks_mcp_mode ) {
	echo wp_json_encode( bricks_mcp_direct_cases( (string) ( $argv[2] ?? '' ), (string) ( $argv[3] ?? '' ) ) );
	exit( 0 );
}

if ( 'encoding' === $bricks_mcp_mode ) {
	echo wp_json_encode(
		[
			'-d default_charset=ISO-8859-1' => bricks_mcp_encoding( 'default_charset', 'ISO-8859-1' ),
			'-d internal_encoding=UTF-8'    => bricks_mcp_encoding( 'internal_encoding', 'UTF-8' ),
		]
	);
	exit( 0 );
}

if ( 'scans' === $bricks_mcp_mode ) {
	$bricks_mcp_scans = bricks_mcp_scans();
	echo wp_json_encode( $bricks_mcp_scans );
	exit( 0 === $bricks_mcp_scans['status'] ? 0 : 1 );
}

$bricks_mcp_first  = (string) ( $argv[2] ?? '' );
$bricks_mcp_second = (string) ( $argv[3] ?? '' );
$bricks_mcp_ini    = tempnam( sys_get_temp_dir(), 'bricks_mcp_test_' );
$bricks_mcp_loaded = php_ini_loaded_file();
file_put_contents( $bricks_mcp_ini, ( false === $bricks_mcp_loaded ? '' : file_get_contents( (string) $bricks_mcp_loaded ) ) . "\ndisable_functions = exec\n" );
$bricks_mcp_commands = [
	'mbstring'     => bricks_mcp_script_command( 'direct', $bricks_mcp_first, $bricks_mcp_second ),
	'encoding'     => bricks_mcp_script_command( 'encoding' ),
	'lacks_putenv' => bricks_mcp_lacks_putenv_command(),
	'rows'         => bricks_mcp_rows_command( $bricks_mcp_first, $bricks_mcp_second ),
	'loads_c'      => bricks_mcp_script_command( 'loads-c' ),
	'scans'        => bricks_mcp_script_command( 'scans' ),
	'enables_exec' => escapeshellarg( PHP_BINARY ) . ' -c ' . escapeshellarg( (string) $bricks_mcp_ini ) . ' -d ' . escapeshellarg( 'disable_functions=' . (string) ini_get( 'disable_functions' ) ) . ' ' . escapeshellarg( __FILE__ ) . ' enables-exec',
];

try {
	if ( function_exists( 'proc_open' ) ) {
		$bricks_mcp_parts = bricks_mcp_parallel( $bricks_mcp_commands );
	} else {
		$bricks_mcp_parts = [];
		foreach ( $bricks_mcp_commands as $bricks_mcp_key => $bricks_mcp_command ) {
			$bricks_mcp_parts[ $bricks_mcp_key ] = bricks_mcp_exec( $bricks_mcp_command );
		}
	}
} finally {
	unlink( (string) $bricks_mcp_ini );
}

$bricks_mcp_report = [];
foreach ( $bricks_mcp_parts as $bricks_mcp_key => $bricks_mcp_part ) {
	if ( ! is_array( $bricks_mcp_part['json'] ) ) {
		$bricks_mcp_report[ $bricks_mcp_key ] = [
			'status' => 1,
			'output' => $bricks_mcp_part['output'],
		];
		continue;
	}
	if ( 'mbstring' === $bricks_mcp_key || 'encoding' === $bricks_mcp_key ) {
		$bricks_mcp_report[ $bricks_mcp_key ] = $bricks_mcp_part['json'];
		continue;
	}
	$bricks_mcp_report[ $bricks_mcp_key ] = $bricks_mcp_part['json'];
	if ( ! isset( $bricks_mcp_report[ $bricks_mcp_key ]['output'] ) || '' === $bricks_mcp_report[ $bricks_mcp_key ]['output'] ) {
		$bricks_mcp_report[ $bricks_mcp_key ]['output'] = $bricks_mcp_part['output'];
	}
	if ( 0 !== $bricks_mcp_part['status'] ) {
		$bricks_mcp_report[ $bricks_mcp_key ]['status'] = $bricks_mcp_part['status'];
	}
}

echo wp_json_encode( $bricks_mcp_report );
