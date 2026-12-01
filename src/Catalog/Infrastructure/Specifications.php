<?php
/**
 * A product's Tier 2 values: checked against its categories' schema, and whether it may be published with them
 * (CTL-36, CTL-37, CTL-38, CTL-39).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use DateTimeImmutable;
use InvalidArgumentException;
use Mercatus\Core\Catalog\Application\AttributeSerializer;
use Mercatus\Core\Catalog\Domain\Attribute;
use Mercatus\Core\Shared\Errors\DomainError;
use Mercatus\Core\Shared\Money\Decimal;

/**
 * A product's categories decide which attributes it may have values for: the union of their schemas, and an
 * attribute is required when any map on their paths requires it (CTL-33). A value given by name is found among
 * its attribute's values ignoring case, or added in the vendor's name when the attribute takes new values.
 */
final class Specifications {

	/**
	 * Creates the service.
	 *
	 * @param AttributeRepository     $attributes     Attributes and values.
	 * @param CategoryMapRepository   $maps           Category maps.
	 * @param SpecificationRepository $specifications Products' values.
	 * @param Attributes              $tier2          Adding values (CTL-38).
	 */
	public function __construct(
		private AttributeRepository $attributes,
		private CategoryMapRepository $maps,
		private SpecificationRepository $specifications,
		private Attributes $tier2,
	) {}

	/**
	 * The schema of a product in these categories.
	 *
	 * @param list<int> $category_ids Its categories, in any language.
	 * @return array{attributes: array<int, Attribute>, required: list<int>}
	 */
	public function schemaOf( array $category_ids ): array {
		$attributes = array();
		$required   = array();
		foreach ( $this->maps->forCategories( $category_ids ) as $map ) {
			$attributes[ $map['attribute']->id ] = $map['attribute'];
			if ( $map['is_required'] ) {
				$required[ $map['attribute']->id ] = true;
			}
		}

		return array(
			'attributes' => $attributes,
			'required'   => array_keys( $required ),
		);
	}

	/**
	 * Checks a change against the schema and turns it into value IDs or a number by attribute; null removes an
	 * attribute's values.
	 *
	 * @param array<int, int|string|bool|list<int|string>|null>        $changes   As the product input let them through.
	 * @param array{attributes: array<int, Attribute>, required: list<int>} $schema    The schema of the product's categories.
	 * @param int                                                        $vendor_id Who adds new values; 0 for an administrator.
	 * @return array<int, list<int>|string|null>
	 * @throws DomainError When a value doesn't fit (mercatus_product_invalid).
	 */
	public function check( array $changes, array $schema, int $vendor_id ): array {
		$named = array();
		foreach ( $changes as $given ) {
			foreach ( is_array( $given ) ? $given : array( $given ) as $item ) {
				if ( is_int( $item ) ) {
					$named[] = $item;
				}
			}
		}
		$values  = $this->attributes->valuesByIds( array_values( array_unique( $named ) ) );
		$checked = array();
		foreach ( $changes as $attribute_id => $given ) {
			if ( null === $given ) {
				$checked[ $attribute_id ] = null;
				continue;
			}
			$attribute = $schema['attributes'][ $attribute_id ] ?? throw self::invalid( $attribute_id );
			if ( $attribute->linked() ) {
				// Variation attributes filter through the variations themselves (CTL-42).
				throw self::invalid( $attribute_id );
			}
			$type = $attribute->type();
			if ( ! $type->hasValues() ) {
				$checked[ $attribute_id ] = self::number( $given, $attribute_id );
				continue;
			}
			if ( is_bool( $given ) ) {
				// Yes or no, named by its fixed value's slug.
				$checked[ $attribute_id ] = array( $this->attributes->valueBySlug( $attribute->id, $given ? 'yes' : 'no' )->id ?? throw self::invalid( $attribute_id ) );
				continue;
			}
			$items = is_array( $given ) ? $given : array( $given );
			if ( ! $type->multiple() && count( $items ) > 1 ) {
				throw self::invalid( $attribute_id );
			}
			$ids = array();
			foreach ( $items as $item ) {
				if ( is_int( $item ) ) {
					$value = $values[ $item ] ?? null;
					$ids[] = null !== $value && $value->attributeId === $attribute->id ? $item : throw self::invalid( $attribute_id );
					continue;
				}
				if ( ! $type->open() ) {
					throw self::invalid( $attribute_id );
				}
				$ids[] = $this->tier2->addFromVendor( $attribute, $item, $vendor_id )[0];
			}
			$checked[ $attribute_id ] = array_values( array_unique( $ids ) );
		}

		return $checked;
	}

	/**
	 * Writes a product's checked changes.
	 *
	 * @param int                                $catalog_product_id Catalog product.
	 * @param array<int, list<int>|string|null> $changes            Checked changes.
	 * @param DateTimeImmutable                  $now                Current time.
	 */
	public function apply( int $catalog_product_id, array $changes, DateTimeImmutable $now ): void {
		$this->specifications->apply( $catalog_product_id, $changes, $now );
	}

	/**
	 * The attributes a product has values for once these changes apply.
	 *
	 * @param int                                $catalog_product_id Catalog product.
	 * @param array<int, list<int>|string|null> $changes            Checked changes, or none.
	 * @return list<int>
	 */
	public function filled( int $catalog_product_id, array $changes = array() ): array {
		$values = $catalog_product_id > 0 ? $this->specifications->forProduct( $catalog_product_id ) : array();
		foreach ( $changes as $attribute_id => $value ) {
			if ( null === $value ) {
				unset( $values[ $attribute_id ] );
				continue;
			}
			$values[ $attribute_id ] = $value;
		}

		return array_keys( $values );
	}

	/**
	 * The required attributes a product in these categories has no value for (CTL-39).
	 *
	 * @param int       $catalog_product_id Catalog product.
	 * @param list<int> $category_ids       Its categories.
	 * @return list<int>
	 */
	public function missing( int $catalog_product_id, array $category_ids ): array {
		return array_values( array_diff( $this->schemaOf( $category_ids )['required'], $this->filled( $catalog_product_id ) ) );
	}

	/**
	 * A product's values for its form, by attribute: each value with its name, or a number.
	 *
	 * @param int $catalog_product_id Catalog product.
	 * @return list<array{attribute_id: int, values: list<array{id: int, slug: string, name: string}>, number: string|null}>
	 */
	public function forProduct( int $catalog_product_id ): array {
		$stored = $this->specifications->forProduct( $catalog_product_id );
		$ids    = array();
		foreach ( $stored as $value ) {
			if ( is_array( $value ) ) {
				$ids = array_merge( $ids, $value );
			}
		}
		$values = $this->attributes->valuesByIds( array_values( array_unique( $ids ) ) );
		$list   = array();
		foreach ( $stored as $attribute_id => $value ) {
			$terms = array();
			foreach ( is_array( $value ) ? $value : array() as $value_id ) {
				if ( isset( $values[ $value_id ] ) ) {
					$terms[] = AttributeSerializer::term( $values[ $value_id ] );
				}
			}
			$list[] = array(
				'attribute_id' => $attribute_id,
				'values'       => $terms,
				'number'       => is_string( $value ) ? $value : null,
			);
		}

		return $list;
	}

	/**
	 * A number, as an exact decimal (CTL-37).
	 *
	 * @param mixed $given        Value.
	 * @param int   $attribute_id Attribute, for the refusal.
	 * @throws DomainError When it isn't one.
	 */
	private static function number( mixed $given, int $attribute_id ): string {
		if ( ! is_string( $given ) && ! is_int( $given ) ) {
			throw self::invalid( $attribute_id );
		}
		try {
			return Decimal::of( $given )->toString();
		} catch ( InvalidArgumentException ) {
			throw self::invalid( $attribute_id );
		}
	}

	/**
	 * The refusal for an attribute's value.
	 *
	 * @param int $attribute_id Attribute.
	 */
	private static function invalid( int $attribute_id ): DomainError {
		return DomainError::of(
			'mercatus_product_invalid',
			array(
				'field'        => 'specifications',
				'attribute_id' => $attribute_id,
			)
		);
	}
}
