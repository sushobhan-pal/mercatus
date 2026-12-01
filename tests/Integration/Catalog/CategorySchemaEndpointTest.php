<?php
/**
 * GET /catalog/categories/{id}/schema: the attributes a branch allows or requires (CAT-3, CTL-33).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Infrastructure\CategoryIndex;
use Mercatus\Core\Tests\Integration\Support\FakePolylang;
use WP_UnitTestCase;

/**
 * Anyone reads it; maps on a category apply to its whole branch, and a moved branch takes its maps along.
 */
final class CategorySchemaEndpointTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use MultilingualTestHelpers;
	use Tier2TestHelpers;

	public function tear_down(): void {
		$this->monolingual();
		parent::tear_down();
	}

	public function testABranchInheritsItsAncestorsMapsAndAnyRequirementWins(): void {
		$clothing = self::productCategory( 'Clothing' );
		$shirts   = self::productCategory( 'Shirts', $clothing );
		$material = $this->tier2( 'Material', 'select', array( 'Cotton', 'Linen' ) );
		$size     = $this->tier2( 'Chest', 'number', array(), array( 'unit' => 'cm' ) );
		$sleeve   = $this->tier2( 'Sleeve', 'select', array( 'Short', 'Long' ) );
		$this->mapCategory( $clothing, array( array( 'attribute_id' => $material ), array( 'attribute_id' => $size ) ) );
		$this->mapCategory(
			$shirts,
			array(
				array( 'attribute_id' => $sleeve ),
				array(
					'attribute_id' => $material,
					'is_required'  => true,
				),
			)
		);
		wp_set_current_user( 0 );

		$schema = $this->schema( $shirts );

		$this->assertSame( array( $material, $size, $sleeve ), array_column( $schema['attributes'], 'id' ), 'The parent\'s first, in its order.' );
		$this->assertSame( array( true, false, false ), array_column( $schema['attributes'], 'required' ), 'Shirts require a material.' );
		$this->assertSame( array( 'select', 'number', 'select' ), array_column( $schema['attributes'], 'type' ) );
		$this->assertSame( 'cm', $schema['attributes'][1]['unit'] );
		$this->assertSame( array( 'Cotton', 'Linen' ), array_column( $schema['attributes'][0]['values'], 'name' ) );
		$this->assertSame( array( $material, $size ), array_column( $this->schema( $clothing )['attributes'], 'id' ), 'Maps don\'t climb up.' );
	}

	public function testASelectCarriesItsFirstValuesAndSaysWhenThereAreMore(): void {
		$colours = array();
		for ( $i = 1; $i <= 25; ++$i ) {
			$colours[] = sprintf( 'Colour %02d', $i );
		}
		$category = self::productCategory( 'Paint' );
		$colour   = $this->tier2( 'Colour', 'select', $colours );
		$gloss    = $this->tier2( 'Gloss', 'boolean' );
		$this->mapCategory( $category, array( array( 'attribute_id' => $colour ), array( 'attribute_id' => $gloss ) ) );
		wp_set_current_user( 0 );

		$attributes = $this->schema( $category )['attributes'];

		$this->assertCount( 20, $attributes[0]['values'] );
		$this->assertSame( array( 'Colour 01', false ), array( $attributes[0]['values'][0]['name'], $attributes[0]['values_complete'] ) );
		$this->assertSame( array( array( 'Yes', 'No' ), true, false ), array( array_column( $attributes[1]['values'], 'name' ), $attributes[1]['values_complete'], $attributes[1]['open'] ) );
		$this->assertTrue( $attributes[0]['open'], 'Vendors may add to a select.' );
	}

	public function testAMovedBranchTakesItsMapsAlongAndLeavesItsOldParentsBehind(): void {
		$clothing = self::productCategory( 'Clothing' );
		$gifts    = self::productCategory( 'Gifts' );
		$shirts   = self::productCategory( 'Shirts', $clothing );
		$material = $this->tier2( 'Material', 'select' );
		$sleeve   = $this->tier2( 'Sleeve', 'select' );
		$this->mapCategory( $clothing, array( array( 'attribute_id' => $material ) ) );
		$this->mapCategory( $shirts, array( array( 'attribute_id' => $sleeve ) ) );

		wp_update_term( $shirts, 'product_cat', array( 'parent' => absint( $gifts ) ) );

		wp_set_current_user( 0 );
		$this->assertSame( array( $sleeve ), array_column( $this->schema( $shirts )['attributes'], 'id' ) );
	}

	public function testTheSchemaFollowsMapChangesAndUnknownCategoriesAreNotFound(): void {
		$category = self::productCategory( 'Paint' );
		$colour   = $this->tier2( 'Colour', 'select' );
		wp_set_current_user( 0 );
		$before = $this->request( 'GET', '/catalog/categories/' . $category . '/schema' );
		$this->assertSame( array(), $this->data( $before, 200 )['attributes'] );

		$this->mapCategory( $category, array( array( 'attribute_id' => $colour ) ) );

		$after = $this->request( 'GET', '/catalog/categories/' . $category . '/schema' );
		$this->assertSame( array( $colour ), array_column( $this->data( $after, 200 )['attributes'], 'id' ) );
		$this->assertNotSame( $this->etag( $before ), $this->etag( $after ) );
		$this->assertSame( 404, $this->request( 'GET', '/catalog/categories/999999/schema' )->get_status() );
	}

	/**
	 * @dataProvider plugins
	 *
	 * @param string $plugin wpml or polylang.
	 */
	public function testATranslatedCategorySharesItsOriginalsSchema( string $plugin ): void {
		$this->multilingual( $plugin );
		$clothing  = self::productCategory( 'Clothing' );
		$vetements = self::productCategory( 'Vêtements' );
		if ( null !== $this->wpml ) {
			$this->wpml->linkTerm( $clothing, $vetements, 'fr' );
		} else {
			FakePolylang::linkTerm( $clothing, $vetements, 'fr' );
		}
		self::kernel()->container()->get( CategoryIndex::class )->sync();
		$material = $this->tier2( 'Material', 'select' );

		$this->mapCategory( $vetements, array( array( 'attribute_id' => $material ) ) );

		wp_set_current_user( 0 );
		$this->assertSame( array( $material ), array_column( $this->schema( $clothing )['attributes'], 'id' ), 'The map sits on the original.' );
		$this->assertSame( array( $material ), array_column( $this->schema( $vetements )['attributes'], 'id' ) );
	}

	/**
	 * A category's schema.
	 *
	 * @param int $category_id Category.
	 * @return array<string, mixed>
	 */
	private function schema( int $category_id ): array {
		return $this->data( $this->request( 'GET', '/catalog/categories/' . $category_id . '/schema' ), 200 );
	}
}
