<?php
/**
 * One offer and one stock for every translation (CTL-25).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use WC_Order;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * With WPML and with Polylang, an order of a translation takes from the family's one stock; cards carry each
 * language's name; and a translation made in the plugin's own tools is adopted as the product's, not as a
 * new product of the marketplace's.
 */
final class MultilingualProductTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use MultilingualTestHelpers;

	public function tear_down(): void {
		$this->monolingual();
		parent::tear_down();
	}

	/**
	 * An order of a translation takes from the family's stock.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin The multilingual plugin.
	 */
	public function testAnOrderOfATranslationTakesFromTheFamilysStock( string $plugin ): void {
		$this->multilingual( $plugin );
		list( $id, $fr ) = $this->translated();

		$order = wc_create_order();
		$this->assertInstanceOf( WC_Order::class, $order );
		$order->add_product( self::woo( $fr ), 2 );
		$order->save();
		wc_reduce_stock_levels( $order->get_id() );
		self::drainOutbox();

		$this->assertSame( array( 'order', '-2' ), self::movements( $id )[1] ?? null, 'One stock for the family.' );
		$this->assertSame( array( 3, 3 ), array( self::woo( $id )->get_stock_quantity(), self::woo( $fr )->get_stock_quantity() ), 'Every copy follows.' );
	}

	/**
	 * Lists show the visitor's language.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin The multilingual plugin.
	 */
	public function testCardsCarryEachLanguagesName( string $plugin ): void {
		$this->multilingual( $plugin );
		list( $id ) = $this->translated();
		self::drainOutbox();
		$slug = (string) $this->data( $this->call( 'GET', '/me/store' ), 200 )['slug'];

		$card = json_decode( (string) self::productRow( $id )['card'], true );
		$this->assertSame( array( 'Old map', 'Vieille carte' ), array( $card['i18n']['en']['name'] ?? null, $card['i18n']['fr']['name'] ?? null ) );
		wp_set_current_user( 0 );
		$this->reading( 'fr' );
		$this->assertSame( 'Vieille carte', $this->data( $this->request( 'GET', '/catalog/offers', array( 'store' => $slug ) ), 200 )['items'][0]['name'] );
	}

	/**
	 * A translation made in the plugin's own tools is the product's.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin The multilingual plugin.
	 */
	public function testATranslationMadeInThePluginIsTheProducts( string $plugin ): void {
		$this->multilingual( $plugin );
		$vendor = $this->vendorWithStore();
		$this->openMyStore();
		$id = (int) $this->createProduct()['id'];
		$this->act( $id, 'publish' );

		wp_set_current_user( $this->userAs( 'administrator' ) );
		$translation = new WC_Product_Simple();
		$translation->set_name( 'Mapa antiguo' );
		$translation->set_regular_price( '20' );
		$translation->set_status( 'publish' );
		$es = $translation->save();
		$this->linkInPlugin( $id, $es, 'fr' );
		self::drainOutbox();

		$this->assertNull( self::kernel()->container()->get( \Mercatus\Core\Catalog\Infrastructure\ProductRepository::class )->byWooId( $es ), 'Not a new product.' );
		wp_set_current_user( $vendor['user_id'] );
		$this->assertSame( $id, $this->data( $this->request( 'GET', '/me/products/' . $es ), 200 )['id'] );
		$this->data( $this->call( 'PATCH', '/me/store', array( 'visibility' => 'hidden' ), $this->etag( $this->call( 'GET', '/me/store' ) ) ), 200 );
		$this->assertFalse( self::woo( $es )->is_purchasable(), 'It follows its original\'s store.' );
	}

	/**
	 * A published product with a French translation, in an open store.
	 *
	 * @return array{0: int, 1: int} The original and the translation.
	 */
	private function translated(): array {
		$this->vendorWithStore();
		$this->openMyStore();
		$id = (int) $this->createProduct(
			array(
				'stock' => array(
					'manage_stock' => true,
					'quantity'     => '5',
				),
			)
		)['id'];
		$this->act( $id, 'publish' );
		$saved = $this->changeProduct( $id, array( 'translations' => array( 'fr' => array( 'name' => 'Vieille carte' ) ) ) );

		return array( $id, (int) $saved['translations']['fr']['id'] );
	}
}
