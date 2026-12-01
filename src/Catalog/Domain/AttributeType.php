<?php
/**
 * The contract every Tier 2 attribute type follows (CTL-37).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

/**
 * A type says what an attribute's values are, so checking, storing, filtering and showing them follow from it,
 * and a new type is a new class rather than a change to Core.
 */
interface AttributeType {

	/**
	 * The type's name, as the API names it.
	 */
	public function name(): string;

	/**
	 * Whether its values are a list the marketplace keeps, as opposed to numbers.
	 */
	public function hasValues(): bool;

	/**
	 * Whether a product may have several of its values.
	 */
	public function multiple(): bool;

	/**
	 * Whether new values may be added to its list: by administrators, and by vendors from a product (CTL-38).
	 */
	public function open(): bool;

	/**
	 * The values it comes with, created with the attribute and kept.
	 *
	 * @return list<array{slug: string, name: string}>
	 */
	public function fixedValues(): array;
}
