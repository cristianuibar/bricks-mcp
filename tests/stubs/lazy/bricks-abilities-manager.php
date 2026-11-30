<?php
/**
 * Bricks abilities manager stub. Disabled native abilities stay registered.
 *
 * @package BricksMCP
 * @license GPL-2.0-or-later
 */

namespace Bricks\Abilities;

/**
 * Stub for Bricks\Abilities\Manager::is_ability_disabled().
 */
class Manager {
	/**
	 * Ability names the test treats as switched off in Bricks.
	 *
	 * @var array<string, bool>
	 */
	public static array $disabled = [];

	public static function is_ability_disabled( string $ability_name ): bool {
		return self::$disabled[ $ability_name ] ?? false;
	}
}
