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
use Mercatus\Core\Shared\Errors\DomainError;
use Mercatus\Core\Shared\Http\ListRequest;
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
	 */
	public function __construct( private AvailabilityRepository $availability, private Products $products, private Stores $stores, private CachePort $cache, private ProductTranslations $translations ) {}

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
}
