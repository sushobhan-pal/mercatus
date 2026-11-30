<?php
/**
 * A category's schema: the attributes its branch allows or requires (CAT-3, CTL-33).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

/**
 * A map on a category applies to its whole branch, so a category's schema is the union of the maps on its
 * path. An attribute is required when any of them requires it, and it's listed where the map nearest the top
 * of the tree puts it, so a branch's own attributes follow the ones it shares with its parents.
 */
final class CategorySchema {

	/**
	 * Merges the maps on a path.
	 *
	 * @param list<array{attribute_id: int, is_required: bool, sort_order: int, depth: int}> $maps The maps on the path, any order.
	 * @return list<array{attribute_id: int, required: bool}>
	 */
	public static function merge( array $maps ): array {
		$merged = array();
		foreach ( $maps as $map ) {
			$id   = $map['attribute_id'];
			$key  = array( $map['depth'], $map['sort_order'], $id );
			$seen = $merged[ $id ] ?? null;
			if ( null === $seen || $key < $seen['key'] ) {
				$merged[ $id ] = array(
					'key'      => $key,
					'required' => $map['is_required'] || ( $seen['required'] ?? false ),
				);
			} elseif ( $map['is_required'] ) {
				$merged[ $id ]['required'] = true;
			}
		}
		uasort( $merged, static fn( array $a, array $b ): int => $a['key'] <=> $b['key'] );
		$schema = array();
		foreach ( $merged as $id => $entry ) {
			$schema[] = array(
				'attribute_id' => $id,
				'required'     => $entry['required'],
			);
		}

		return $schema;
	}

	/**
	 * The attributes a product's categories require that it has no value for.
	 *
	 * @param list<array{attribute_id: int, required: bool}> $schema The schema of the product's categories.
	 * @param list<int>                                       $filled Attributes the product has values for.
	 * @return list<int>
	 */
	public static function missing( array $schema, array $filled ): array {
		$filled  = array_flip( $filled );
		$missing = array();
		foreach ( $schema as $entry ) {
			if ( $entry['required'] && ! isset( $filled[ $entry['attribute_id'] ] ) ) {
				$missing[] = $entry['attribute_id'];
			}
		}

		return $missing;
	}
}
