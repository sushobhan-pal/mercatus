<?php
/**
 * Tier 2 attributes, their values, category maps and schemas (API-2, CAT-2, CAT-3, CTL-33, CTL-37, CTL-38).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Application;

use Mercatus\Core\Shared\Http\ListRequest;

/**
 * Administrators, and managers holding `attributes.manage`, change attributes, values and maps; anyone reads a
 * category's schema and an attribute's values. An `{id}` naming a category may be any of its translations.
 */
interface AttributeDirectory {

	/**
	 * A page of attributes by name.
	 *
	 * @param string      $search  Text the name contains, or ''.
	 * @param ListRequest $request Page, sorted by name.
	 * @return list<array{id: int, version: int, name: string, attribute: array<string, mixed>}>
	 */
	public function attributes( string $search, ListRequest $request ): array;

	/**
	 * One attribute.
	 *
	 * @param int $id Attribute.
	 * @return array{attribute: array<string, mixed>, version: int}
	 */
	public function attribute( int $id ): array;

	/**
	 * Creates an attribute; a yes-or-no one comes with its two values.
	 *
	 * @param array<string, mixed> $input name, type, and optionally slug, unit, is_filterable and sort_order.
	 * @return array{attribute: array<string, mixed>, version: int}
	 */
	public function createAttribute( array $input ): array;

	/**
	 * Changes an attribute; its type never changes.
	 *
	 * @param int                  $id       Attribute.
	 * @param array<string, mixed> $changes  Fields to change.
	 * @param int                  $expected The version If-Match names.
	 * @return array{attribute: array<string, mixed>, version: int}
	 */
	public function updateAttribute( int $id, array $changes, int $expected ): array;

	/**
	 * Deletes an attribute, with its values, its place in every map and every product's values of it.
	 *
	 * @param int $id Attribute.
	 * @return array{attribute: array<string, mixed>, version: int} What was deleted.
	 */
	public function deleteAttribute( int $id ): array;

	/**
	 * A page of an attribute's values by name, with who added each.
	 *
	 * @param int         $attribute_id Attribute.
	 * @param string      $search       The start of the name, or ''.
	 * @param ListRequest $request      Page, sorted by name.
	 * @return list<array{id: int, version: int, name: string, value: array<string, mixed>}>
	 */
	public function values( int $attribute_id, string $search, ListRequest $request ): array;

	/**
	 * One value.
	 *
	 * @param int $attribute_id Attribute.
	 * @param int $value_id     Value.
	 * @return array{value: array<string, mixed>, version: int}
	 */
	public function value( int $attribute_id, int $value_id ): array;

	/**
	 * Adds a value to a select or multi-select.
	 *
	 * @param int                  $attribute_id Attribute.
	 * @param array<string, mixed> $input        name, and optionally slug and sort_order.
	 * @return array{value: array<string, mixed>, version: int}
	 */
	public function createValue( int $attribute_id, array $input ): array;

	/**
	 * Renames or moves a value.
	 *
	 * @param int                  $attribute_id Attribute.
	 * @param int                  $value_id     Value.
	 * @param array<string, mixed> $changes      Fields to change.
	 * @param int                  $expected     The version If-Match names.
	 * @return array{value: array<string, mixed>, version: int}
	 */
	public function updateValue( int $attribute_id, int $value_id, array $changes, int $expected ): array;

	/**
	 * Deletes a value, and every product's use of it.
	 *
	 * @param int $attribute_id Attribute.
	 * @param int $value_id     Value.
	 * @return array{value: array<string, mixed>, version: int} What was deleted.
	 */
	public function deleteValue( int $attribute_id, int $value_id ): array;

	/**
	 * Merges a value into another of the same attribute: products using it use the other, and it goes.
	 *
	 * @param int $attribute_id Attribute.
	 * @param int $value_id     The value merged away.
	 * @param int $into         The value it becomes.
	 * @return array{value: array<string, mixed>, version: int} The value it became.
	 */
	public function mergeValue( int $attribute_id, int $value_id, int $into ): array;

	/**
	 * A category's own map.
	 *
	 * @param int $category_id Category, in any language.
	 * @return array{map: array<string, mixed>, version: int}
	 */
	public function map( int $category_id ): array;

	/**
	 * Replaces a category's own map.
	 *
	 * @param int   $category_id Category, in any language.
	 * @param mixed $entries     The whole map: attribute_id, is_required and sort_order each.
	 * @param int   $expected    The category version If-Match names.
	 * @return array{map: array<string, mixed>, version: int}
	 */
	public function replaceMap( int $category_id, mixed $entries, int $expected ): array;

	/**
	 * A category's schema: the attributes its branch allows or requires, with each select's first values.
	 *
	 * @param int $category_id Category, in any language.
	 * @return array<string, mixed>
	 */
	public function schema( int $category_id ): array;

	/**
	 * Values' names in the visitor's language, falling back to their own (CTL-45). Values that don't exist are
	 * left out.
	 *
	 * @param list<int> $ids Values.
	 * @return array<int, string> By value.
	 */
	public function valueNames( array $ids ): array;

	/**
	 * A page of an attribute's values by name, for buyers and vendors.
	 *
	 * @param int         $attribute_id Attribute.
	 * @param string      $search       The start of the name, or ''.
	 * @param ListRequest $request      Page, sorted by name.
	 * @return list<array{id: int, version: int, name: string, term: array<string, mixed>}>
	 */
	public function terms( int $attribute_id, string $search, ListRequest $request ): array;
}
