<?php
/**
 * Tier 2 names in every language (CTL-45), and category counts in the visitor's language (CTL-47).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Infrastructure\AttributeRepository;
use Mercatus\Core\Catalog\Infrastructure\CategoryIndex;
use Mercatus\Core\Catalog\Infrastructure\VariationFilters;
use Mercatus\Core\Tests\Integration\Support\FakePolylang;
use WP_UnitTestCase;

/**
 * With WPML and with Polylang: administrators name attributes and values in the site's other languages;
 * buyers' and vendors' reads use the visitor's language, falling back to the original; each language's search
 * text holds its names and follows a rename; linked values take their terms' translations; a vendor's typed
 * value matches a name in their language; and the categories facet uses the visitor's categories.
 */
final class AttributeTranslationTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use MultilingualTestHelpers;
	use Tier2TestHelpers;

	private int $woo = 0;

	public function tear_down(): void {
		$this->monolingual();
		if ( 0 !== $this->woo ) {
			// WooCommerce caches its attributes outside the database, which the test's rollback doesn't reach.
			wc_delete_attribute( $this->woo );
			unregister_taxonomy( 'pa_colour' );
		}
		parent::tear_down();
	}

	/**
	 * Administrators set, change and remove names in the site's other languages.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin wpml or polylang.
	 */
	public function testAdministratorsNameAttributesAndValuesInTheOtherLanguages( string $plugin ): void {
		$this->multilingual( $plugin );
		wp_set_current_user( $this->userAs( 'administrator' ) );

		$attribute = $this->data(
			$this->request(
				'POST',
				'/attributes',
				array(
					'name' => 'Material',
					'type' => 'select',
					'i18n' => array( 'fr' => 'Matière' ),
				)
			),
			201
		);
		$this->assertSame( array( 'fr' => 'Matière' ), $attribute['i18n'] );

		$path  = '/attributes/' . (string) $attribute['id'] . '/values';
		$value = $this->data( $this->request( 'POST', $path, array( 'name' => 'Cotton' ) ), 201 );
		$this->assertSame( array( 'fr' => '' ), $value['i18n'], 'Each other language is listed, empty until named.' );

		$value = $this->patch( $path . '/' . (string) $value['id'], array( 'i18n' => array( 'fr' => 'Coton' ) ) );
		$this->assertSame( array( 'fr' => 'Coton' ), $value['i18n'] );
		$this->assertSame( 'Cotton', $value['name'] );

		$value = $this->patch( $path . '/' . (string) $value['id'], array( 'i18n' => array( 'fr' => '' ) ) );
		$this->assertSame( array( 'fr' => '' ), $value['i18n'], 'An empty name removes it.' );

		foreach ( array( 'de', 'en' ) as $language ) {
			$etag = $this->etag( $this->request( 'GET', '/attributes/' . (string) $attribute['id'] ) );
			$this->assertSame(
				array( 'mercatus_attribute_invalid', 'i18n' ),
				$this->refusal( $this->request( 'PATCH', '/attributes/' . (string) $attribute['id'], array( 'i18n' => array( $language => 'Stoff' ) ), array( 'If-Match' => $etag ) ), 422 ),
				$language . ' is no other language of the site.'
			);
		}
	}

	public function testWithoutAMultilingualPluginThereAreNoOtherNames(): void {
		wp_set_current_user( $this->userAs( 'administrator' ) );

		$this->assertSame(
			array( 'mercatus_attribute_invalid', 'i18n' ),
			$this->refusal(
				$this->request(
					'POST',
					'/attributes',
					array(
						'name' => 'Material',
						'type' => 'select',
						'i18n' => array( 'fr' => 'Matière' ),
					)
				),
				422
			)
		);
		$created = $this->data(
			$this->request(
				'POST',
				'/attributes',
				array(
					'name' => 'Material',
					'type' => 'select',
				)
			),
			201
		);
		$this->assertArrayNotHasKey( 'i18n', $created );
	}

	/**
	 * Schemas and terms read in the visitor's language, falling back to the original names.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin wpml or polylang.
	 */
	public function testReadsUseTheVisitorsLanguageFallingBackToTheOriginal( string $plugin ): void {
		$this->multilingual( $plugin );
		$clothing = self::productCategory( 'Clothing' );
		$material = $this->tier2( 'Material', 'select', array( 'Cotton', 'Linen' ), array( 'i18n' => array( 'fr' => 'Matière' ) ) );
		$this->mapCategory( $clothing, array( array( 'attribute_id' => $material ) ) );
		$this->nameValue( $material, 'Cotton', 'Coton' );
		wp_set_current_user( 0 );

		$this->reading( 'fr' );
		$schema = $this->data( $this->request( 'GET', '/catalog/categories/' . $clothing . '/schema' ), 200 );
		$this->assertSame( 'Matière', $schema['attributes'][0]['name'] );
		$this->assertSame( array( 'Coton', 'Linen' ), array_column( $schema['attributes'][0]['values'], 'name' ), 'Linen has no French name yet.' );
		$french = $this->etag( $this->request( 'GET', '/catalog/categories/' . $clothing . '/schema' ) );
		$this->assertSame( array( 'Coton' ), $this->termNames( $material, 'Coto' ), 'A French name is found by its start too.' );

		$this->reading( 'en' );
		$schema = $this->data( $this->request( 'GET', '/catalog/categories/' . $clothing . '/schema' ), 200 );
		$this->assertSame( 'Material', $schema['attributes'][0]['name'] );
		$this->assertSame( array( 'Cotton', 'Linen' ), array_column( $schema['attributes'][0]['values'], 'name' ) );
		$this->assertNotSame( $french, $this->etag( $this->request( 'GET', '/catalog/categories/' . $clothing . '/schema' ) ), 'Each language has its own ETag.' );
		$this->assertSame( array( 'Cotton', 'Linen' ), $this->termNames( $material, '' ) );
	}

	/**
	 * Each language's search text holds its names, and follows a rename.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin wpml or polylang.
	 */
	public function testEachLanguagesSearchTextUsesItsNames( string $plugin ): void {
		$this->multilingual( $plugin );
		$clothing = self::productCategory( 'Clothing' );
		$material = $this->tier2( 'Material', 'select', array( 'Cotton' ) );
		$this->mapCategory( $clothing, array( array( 'attribute_id' => $material ) ) );
		$cotton = $this->nameValue( $material, 'Cotton', 'Coton' );
		$this->vendorWithStore();
		$this->createProduct(
			array(
				'name'           => 'Shirt 7731',
				'categories'     => array( $clothing ),
				'specifications' => array( $material => $cotton ),
			)
		);

		$this->assertStringContainsString( 'Coton', self::searchText( 'Shirt 7731', 'fr' ) );
		$this->assertStringContainsString( 'Cotton', self::searchText( 'Shirt 7731', 'en' ) );

		$this->nameValue( $material, 'Cotton', 'Coton bio' );
		self::drainOutbox();

		$this->assertStringContainsString( 'Coton bio', self::searchText( 'Shirt 7731', 'fr' ), 'A rename walks the products that hold the value.' );
	}

	/**
	 * Linked values take their terms' translations (CTL-42).
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin wpml or polylang.
	 */
	public function testLinkedValuesTakeTheirTermsTranslations( string $plugin ): void {
		$this->multilingual( $plugin );
		$woo = wc_create_attribute(
			array(
				'name' => 'Colour',
				'slug' => 'colour',
			)
		);
		$this->assertIsInt( $woo );
		$this->woo = $woo;
		register_taxonomy( 'pa_colour', array( 'product' ) );
		$red   = wp_insert_term( 'Red', 'pa_colour' );
		$rouge = wp_insert_term( 'Rouge', 'pa_colour' );
		$this->assertIsArray( $red );
		$this->assertIsArray( $rouge );
		if ( null !== $this->wpml ) {
			$this->wpml->linkTerm( (int) $red['term_id'], (int) $rouge['term_id'], 'fr', 'pa_colour' );
		} else {
			FakePolylang::linkTerm( (int) $red['term_id'], (int) $rouge['term_id'], 'fr' );
		}

		self::kernel()->container()->get( VariationFilters::class )->syncAttribute( $woo );

		$attributes = self::kernel()->container()->get( AttributeRepository::class );
		$linked     = $attributes->byWooAttribute( $woo );
		$this->assertNotNull( $linked );
		$values = $attributes->valuesOf( $linked->id );
		$this->assertSame( array( 'Red' ), array_map( static fn( $value ): string => $value->name, $values ), 'The translation is no value of its own.' );
		$this->assertSame( array( 'fr' => 'Rouge' ), $values[0]->i18n );
	}

	/**
	 * A vendor's typed value matches a name in their language instead of adding another (CTL-38).
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin wpml or polylang.
	 */
	public function testAVendorsTypedValueMatchesANameInTheirLanguage( string $plugin ): void {
		$this->multilingual( $plugin );
		$clothing = self::productCategory( 'Clothing' );
		$material = $this->tier2( 'Material', 'select', array( 'Cotton' ) );
		$this->mapCategory( $clothing, array( array( 'attribute_id' => $material ) ) );
		$cotton = $this->nameValue( $material, 'Cotton', 'Coton' );
		$this->vendorWithStore();

		$this->reading( 'fr' );
		$product = $this->createProduct(
			array(
				'categories'     => array( $clothing ),
				'specifications' => array( $material => 'coton' ),
			)
		);

		$this->assertSame( array( $cotton ), array_column( $product['specifications'][0]['values'] ?? array(), 'id' ) );
		$this->assertCount( 1, self::kernel()->container()->get( AttributeRepository::class )->valuesOf( $material ), 'No second Cotton.' );
	}

	/**
	 * The categories facet counts the visitor's categories, as `GET /catalog/categories` lists them.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $plugin wpml or polylang.
	 */
	public function testCategoryCountsComeInTheVisitorsLanguage( string $plugin ): void {
		$this->multilingual( $plugin );
		$clothing  = self::productCategory( 'Clothing' );
		$vetements = self::productCategory( 'Vêtements' );
		if ( null !== $this->wpml ) {
			$this->wpml->linkTerm( $clothing, $vetements, 'fr' );
		} else {
			FakePolylang::linkTerm( $clothing, $vetements, 'fr' );
		}
		self::kernel()->container()->get( CategoryIndex::class )->sync();
		$this->vendorWithStore();
		$this->openMyStore();
		$this->act( (int) $this->createProduct( array( 'categories' => array( $clothing ) ) )['id'], 'publish' );
		wp_set_current_user( 0 );

		$this->reading( 'fr' );
		$this->assertSame( 1, $this->categoryCount( $vetements ) );
		$this->assertNull( $this->categoryCount( $clothing ) );

		$this->reading( 'en' );
		$this->assertSame( 1, $this->categoryCount( $clothing ) );
	}

	/**
	 * Names a value in French, as an administrator; returns its ID.
	 *
	 * @param int    $attribute_id Attribute.
	 * @param string $name         The value's name.
	 * @param string $french       Its French name.
	 */
	private function nameValue( int $attribute_id, string $name, string $french ): int {
		return $this->asAdmin(
			function () use ( $attribute_id, $name, $french ): int {
				foreach ( $this->data( $this->request( 'GET', '/attributes/' . $attribute_id . '/values' ), 200 )['items'] as $value ) {
					if ( $name === $value['name'] ) {
						$this->patch( '/attributes/' . $attribute_id . '/values/' . (string) $value['id'], array( 'i18n' => array( 'fr' => $french ) ) );

						return (int) $value['id'];
					}
				}
				$this->fail( 'No value ' . $name );
			}
		);
	}

	/**
	 * Changes a resource with its ETag; returns the new representation.
	 *
	 * @param string               $path    Path.
	 * @param array<string, mixed> $changes Changes.
	 * @return array<string, mixed>
	 */
	private function patch( string $path, array $changes ): array {
		return $this->data( $this->request( 'PATCH', $path, $changes, array( 'If-Match' => $this->etag( $this->request( 'GET', $path ) ) ) ), 200 );
	}

	/**
	 * An attribute's terms' names, as buyers read them.
	 *
	 * @param int    $attribute_id Attribute.
	 * @param string $search       The start of a name, or ''.
	 * @return list<string>
	 */
	private function termNames( int $attribute_id, string $search ): array {
		return array_column( $this->data( $this->request( 'GET', '/catalog/attributes/' . $attribute_id . '/terms', '' === $search ? array() : array( 'search' => $search ) ), 200 )['items'], 'name' );
	}

	/**
	 * A category's count in the whole catalog's facets, or null when it has none.
	 *
	 * @param int $category_id Category.
	 */
	private function categoryCount( int $category_id ): ?int {
		foreach ( $this->data( $this->request( 'GET', '/catalog/offers' ), 200 )['facets']['categories'] as $entry ) {
			if ( $category_id === $entry['category_id'] ) {
				return (int) $entry['count'];
			}
		}

		return null;
	}

	/**
	 * A product's search text in a language.
	 *
	 * @param string $name     The product's name.
	 * @param string $language Language.
	 */
	private static function searchText( string $name, string $language ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading the projection the commands wrote.
		$text = $wpdb->get_var( $wpdb->prepare( 'SELECT text FROM %i WHERE language = %s AND text LIKE %s', $wpdb->prefix . 'mercatus_catalog_search', $language, '%' . $wpdb->esc_like( $name ) . '%' ) );

		return is_string( $text ) ? $text : '';
	}
}
