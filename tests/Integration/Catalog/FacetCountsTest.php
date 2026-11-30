<?php
/**
 * Facet counts precomputed per category (CAT-4, CTL-41).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Infrastructure\FacetCounts;
use Mercatus\Core\Shared\Events\EventLane;
use WP_UnitTestCase;

/**
 * A product's change queues recounts of its categories a little later, coalesced; a recount counts the branch's
 * purchasable products by value, each number's range and the branch's total.
 */
final class FacetCountsTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use Tier2TestHelpers;

	private int $clothing;

	private int $shirts;

	private int $material;

	private int $chest;

	public function set_up(): void {
		parent::set_up();
		$this->clothing = self::productCategory( 'Clothing' );
		$this->shirts   = self::productCategory( 'Shirts', $this->clothing );
		$this->material = $this->tier2( 'Material', 'select', array( 'Cotton', 'Linen' ) );
		$this->chest    = $this->tier2( 'Chest', 'number', array(), array( 'unit' => 'cm' ) );
		$this->mapCategory( $this->clothing, array( array( 'attribute_id' => $this->material ), array( 'attribute_id' => $this->chest ) ) );
	}

	public function testABranchCountsItsPurchasableProductsByValueWithEachNumbersRange(): void {
		$this->vendorWithStore();
		$this->openMyStore();
		$cotton = $this->value( 'Cotton' );
		$linen  = $this->value( 'Linen' );
		$this->act( (int) $this->shirt( $cotton, '96' )['id'], 'publish' );
		$this->act( (int) $this->shirt( $linen, '100.5' )['id'], 'publish' );
		$this->shirt( $cotton, '90' );

		self::counts()->refresh( $this->clothing );

		$counts = self::counts()->forCategory( $this->clothing );
		$this->assertNotNull( $counts );
		$this->assertSame( 2, $counts['total'], 'The draft isn\'t for sale.' );
		$this->assertSame(
			array(
				$cotton => 1,
				$linen  => 1,
			),
			$counts['values'][ $this->material ] ?? null
		);
		$this->assertSame(
			array(
				'min' => '96.000000',
				'max' => '100.500000',
			),
			$counts['ranges'][ $this->chest ] ?? null
		);
		$this->assertSame( 2, $counts['values'][0][ $this->shirts ] ?? null, 'Subcategories are counted too.' );
	}

	public function testAChangeQueuesItsCategoriesRecountsALittleLaterCoalesced(): void {
		$this->vendorWithStore();

		$this->shirt( $this->value( 'Cotton' ), '96' );

		foreach ( array( 0, $this->clothing, $this->shirts ) as $category ) {
			$queued = self::queued( $category );
			$this->assertNotEmpty( $queued, 'Category ' . $category );
			$this->assertSame( array( EventLane::Bulk->value ), array_values( array_unique( array_column( $queued, 'lane' ) ) ) );
			$this->assertGreaterThan( gmdate( 'Y-m-d H:i:s' ), $queued[0]['available_at'], 'It waits for more changes.' );
		}
	}

	public function testAnEmptyBranchIsCountedAsEmptyAndAnUncountedOneIsUnknown(): void {
		$gifts = self::productCategory( 'Gifts' );
		$this->assertNull( self::counts()->forCategory( $gifts ) );

		self::counts()->refresh( $gifts );

		$this->assertSame(
			array(
				'total'  => 0,
				'values' => array( 0 => array( $gifts => 0 ) ),
				'ranges' => array(),
			),
			self::counts()->forCategory( $gifts )
		);
	}

	public function testTheWholeCatalogIsCategoryZero(): void {
		$this->vendorWithStore();
		$this->openMyStore();
		$this->act( (int) $this->shirt( $this->value( 'Cotton' ), '96' )['id'], 'publish' );

		self::counts()->refresh( 0 );

		$counts = self::counts()->forCategory( 0 );
		$this->assertNotNull( $counts );
		$this->assertSame( 1, $counts['total'] );
		$this->assertSame( 1, $counts['values'][0][ $this->clothing ] ?? null );
	}

	/**
	 * Creates a shirt.
	 *
	 * @param int    $material Material value.
	 * @param string $chest    Chest size.
	 * @return array<string, mixed>
	 */
	private function shirt( int $material, string $chest ): array {
		return $this->createProduct(
			array(
				'categories'     => array( $this->shirts ),
				'specifications' => array(
					$this->material => $material,
					$this->chest    => $chest,
				),
			)
		);
	}

	/**
	 * A material's value ID.
	 *
	 * @param string $name Name.
	 */
	private function value( string $name ): int {
		foreach ( $this->data( $this->request( 'GET', '/catalog/attributes/' . $this->material . '/terms' ), 200 )['items'] as $term ) {
			if ( $name === $term['name'] ) {
				return (int) $term['id'];
			}
		}
		$this->fail( 'No value ' . $name );
	}

	/**
	 * The counts.
	 */
	private static function counts(): FacetCounts {
		return self::kernel()->container()->get( FacetCounts::class );
	}

	/**
	 * A category's queued recounts.
	 *
	 * @param int $category Category, or 0.
	 * @return list<array<string, mixed>>
	 */
	private static function queued( int $category ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading the outbox the commands wrote.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT lane, available_at FROM %i WHERE event_name = %s AND coalesce_key = %s AND status = %s', $wpdb->prefix . 'mercatus_events_outbox', 'catalog.facet_counts.refresh', 'facet_counts:' . $category, 'pending' ), ARRAY_A );

		return array_values( is_array( $rows ) ? $rows : array() );
	}
}
