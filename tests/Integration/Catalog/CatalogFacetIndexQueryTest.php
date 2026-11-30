<?php
/**
 * TEST-3 row 6: filters, branches and counts read only the projections (CAT-4, CAT-5, CTL-34, CTL-41).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Infrastructure\CatalogSearch;
use Mercatus\Core\Catalog\Infrastructure\FacetCounts;
use Mercatus\Core\Contracts\Catalog\CatalogQuery;
use WP_UnitTestCase;

/**
 * A branch holds its subcategories' products; within one attribute any value matches, and every attribute
 * must; numbers and prices filter by range. No query reads `wp_postmeta` or `wp_term_relationships`, and a
 * repeated search reads nothing.
 */
final class CatalogFacetIndexQueryTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use Tier2TestHelpers;

	/**
	 * The queries run while recording.
	 *
	 * @var list<string>
	 */
	private array $queries = array();

	private int $clothing;

	private int $shirts;

	private int $hats;

	private int $material;

	private int $chest;

	/**
	 * Products by name: WooCommerce ID.
	 *
	 * @var array<string, int>
	 */
	private array $products = array();

	public function set_up(): void {
		parent::set_up();
		$this->clothing = self::productCategory( 'Clothing' );
		$this->shirts   = self::productCategory( 'Shirts', $this->clothing );
		$this->hats     = self::productCategory( 'Hats', $this->clothing );
		$this->material = $this->tier2( 'Material', 'select', array( 'Cotton', 'Linen' ) );
		$this->chest    = $this->tier2( 'Chest', 'number', array(), array( 'unit' => 'cm' ) );
		$this->mapCategory( $this->clothing, array( array( 'attribute_id' => $this->material ), array( 'attribute_id' => $this->chest ) ) );
		$this->vendorWithStore();
		$this->openMyStore();
		$this->products['cotton shirt'] = $this->item( 'Cotton shirt', $this->shirts, 'Cotton', '96', '20' );
		$this->products['linen shirt']  = $this->item( 'Linen shirt', $this->shirts, 'Linen', '104', '35' );
		$this->products['cotton hat']   = $this->item( 'Cotton hat', $this->hats, 'Cotton', null, '15' );
		$this->products['draft shirt']  = $this->item( 'Draft shirt', $this->shirts, 'Cotton', '90', '10', false );
	}

	public function testABranchHoldsItsSubcategoriesPurchasableProducts(): void {
		$this->assertSame( array( 'cotton hat', 'cotton shirt', 'linen shirt' ), $this->names( new CatalogQuery( categoryId: $this->clothing ) ) );
		$this->assertSame( array( 'cotton shirt', 'linen shirt' ), $this->names( new CatalogQuery( categoryId: $this->shirts ) ), 'The draft isn\'t for sale.' );
	}

	public function testValuesNumbersAndPricesFilter(): void {
		$cotton = $this->value( 'Cotton' );
		$linen  = $this->value( 'Linen' );

		$this->assertSame( array( 'cotton hat', 'cotton shirt' ), $this->names( new CatalogQuery( attributeValues: array( $this->material => array( $cotton ) ) ) ) );
		$this->assertSame( array( 'cotton hat', 'cotton shirt', 'linen shirt' ), $this->names( new CatalogQuery( attributeValues: array( $this->material => array( $cotton, $linen ) ) ) ), 'Any value of one attribute.' );
		$this->assertSame( array( 'cotton shirt' ), $this->names( new CatalogQuery( categoryId: $this->shirts, attributeValues: array( $this->material => array( $cotton ) ) ) ), 'A branch and a value.' );
		$this->assertSame( array( 'linen shirt' ), $this->names( new CatalogQuery( numberRanges: array( $this->chest => array( 'min' => '100' ) ) ) ) );
		$this->assertSame( array( 'cotton hat', 'cotton shirt' ), $this->names( new CatalogQuery( minPrice: '10', maxPrice: '25' ) ) );
	}

	public function testCountsComeFromTheCategoryOnceCountedAndFromTheMatchesOtherwise(): void {
		$cotton = $this->value( 'Cotton' );

		$matched = self::search()->search( new CatalogQuery( categoryId: $this->clothing, attributeValues: array( $this->material => array( $cotton ) ) ) );
		$this->assertTrue( $matched->facetCountsApproximate );
		$this->assertSame( 2, $matched->facetCounts[ $this->material ][ $cotton ] ?? null );

		self::kernel()->container()->get( FacetCounts::class )->refresh( $this->clothing );
		$browsed = self::search()->search( new CatalogQuery( categoryId: $this->clothing ) );
		$this->assertFalse( $browsed->facetCountsApproximate );
		$this->assertSame( 2, $browsed->facetCounts[ $this->material ][ $cotton ] ?? null );
		$this->assertSame(
			array(
				'min' => '96.000000',
				'max' => '104.000000',
			),
			$browsed->numberRanges[ $this->chest ] ?? null
		);
	}

	public function testNoQueryReadsWordPressPostOrTermTablesAndARepeatReadsNothing(): void {
		$query = new CatalogQuery( categoryId: $this->clothing, attributeValues: array( $this->material => array( $this->value( 'Cotton' ) ) ), sort: CatalogQuery::PRICE );
		add_filter( 'query', array( $this, 'record' ) );
		self::search()->search( $query );
		$cold          = $this->queries;
		$this->queries = array();
		self::search()->search( $query );
		remove_filter( 'query', array( $this, 'record' ) );

		$this->assertNotEmpty( $cold );
		$this->assertLessThanOrEqual( 3, count( $cold ), 'PLAT-10: at most 3 cold.' );
		foreach ( $cold as $sql ) {
			$this->assertStringNotContainsString( 'postmeta', $sql );
			$this->assertStringNotContainsString( 'term_relationships', $sql );
		}
		$this->assertSame( array(), $this->queries, 'Warm: no query.' );
	}

	/**
	 * Records a query.
	 *
	 * @param string $sql Query.
	 */
	public function record( string $sql ): string {
		$this->queries[] = $sql;

		return $sql;
	}

	/**
	 * Creates a product, published unless told otherwise.
	 *
	 * @param string      $name     Name.
	 * @param int         $category Category.
	 * @param string      $material Material.
	 * @param string|null $chest    Chest size, or null.
	 * @param string      $price    Price.
	 * @param bool        $publish  Whether to publish it.
	 */
	private function item( string $name, int $category, string $material, ?string $chest, string $price, bool $publish = true ): int {
		$product = $this->createProduct(
			array(
				'name'           => $name,
				'regular_price'  => $price,
				'categories'     => array( $category ),
				'specifications' => array( $this->material => $this->value( $material ) ) + ( null === $chest ? array() : array( $this->chest => $chest ) ),
			)
		);
		if ( $publish ) {
			$this->act( (int) $product['id'], 'publish' );
		}

		return (int) $product['id'];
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
	 * The names of a query's matches, sorted.
	 *
	 * @param CatalogQuery $query Query.
	 * @return list<string>
	 */
	private function names( CatalogQuery $query ): array {
		$names = array();
		foreach ( self::search()->search( $query )->catalogProductIds as $id ) {
			$name    = array_search( $id, array_map( static fn( int $woo ): int => self::catalogProduct( $woo )->id, $this->products ), true );
			$names[] = false === $name ? (string) $id : $name;
		}
		sort( $names );

		return $names;
	}

	/**
	 * Core's search.
	 */
	private static function search(): CatalogSearch {
		return self::kernel()->container()->get( CatalogSearch::class );
	}
}
