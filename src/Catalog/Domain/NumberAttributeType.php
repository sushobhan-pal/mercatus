<?php
/**
 * A number in the attribute's unit, filtered by a range (CTL-37).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

/**
 * Such as Screen size: 6.1 in. Numbers are exact decimals, never floats.
 */
final class NumberAttributeType implements AttributeType {

	public const NAME = 'number';

	public function name(): string {
		return self::NAME;
	}

	public function hasValues(): bool {
		return false;
	}

	public function multiple(): bool {
		return false;
	}

	public function open(): bool {
		return false;
	}

	public function fixedValues(): array {
		return array();
	}
}
