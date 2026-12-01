<?php
/**
 * Yes or no (CTL-37).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

/**
 * Such as Waterproof: yes. Its two values come with it, so it filters like a select.
 */
final class YesNoAttributeType implements AttributeType {

	public const NAME = 'boolean';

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
		return false;
	}

	public function fixedValues(): array {
		return array(
			array(
				'slug' => 'yes',
				'name' => 'Yes',
			),
			array(
				'slug' => 'no',
				'name' => 'No',
			),
		);
	}
}
