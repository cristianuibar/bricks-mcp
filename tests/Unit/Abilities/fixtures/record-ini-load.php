<?php
/**
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

file_put_contents( (string) get_cfg_var( 'bricks_mcp_test_log' ), end( $_SERVER['argv'] ) . "\n", FILE_APPEND );
