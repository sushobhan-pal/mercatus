<?php
/**
 * Vendors translate their own products (CTL-25).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use WC_Product_Variable;
use WP_UnitTestCase;

/**
 * With WPML and with Polylang, a vendor's translation creates the translated product through the plugin's
 * API and links it. It holds its own name, descriptions and slug, cleaned like the original's, and shares
 * the SKU, prices, stock and status, which follow the original. Its ID stands for the product.
 */
final class VendorProductTranslationTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use MultilingualTestHelpers;

	public function tear_down(): void {
		$this->monolingual();
		parent::tear_down();
	}

	/**
	 * A vendor's translation is made, linked, and kept in step.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin The multilingual plugin.
	 */
	public function testAVendorsTranslationIsMadeLinkedAndKeptInStep( string $plugin ): void {
		$this->multilingual( $plugin );
		$this->vendorWithStore();
		$this->openMyStore();
		$product = $this->createProduct(
			array(
				'sku'   => 'MAP-1',
				'stock' => array(
					'manage_stock' => true,
					'quantity'     => '5',
				),
			)
		);
		$id      = (int) $product['id'];
		$form    = $this->data( $this->request( 'GET', '/me/products/' . $id ), 200 );
		$this->assertSame( 'en', $form['language'] );
		$this->assertArrayHasKey( 'fr', $form['translations'] );
		$this->assertNull( $form['translations']['fr']['id'], 'French has no translation yet.' );

		$saved = $this->changeProduct(
			$id,
			array(
				'translations' => array(
					'fr' => array(
						'name'        => 'Vieille carte',
						'description' => '<p>Une <strong>vieille</strong> carte</p><script>alert(1)</script>',
						'slug'        => 'vieille carte',
					),
				),
			)
		);

		$fr = (int) $saved['translations']['fr']['id'];
		$this->assertGreaterThan( 0, $fr );
		$this->assertSame( array( 'Vieille carte', 'vieille-carte' ), array( $saved['translations']['fr']['name'], $saved['translations']['fr']['slug'] ) );
		$this->assertStringNotContainsString( '<script', (string) $saved['translations']['fr']['description'], 'Cleaned like the original (TM-28).' );
		$this->assertSame(
			array(
				'en' => $id,
				'fr' => $fr,
			),
			self::translationsOf( $id )
		);
		$copy = self::woo( $fr );
		$this->assertSame( array( 'MAP-1', '20', 5, 'draft' ), array( $copy->get_sku(), $copy->get_regular_price(), $copy->get_stock_quantity(), $copy->get_status() ), 'It shares the SKU, price, stock and status.' );

		$this->act( $id, 'publish' );
		$this->changeProduct( $id, array( 'regular_price' => '25' ) );
		$this->assertSame( array( 'publish', '25' ), array( self::woo( $fr )->get_status(), self::woo( $fr )->get_regular_price() ), 'They follow the original.' );
		$this->assertSame( $id, $this->data( $this->request( 'GET', '/me/products/' . $fr ), 200 )['id'], 'Its ID stands for the product (CTL-3).' );
	}

	/**
	 * A variable product's translation gets the original's variations, with their own descriptions.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin The multilingual plugin.
	 */
	public function testAVariableProductsTranslationHasItsVariations( string $plugin ): void {
		$this->multilingual( $plugin );
		$this->vendorWithStore();
		$product    = $this->createProduct( self::variable() );
		$variations = array_column( $product['variations'], 'id' );

		$saved = $this->changeProduct(
			(int) $product['id'],
			array(
				'translations' => array(
					'fr' => array(
						'name'       => 'Chemise en lin',
						'variations' => array(
							array(
								'id'          => $variations[0],
								'description' => 'Petite',
							),
						),
					),
				),
			)
		);

		$copy = self::woo( (int) $saved['translations']['fr']['id'] );
		$this->assertInstanceOf( WC_Product_Variable::class, $copy );
		$this->assertCount( 2, $copy->get_children() );
		$this->assertSame( array( 'Petite', '' ), array_column( $saved['translations']['fr']['variations'], 'description' ) );
		$prices = array_map( static fn( int $child ): string => self::woo( $child )->get_regular_price(), $copy->get_children() );
		sort( $prices );
		$this->assertSame( array( '10', '12' ), $prices );
	}

	/**
	 * Only the site's other languages can be translated into.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin The multilingual plugin.
	 */
	public function testOnlyTheSitesOtherLanguagesAreAccepted( string $plugin ): void {
		$this->multilingual( $plugin );
		$this->vendorWithStore();
		$id   = (int) $this->createProduct()['id'];
		$etag = $this->etag( $this->request( 'GET', '/me/products/' . $id ) );

		foreach ( array( 'de', 'en' ) as $language ) {
			$this->assertSame( array( 'mercatus_product_invalid', 'translations' ), $this->refusal( $this->request( 'PATCH', '/me/products/' . $id, array( 'translations' => array( $language => array( 'name' => 'Karte' ) ) ), array( 'If-Match' => $etag ) ), 422 ), $language );
		}
	}

	public function testWithoutAMultilingualPluginThereAreNoTranslations(): void {
		$this->vendorWithStore();
		$id = (int) $this->createProduct()['id'];

		$this->assertArrayNotHasKey( 'translations', $this->data( $this->request( 'GET', '/me/products/' . $id ), 200 ) );
		$this->assertSame( array( 'mercatus_product_invalid', 'translations' ), $this->refusal( $this->request( 'PATCH', '/me/products/' . $id, array( 'translations' => array( 'fr' => array( 'name' => 'Carte' ) ) ), array( 'If-Match' => $this->etag( $this->request( 'GET', '/me/products/' . $id ) ) ) ), 422 ) );
	}

	/**
	 * A product's family by language.
	 *
	 * @param int $id WooCommerce product.
	 * @return array<string, int>
	 */
	private static function translationsOf( int $id ): array {
		$family = self::kernel()->container()->get( \Mercatus\Core\Catalog\Infrastructure\ProductTranslations::class )->family( $id );
		ksort( $family );

		return $family;
	}
}
