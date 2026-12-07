<?php
/**
 * Quality ability test doubles.
 *
 * @package BricksMCP
 */

declare(strict_types=1);

namespace BricksMCP\Abilities;

function class_exists( string $class, bool $autoload = true ): bool {
	return ! ( \DOMDocument::class === $class && ( $GLOBALS['_bricks_mcp_test_dom_missing'] ?? false ) ) && \class_exists( $class, $autoload );
}
