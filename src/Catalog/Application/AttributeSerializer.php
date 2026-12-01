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
	 * @param Attribute    $attribute Attribute.
	 * @param list<string> $languages The site's languages besides its default, for `i18n`.
	 * @return array<string, mixed>
	 */
	public static function attribute( Attribute $attribute, array $languages = array() ): array {
		return array(
			'id'                  => $attribute->id,
			'slug'                => $attribute->slug,
			'name'                => $attribute->name,
			'type'                => $attribute->type,
			'unit'                => $attribute->unit,
			'is_filterable'       => $attribute->filterable,
			'linked_attribute_id' => $attribute->wooAttributeId,
			'sort_order'          => $attribute->sortOrder,
		) + self::i18n( $attribute->i18n, $languages );
	}

	/**
	 * A value, for those who manage them.
	 *
	 * @param AttributeValue $value     Value.
	 * @param list<string>   $languages The site's languages besides its default, for `i18n`.
	 * @return array<string, mixed>
	 */
	public static function value( AttributeValue $value, array $languages = array() ): array {
		return array(
			'id'                 => $value->id,
			'attribute_id'       => $value->attributeId,
			'slug'               => $value->slug,
			'name'               => $value->name,
			'sort_order'         => $value->sortOrder,
			'added_by_vendor_id' => $value->createdBy,
		) + self::i18n( $value->i18n, $languages );
	}

	/**
	 * A value, for anyone.
	 *
	 * @param AttributeValue $value    Value.
	 * @param string         $language The visitor's language, or '' (CTL-45).
	 * @return array{id: int, slug: string, name: string}
	 */
	public static function term( AttributeValue $value, string $language = '' ): array {
		return array(
			'id'   => $value->id,
			'slug' => $value->slug,
			'name' => $value->nameIn( $language ),
		);
	}

	/**
	 * With a multilingual plugin, `i18n`: the name in each of the site's other languages, '' where it has none,
	 * so that editors see which languages there are (CTL-45).
	 *
	 * @param array<string, string> $names     Names by language.
	 * @param list<string>          $languages The site's languages besides its default.
	 * @return array{i18n?: array<string, string>}
	 */
	private static function i18n( array $names, array $languages ): array {
		if ( array() === $languages ) {
			return array();
		}
		$i18n = array();
		foreach ( $languages as $language ) {
			$i18n[ $language ] = $names[ $language ] ?? '';
		}

		return array( 'i18n' => $i18n );
	}
}
