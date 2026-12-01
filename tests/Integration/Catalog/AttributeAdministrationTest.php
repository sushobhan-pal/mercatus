<?php
/**
 * Tier 2 attributes, values and category maps, managed through the API (API-2, CAT-2, CTL-33, CTL-37, CTL-38).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Application\CatalogAccess;
use Mercatus\Core\Shared\Events\DomainEvent;
use WP_UnitTestCase;

/**
 * Administrators, and managers holding attributes.manage, manage attributes. None of it registers a
 * WooCommerce attribute taxonomy.
 */
final class AttributeAdministrationTest extends WP_UnitTestCase {

	use CatalogTestHelpers;

	/**
	 * Events seen: name and payload.
	 *
	 * @var list<array{0: string, 1: array<string, mixed>}>
	 */
	private array $events = array();

	public function set_up(): void {
		parent::set_up();
		foreach ( array( 'attribute_created', 'attribute_value_created', 'attribute_value_merged', 'category_map_updated' ) as $event ) {
			add_action( 'mercatus_event_catalog_' . $event, array( $this, 'seen' ) );
		}
		wp_set_current_user( $this->userAs( 'administrator' ) );
	}

	public function tear_down(): void {
		foreach ( array( 'attribute_created', 'attribute_value_created', 'attribute_value_merged', 'category_map_updated' ) as $event ) {
			remove_action( 'mercatus_event_catalog_' . $event, array( $this, 'seen' ) );
		}
		// A persistent cache outlives the test's rollback, so the grant is undone in the settings too.
		self::grantManagers( array() );
		parent::tear_down();
	}

	/**
	 * Records an event.
	 *
	 * @param DomainEvent $event Event.
	 */
	public function seen( DomainEvent $event ): void {
		$this->events[] = array( $event->name, $event->payload );
	}

	public function testAnAttributeOfEachTypeIsCreatedWithoutAnyTaxonomy(): void {
		$taxonomies = wc_get_attribute_taxonomy_names();

		$material   = $this->createAttribute( 'Material', 'select' );
		$size       = $this->createAttribute( 'Screen size', 'number', array( 'unit' => 'in' ) );
		$waterproof = $this->createAttribute( 'Waterproof', 'boolean', array( 'unit' => 'in' ) );

		$this->assertSame( array( 'material', '', true ), array( $material['slug'], $material['unit'], $material['is_filterable'] ) );
		$this->assertSame( array( 'screen-size', 'in' ), array( $size['slug'], $size['unit'] ) );
		$this->assertSame( '', $waterproof['unit'], 'Only numbers have units.' );
		$this->assertSame( array( 'No', 'Yes' ), self::names( $this->data( $this->request( 'GET', '/attributes/' . $waterproof['id'] . '/values' ), 200 ) ), 'Yes or no comes with its two values.' );
		$this->assertSame( $taxonomies, wc_get_attribute_taxonomy_names() );
		$this->assertFalse( taxonomy_exists( 'pa_material' ), 'Tier 2 is never a pa_* taxonomy (G-DB-2).' );
		$this->assertContains( array( 'catalog.attribute.created', array( 'attribute_id' => $material['id'] ) ), $this->events );
	}

	public function testSlugsFollowTheTier2RuleAndStayUnique(): void {
		$first  = $this->createAttribute( 'Screen Size', 'number' );
		$second = $this->createAttribute( 'Screen size!', 'number' );
		$other  = $this->createAttribute( '材质', 'select' );

		$this->assertSame( array( 'screen-size', 'screen-size-2' ), array( $first['slug'], $second['slug'] ) );
		$this->assertStringStartsWith( 'v-', $other['slug'], 'A name with no Latin letters or digits.' );
		$this->assertSame( array( 'mercatus_attribute_invalid', 'slug' ), $this->refusal( $this->request( 'POST', '/attributes', self::fields( 'Colour', 'select', array( 'slug' => 'pa_color' ) ) ), 422 ) );
		$this->assertSame( 409, $this->request( 'POST', '/attributes', self::fields( 'Size', 'number', array( 'slug' => 'screen-size' ) ) )->get_status() );
	}

	public function testATypeNeverChangesAndAChangeNeedsTheETag(): void {
		$material = $this->createAttribute( 'Material', 'select' );
		$etag     = $this->etag( $this->request( 'GET', '/attributes/' . $material['id'] ) );

		$this->assertSame( 428, $this->request( 'PATCH', '/attributes/' . $material['id'], array( 'name' => 'Fabric' ) )->get_status() );
		$this->assertSame( array( 'mercatus_attribute_invalid', 'type' ), $this->refusal( $this->request( 'PATCH', '/attributes/' . $material['id'], array( 'type' => 'number' ), array( 'If-Match' => $etag ) ), 422 ) );
		$changed = $this->request( 'PATCH', '/attributes/' . $material['id'], array( 'name' => 'Fabric' ), array( 'If-Match' => $etag ) );
		$this->assertSame( 'Fabric', $this->data( $changed, 200 )['name'] );
		$this->assertNotSame( $etag, $this->etag( $changed ) );
		$this->assertSame( 409, $this->request( 'PATCH', '/attributes/' . $material['id'], array( 'name' => 'Cloth' ), array( 'If-Match' => $etag ) )->get_status(), 'A stale ETag.' );
	}

	public function testAValueIsFoundIgnoringCaseAndMergingMovesProductsToTheOther(): void {
		$material = $this->createAttribute( 'Material', 'select' );
		$cotton   = $this->addValue( $material['id'], 'Cotton' );
		$linen    = $this->addValue( $material['id'], 'Linen' );
		$this->assertSame( 409, $this->request( 'POST', '/attributes/' . $material['id'] . '/values', array( 'name' => 'cotton' ) )->get_status() );
		self::specify( 991, $material['id'], $cotton['id'] );
		self::specify( 992, $material['id'], $cotton['id'] );
		self::specify( 992, $material['id'], $linen['id'] );

		$kept = $this->data( $this->request( 'POST', '/attributes/' . $material['id'] . '/values/' . $cotton['id'] . '/merge', array( 'into' => $linen['id'] ) ), 200 );

		$this->assertSame( $linen['id'], $kept['id'] );
		$this->assertSame( array( 'Linen' ), self::names( $this->data( $this->request( 'GET', '/attributes/' . $material['id'] . '/values' ), 200 ) ) );
		$this->assertSame(
			array(
				991 => array( $linen['id'] ),
				992 => array( $linen['id'] ),
			),
			self::specifications( $material['id'] ),
			'A product that had both keeps one.'
		);
		$this->assertContains(
			array(
				'catalog.attribute_value.merged',
				array(
					'attribute_id' => $material['id'],
					'value_id'     => $cotton['id'],
					'into'         => $linen['id'],
				),
			),
			$this->events
		);

		$this->data( $this->request( 'DELETE', '/attributes/' . $material['id'] . '/values/' . $linen['id'] ), 200 );
		$this->assertSame( array(), self::specifications( $material['id'] ), 'Deleting a value takes it off products.' );
	}

	public function testYesOrNoAndNumberAttributesTakeNoNewValues(): void {
		$waterproof = $this->createAttribute( 'Waterproof', 'boolean' );
		$size       = $this->createAttribute( 'Screen size', 'number' );
		$yes        = $this->data( $this->request( 'GET', '/attributes/' . $waterproof['id'] . '/values', array( 'search' => 'Y' ) ), 200 )['items'][0];

		$this->assertSame( 'mercatus_attribute_values_closed', $this->refusal( $this->request( 'POST', '/attributes/' . $waterproof['id'] . '/values', array( 'name' => 'Maybe' ) ), 409 )[0] );
		$this->assertSame( 409, $this->request( 'DELETE', '/attributes/' . $waterproof['id'] . '/values/' . $yes['id'] )->get_status() );
		$this->assertSame( 409, $this->request( 'POST', '/attributes/' . $size['id'] . '/values', array( 'name' => '6.1' ) )->get_status() );
		$etag = $this->etag( $this->request( 'GET', '/attributes/' . $waterproof['id'] . '/values/' . $yes['id'] ) );
		$this->assertSame( 'Yes, really', $this->data( $this->request( 'PATCH', '/attributes/' . $waterproof['id'] . '/values/' . $yes['id'], array( 'name' => 'Yes, really' ), array( 'If-Match' => $etag ) ), 200 )['name'], 'Its values may still be renamed.' );
	}

	public function testDeletingAnAttributeTakesItOffMapsAndProducts(): void {
		$material = $this->createAttribute( 'Material', 'select' );
		$cotton   = $this->addValue( $material['id'], 'Cotton' );
		$clothing = self::category( 'Clothing' );
		$this->putMap( $clothing, array( array( 'attribute_id' => $material['id'] ) ) );
		self::specify( 991, $material['id'], $cotton['id'] );

		$this->assertSame( $material['id'], $this->data( $this->request( 'DELETE', '/attributes/' . $material['id'] ), 200 )['id'] );

		$this->assertSame( 404, $this->request( 'GET', '/attributes/' . $material['id'] )->get_status() );
		$this->assertSame( array(), $this->data( $this->request( 'GET', '/categories/' . $clothing . '/attributes' ), 200 )['attributes'] );
		$this->assertSame( array(), self::specifications( $material['id'] ) );
	}

	public function testAMapIsReplacedWholeWithItsCategorysETag(): void {
		$material = $this->createAttribute( 'Material', 'select' );
		$size     = $this->createAttribute( 'Size', 'number' );
		$clothing = self::category( 'Clothing' );
		$etag     = $this->etag( $this->request( 'GET', '/categories/' . $clothing . '/attributes' ) );

		$map = $this->request(
			'PUT',
			'/categories/' . $clothing . '/attributes',
			array(
				'attributes' => array(
					array(
						'attribute_id' => $material['id'],
						'is_required'  => true,
					),
					array( 'attribute_id' => $size['id'] ),
				),
			),
			array( 'If-Match' => $etag )
		);

		$this->assertSame(
			array(
				array(
					'attribute_id' => $material['id'],
					'name'         => 'Material',
					'type'         => 'select',
					'is_required'  => true,
					'sort_order'   => 0,
				),
				array(
					'attribute_id' => $size['id'],
					'name'         => 'Size',
					'type'         => 'number',
					'is_required'  => false,
					'sort_order'   => 1,
				),
			),
			$this->data( $map, 200 )['attributes']
		);
		$this->assertSame( 409, $this->request( 'PUT', '/categories/' . $clothing . '/attributes', array( 'attributes' => array() ), array( 'If-Match' => $etag ) )->get_status(), 'A stale ETag.' );
		$fresh = $this->etag( $map );
		$this->assertSame( array( 'mercatus_attribute_invalid', 'attributes' ), $this->refusal( $this->request( 'PUT', '/categories/' . $clothing . '/attributes', array( 'attributes' => array( array( 'attribute_id' => 999999 ) ) ), array( 'If-Match' => $fresh ) ), 422 ) );
		$this->assertContains( array( 'catalog.category_map.updated', array( 'category_id' => $clothing ) ), $this->events );
		$this->assertSame( 404, $this->request( 'GET', '/categories/999999/attributes' )->get_status() );
	}

	public function testOnlyAdministratorsAndManagersHoldingThePermissionManageAttributes(): void {
		$this->vendorWithStore();
		$this->assertSame( 403, $this->request( 'GET', '/attributes' )->get_status(), 'A vendor.' );

		wp_set_current_user( $this->userAs( 'marketplace_manager' ) );
		$this->assertSame( 403, $this->request( 'GET', '/attributes' )->get_status(), 'A manager without attributes.manage.' );
		self::grantManagers( array( CatalogAccess::MANAGE_ATTRIBUTES ) );
		wp_set_current_user( $this->userAs( 'marketplace_manager' ) );
		$this->assertSame( 201, $this->request( 'POST', '/attributes', self::fields( 'Material', 'select' ) )->get_status() );
		$this->assertSame( array( 'Material' ), self::names( $this->data( $this->request( 'GET', '/attributes' ), 200 ) ) );
	}

	/**
	 * Creates an attribute.
	 *
	 * @param string               $name  Name.
	 * @param string               $type  Type.
	 * @param array<string, mixed> $extra More fields.
	 * @return array<string, mixed>
	 */
	private function createAttribute( string $name, string $type, array $extra = array() ): array {
		return $this->data( $this->request( 'POST', '/attributes', self::fields( $name, $type, $extra ) ), 201 );
	}

	/**
	 * Adds a value.
	 *
	 * @param mixed  $attribute_id Attribute.
	 * @param string $name         Name.
	 * @return array<string, mixed>
	 */
	private function addValue( mixed $attribute_id, string $name ): array {
		return $this->data( $this->request( 'POST', '/attributes/' . (string) $attribute_id . '/values', array( 'name' => $name ) ), 201 );
	}

	/**
	 * Replaces a category's map.
	 *
	 * @param int                              $category_id Category.
	 * @param list<array<string, mixed>>       $entries     Map.
	 */
	private function putMap( int $category_id, array $entries ): void {
		$etag = $this->etag( $this->request( 'GET', '/categories/' . $category_id . '/attributes' ) );
		$this->data( $this->request( 'PUT', '/categories/' . $category_id . '/attributes', array( 'attributes' => $entries ), array( 'If-Match' => $etag ) ), 200 );
	}

	/**
	 * An attribute's create fields.
	 *
	 * @param string               $name  Name.
	 * @param string               $type  Type.
	 * @param array<string, mixed> $extra More fields.
	 * @return array<string, mixed>
	 */
	private static function fields( string $name, string $type, array $extra = array() ): array {
		return array(
			'name' => $name,
			'type' => $type,
		) + $extra;
	}

	/**
	 * Creates a product category, indexed at once.
	 *
	 * @param string $name Name.
	 */
	private static function category( string $name ): int {
		$term = wp_insert_term( $name, 'product_cat' );
		if ( ! is_array( $term ) ) {
			self::fail( 'The category could not be created.' );
		}

		return (int) $term['term_id'];
	}

	/**
	 * Gives a catalog product a value, as the product form will.
	 *
	 * @param int   $catalog_product_id Catalog product.
	 * @param mixed $attribute_id       Attribute.
	 * @param mixed $value_id           Value.
	 */
	private static function specify( int $catalog_product_id, mixed $attribute_id, mixed $value_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a product's value, as the product form will write it.
		$wpdb->insert(
			$wpdb->prefix . 'mercatus_product_specifications',
			array(
				'catalog_product_id' => $catalog_product_id,
				'attribute_id'       => (int) $attribute_id,
				'value_id'           => (int) $value_id,
				'updated_at'         => '2026-11-30 12:00:00.000',
			)
		);
	}

	/**
	 * Products' values of an attribute, by catalog product.
	 *
	 * @param mixed $attribute_id Attribute.
	 * @return array<int, list<int>>
	 */
	private static function specifications( mixed $attribute_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading what the commands wrote.
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT catalog_product_id, value_id FROM %i WHERE attribute_id = %d ORDER BY catalog_product_id, value_id', $wpdb->prefix . 'mercatus_product_specifications', (int) $attribute_id ), ARRAY_A );
		$values = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$values[ (int) $row['catalog_product_id'] ][] = (int) $row['value_id'];
		}

		return $values;
	}

	/**
	 * The names in a list.
	 *
	 * @param array<string, mixed> $page A list response.
	 * @return list<string>
	 */
	private static function names( array $page ): array {
		return array_map( 'strval', array_column( (array) $page['items'], 'name' ) );
	}
}
