<?php
/**
 * A multi-select: several values from a list (CTL-37).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

/**
 * Such as Connectivity: Bluetooth, Wi-Fi.
 */
final class MultiSelectAttributeType implements AttributeType {

	public const NAME = 'multiselect';

	public function name(): string {
		return self::NAME;
	}

	public function hasValues(): bool {
		return true;
	}

	public function multiple(): bool {
		return true;
	}

	public function open(): bool {
		return true;
	}

	public function fixedValues(): array {
		return array();
	}
}
