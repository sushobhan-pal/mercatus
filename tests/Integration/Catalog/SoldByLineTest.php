<?php
/**
 * "Sold by" (SCOPE-3, CTL-16).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Application\CatalogSettings;
use Mercatus\Core\Catalog\Infrastructure\AvailabilityRepository;
use Mercatus\Core\Catalog\Infrastructure\CatalogStorefront;
use Mercatus\Core\Catalog\Infrastructure\Products;
use Mercatus\Core\Catalog\Infrastructure\ProductTranslations;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Contracts\Settings\SettingsReader;
use Mercatus\Core\Store\Infrastructure\Stores;
use Mercatus\Core\Store\Infrastructure\StoreUrls;
use WC_Product_Simple;
use WP_Block;
use WP_Block_Template;
use WP_UnitTestCase;

/**
 * WooCommerce's product pages and lists name the product's store with a link to its page, in classic themes
 * through its template hooks and in block themes through a block after the product title. The marketplace's
 * own products name the site. A list loads its products' rows together.
 */
final class SoldByLineTest extends WP_UnitTestCase {

	use CatalogTestHelpers;

	public function tear_down(): void {
		self::kernel()->settings()->set( CatalogSettings::SHOW_SOLD_BY, true );
		parent::tear_down();
	}

	public function testAProductPageNamesItsStoreWithALink(): void {
		$vendor = $this->vendorWithStore();
		$id     = $this->published();

		$line = $this->printed( $id );

		$this->assertStringContainsString( 'Sold by <a href="' . esc_url( self::kernel()->container()->get( StoreUrls::class )->url( $vendor['slug'] ) ) . '">Rare Maps</a>', $line );
		$this->assertNotFalse( has_action( 'woocommerce_single_product_summary', array( self::storefront(), 'printSoldBy' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_after_shop_loop_item_title', array( self::storefront(), 'printSoldBy' ) ), 'And product lists.' );
	}

	public function testTheMarketplacesOwnProductsNameTheSite(): void {
		update_option( 'blogname', 'Mercatus Market' );
		wp_set_current_user( $this->userAs( 'administrator' ) );
		$product = new WC_Product_Simple();
		$product->set_name( 'Shop map' );
		$product->set_regular_price( '30' );
		$product->set_status( 'publish' );
		$id = $product->save();
		self::drainOutbox();

		$this->assertSame( '<p class="mercatus-sold-by">Sold by Mercatus Market</p>', $this->printed( $id ) );
	}

	public function testTheSettingTurnsItOff(): void {
		$this->vendorWithStore();
		$id = $this->published();
		self::kernel()->settings()->set( CatalogSettings::SHOW_SOLD_BY, false );

		$this->assertSame( '', $this->printed( $id ) );
		$this->assertSame( '', ( new WP_Block( array( 'blockName' => 'mercatus/sold-by' ), array( 'postId' => $id ) ) )->render() );
	}

	public function testBlockThemesGetTheBlockAfterTheProductTitle(): void {
		$this->vendorWithStore();
		$id = $this->published();

		$this->assertStringContainsString( 'Sold by <a', ( new WP_Block( array( 'blockName' => 'mercatus/sold-by' ), array( 'postId' => $id ) ) )->render() );
		$product_page       = new WP_Block_Template();
		$product_page->slug = 'single-product';
		$this->assertContains( 'mercatus/sold-by', apply_filters( 'hooked_block_types', array(), 'after', 'core/post-title', $product_page ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's block hooks.
		$blog_post       = new WP_Block_Template();
		$blog_post->slug = 'single';
		$this->assertNotContains( 'mercatus/sold-by', apply_filters( 'hooked_block_types', array(), 'after', 'core/post-title', $blog_post ), 'Not on blog posts.' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's block hooks.
	}

	public function testAListLoadsItsProductsTogether(): void {
		global $wpdb;
		$this->vendorWithStore();
		$ids = array( $this->published(), $this->published() );
		$this->vendorWithStore( 'Other Maps' );
		$ids[] = $this->published();
		wp_cache_flush();
		$posts    = array_map( 'get_post', $ids );
		$products = array_map( array( self::class, 'woo' ), $ids );

		$storefront = self::freshStorefront();
		$before     = $wpdb->num_queries;
		$storefront->prefetch( $posts );
		$this->assertSame( 1, $wpdb->num_queries - $before, 'One query for the whole page.' );
		$before = $wpdb->num_queries;
		foreach ( $products as $product ) {
			$this->assertStringContainsString( 'Sold by', $storefront->soldBy( $product->get_id() ) );
			$this->assertTrue( $storefront->purchasable( true, $product ) );
		}
		$this->assertSame( 0, $wpdb->num_queries - $before, 'Nothing more for the line or the purchasability check.' );

		$again  = self::freshStorefront();
		$before = $wpdb->num_queries;
		$again->prefetch( $posts );
		foreach ( $products as $product ) {
			$again->purchasable( true, $product );
		}
		$this->assertSame( 0, $wpdb->num_queries - $before, 'The next page load reads the cache.' );
	}

	/**
	 * Creates and publishes a product as the current vendor, in an open store.
	 */
	private function published(): int {
		$this->openMyStore();
		$id = (int) $this->createProduct()['id'];
		$this->act( $id, 'publish' );

		return $id;
	}

	/**
	 * What the classic template hooks print for a product.
	 *
	 * @param int $id WooCommerce product.
	 */
	private function printed( int $id ): string {
		$post = get_post( $id );
		$this->assertNotNull( $post );
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the product WooCommerce's template shows.
		setup_postdata( $post );
		ob_start();
		self::storefront()->printSoldBy();

		return (string) ob_get_clean();
	}

	/**
	 * The storefront service the hooks use.
	 */
	private static function storefront(): CatalogStorefront {
		return self::kernel()->container()->get( CatalogStorefront::class );
	}

	/**
	 * A storefront with nothing loaded yet, as a new page load starts with.
	 */
	private static function freshStorefront(): CatalogStorefront {
		$container = self::kernel()->container();

		return new CatalogStorefront(
			$container->get( Products::class ),
			$container->get( AvailabilityRepository::class ),
			$container->get( Stores::class ),
			$container->get( SettingsReader::class ),
			$container->get( CachePort::class ),
			$container->get( ProductTranslations::class )
		);
	}
}
