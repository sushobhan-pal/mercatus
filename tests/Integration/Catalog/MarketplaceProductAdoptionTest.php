<?php
/**
 * The marketplace's own products (CAT-1, CTL-23).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Infrastructure\CatalogReconciler;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

/**
 * Existing and new WooCommerce products that no vendor created become the marketplace's: a `marketplace`
 * catalog product with the marketplace's offer at its own location, made from WooCommerce's store address.
 */
final class MarketplaceProductAdoptionTest extends WP_UnitTestCase {

	use CatalogTestHelpers;

	public function set_up(): void {
		parent::set_up();
		update_option( 'woocommerce_store_address', '1 Market Street' );
		update_option( 'woocommerce_store_city', 'Leeds' );
		update_option( 'woocommerce_store_postcode', 'LS1 1AA' );
		update_option( 'woocommerce_default_country', 'GB:ENG' );
		wp_set_current_user( $this->userAs( 'administrator' ) );
	}

	public function testANewProductWithoutAVendorIsTheMarketplaces(): void {
		$id = self::simpleProduct( 'Shop map', '30', 7 );

		$product = self::catalogProduct( $id );
		$this->assertSame( array( 'marketplace', 0, 'approved' ), array( $product->scope, $product->ownerVendorId, $product->status ) );
		$offer = self::offerOf( $id );
		$this->assertSame( array( '0', 'active', '30.000000' ), array( $offer['vendor_id'], $offer['status'], $offer['base_price'] ) );
		$this->assertSame(
			array(
				'vendor_id' => '0',
				'address_1' => '1 Market Street',
				'city'      => 'Leeds',
				'state'     => 'ENG',
				'postcode'  => 'LS1 1AA',
				'country'   => 'GB',
			),
			self::locationOf( $id )
		);
		$this->assertSame( array( array( 'initial', '7' ) ), self::movements( $id ) );

		self::drainOutbox();
		$row = self::productRow( $id );
		$this->assertSame( array( '0', '1', '30.000000' ), array( $row['vendor_id'], $row['is_purchasable'], $row['effective_price'] ) );
		$this->assertNull( json_decode( (string) $row['card'], true )['store'] ?? null, 'No store: "Sold by" names the site (CTL-16).' );
		$this->assertTrue( self::woo( $id )->is_purchasable() );
	}

	public function testAVariableProductIsAdoptedWithItsVariations(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Shop shirt' );
		$parent->set_status( 'publish' );
		$parent->save();
		foreach ( array(
			'S' => '10',
			'M' => '12',
		) as $fit => $price ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $parent->get_id() );
			$variation->set_attributes( array( 'fit' => $fit ) );
			$variation->set_regular_price( $price );
			$variation->save();
		}
		self::drainOutbox();

		$this->assertSame( 'variable', self::catalogProduct( $parent->get_id() )->type );
		$prices = array_column( array_filter( self::rows( $parent->get_id() ), static fn( array $row ): bool => '0' !== $row['variation_id'] ), 'effective_price' );
		sort( $prices );
		$this->assertSame( array( '10.000000', '12.000000' ), $prices );
	}

	public function testTheReconcilersWalkAdoptsExistingProducts(): void {
		$id = self::simpleProduct( 'Old stock', '5', 1 );
		self::forget( $id );

		$reconciler = self::kernel()->container()->get( CatalogReconciler::class );
		$reconciler->start();
		self::drainOutbox();

		$this->assertSame( 'marketplace', self::catalogProduct( $id )->scope );
		$this->assertSame( 1, ( (array) get_option( CatalogReconciler::REPORT ) )['adopted'] ?? null );
	}

	public function testTheMarketplacesLocationFollowsTheStoreAddress(): void {
		$id = self::simpleProduct( 'Shop map', '30', 7 );

		update_option( 'woocommerce_store_city', 'York' );

		$this->assertSame( 'York', self::locationOf( $id )['city'] );
	}

	/**
	 * A published simple product, made in WooCommerce.
	 *
	 * @param string $name     Name.
	 * @param string $price    Regular price.
	 * @param int    $quantity Stock.
	 */
	private static function simpleProduct( string $name, string $price, int $quantity ): int {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( $price );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $quantity );
		$product->set_status( 'publish' );

		return $product->save();
	}

	/**
	 * Removes a product's catalog rows, as if it existed before Mercatus.
	 *
	 * @param int $id WooCommerce product.
	 */
	private static function forget( int $id ): void {
		global $wpdb;
		$product = self::catalogProduct( $id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- making a product that predates Mercatus.
		$offers = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE catalog_product_id = %d', $wpdb->prefix . 'mercatus_vendor_offers', $product->id ) );
		foreach ( $offers as $offer ) {
			$wpdb->delete( $wpdb->prefix . 'mercatus_inventory_balances', array( 'vendor_offer_id' => (int) $offer ) );
			$wpdb->delete( $wpdb->prefix . 'mercatus_offer_locations', array( 'vendor_offer_id' => (int) $offer ) );
			$wpdb->delete( $wpdb->prefix . 'mercatus_offer_availability', array( 'vendor_offer_id' => (int) $offer ) );
		}
		$wpdb->delete( $wpdb->prefix . 'mercatus_vendor_offers', array( 'catalog_product_id' => $product->id ) );
		$wpdb->delete( $wpdb->prefix . 'mercatus_catalog_products', array( 'id' => $product->id ) );
		// phpcs:enable
		wp_cache_flush();
	}

	/**
	 * A product's offer row.
	 *
	 * @param int $id WooCommerce product.
	 * @return array<string, string>
	 */
	private static function offerOf( int $id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading what the adoption wrote.
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT vendor_id, status, base_price FROM %i WHERE catalog_product_id = %d', $wpdb->prefix . 'mercatus_vendor_offers', self::catalogProduct( $id )->id ), ARRAY_A );
	}

	/**
	 * The location a product's offer is at.
	 *
	 * @param int $id WooCommerce product.
	 * @return array<string, string>
	 */
	private static function locationOf( int $id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading what the adoption wrote.
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT l.vendor_id, l.address_1, l.city, l.state, l.postcode, l.country FROM %i l JOIN %i ol ON ol.location_id = l.id JOIN %i o ON o.id = ol.vendor_offer_id WHERE o.catalog_product_id = %d', $wpdb->prefix . 'mercatus_fulfilment_locations', $wpdb->prefix . 'mercatus_offer_locations', $wpdb->prefix . 'mercatus_vendor_offers', self::catalogProduct( $id )->id ), ARRAY_A );
	}
}
