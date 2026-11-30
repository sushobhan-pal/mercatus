<?php
/**
 * The Catalog page and its block (CTL-44).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Application\CatalogSettings;
use Mercatus\Core\Catalog\Infrastructure\CatalogPage;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * The block renders the catalog read on the server: products with "Sold by", the category tree by level with
 * counts, the browsed category's filters as plain links, and the next page; the query string carries the
 * filters, and filters that don't fit show the whole catalog with a notice.
 */
final class CatalogBlockTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use Tier2TestHelpers;

	private const BLOCK = '<!-- wp:mercatus/catalog /-->';

	private int $clothing;

	private int $shirts;

	private int $material;

	private int $chest;

	private ?string $address;

	public function set_up(): void {
		parent::set_up();
		$this->address          = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
		$_SERVER['REQUEST_URI'] = '/catalog/';
		$this->clothing         = self::productCategory( 'Clothing' );
		$this->shirts           = self::productCategory( 'Shirts', $this->clothing );
		$this->material         = $this->tier2( 'Material', 'select', array( 'Cotton', 'Linen' ) );
		$this->chest            = $this->tier2( 'Chest', 'number', array(), array( 'unit' => 'cm' ) );
		$this->mapCategory( $this->clothing, array( array( 'attribute_id' => $this->material ), array( 'attribute_id' => $this->chest ) ) );
	}

	public function tear_down(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- resetting the request between tests.
		foreach ( array_keys( $_GET ) as $name ) {
			unset( $_GET[ $name ] );
		}
		if ( null === $this->address ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->address;
		}
		self::kernel()->settings()->set( CatalogSettings::CATALOG_PAGE, 0 );
		self::kernel()->settings()->set( CatalogSettings::SHOW_SOLD_BY, true );
		parent::tear_down();
	}

	public function testTheCatalogPageIsMadeOnceBySomeoneWhoMayPublishPages(): void {
		$page = self::kernel()->container()->get( CatalogPage::class );
		wp_set_current_user( $this->userAs( 'customer' ) );
		$page->ensurePage();
		$this->assertSame( 0, self::kernel()->settings()->int( CatalogSettings::CATALOG_PAGE ) );

		wp_set_current_user( $this->userAs( 'administrator' ) );
		$page->ensurePage();
		$page->ensurePage();

		$id = self::kernel()->settings()->int( CatalogSettings::CATALOG_PAGE );
		$this->assertGreaterThan( 0, $id );
		$this->assertStringContainsString( self::BLOCK, (string) get_post_field( 'post_content', $id ) );
		$this->assertCount(
			1,
			get_posts(
				array(
					'post_type' => 'page',
					'name'      => 'catalog',
					'fields'    => 'ids',
				)
			)
		);
	}

	public function testItListsWhatsForSaleWithSoldByAndTheTopCategoriesWithCounts(): void {
		$this->vendorWithStore( 'Linen House' );
		$this->openMyStore();
		$this->shirt( 'Cotton shirt', 'Cotton', '96', '20' );
		$this->shirt( 'Linen shirt', 'Linen', '100.5', '30' );
		$this->createProduct( array( 'name' => 'Draft shirt' ) );
		wp_set_current_user( 0 );

		$html = do_blocks( self::BLOCK );

		$this->assertStringContainsString( 'Cotton shirt', $html );
		$this->assertStringContainsString( 'Linen shirt', $html );
		$this->assertStringNotContainsString( 'Draft shirt', $html );
		$this->assertMatchesRegularExpression( '/Sold by <a href="[^"]+">Linen House<\/a>/', $html );
		$this->assertMatchesRegularExpression( '/<a href="[^"]*catalog_category=' . $this->clothing . '[^"]*">Clothing \(2\)<\/a>/', $html );
		$this->assertStringNotContainsString( '>Shirts', $html, 'One level at a time.' );
		$this->assertStringNotContainsString( 'More products', $html );

		self::kernel()->settings()->set( CatalogSettings::SHOW_SOLD_BY, false );
		$this->assertStringNotContainsString( 'Sold by', do_blocks( self::BLOCK ), 'The "Sold by" setting holds here too.' );
	}

	public function testABrowsedCategoryShowsItsTrailAndItsSchemasFiltersAsPlainLinks(): void {
		$this->vendorWithStore();
		$this->openMyStore();
		$cotton = $this->shirt( 'Cotton shirt', 'Cotton', '96', '20' );
		$this->shirt( 'Linen shirt', 'Linen', '100.5', '30' );
		wp_set_current_user( 0 );
		$_GET['catalog_category'] = (string) $this->shirts;

		$html = do_blocks( self::BLOCK );

		$this->assertMatchesRegularExpression( '/>All categories<\/a> › <a href="[^"]*catalog_category=' . $this->clothing . '[^"]*">Clothing<\/a> › <span aria-current="page">Shirts<\/span>/', $html );
		$this->assertStringContainsString( '<h3>Material</h3>', $html );
		$this->assertMatchesRegularExpression( '/<a rel="nofollow" href="[^"]*catalog_filters%5B' . $this->material . '%5D=' . $cotton . '[^"]*">Cotton \(1\)<\/a>/', $html );
		$this->assertStringContainsString( 'Linen (1)', $html );
		$this->assertStringContainsString( 'Chest (cm): 96–100.5', $html, 'A number filters by range.' );

		$_GET['catalog_filters'] = array( $this->material => (string) $cotton );
		$html                    = do_blocks( self::BLOCK );

		$this->assertStringContainsString( 'Cotton shirt', $html );
		$this->assertStringNotContainsString( 'Linen shirt', $html );
		$this->assertMatchesRegularExpression( '/<li class="is-chosen"><a rel="nofollow" href="([^"]*)" aria-current="true">Cotton \(1\)<\/a>/', $html );
		preg_match( '/<li class="is-chosen"><a rel="nofollow" href="([^"]*)"/', $html, $chosen );
		$this->assertStringNotContainsString( 'catalog_filters', html_entity_decode( $chosen[1] ?? '' ), 'Choosing it again removes it.' );
		$this->assertStringContainsString( 'name="catalog_filters[' . $this->material . ']" value="' . $cotton . '"', $html, 'The search form keeps it.' );

		$_GET['catalog_filters'] = array( $this->chest => array( 'min' => '98' ) );
		$html                    = do_blocks( self::BLOCK );

		$this->assertStringContainsString( 'Linen shirt', $html );
		$this->assertStringNotContainsString( 'Cotton shirt', $html );
	}

	public function testTheNextPageLinkCarriesTheCursorAndTheFilters(): void {
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->marketplaceProduct( 'House item ' . $i, (string) ( 10 + $i ) );
		}
		wp_set_current_user( 0 );
		$_GET['catalog_order'] = 'price';

		$first = do_blocks( self::BLOCK );

		$this->assertSame( 24, substr_count( $first, 'mercatus-catalog__item' ) );
		$this->assertStringContainsString( 'House item 1<', $first, 'Cheapest first.' );
		$this->assertSame( 1, preg_match( '/<p class="mercatus-catalog__more"><a href="([^"]+)">/', $first, $more ) );
		parse_str( (string) wp_parse_url( html_entity_decode( $more[1] ?? '' ), PHP_URL_QUERY ), $query );
		$this->assertSame( 'price', $query['catalog_order'] ?? null );
		$this->assertIsString( $query['catalog_cursor'] ?? null );

		$_GET['catalog_cursor'] = $query['catalog_cursor'];
		$second                 = do_blocks( self::BLOCK );

		$this->assertSame( 1, substr_count( $second, 'mercatus-catalog__item' ) );
		$this->assertStringContainsString( 'House item 25<', $second );
		$this->assertStringNotContainsString( 'More products', $second );
	}

	public function testLinksEncodeTheSearchAndKeepTheRestOfTheAddress(): void {
		$_GET['catalog_search'] = 'linen & cotton';
		$_GET['lang']           = 'fr';
		$_SERVER['REQUEST_URI'] = '/catalog/?lang=fr&catalog_search=linen+%26+cotton';

		$html = do_blocks( self::BLOCK );

		$this->assertSame( 1, preg_match( '/<a href="([^"]+)">Clothing<\/a>/', $html, $link ), 'Uncounted, categories show without counts.' );
		$this->assertStringContainsString( 'catalog_search=linen%20%26%20cotton', $link[1] ?? '' );
		parse_str( (string) wp_parse_url( html_entity_decode( $link[1] ?? '' ), PHP_URL_QUERY ), $query );
		$this->assertSame( array( 'fr', (string) $this->clothing, 'linen & cotton' ), array( $query['lang'] ?? null, $query['catalog_category'] ?? null, $query['catalog_search'] ?? null ) );
		$this->assertStringContainsString( '<input type="hidden" name="lang" value="fr">', $html );
		$this->assertStringContainsString( 'value="linen &amp; cotton"', $html );
	}

	public function testFiltersThatDontFitShowTheWholeCatalogWithANotice(): void {
		$this->marketplaceProduct( 'House scarf', '12' );
		wp_set_current_user( 0 );

		foreach ( array(
			'catalog_category'  => '999999',
			'catalog_min_price' => 'cheap',
		) as $name => $value ) {
			$_GET[ $name ] = $value;
			$html          = do_blocks( self::BLOCK );
			unset( $_GET[ $name ] );

			$this->assertStringContainsString( 'mercatus-catalog__notice', $html, $name );
			$this->assertStringContainsString( 'House scarf', $html, $name );
		}

		$_GET['catalog_max_price'] = '5';
		$html                      = do_blocks( self::BLOCK );
		$this->assertStringContainsString( 'Nothing matches these filters.', $html );
		$this->assertStringNotContainsString( 'mercatus-catalog__notice', $html, 'A filter that fits but matches nothing is no mistake.' );
	}

	/**
	 * Creates and publishes a shirt as the current vendor.
	 *
	 * @param string $name     Name.
	 * @param string $material Material's name.
	 * @param string $chest    Chest size.
	 * @param string $price    Price.
	 * @return int The material's value.
	 */
	private function shirt( string $name, string $material, string $chest, string $price ): int {
		$value   = $this->value( $material );
		$product = $this->createProduct(
			array(
				'name'           => $name,
				'regular_price'  => $price,
				'categories'     => array( $this->shirts ),
				'specifications' => array(
					$this->material => $value,
					$this->chest    => $chest,
				),
			)
		);
		$this->act( (int) $product['id'], 'publish' );

		return $value;
	}

	/**
	 * Creates one of the marketplace's own products, published.
	 *
	 * @param string $name  Name.
	 * @param string $price Price.
	 */
	private function marketplaceProduct( string $name, string $price ): void {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( $price );
		$product->set_status( 'publish' );
		$product->save();
		self::drainOutbox();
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
