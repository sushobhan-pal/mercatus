<?php
/**
 * The API's shapes for attributes and values (API-2).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Application;

use Mercatus\Core\Catalog\Domain\Attribute;
use Mercatus\Core\Catalog\Domain\AttributeValue;

/**
 * Names are plain text, escaped by whoever renders them.
 */
final class AttributeSerializer {

	/**
	 * An attribute, for those who manage them.
	 *
	 * @param Attribute $attribute Attribute.
	 * @return array<string, mixed>
	 */
	public static function attribute( Attribute $attribute ): array {
		return array(
			'id'                  => $attribute->id,
			'slug'                => $attribute->slug,
			'name'                => $attribute->name,
			'type'                => $attribute->type,
			'unit'                => $attribute->unit,
			'is_filterable'       => $attribute->filterable,
			'linked_attribute_id' => $attribute->wooAttributeId,
			'sort_order'          => $attribute->sortOrder,
		);
	}

	/**
	 * A value, for those who manage them.
	 *
	 * @param AttributeValue $value Value.
	 * @return array<string, mixed>
	 */
	public static function value( AttributeValue $value ): array {
		return array(
			'id'                 => $value->id,
			'attribute_id'       => $value->attributeId,
			'slug'               => $value->slug,
			'name'               => $value->name,
			'sort_order'         => $value->sortOrder,
			'added_by_vendor_id' => $value->createdBy,
		);
	}

	/**
	 * A value, for anyone.
	 *
	 * @param AttributeValue $value Value.
	 * @return array{id: int, slug: string, name: string}
	 */
	public static function term( AttributeValue $value ): array {
		return array(
			'id'   => $value->id,
			'slug' => $value->slug,
			'name' => $value->name,
		);
	}
}
