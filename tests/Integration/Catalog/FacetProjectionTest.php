<?php
/**
 * The facet index and the search text follow their products (CTL-32, CTL-36, CTL-40).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use WP_UnitTestCase;

/**
 * A product's rows are rebuilt with its availability rows: its categories with their ancestors and its values,
 * purchasable only while buyers may buy it. A merged value or a moved category walks the products it touched.
 */
final class FacetProjectionTest extends WP_UnitTestCase {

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

	public function testAProductsFacetsHoldItsCategoriesAncestorsAndValuesPurchasableOnlyWhenBuyable(): void {
		$this->vendorWithStore();
		$this->openMyStore();
		$product = $this->shirt( 'Cotton' );
		$id      = (int) $product['id'];

		$this->assertSame(
			array(
				array( 0, $this->clothing, null, 0 ),
				array( 0, $this->shirts, null, 0 ),
				array( $this->material, $this->value( 'Cotton' ), null, 0 ),
				array( $this->chest, 0, '96.500000', 0 ),
			),
			self::facets( $id ),
			'A draft: every row, none purchasable.'
		);
		$this->act( $id, 'publish' );
		$this->assertSame( array( 1 ), array_values( array_unique( array_column( self::facets( $id ), 3 ) ) ) );
		$this->act( $id, 'unpublish' );
		$this->assertSame( array( 0 ), array_values( array_unique( array_column( self::facets( $id ), 3 ) ) ) );
	}

	public function testTheSearchTextHoldsTheNameSkuCategoriesAndValues(): void {
		$this->vendorWithStore();

		$id = (int) $this->shirt( 'Linen', array( 'sku' => 'LS-1' ) )['id'];

		$text = self::searchText( $id );
		foreach ( array( 'Summer shirt', 'LS-1', 'Shirts', 'Clothing', 'Linen' ) as $part ) {
			$this->assertStringContainsString( $part, $text );
		}
	}

	public function testMergingAValueWalksItsProductsVersionsAndRows(): void {
		$this->vendorWithStore();
		$first  = $this->shirt( 'Cotton' );
		$second = $this->shirt( 'Cotton' );
		$cotton = $this->value( 'Cotton' );
		$linen  = $this->value( 'Linen' );

		$this->asAdmin( fn() => $this->data( $this->request( 'POST', '/attributes/' . $this->material . '/values/' . $cotton . '/merge', array( 'into' => $linen ) ), 200 ) );
		self::drainOutbox();

		foreach ( array( $first, $second ) as $product ) {
			$facets = self::facets( (int) $product['id'] );
			$this->assertContains( array( $this->material, $linen, null, 0 ), $facets );
			$this->assertNotContains( array( $this->material, $cotton, null, 0 ), $facets );
			$this->assertGreaterThan( $product['version'], $this->data( $this->request( 'GET', '/me/products/' . $product['id'] ), 200 )['version'], 'Its ETag moves on.' );
		}
	}

	public function testAMovedBranchsProductsNameTheirNewAncestors(): void {
		$this->vendorWithStore();
		$gifts = self::productCategory( 'Gifts' );
		$id    = (int) $this->shirt( 'Cotton' )['id'];

		wp_update_term( $this->shirts, 'product_cat', array( 'parent' => absint( $gifts ) ) );
		self::drainOutbox();

		$categories = array_column( array_filter( self::facets( $id ), static fn( array $row ): bool => 0 === $row[0] ), 1 );
		sort( $categories );
		$expected = array( $gifts, $this->shirts );
		sort( $expected );
		$this->assertSame( $expected, $categories );
	}

	/**
	 * Creates a shirt with a material and a chest size.
	 *
	 * @param string               $material Material.
	 * @param array<string, mixed> $extra    More fields.
	 * @return array<string, mixed>
	 */
	private function shirt( string $material, array $extra = array() ): array {
		return $this->createProduct(
			array(
				'name'           => 'Summer shirt',
				'categories'     => array( $this->shirts ),
				'specifications' => array(
					$this->material => $this->value( $material ),
					$this->chest    => '96.5',
				),
			) + $extra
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
	 * A product's facet rows: attribute, value, number and whether it's purchasable, in order.
	 *
	 * @param int $woo_id WooCommerce product.
	 * @return list<array{0: int, 1: int, 2: string|null, 3: int}>
	 */
	private static function facets( int $woo_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading the projection.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT attribute_id, value_id, numeric_value, is_purchasable FROM %i WHERE catalog_product_id = %d ORDER BY attribute_id, value_id', $wpdb->prefix . 'mercatus_catalog_facets', self::catalogProduct( $woo_id )->id ), ARRAY_A );

		return array_values( array_map( static fn( array $row ): array => array( (int) $row['attribute_id'], (int) $row['value_id'], null === $row['numeric_value'] ? null : (string) $row['numeric_value'], (int) $row['is_purchasable'] ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * A product's search text, without a multilingual plugin.
	 *
	 * @param int $woo_id WooCommerce product.
	 */
	private static function searchText( int $woo_id ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading the projection.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT text FROM %i WHERE catalog_product_id = %d AND language = %s', $wpdb->prefix . 'mercatus_catalog_search', self::catalogProduct( $woo_id )->id, '' ) );
	}
}
