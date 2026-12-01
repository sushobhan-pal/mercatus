<?php
/**
 * The public catalog reads of 5a (API-2, CTL-9, CTL-10, CTL-15).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Application\CatalogOffers;
use Mercatus\Core\Catalog\Application\ProductSerializer;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Contracts\Catalog\CatalogQuery;
use Mercatus\Core\Contracts\Catalog\CatalogSearchPort;
use Mercatus\Core\Shared\Errors\DomainError;
use Mercatus\Core\Shared\Http\ETag;
use Mercatus\Core\Shared\Http\ListRequest;
use Mercatus\Core\Shared\Money\Decimal;
use Mercatus\Core\Store\Infrastructure\Stores;

/**
 * A store's pages are cached in `mercatus_availability` under its vendor's revision, which every change to the
 * vendor's rows bumps; a product's offers under the product's revision. A hidden, suspended or closed store
 * lists nothing (CTL-13).
 */
final class PublicCatalog implements CatalogOffers {

	private const GROUP = 'mercatus_availability';

	private const TTL = 3600;

	/**
	 * Creates the reads.
	 *
	 * @param AvailabilityRepository $availability The projection.
	 * @param Products               $products     Products, for whether buyers may see one.
	 * @param Stores                 $stores       Stores.
	 * @param CachePort              $cache        Cache.
	 * @param ProductTranslations    $translations The visitor's language (CTL-25).
	 * @param CatalogSearchPort      $search       The catalog search: Core's, or an external engine (CTL-34).
	 * @param CategoryIndex          $categories   The category index, for a category's original.
	 */
	public function __construct( private AvailabilityRepository $availability, private Products $products, private Stores $stores, private CachePort $cache, private ProductTranslations $translations, private CatalogSearchPort $search, private CategoryIndex $categories ) {}

	public function ofStore( string $store, ListRequest $request ): array {
		$pair      = $this->stores->listedByKey( $store ) ?? throw DomainError::of( 'mercatus_store_unknown' );
		$vendor_id = $pair[0]->vendorId;
		$page      = implode( '|', array( $request->sort, $request->direction, $request->perPage, $request->afterId ?? 0, (string) ( $request->afterValue ?? '' ) ) );
		$rows      = $this->cache->remember(
			self::GROUP,
			'store:' . $vendor_id . ':r' . $this->cache->revision( AvailabilityProjector::vendorScope( $vendor_id ) ) . ':' . md5( $page ),
			self::TTL,
			fn(): array => $this->availability->storePage( $vendor_id, $request )
		);

		$language = $this->translations->current();

		return array_map(
			static fn( array $row ): array => array(
				'id'      => (int) $row['catalog_product_id'],
				'version' => (int) $row['version'],
				'price'   => $row['min_price'],
				'offer'   => ProductSerializer::publicItem( $row, $language ),
			),
			$rows
		);
	}

	public function catalog( array $filters ): array {
		$query = $this->query( $filters );
		if ( $this->search instanceof CatalogSearch ) {
			$page   = $this->search->page( $query );
			$result = $page['result'];
			$rows   = $page['rows'];
		} else {
			// An external engine gives IDs; the cards come from the projection.
			$result = $this->search->search( $query );
			$found  = $this->availability->productRows( $result->catalogProductIds );
			$rows   = array_values( array_filter( array_map( static fn( int $id ): ?array => $found[ $id ] ?? null, $result->catalogProductIds ) ) );
		}
		$language = $this->translations->current();

		return array(
			'items'       => array_map( static fn( array $row ): array => ProductSerializer::publicItem( $row, $language ), $rows ),
			'per_page'    => $query->perPage,
			'next_cursor' => $result->nextCursor,
			'has_more'    => null !== $result->nextCursor,
			'facets'      => self::facets( $result->facetCounts, $result->numberRanges, $result->facetCountsApproximate, $this->categories->forVisitor( array_keys( $result->facetCounts[0] ?? array() ) ) ),
			'etag'        => ETag::forList( array_map( static fn( array $row ): array => array( (int) $row['catalog_product_id'], (int) $row['version'] ), $rows ) ),
		);
	}

	public function ofProduct( int $woo_id ): array {
		if ( true !== $this->products->sellable( $woo_id, 0 ) ) {
			throw DomainError::of( 'mercatus_product_unknown' );
		}
		$product_id = $this->products->catalogId( $woo_id );
		$rows       = $this->cache->remember(
			self::GROUP,
			'product:' . $product_id . ':r' . $this->cache->revision( AvailabilityProjector::productScope( $product_id ) ),
			self::TTL,
			fn(): array => array_values( $this->availability->rows( $product_id ) )
		);
		$offers     = array();
		$version    = 0;
		foreach ( $rows as $row ) {
			$version = max( $version, (int) $row['version'] );
			if ( '0' !== $row['variation_id'] || '1' !== $row['is_purchasable'] ) {
				continue;
			}
			$variations = array_values( array_filter( $rows, static fn( array $variation ): bool => '0' !== $variation['variation_id'] && $variation['vendor_offer_id'] === $row['vendor_offer_id'] && $variation['location_id'] === $row['location_id'] ) );
			$offers[]   = ProductSerializer::publicOffer( $row, $variations );
		}

		return array(
			'offers'  => $offers,
			'version' => $version,
		);
	}

	/**
	 * A catalog query from the request's filters.
	 *
	 * @param array<string, mixed> $filters Filters.
	 * @throws DomainError When one doesn't fit, or names no category or store.
	 */
	private function query( array $filters ): CatalogQuery {
		$text = trim( is_string( $filters['search'] ?? null ) ? $filters['search'] : '' );
		$sort = match ( $filters['orderby'] ?? null ) {
			'price'     => CatalogQuery::PRICE,
			'relevance' => '' === $text ? throw self::invalid( 'orderby' ) : CatalogQuery::RELEVANCE,
			'id'        => CatalogQuery::NEWEST,
			default     => '' === $text ? CatalogQuery::NEWEST : CatalogQuery::RELEVANCE,
		};
		$category = null;
		if ( isset( $filters['category'] ) ) {
			$category = is_numeric( $filters['category'] ) ? $this->categories->originalOf( (int) $filters['category'] ) : null;
			if ( null === $category ) {
				throw DomainError::of( 'mercatus_category_unknown' );
			}
		}
		$vendor = null;
		if ( is_string( $filters['store'] ?? null ) && '' !== trim( $filters['store'] ) ) {
			$vendor = ( $this->stores->listedByKey( trim( $filters['store'] ) ) ?? throw DomainError::of( 'mercatus_store_unknown' ) )[0]->vendorId;
		}
		list( $values, $ranges ) = self::attributes( $filters['attributes'] ?? array() );
		$per_page                = is_numeric( $filters['per_page'] ?? null ) ? (int) $filters['per_page'] : 24;
		if ( $per_page < 1 || $per_page > CatalogQuery::MAX_PER_PAGE ) {
			throw self::invalid( 'per_page' );
		}

		return new CatalogQuery( $text, $category, $values, is_string( $filters['cursor'] ?? null ) && '' !== $filters['cursor'] ? $filters['cursor'] : null, $per_page, $vendor, self::price( $filters, 'min_price' ), self::price( $filters, 'max_price' ), $ranges, $sort, $this->translations->current() );
	}

	/**
	 * Attribute filters: value IDs, given as a list or comma-separated, or a number's `min` and `max`.
	 *
	 * @param mixed $attributes By attribute ID.
	 * @return array{0: array<int, list<int>>, 1: array<int, array{min?: string, max?: string}>}
	 * @throws DomainError When one doesn't fit.
	 */
	private static function attributes( mixed $attributes ): array {
		if ( ! is_array( $attributes ) || count( $attributes ) > 50 ) {
			throw self::invalid( 'attributes' );
		}
		$values = array();
		$ranges = array();
		foreach ( $attributes as $attribute_id => $given ) {
			if ( ! is_int( $attribute_id ) || $attribute_id <= 0 ) {
				throw self::invalid( 'attributes' );
			}
			if ( is_array( $given ) && ( isset( $given['min'] ) || isset( $given['max'] ) ) ) {
				$range = array();
				foreach ( array( 'min', 'max' ) as $end ) {
					if ( isset( $given[ $end ] ) && '' !== $given[ $end ] ) {
						$range[ $end ] = Decimal::valid( $given[ $end ] ) ? Decimal::of( (string) $given[ $end ] )->toString() : throw self::invalid( 'attributes' );
					}
				}
				$ranges[ $attribute_id ] = $range;
				continue;
			}
			$ids = array_values( array_unique( array_filter( array_map( 'intval', is_array( $given ) ? $given : explode( ',', (string) ( is_scalar( $given ) ? $given : '' ) ) ), static fn( int $id ): bool => $id > 0 ) ) );
			if ( array() === $ids || count( $ids ) > 100 ) {
				throw self::invalid( 'attributes' );
			}
			$values[ $attribute_id ] = $ids;
		}

		return array( $values, $ranges );
	}

	/**
	 * A price filter, as an exact decimal, or null.
	 *
	 * @param array<string, mixed> $filters Filters.
	 * @param string               $field   min_price or max_price.
	 * @throws DomainError When it isn't a decimal.
	 */
	private static function price( array $filters, string $field ): ?string {
		$value = $filters[ $field ] ?? null;
		if ( null === $value || '' === $value ) {
			return null;
		}

		return Decimal::valid( $value ) ? Decimal::of( (string) $value )->toString() : throw self::invalid( $field );
	}

	/**
	 * The response's facets: counts by category, in the visitor's language as the categories are listed
	 * (CTL-17, CTL-47), and by attribute value, and each number's range.
	 *
	 * @param array<int, array<int, int>>                 $counts      Attribute ID => value ID => products; categories by original.
	 * @param array<int, array{min: string, max: string}> $ranges      Number attribute ID => range.
	 * @param bool                                        $approximate Whether they're estimates.
	 * @param array<int, int>                             $visitor     Each original category in the visitor's language.
	 * @return array<string, mixed>
	 */
	private static function facets( array $counts, array $ranges, bool $approximate, array $visitor ): array {
		$categories = array();
		foreach ( $counts[0] ?? array() as $original => $products ) {
			$categories[] = array(
				'category_id' => $visitor[ $original ] ?? $original,
				'count'       => $products,
			);
		}
		$attributes = array();
		foreach ( array_unique( array_merge( array_keys( $counts ), array_keys( $ranges ) ) ) as $attribute_id ) {
			if ( 0 === $attribute_id ) {
				continue;
			}
			$values = array();
			foreach ( $counts[ $attribute_id ] ?? array() as $value_id => $products ) {
				$values[] = array(
					'value_id' => $value_id,
					'count'    => $products,
				);
			}
			$attributes[] = array(
				'attribute_id' => $attribute_id,
				'values'       => $values,
				'min'          => isset( $ranges[ $attribute_id ] ) ? Decimal::of( $ranges[ $attribute_id ]['min'] )->toString() : null,
				'max'          => isset( $ranges[ $attribute_id ] ) ? Decimal::of( $ranges[ $attribute_id ]['max'] )->toString() : null,
			);
		}

		return array(
			'approximate' => $approximate,
			'categories'  => $categories,
			'attributes'  => $attributes,
		);
	}

	/**
	 * The refusal for a filter.
	 *
	 * @param string $field Field.
	 */
	private static function invalid( string $field ): DomainError {
		return DomainError::of( 'mercatus_catalog_query_invalid', array( 'field' => $field ) );
	}
}
