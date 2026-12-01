<?php
/**
 * Core's catalog search passes the port's conformance trait (TEST-1 Layer 3, CTL-34).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Infrastructure\CatalogProjection;
use Mercatus\Core\Catalog\Infrastructure\CatalogSearch;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Contracts\Catalog\CatalogSearchPort;
use Mercatus\Core\Kernel\Container;
use Mercatus\Core\Kernel\Kernel;
use Mercatus\Core\Tests\Contract\Conformance\CatalogSearchPortConformanceTrait;
use RuntimeException;
use WP_UnitTestCase;

/**
 * The trait's products become projection rows, since Core searches only those. They're committed, because
 * InnoDB's full-text index only sees committed rows; each test's own changes still roll back, and the rows
 * go when the class ends.
 */
final class CatalogSearchPortTest extends WP_UnitTestCase {

	use CatalogSearchPortConformanceTrait;

	private const OFFERS = 900000;

	public static function wpTearDownAfterClass(): void {
		self::clear();
		self::commit_transaction();
	}

	/**
	 * Writes the trait's products as projection rows, commits them and returns Core's search.
	 *
	 * @param array<int, array{title: string, category_id: int, attributes: array<int, list<int>>}> $products Products.
	 */
	protected function createCatalogSearchPort( array $products ): CatalogSearchPort {
		global $wpdb;
		self::clear();
		$time = '2026-11-30 12:00:00.000';
		foreach ( $products as $id => $product ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the fixture.
			$wpdb->insert(
				$wpdb->prefix . 'mercatus_offer_availability',
				array(
					'vendor_offer_id'    => self::OFFERS + $id,
					'variation_id'       => 0,
					'location_id'        => 1,
					'catalog_product_id' => $id,
					'vendor_id'          => 1,
					'status'             => 'published',
					'is_purchasable'     => 1,
					'effective_price'    => '10.000000',
					'min_price'          => '10.000000',
					'max_price'          => '10.000000',
					'stock_status'       => 'instock',
					'name'               => $product['title'],
					'sku'                => '',
					'card'               => '{}',
					'updated_at'         => $time,
					'version'            => 1,
				)
			);
			$values = array( array( 0, $product['category_id'] ) );
			foreach ( $product['attributes'] as $attribute_id => $value_ids ) {
				foreach ( $value_ids as $value_id ) {
					$values[] = array( $attribute_id, $value_id );
				}
			}
			foreach ( $values as list( $attribute_id, $value_id ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the fixture.
				$wpdb->insert(
					$wpdb->prefix . 'mercatus_catalog_facets',
					array(
						'catalog_product_id' => $id,
						'attribute_id'       => $attribute_id,
						'value_id'           => $value_id,
						'location_id'        => 1,
						'is_purchasable'     => 1,
						'updated_at'         => $time,
					)
				);
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the fixture.
			$wpdb->insert(
				$wpdb->prefix . 'mercatus_catalog_search',
				array(
					'catalog_product_id' => $id,
					'language'           => '',
					'text'               => $product['title'],
					'updated_at'         => $time,
				)
			);
		}
		self::commit_transaction();
		$this->start_transaction();
		self::services()->get( CachePort::class )->bumpRevision( CatalogProjection::SEARCH_SCOPE );

		return self::services()->get( CatalogSearch::class );
	}

	/**
	 * Deletes the fixture's rows.
	 */
	private static function clear(): void {
		global $wpdb;
		$ids = '1,2,3,4,5';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- the fixture's own integer IDs.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE vendor_offer_id > %d', $wpdb->prefix . 'mercatus_offer_availability', self::OFFERS ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE catalog_product_id IN (', $wpdb->prefix . 'mercatus_catalog_facets' ) . $ids . ')' );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE catalog_product_id IN (', $wpdb->prefix . 'mercatus_catalog_search' ) . $ids . ')' );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * The site kernel's services.
	 *
	 * @throws RuntimeException When it didn't boot.
	 */
	private static function services(): Container {
		return ( Kernel::instance() ?? throw new RuntimeException( 'The site kernel did not boot.' ) )->container();
	}
}
