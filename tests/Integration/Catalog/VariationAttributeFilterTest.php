<?php
/**
 * Shared variation attributes filter through linked Tier 2 attributes (CTL-42).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Domain\Attribute;
use Mercatus\Core\Catalog\Infrastructure\AttributeRepository;
use WP_UnitTestCase;

/**
 * The linked attribute's values mirror the shared attribute's terms and follow them; a variable product's rows
 * for it come from its variations, purchasable only while a variation with the value is.
 */
final class VariationAttributeFilterTest extends WP_UnitTestCase {

	use CatalogTestHelpers;

	private int $woo;

	public function set_up(): void {
		parent::set_up();
		$attribute = wc_create_attribute(
			array(
				'name' => 'Size',
				'slug' => 'size',
			)
		);
		$this->assertIsInt( $attribute );
		$this->woo = $attribute;
		register_taxonomy( 'pa_size', array( 'product' ) );
	}

	public function tear_down(): void {
		// WooCommerce caches its attributes outside the database, which the test's rollback doesn't reach.
		wc_delete_attribute( $this->woo );
		unregister_taxonomy( 'pa_size' );
		parent::tear_down();
	}

	public function testASharedAttributeIsMirroredWithItsTermsAndFollowsThem(): void {
		$small  = wp_insert_term( 'S', 'pa_size' );
		$medium = wp_insert_term( 'M', 'pa_size' );
		$this->assertIsArray( $small );
		$this->assertIsArray( $medium );

		$linked = $this->linked();
		$this->assertSame( array( 'woo-size', 'Size', 'multiselect' ), array( $linked->slug, $linked->name, $linked->type ) );
		$this->assertSame( array( 'M', 'S' ), $this->valueNames( $linked ) );

		wp_update_term( (int) $medium['term_id'], 'pa_size', array( 'name' => 'Medium' ) );
		wp_delete_term( (int) $small['term_id'], 'pa_size' );
		$this->assertSame( array( 'Medium' ), $this->valueNames( $linked ) );

		wp_set_current_user( $this->userAs( 'administrator' ) );
		$etag = $this->etag( $this->request( 'GET', '/attributes/' . $linked->id ) );
		$this->assertSame( 'mercatus_attribute_linked', $this->refusal( $this->request( 'PATCH', '/attributes/' . $linked->id, array( 'name' => 'Sizes' ), array( 'If-Match' => $etag ) ), 409 )[0], 'It changes in WooCommerce.' );
	}

	public function testAVariableProductFiltersByTheSizesItCanSell(): void {
		wp_insert_term( 'S', 'pa_size' );
		wp_insert_term( 'M', 'pa_size' );
		$this->vendorWithStore();
		$this->openMyStore();
		$product = $this->createProduct(
			array(
				'type'       => 'variable',
				'name'       => 'Linen shirt',
				'attributes' => array(
					array(
						'name'   => 'size',
						'values' => array( 'S', 'M' ),
					),
				),
				'variations' => array(
					array(
						'attributes'    => array( 'size' => 'S' ),
						'regular_price' => '10',
						'stock'         => array(
							'manage_stock' => true,
							'quantity'     => '5',
						),
					),
					array(
						'attributes'    => array( 'size' => 'M' ),
						'regular_price' => '10',
						'stock'         => array(
							'manage_stock' => true,
							'quantity'     => '0',
						),
					),
				),
			)
		);
		$this->act( (int) $product['id'], 'publish' );

		$linked = $this->linked();
		$names  = array();
		foreach ( self::facetRows( (int) $product['id'], $linked->id ) as $value_id => $purchasable ) {
			$names[ $this->valueName( $value_id ) ] = $purchasable;
		}
		ksort( $names );
		$this->assertSame(
			array(
				'M' => 0,
				'S' => 1,
			),
			$names,
			'M is out of stock.'
		);
	}

	public function testDeletingTheSharedAttributeForgetsItsFilter(): void {
		$linked = $this->linked();

		wc_delete_attribute( $this->woo );

		$this->assertNull( self::attributes()->byId( $linked->id ) );
	}

	/**
	 * The linked attribute.
	 */
	private function linked(): Attribute {
		$linked = self::attributes()->byWooAttribute( $this->woo );
		$this->assertNotNull( $linked );

		return $linked;
	}

	/**
	 * A linked attribute's value names, sorted.
	 *
	 * @param Attribute $linked Attribute.
	 * @return list<string>
	 */
	private function valueNames( Attribute $linked ): array {
		$names = array_map( static fn( $value ): string => $value->name, self::attributes()->valuesOf( $linked->id ) );
		sort( $names );

		return $names;
	}

	/**
	 * A value's name.
	 *
	 * @param int $value_id Value.
	 */
	private function valueName( int $value_id ): string {
		return self::attributes()->value( $value_id )->name ?? '';
	}

	/**
	 * A product's facet rows of an attribute: whether each value is purchasable.
	 *
	 * @param int $woo_id       WooCommerce product.
	 * @param int $attribute_id Attribute.
	 * @return array<int, int>
	 */
	private static function facetRows( int $woo_id, int $attribute_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading the projection.
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT value_id, is_purchasable FROM %i WHERE catalog_product_id = %d AND attribute_id = %d', $wpdb->prefix . 'mercatus_catalog_facets', self::catalogProduct( $woo_id )->id, $attribute_id ), ARRAY_A );
		$facets = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$facets[ (int) $row['value_id'] ] = (int) $row['is_purchasable'];
		}

		return $facets;
	}

	/**
	 * The attributes.
	 */
	private static function attributes(): AttributeRepository {
		return self::kernel()->container()->get( AttributeRepository::class );
	}
}
