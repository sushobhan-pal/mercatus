<?php
/**
 * The facet index, a projection rebuilt with the availability rows (CAT-4, DRY-2, CTL-32).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Domain\Product;
use Mercatus\Core\Infrastructure\Outbox\EventPayloadSerializer;
use Mercatus\Core\Shared\Clock\Clock;
use Mercatus\Core\Shared\Money\Decimal;
use Mercatus\Core\Shared\Projection\Projector;

/**
 * A product's rows hold its categories with their ancestors, as originals, and its specification values, at
 * each location the availability rows list, with whether buyers may buy it there. It's built right after the
 * availability rows, from them and from the same sources, so the two always agree.
 */
final class FacetProjector implements Projector {

	/**
	 * Creates the projector.
	 *
	 * @param ProductRepository       $products       Catalog products.
	 * @param AvailabilityRepository  $availability   The availability rows.
	 * @param FacetRepository         $facets         The facet index.
	 * @param CategoryRepository      $categories     The category index.
	 * @param SpecificationRepository $specifications Products' values.
	 * @param WooCatalog              $woo            WooCommerce, for the product's categories.
	 * @param Clock                   $clock          Clock.
	 * @param FacetCounts             $counts         Counts per category, recounted after a change (CTL-41).
	 * @param AttributeRepository     $attributes     The values that mirror shared attributes' terms (CTL-42).
	 */
	public function __construct(
		private ProductRepository $products,
		private AvailabilityRepository $availability,
		private FacetRepository $facets,
		private CategoryRepository $categories,
		private SpecificationRepository $specifications,
		private WooCatalog $woo,
		private Clock $clock,
		private FacetCounts $counts,
		private AttributeRepository $attributes,
	) {}

	public function desired( int $key ): array {
		$product = $this->products->byId( $key );
		$content = null === $product || Product::DELETED === $product->status ? null : $this->woo->read( $product->wooProductId );
		if ( null === $content ) {
			return array();
		}
		$locations = array();
		foreach ( $this->availability->rows( $key ) as $row ) {
			if ( '0' === (string) $row['variation_id'] ) {
				$location               = (int) $row['location_id'];
				$locations[ $location ] = ( $locations[ $location ] ?? false ) || '1' === (string) $row['is_purchasable'];
			}
		}
		$values = array();
		foreach ( $this->categories->ancestorsOf( self::ids( $content['categories'] ?? array() ) ) as $category ) {
			$values[] = array( FacetRepository::CATEGORY, $category, null );
		}
		foreach ( $this->specifications->forProduct( $key ) as $attribute_id => $value ) {
			if ( is_string( $value ) ) {
				$values[] = array( $attribute_id, 0, Decimal::of( $value )->toDatabase() );
				continue;
			}
			foreach ( $value as $value_id ) {
				$values[] = array( $attribute_id, $value_id, null );
			}
		}
		$rows = array();
		foreach ( $locations as $location => $purchasable ) {
			foreach ( $values as list( $attribute_id, $value_id, $number ) ) {
				$rows[ FacetRepository::key( $attribute_id, $value_id, $location ) ] = self::row( $key, $attribute_id, $value_id, $number, $location, $purchasable );
			}
		}
		foreach ( Product::VARIABLE === $product->type ? $this->variationValues( $key, $product->wooProductId ) : array() as $location => $linked ) {
			foreach ( $linked as $pair => $purchasable ) {
				list( $attribute_id, $value_id ) = array_map( 'intval', explode( ':', (string) $pair ) );
				$rows[ FacetRepository::key( $attribute_id, $value_id, (int) $location ) ] = self::row( $key, $attribute_id, $value_id, null, (int) $location, $purchasable );
			}
		}

		return $rows;
	}

	public function stored( int $key ): array {
		return $this->facets->rows( $key );
	}

	public function write( int $key, array $upserts, array $deletes ): void {
		$this->facets->write( $key, $upserts, $deletes, EventPayloadSerializer::format( $this->clock->now() ) );
		// Every category the product is in now, or just left, counts it differently.
		$categories = array();
		foreach ( array_merge( array_keys( $this->facets->rows( $key ) ), $deletes ) as $row_key ) {
			$parts = explode( ':', (string) $row_key );
			if ( '0' === $parts[0] && isset( $parts[1] ) ) {
				$categories[ (int) $parts[1] ] = true;
			}
		}
		$this->counts->queue( array_keys( $categories ) );
	}

	public function scope( int $key ): string {
		return AvailabilityProjector::productScope( $key );
	}

	/**
	 * The linked values a variable product's variations give, by location, each purchasable when any variation
	 * with it is (CTL-42).
	 *
	 * @param int $key    Catalog product.
	 * @param int $woo_id WooCommerce product.
	 * @return array<int, array<string, bool>> By location: whether each `attribute:value` can be bought.
	 */
	private function variationValues( int $key, int $woo_id ): array {
		$terms = $this->woo->variationTermIds( $woo_id );
		if ( array() === $terms ) {
			return array();
		}
		$values = $this->attributes->valuesByTermIds( array_values( array_unique( array_merge( ...array_values( $terms ) ) ) ) );
		$linked = array();
		foreach ( $this->availability->rows( $key ) as $row ) {
			$variation = (int) $row['variation_id'];
			foreach ( 0 === $variation ? array() : ( $terms[ $variation ] ?? array() ) as $term_id ) {
				$value = $values[ $term_id ] ?? null;
				if ( null === $value ) {
					continue;
				}
				$pair                         = $value->attributeId . ':' . $value->id;
				$location                     = (int) $row['location_id'];
				$linked[ $location ][ $pair ] = ( $linked[ $location ][ $pair ] ?? false ) || '1' === (string) $row['is_purchasable'];
			}
		}

		return $linked;
	}

	/**
	 * A facet row, as strings.
	 *
	 * @param int         $key          Catalog product.
	 * @param int         $attribute_id Attribute, or 0 for a category.
	 * @param int         $value_id     Value or category, or 0 for a number.
	 * @param string|null $number       The number, for the database.
	 * @param int         $location     Location.
	 * @param bool        $purchasable  Whether buyers may buy it there.
	 * @return array<string, string|null>
	 */
	private static function row( int $key, int $attribute_id, int $value_id, ?string $number, int $location, bool $purchasable ): array {
		return array(
			'catalog_product_id' => (string) $key,
			'attribute_id'       => (string) $attribute_id,
			'value_id'           => (string) $value_id,
			'numeric_value'      => $number,
			'location_id'        => (string) $location,
			'is_purchasable'     => $purchasable ? '1' : '0',
		);
	}

	/**
	 * Positive IDs from a list.
	 *
	 * @param mixed $ids List.
	 * @return list<int>
	 */
	private static function ids( mixed $ids ): array {
		return array_values( array_filter( array_map( 'intval', is_array( $ids ) ? $ids : array() ), static fn( int $id ): bool => $id > 0 ) );
	}
}
