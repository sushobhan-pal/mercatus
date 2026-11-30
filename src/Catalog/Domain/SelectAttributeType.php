<?php
/**
 * A select: one value from a list (CTL-37).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

/**
 * Such as Material: Cotton.
 */
final class SelectAttributeType implements AttributeType {

	public const NAME = 'select';

	public function name(): string {
		return self::NAME;
	}

	public function hasValues(): bool {
		return true;
	}

	public function multiple(): bool {
		return false;
	}

	public function open(): bool {
		return true;
	}

	public function fixedValues(): array {
		return array();
	}
}
