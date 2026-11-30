<?php
/**
 * Changes made in WooCommerce are adopted (ARCH-12, CTL-11).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Shared\Events\DomainEvent;
use WC_Order;
use WC_Product_Variation;
use WP_UnitTestCase;

/**
 * An administrator's price, stock and status changes in WooCommerce, and WooCommerce's stock reduction for an
 * order, update the offer, the balance and, on the bulk lane, the projection. Mercatus's own writes aren't
 * adopted back.
 */
final class OutsideEditAdoptionTest extends WP_UnitTestCase {

	use CatalogTestHelpers;

	/**
	 * Events published, by name.
	 *
	 * @var list<string>
	 */
	private array $events = array();

	public function set_up(): void {
		parent::set_up();
		add_action( 'mercatus_event', array( $this, 'onEvent' ) );
	}

	public function tear_down(): void {
		remove_action( 'mercatus_event', array( $this, 'onEvent' ) );
		parent::tear_down();
	}

	/**
	 * Records an event.
	 *
	 * @param DomainEvent $event Event.
	 */
	public function onEvent( DomainEvent $event ): void {
		$this->events[] = $event->name;
	}

	public function testAnAdministratorsPriceAndStockChangesAreAdopted(): void {
		$vendor  = $this->vendorWithStore();
		$product = $this->createProduct(
			array(
				'stock' => array(
					'manage_stock' => true,
					'quantity'     => '5',
				),
			)
		);
		$id      = (int) $product['id'];

		$this->asSiteAdministrator();
		$woo = self::woo( $id );
		$woo->set_regular_price( '25' );
		$woo->set_stock_quantity( 3 );
		$woo->save();

		wp_set_current_user( $vendor['user_id'] );
		$after = $this->data( $this->request( 'GET', '/me/products/' . $id ), 200 );
		$this->assertSame( array( '25', '3' ), array( $after['regular_price'], $after['stock']['quantity'] ) );
		$this->assertGreaterThan( $product['version'], $after['version'], 'The product changed, so its version did (CTL-7).' );
		$this->assertSame( array( array( 'initial', '5' ), array( 'outside', '-2' ) ), self::movements( $id ) );
		$this->assertContains( 'catalog.inventory.adjusted', $this->events );

		$this->assertSame( '20.000000', self::productRow( $id )['effective_price'], 'The rows follow on the bulk lane.' );
		self::drainOutbox();
		$this->assertSame( array( '25.000000', '3.000000' ), array( self::productRow( $id )['effective_price'], self::productRow( $id )['stock_quantity'] ) );
	}

	public function testAnOrdersStockReductionIsAnOrderMovement(): void {
		$this->vendorWithStore();
		$id = (int) $this->createProduct(
			array(
				'stock' => array(
					'manage_stock' => true,
					'quantity'     => '5',
				),
			)
		)['id'];

		$order = wc_create_order();
		$this->assertInstanceOf( WC_Order::class, $order );
		$order->add_product( self::woo( $id ), 2 );
		$order->save();
		wc_reduce_stock_levels( $order->get_id() );

		$this->assertSame( array( array( 'initial', '5' ), array( 'order', '-2' ) ), self::movements( $id ) );
		wc_increase_stock_levels( $order->get_id() );
		$this->assertSame( array( array( 'initial', '5' ), array( 'order', '-2' ), array( 'order', '2' ) ), self::movements( $id ), 'Restoring it is one too.' );

		$this->asSiteAdministrator();
		$woo = self::woo( $id );
		$woo->set_stock_quantity( 9 );
		$woo->save();
		$this->assertSame( array( array( 'initial', '5' ), array( 'order', '-2' ), array( 'order', '2' ), array( 'outside', '4' ) ), self::movements( $id ), 'Afterwards a change is an outside one again.' );
	}

	public function testStatusChangesAreAdoptedAndMercatusRulesApply(): void {
		$this->vendorWithStore();
		$this->openMyStore();
		$id = (int) $this->createProduct()['id'];
		$this->asSiteAdministrator();

		wp_publish_post( $id );
		$this->assertSame( array( 'approved', 'active' ), self::state( $id ), 'Publishing approves and publishes.' );
		$this->assertSame( 'publish', get_post_status( $id ) );

		$woo = self::woo( $id );
		$woo->set_status( 'draft' );
		$woo->save();
		$this->assertSame( 'taken_down', self::state( $id )[0], 'Taking a published product out of publish takes it down.' );
		$this->assertSame( 'private', get_post_status( $id ), 'Then Mercatus applies its own status (CTL-13).' );
		$this->assertContains( 'catalog.product.taken_down', $this->events );

		wp_trash_post( $id );
		$this->assertSame( 'trashed', self::state( $id )[0] );
		wp_untrash_post( $id );
		$this->assertSame( array( 'draft', 'paused' ), self::state( $id ), 'A restored product comes back as a draft (CTL-5).' );
	}

	public function testAProductDeletedForGoodIsMarkedDeleted(): void {
		$this->vendorWithStore();
		$id = (int) $this->createProduct()['id'];
		$this->assertNotSame( array(), self::rows( $id ) );

		$this->asSiteAdministrator();
		wp_delete_post( $id, true );

		$this->assertSame( 'deleted', self::catalogProduct( $id )->status, 'Orders can still point at its offer.' );
		$this->assertSame( array(), self::rows( $id ) );
	}

	public function testAVariationAddedInWooCommerceJoinsTheOffer(): void {
		$this->vendorWithStore();
		$product = $this->createProduct( self::variable() );
		$this->asSiteAdministrator();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( (int) $product['id'] );
		$variation->set_attributes( array( 'fit' => 'L' ) );
		$variation->set_regular_price( '14' );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 2 );
		$variation->save();
		self::drainOutbox();

		$rows = array_values( array_filter( self::rows( (int) $product['id'] ), static fn( array $row ): bool => (string) $variation->get_id() === $row['variation_id'] ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( '14.000000', '2.000000' ), array( $rows[0]['effective_price'], $rows[0]['stock_quantity'] ) );
	}

	public function testMercatusOwnWritesArentAdoptedBack(): void {
		$this->vendorWithStore();
		$product = $this->createProduct(
			array(
				'stock' => array(
					'manage_stock' => true,
					'quantity'     => '5',
				),
			)
		);
		$this->changeProduct( (int) $product['id'], array( 'regular_price' => '22' ) );
		$this->data(
			$this->request(
				'PATCH',
				'/me/offers/' . $product['offer']['id'] . '/inventory',
				array(
					'items' => array(
						array(
							'variation_id' => 0,
							'quantity'     => '8',
						),
					),
				),
				array( 'If-Match' => $this->etag( $this->request( 'GET', '/me/products/' . $product['id'] ) ) )
			),
			200
		);

		global $wpdb;
		$this->assertSame( array( array( 'initial', '5' ), array( 'set', '3' ) ), self::movements( (int) $product['id'] ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading what the commands queued.
		$queued = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_name = %s AND aggregate_id = %s', $wpdb->prefix . 'mercatus_events_outbox', 'catalog.product.refresh', (string) $product['id'] ) );
		$this->assertSame( 0, $queued, 'Nothing came back as an outside edit.' );
	}

	/**
	 * Signs in an administrator of the site.
	 */
	private function asSiteAdministrator(): void {
		wp_set_current_user( $this->userAs( 'administrator' ) );
	}

	/**
	 * A product's state and its offer's.
	 *
	 * @param int $id WooCommerce product.
	 * @return array{0: string, 1: string}
	 */
	private static function state( int $id ): array {
		global $wpdb;
		$product = self::catalogProduct( $id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading the offer the adoption wrote.
		$offer = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE catalog_product_id = %d', $wpdb->prefix . 'mercatus_vendor_offers', $product->id ) );

		return array( $product->status, $offer );
	}
}
