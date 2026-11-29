<?php
/**
 * Products follow their store (STO-2, STO-13, CTL-13).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use WP_UnitTestCase;

/**
 * Hiding, suspending and reopening a store hides and shows its products. Sales stop at once, before the walk
 * that gives the products their WooCommerce status has run; a renamed store's cards carry its new name.
 */
final class ProductVisibilityFollowsStoreTest extends WP_UnitTestCase {

	use CatalogTestHelpers;

	public function testHidingAStoreStopsSalesAtOnceAndReopeningItSellsAgain(): void {
		$id = $this->publishedProduct();

		$this->setVisibility( 'hidden' );

		$this->assertFalse( self::woo( $id )->is_purchasable(), 'Sales stop at once.' );
		$this->assertSame( 'publish', get_post_status( $id ), 'Before the walk has run.' );
		self::drainOutbox();
		$this->assertSame( array( 'private', '0' ), array( get_post_status( $id ), self::productRow( $id )['is_purchasable'] ) );

		$this->setVisibility( 'public' );
		self::drainOutbox();

		$this->assertSame( array( 'publish', '1' ), array( get_post_status( $id ), self::productRow( $id )['is_purchasable'] ) );
		$this->assertTrue( self::woo( $id )->is_purchasable() );
	}

	public function testSuspendingTheVendorHidesTheirProducts(): void {
		$id     = $this->publishedProduct();
		$vendor = self::catalogProduct( $id )->ownerVendorId;

		$this->data( $this->asAdministrator( 'POST', '/vendors/' . $vendor . '/suspend', array( 'reason' => 'Unpaid fees' ) ), 200 );

		$this->assertFalse( self::woo( $id )->is_purchasable() );
		self::drainOutbox();
		$this->assertSame( 'private', get_post_status( $id ) );
	}

	public function testARenamedStoresCardsCarryItsNewName(): void {
		$id = $this->publishedProduct();

		$this->data( $this->call( 'PATCH', '/me/store', array( 'name' => 'Rarer Maps' ), $this->etag( $this->call( 'GET', '/me/store' ) ) ), 200 );
		self::drainOutbox();

		$this->assertSame( 'Rarer Maps', json_decode( (string) self::productRow( $id )['card'], true )['store']['name'] ?? null );
	}

	/**
	 * A published product of an open store, as its vendor.
	 */
	private function publishedProduct(): int {
		$this->vendorWithStore();
		$this->openMyStore();
		$id = (int) $this->createProduct()['id'];
		$this->act( $id, 'publish' );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertTrue( self::woo( $id )->is_purchasable() );

		return $id;
	}

	/**
	 * Opens or hides the current vendor's store.
	 *
	 * @param string $visibility public or hidden.
	 */
	private function setVisibility( string $visibility ): void {
		$this->data( $this->call( 'PATCH', '/me/store', array( 'visibility' => $visibility ), $this->etag( $this->call( 'GET', '/me/store' ) ) ), 200 );
	}
}
