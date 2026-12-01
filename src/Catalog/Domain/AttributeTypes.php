<?php
/**
 * The Tier 2 attribute types Core offers (CTL-37).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

/**
 * Select, multi-select, number and yes or no. Free text isn't a type: it would be vendor text in every
 * language, with no filter to justify it.
 */
final class AttributeTypes {

	/**
	 * A type by name, or null.
	 *
	 * @param string $name Name.
	 */
	public static function of( string $name ): ?AttributeType {
		return match ( $name ) {
			SelectAttributeType::NAME      => new SelectAttributeType(),
			MultiSelectAttributeType::NAME => new MultiSelectAttributeType(),
			NumberAttributeType::NAME      => new NumberAttributeType(),
			YesNoAttributeType::NAME       => new YesNoAttributeType(),
			default                        => null,
		};
	}

	/**
	 * Every type's name.
	 *
	 * @return list<string>
	 */
	public static function names(): array {
		return array( SelectAttributeType::NAME, MultiSelectAttributeType::NAME, NumberAttributeType::NAME, YesNoAttributeType::NAME );
	}
}
