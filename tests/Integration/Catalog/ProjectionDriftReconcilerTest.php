<?php
/**
 * The nightly reconciler (ARCH-12, CTL-8, CTL-12).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Infrastructure\CatalogReconciler;
use Mercatus\Core\Catalog\Infrastructure\CatalogReconcilerHealthCheck;
use Mercatus\Core\Catalog\Infrastructure\WooCatalog;
use Mercatus\Core\Contracts\Health\HealthStatus;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Its walk adopts what the hooks missed, repairs drifted rows, trashes what Mercatus started but never
 * recorded, and marks a catalog product whose WooCommerce product is gone; the health check reports the run.
 */
final class ProjectionDriftReconcilerTest extends WP_UnitTestCase {

	use CatalogTestHelpers;

	public function testDriftedRowsAreRepaired(): void {
		global $wpdb;
		$this->vendorWithStore();
		$id = (int) $this->createProduct()['id'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a row that drifted.
		$wpdb->update( $wpdb->prefix . 'mercatus_offer_availability', array( 'effective_price' => '999.000000' ), array( 'catalog_product_id' => self::catalogProduct( $id )->id ) );

		$this->reconcile();

		$this->assertSame( '20.000000', self::productRow( $id )['effective_price'] );
		$this->assertSame( 1, $this->report()['repaired'] );
	}

	public function testAChangeTheHooksMissedIsAdopted(): void {
		$this->vendorWithStore();
		$id = (int) $this->createProduct()['id'];
		// Another plugin writes WooCommerce's meta directly, so no hook sees it.
		update_post_meta( $id, '_regular_price', '24' );
		update_post_meta( $id, '_price', '24' );
		wp_cache_flush();

		$this->reconcile();

		$this->assertSame( '24', $this->data( $this->request( 'GET', '/me/products/' . $id ), 200 )['regular_price'] );
		$this->assertSame( '24.000000', self::productRow( $id )['effective_price'] );
	}

	public function testAProductMercatusNeverRecordedIsTrashedOnceItsOld(): void {
		$old   = self::unrecorded( '-1 hour' );
		$fresh = self::unrecorded( 'now' );

		$this->reconcile();

		$this->assertSame( 'trash', get_post_status( $old ) );
		$this->assertSame( 'draft', get_post_status( $fresh ), 'A create that may still be running is left alone.' );
		$this->assertSame( 1, $this->report()['trashed'] );
	}

	public function testAProductWhoseWooCommerceProductIsGoneIsMarkedDeleted(): void {
		global $wpdb;
		$this->vendorWithStore();
		$id = (int) $this->createProduct()['id'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- gone without any hook seeing it.
		$wpdb->delete( $wpdb->posts, array( 'ID' => $id ) );
		wp_cache_flush();

		$this->reconcile();

		$this->assertSame( 'deleted', self::catalogProduct( $id )->status );
		$this->assertSame( array(), self::rows( $id ) );
		$this->assertSame( 1, $this->report()['deleted'] );
	}

	public function testTheHealthCheckReportsTheLastRun(): void {
		$check = self::kernel()->container()->get( CatalogReconcilerHealthCheck::class );
		delete_option( CatalogReconciler::REPORT );
		$this->assertSame( array( HealthStatus::Warning, 'mercatus_catalog_reconciler_never_ran' ), array( $check->check()->status, $check->check()->code ) );

		$this->reconcile();

		$result = $check->check();
		$this->assertSame( array( HealthStatus::Ok, 'mercatus_catalog_reconciler_ran' ), array( $result->status, $result->code ) );
		$this->assertArrayHasKey( 'checked', $result->details );
	}

	/**
	 * Runs a whole walk.
	 */
	private function reconcile(): void {
		self::kernel()->container()->get( CatalogReconciler::class )->start();
		self::drainOutbox();
	}

	/**
	 * The last run's report.
	 *
	 * @return array<string, mixed>
	 */
	private function report(): array {
		$report = get_option( CatalogReconciler::REPORT );
		$this->assertIsArray( $report );
		$this->assertNotNull( $report['finished_at'] ?? null, 'The run finished.' );

		return $report;
	}

	/**
	 * A WooCommerce product Mercatus started but never recorded, as a create that failed halfway leaves (CTL-8).
	 *
	 * @param string $created When it was created.
	 */
	private static function unrecorded( string $created ): int {
		$product = new WC_Product_Simple();
		$product->set_name( 'Half made' );
		$product->set_status( 'draft' );
		$product->update_meta_data( WooCatalog::SELLER_META, '12' );
		$product->set_date_created( (string) strtotime( $created ) );

		return $product->save();
	}
}
