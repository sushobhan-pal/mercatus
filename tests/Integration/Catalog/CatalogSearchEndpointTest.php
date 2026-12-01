<?php
/**
 * GET /catalog/offers for the whole catalog: filters, sorts, cursors and facets (API-2, CTL-15, CTL-34, CTL-41).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Infrastructure\FacetCounts;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Without a store, the list covers every seller, the marketplace's own included; a store with filters is
 * searched the same way, and a store alone keeps its plain list.
 */
final class CatalogSearchEndpointTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use Tier2TestHelpers;

	private int $clothing;

	private int $material;

	public function set_up(): void {
		parent::set_up();
		$this->clothing = self::productCategory( 'Clothing' );
		$this->material = $this->tier2( 'Material', 'select', array( 'Cotton', 'Linen' ) );
		$this->mapCategory( $this->clothing, array( array( 'attribute_id' => $this->material ) ) );
	}

	public function testTheWholeCatalogListsEverySellerTheMarketplaceIncluded(): void {
		$vendor = $this->vendorWithStore();
		$this->openMyStore();
		$this->sell( 'Cotton shirt', 'Cotton', '20' );
		$own = $this->marketplaceProduct( 'House scarf', '12' );
		wp_set_current_user( 0 );

		$page = $this->data( $this->request( 'GET', '/catalog/offers' ), 200 );

		$this->assertSame( array( 'House scarf', 'Cotton shirt' ), array_column( $page['items'], 'name' ), 'Newest first.' );
		$this->assertArrayHasKey( 'facets', $page );
		$this->assertContains( $own, array_column( $page['items'], 'id' ) );
		$this->assertSame(
			array( 'Cotton shirt' ),
			array_column(
				$this->data(
					$this->request(
						'GET',
						'/catalog/offers',
						array(
							'store'    => $vendor['slug'],
							'category' => $this->clothing,
						)
					),
					200
				)['items'],
				'name'
			),
			'A store with a filter.'
		);
		$this->assertArrayNotHasKey( 'facets', $this->data( $this->request( 'GET', '/catalog/offers', array( 'store' => $vendor['slug'] ) ), 200 ), 'A store alone keeps its plain list.' );
	}

	public function testFiltersSortAndPageThroughTheCatalog(): void {
		$this->vendorWithStore();
		$this->openMyStore();
		$this->sell( 'Cotton shirt', 'Cotton', '20' );
		$this->sell( 'Linen shirt', 'Linen', '35' );
		$this->sell( 'Cotton hat', 'Cotton', '15' );
		wp_set_current_user( 0 );

		$cotton = $this->data(
			$this->request(
				'GET',
				'/catalog/offers',
				array(
					'category'   => $this->clothing,
					'attributes' => array( $this->material => (string) $this->value( 'Cotton' ) ),
					'orderby'    => 'price',
				)
			),
			200
		);
		$this->assertSame( array( 'Cotton hat', 'Cotton shirt' ), array_column( $cotton['items'], 'name' ) );
		$this->assertTrue( $cotton['facets']['approximate'] );

		$first = $this->data(
			$this->request(
				'GET',
				'/catalog/offers',
				array(
					'orderby'   => 'price',
					'per_page'  => 2,
					'max_price' => '40',
				)
			),
			200
		);
		$this->assertSame( array( 'Cotton hat', 'Cotton shirt' ), array_column( $first['items'], 'name' ) );
		$rest = $this->data(
			$this->request(
				'GET',
				'/catalog/offers',
				array(
					'orderby'   => 'price',
					'per_page'  => 2,
					'max_price' => '40',
					'cursor'    => $first['next_cursor'],
				)
			),
			200
		);
		$this->assertSame( array( 'Linen shirt' ), array_column( $rest['items'], 'name' ) );
		$this->assertFalse( $rest['has_more'] );
	}

	public function testABrowsedCategorysCountsAreTheOnesKeptForIt(): void {
		$this->vendorWithStore();
		$this->openMyStore();
		$this->sell( 'Cotton shirt', 'Cotton', '20' );
		$this->sell( 'Linen shirt', 'Linen', '35' );
		self::kernel()->container()->get( FacetCounts::class )->refresh( $this->clothing );
		wp_set_current_user( 0 );

		$facets = $this->data( $this->request( 'GET', '/catalog/offers', array( 'category' => $this->clothing ) ), 200 )['facets'];

		$this->assertFalse( $facets['approximate'] );
		$material = array_values( array_filter( $facets['attributes'], fn( array $facet ): bool => $this->material === $facet['attribute_id'] ) );
		$this->assertCount( 1, $material );
		$this->assertSame( 2, array_sum( array_column( $material[0]['values'], 'count' ) ) );
		$this->assertContains(
			array(
				'category_id' => $this->clothing,
				'count'       => 2,
			),
			$facets['categories']
		);
	}

	public function testUnknownCategoriesAndBadFiltersAreRefused(): void {
		$this->assertSame( 404, $this->request( 'GET', '/catalog/offers', array( 'category' => 999999 ) )->get_status() );
		$this->assertSame( array( 'mercatus_catalog_query_invalid', 'orderby' ), $this->refusal( $this->request( 'GET', '/catalog/offers', array( 'orderby' => 'relevance' ) ), 422 ), 'Relevance needs a search.' );
		$this->assertSame( array( 'mercatus_catalog_query_invalid', 'min_price' ), $this->refusal( $this->request( 'GET', '/catalog/offers', array( 'min_price' => 'cheap' ) ), 422 ) );
		$this->assertSame( array( 'mercatus_catalog_query_invalid', 'cursor' ), $this->refusal( $this->request( 'GET', '/catalog/offers', array( 'cursor' => 'not-a-cursor' ) ), 422 ) );
	}

	/**
	 * Creates and publishes a product in Clothing.
	 *
	 * @param string $name     Name.
	 * @param string $material Material.
	 * @param string $price    Price.
	 */
	private function sell( string $name, string $material, string $price ): void {
		$product = $this->createProduct(
			array(
				'name'           => $name,
				'regular_price'  => $price,
				'categories'     => array( $this->clothing ),
				'specifications' => array( $this->material => $this->value( $material ) ),
			)
		);
		$this->act( (int) $product['id'], 'publish' );
	}

	/**
	 * Creates one of the marketplace's own products, published.
	 *
	 * @param string $name  Name.
	 * @param string $price Price.
	 */
	private function marketplaceProduct( string $name, string $price ): int {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( $price );
		$product->set_status( 'publish' );
		$product->save();
		self::drainOutbox();

		return $product->get_id();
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
}
