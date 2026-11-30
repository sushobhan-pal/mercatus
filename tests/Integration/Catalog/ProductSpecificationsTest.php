<?php
/**
 * A product's Tier 2 values: set by its vendor, checked against its categories' schema (CTL-36, CTL-37).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Infrastructure\Products;
use Mercatus\Core\Catalog\Infrastructure\Specifications;
use Mercatus\Core\Catalog\Infrastructure\SpecificationsTab;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * A change sets only the attributes it names; values left from earlier categories stay until removed. An
 * administrator sets any product's values in WooCommerce's product editor.
 */
final class ProductSpecificationsTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use Tier2TestHelpers;

	private int $clothing;

	private int $material;

	private int $chest;

	private int $waterproof;

	private int $features;

	public function set_up(): void {
		parent::set_up();
		$this->clothing   = self::productCategory( 'Clothing' );
		$this->material   = $this->tier2( 'Material', 'select', array( 'Cotton', 'Linen' ) );
		$this->chest      = $this->tier2( 'Chest', 'number', array(), array( 'unit' => 'cm' ) );
		$this->waterproof = $this->tier2( 'Waterproof', 'boolean' );
		$this->features   = $this->tier2( 'Features', 'multiselect', array( 'Pockets', 'Hood', 'Zip' ) );
		$this->mapCategory(
			$this->clothing,
			array(
				array( 'attribute_id' => $this->material ),
				array( 'attribute_id' => $this->chest ),
				array( 'attribute_id' => $this->waterproof ),
				array( 'attribute_id' => $this->features ),
			)
		);
	}

	public function testAVendorGivesTheValuesTheCategoriesAllow(): void {
		$this->vendorWithStore();

		$product = $this->createProduct(
			array(
				'categories'     => array( $this->clothing ),
				'specifications' => array(
					$this->material   => $this->valueId( $this->material, 'Cotton' ),
					$this->chest      => '96.50',
					$this->waterproof => true,
					$this->features   => array( $this->valueId( $this->features, 'Hood' ), $this->valueId( $this->features, 'Zip' ) ),
				),
			)
		);

		$this->assertSame(
			array(
				$this->material   => array( array( 'Cotton' ), null ),
				$this->chest      => array( array(), '96.5' ),
				$this->waterproof => array( array( 'Yes' ), null ),
				$this->features   => array( array( 'Hood', 'Zip' ), null ),
			),
			self::byAttribute( $product['specifications'] ),
			'Numbers are exact decimals; yes or no is one of its two values.'
		);
		$this->assertSame( $product['specifications'], $this->data( $this->request( 'GET', '/me/products/' . $product['id'] ), 200 )['specifications'] );
	}

	public function testAValueTheSchemaDoesntAllowIsRefused(): void {
		$this->vendorWithStore();
		$other   = $this->tier2( 'Sleeve', 'select', array( 'Short' ) );
		$product = $this->createProduct( array( 'categories' => array( $this->clothing ) ) );
		$id      = (int) $product['id'];

		foreach ( array(
			'an attribute no map allows'    => array( $other => $this->valueId( $other, 'Short' ) ),
			'another attribute\'s value'    => array( $this->material => $this->valueId( $other, 'Short' ) ),
			'two values for a select'       => array( $this->material => array( $this->valueId( $this->material, 'Cotton' ), $this->valueId( $this->material, 'Linen' ) ) ),
			'a number that isn\'t one'      => array( $this->chest => 'wide' ),
			'a typed value for a yes or no' => array( $this->waterproof => 'Maybe' ),
		) as $case => $specifications ) {
			$etag = $this->etag( $this->request( 'GET', '/me/products/' . $id ) );
			$this->assertSame( array( 'mercatus_product_invalid', 'specifications' ), $this->refusal( $this->request( 'PATCH', '/me/products/' . $id, array( 'specifications' => $specifications ), array( 'If-Match' => $etag ) ), 422 ), $case );
		}
	}

	public function testAChangeSetsOnlyTheAttributesItNamesAndNullRemovesOne(): void {
		$this->vendorWithStore();
		$product = $this->createProduct(
			array(
				'categories'     => array( $this->clothing ),
				'specifications' => array(
					$this->material => $this->valueId( $this->material, 'Cotton' ),
					$this->chest    => '96',
				),
			)
		);

		$changed = $this->changeProduct( (int) $product['id'], array( 'specifications' => array( $this->material => $this->valueId( $this->material, 'Linen' ) ) ) );
		$this->assertSame(
			array(
				$this->material => array( array( 'Linen' ), null ),
				$this->chest    => array( array(), '96' ),
			),
			self::byAttribute( $changed['specifications'] )
		);
		$this->assertGreaterThan( $product['version'], $changed['version'] );

		$removed = $this->changeProduct( (int) $product['id'], array( 'specifications' => array( $this->chest => null ) ) );
		$this->assertSame( array( $this->material ), array_keys( self::byAttribute( $removed['specifications'] ) ) );
	}

	public function testValuesLeftFromEarlierCategoriesStayUntilRemoved(): void {
		$this->vendorWithStore();
		$gifts   = self::productCategory( 'Gifts' );
		$product = $this->createProduct(
			array(
				'categories'     => array( $this->clothing ),
				'specifications' => array( $this->material => $this->valueId( $this->material, 'Cotton' ) ),
			)
		);
		$id      = (int) $product['id'];

		$moved = $this->changeProduct( $id, array( 'categories' => array( $gifts ) ) );
		$this->assertSame( array( $this->material ), array_keys( self::byAttribute( $moved['specifications'] ) ), 'Kept, so moving back loses nothing.' );
		$etag = $this->etag( $this->request( 'GET', '/me/products/' . $id ) );
		$this->assertSame( 422, $this->request( 'PATCH', '/me/products/' . $id, array( 'specifications' => array( $this->material => $this->valueId( $this->material, 'Linen' ) ) ), array( 'If-Match' => $etag ) )->get_status(), 'Gifts don\'t allow it.' );
		$this->assertSame( array(), $this->changeProduct( $id, array( 'specifications' => array( $this->material => null ) ) )['specifications'], 'It can always be removed.' );
	}

	public function testAnAdministratorSetsAnyProductsValuesInWooCommercesEditor(): void {
		$product = new WC_Product_Simple();
		$product->set_name( 'House jacket' );
		$product->set_regular_price( '80' );
		$product->set_category_ids( array( $this->clothing ) );
		$product->save();
		self::drainOutbox();
		wp_set_current_user( $this->userAs( 'administrator' ) );
		$tab = self::kernel()->container()->get( SpecificationsTab::class );
		$this->assertGreaterThan( 0, self::kernel()->container()->get( Products::class )->catalogId( $product->get_id() ), 'Adopted as the marketplace\'s own.' );

		$_POST[ SpecificationsTab::NONCE . '_nonce' ] = wp_create_nonce( SpecificationsTab::NONCE );
		$_POST['mercatus_specifications']             = array(
			$this->material => (string) $this->valueId( $this->material, 'Linen' ),
			$this->chest    => '104',
			$this->features => array( (string) $this->valueId( $this->features, 'Pockets' ) ),
		);
		try {
			$tab->save( $product->get_id() );
		} finally {
			unset( $_POST[ SpecificationsTab::NONCE . '_nonce' ], $_POST['mercatus_specifications'] );
		}

		$this->assertSame(
			array(
				$this->material => array( array( 'Linen' ), null ),
				$this->chest    => array( array(), '104' ),
				$this->features => array( array( 'Pockets' ), null ),
			),
			self::byAttribute( self::kernel()->container()->get( Specifications::class )->forProduct( self::catalogProduct( $product->get_id() )->id ) ),
			'The marketplace\'s own product.'
		);
		ob_start();
		$GLOBALS['product_object'] = wc_get_product( $product->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce's own global, which the panel reads.
		$tab->panel();
		$panel = (string) ob_get_clean();
		unset( $GLOBALS['product_object'] );
		$this->assertStringContainsString( 'name="mercatus_specifications[' . $this->chest . ']" value="104"', $panel );
		$this->assertStringContainsString( 'Chest (cm)', $panel );
	}

	/**
	 * A value's ID by name.
	 *
	 * @param int    $attribute_id Attribute.
	 * @param string $name         Name.
	 */
	private function valueId( int $attribute_id, string $name ): int {
		foreach ( $this->data( $this->request( 'GET', '/catalog/attributes/' . $attribute_id . '/terms', array( 'per_page' => 100 ) ), 200 )['items'] as $term ) {
			if ( $name === $term['name'] ) {
				return (int) $term['id'];
			}
		}
		$this->fail( 'No value ' . $name );
	}

	/**
	 * A product's values by attribute: value names and number.
	 *
	 * @param mixed $specifications The product's specifications.
	 * @return array<int, array{0: list<string>, 1: string|null}>
	 */
	private static function byAttribute( mixed $specifications ): array {
		$values = array();
		foreach ( is_array( $specifications ) ? $specifications : array() as $entry ) {
			$values[ (int) $entry['attribute_id'] ] = array( array_column( $entry['values'], 'name' ), $entry['number'] );
		}

		return $values;
	}
}
