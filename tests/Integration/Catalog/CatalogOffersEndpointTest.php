<?php
/**
 * The public catalog reads of 5a and the store page's products (API-2, CTL-15, SCOPE-3).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Store\Infrastructure\StorePage;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * A store's products for sale, newest first or by price, from the projection; a product's offers; and the
 * store page's block. A hidden store lists nothing, and a product buyers can't see is not found.
 */
final class CatalogOffersEndpointTest extends WP_UnitTestCase {

	use CatalogTestHelpers;

	public function testAStoresProductsForSaleNewestFirstAndByPrice(): void {
		$vendor = $this->vendorWithStore();
		$this->openMyStore();
		$ids = array();
		foreach ( array( '30', '10', '20' ) as $price ) {
			$ids[] = $this->forSale(
				array(
					'name'          => 'Map at ' . $price,
					'regular_price' => $price,
				)
			);
		}
		$this->createProduct( array( 'name' => 'Draft map' ) );
		wp_set_current_user( 0 );

		$newest = $this->data( $this->request( 'GET', '/catalog/offers', array( 'store' => $vendor['slug'] ) ), 200 );
		$this->assertSame( array_reverse( $ids ), array_column( $newest['items'], 'id' ), 'Only what\'s for sale, newest first.' );
		$this->assertSame( array( 'Map at 20', '20', 'instock', 'Rare Maps' ), array( $newest['items'][0]['name'], $newest['items'][0]['effective_price'], $newest['items'][0]['stock_status'], $newest['items'][0]['store']['name'] ?? null ) );
		$this->assertArrayNotHasKey( 'stock_quantity', $newest['items'][0], 'Buyers don\'t see stock counts.' );

		$cheapest = $this->data(
			$this->request(
				'GET',
				'/catalog/offers',
				array(
					'store'    => (string) $vendor['store_id'],
					'orderby'  => 'price',
					'per_page' => 2,
				)
			),
			200
		);
		$this->assertSame( array( '10', '20' ), array_column( $cheapest['items'], 'effective_price' ), 'By ID too.' );
		$rest = $this->data(
			$this->request(
				'GET',
				'/catalog/offers',
				array(
					'store'    => $vendor['slug'],
					'orderby'  => 'price',
					'per_page' => 2,
					'cursor'   => $cheapest['next_cursor'],
				)
			),
			200
		);
		$this->assertSame( array( '30' ), array_column( $rest['items'], 'effective_price' ) );
		$dearest = $this->data(
			$this->request(
				'GET',
				'/catalog/offers',
				array(
					'store'   => $vendor['slug'],
					'orderby' => 'price',
					'order'   => 'desc',
				)
			),
			200
		);
		$this->assertSame( array( '30', '20', '10' ), array_column( $dearest['items'], 'effective_price' ) );
	}

	public function testAHiddenOrUnknownStoreListsNothing(): void {
		$vendor = $this->vendorWithStore();
		wp_set_current_user( 0 );

		$this->assertSame( 'mercatus_store_unknown', $this->data( $this->request( 'GET', '/catalog/offers', array( 'store' => $vendor['slug'] ) ), 404 )['code'] );
		$this->assertSame( 404, $this->request( 'GET', '/catalog/offers', array( 'store' => 'no-such-store' ) )->get_status() );
	}

	public function testAStoresPageFollowsAChange(): void {
		$vendor = $this->vendorWithStore();
		$this->openMyStore();
		$id = $this->forSale();
		$this->assertSame( '20', $this->data( $this->request( 'GET', '/catalog/offers', array( 'store' => $vendor['slug'] ) ), 200 )['items'][0]['effective_price'] );

		$this->changeProduct( $id, array( 'regular_price' => '25' ) );

		$this->assertSame( '25', $this->data( $this->request( 'GET', '/catalog/offers', array( 'store' => $vendor['slug'] ) ), 200 )['items'][0]['effective_price'], 'The cached page moved on.' );
	}

	public function testAProductsOffers(): void {
		$this->vendorWithStore();
		$this->openMyStore();
		$shirt = $this->forSale( self::variable() );
		$draft = (int) $this->createProduct()['id'];
		wp_set_current_user( 0 );

		$offers = $this->data( $this->request( 'GET', '/catalog/products/' . $shirt . '/offers' ), 200 )['items'];
		$this->assertCount( 1, $offers, 'One offer in Free.' );
		$this->assertSame( array( '10', '12' ), array( $offers[0]['min_price'], $offers[0]['max_price'] ) );
		$this->assertSame( array( array( 'Fit' => 'S' ), array( 'Fit' => 'M' ) ), array_column( $offers[0]['variations'], 'attributes' ) );
		$this->assertSame( 'mercatus_product_unknown', $this->data( $this->request( 'GET', '/catalog/products/' . $draft . '/offers' ), 404 )['code'], 'Buyers can\'t see a draft.' );
	}

	public function testTheMarketplacesOwnProductHasNoStore(): void {
		wp_set_current_user( $this->userAs( 'administrator' ) );
		$product = new WC_Product_Simple();
		$product->set_name( 'Shop map' );
		$product->set_regular_price( '30' );
		$product->set_status( 'publish' );
		$id = $product->save();
		self::drainOutbox();
		wp_set_current_user( 0 );

		$offer = $this->data( $this->request( 'GET', '/catalog/products/' . $id . '/offers' ), 200 )['items'][0];
		$this->assertSame( array( 0, null, '30' ), array( $offer['vendor_id'], $offer['store'], $offer['effective_price'] ) );
	}

	public function testTheStorePageShowsItsProductsForSale(): void {
		$vendor = $this->vendorWithStore();
		$this->openMyStore();
		$this->forSale( array( 'name' => 'Old map of Leeds' ) );
		$this->createProduct( array( 'name' => 'Draft map' ) );
		wp_set_current_user( 0 );
		$this->set_permalink_structure( '/%postname%/' );

		$this->go_to( home_url( '/store/' . $vendor['slug'] . '/' ) );
		self::kernel()->container()->get( StorePage::class )->redirect();
		$html = do_blocks( StorePage::CONTENT );

		$this->assertStringContainsString( 'Old map of Leeds', $html );
		$this->assertStringContainsString( '20.00', $html );
		$this->assertStringNotContainsString( 'Draft map', $html );
		$this->assertStringContainsString( 'products_order', $html, 'It can be sorted.' );
	}

	/**
	 * Creates and publishes a product as the current vendor.
	 *
	 * @param array<string, mixed> $fields Fields.
	 */
	private function forSale( array $fields = array() ): int {
		$id = (int) $this->createProduct( $fields )['id'];
		$this->act( $id, 'publish' );

		return $id;
	}
}
