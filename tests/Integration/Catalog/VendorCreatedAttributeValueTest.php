<?php
/**
 * Vendors may add values to a select from their product (CTL-38).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Shared\Events\DomainEvent;
use WP_UnitTestCase;

/**
 * A typed value is plain text, matched against the attribute's values ignoring case before one is created, and
 * the new one names its vendor.
 */
final class VendorCreatedAttributeValueTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use Tier2TestHelpers;

	/**
	 * Values created: attribute, value and vendor.
	 *
	 * @var list<array{0: mixed, 1: mixed, 2: mixed}>
	 */
	private array $created = array();

	public function set_up(): void {
		parent::set_up();
		add_action( 'mercatus_event_catalog_attribute_value_created', array( $this, 'onCreated' ) );
	}

	public function tear_down(): void {
		remove_action( 'mercatus_event_catalog_attribute_value_created', array( $this, 'onCreated' ) );
		parent::tear_down();
	}

	/**
	 * Records a created value.
	 *
	 * @param DomainEvent $event Event.
	 */
	public function onCreated( DomainEvent $event ): void {
		$this->created[] = array( $event->payload['attribute_id'] ?? null, $event->payload['value_id'] ?? null, $event->payload['vendor_id'] ?? null );
	}

	public function testATypedValueIsFoundIgnoringCaseOrAddedInTheVendorsName(): void {
		$clothing = self::productCategory( 'Clothing' );
		$material = $this->tier2( 'Material', 'select', array( 'Cotton' ) );
		$features = $this->tier2( 'Features', 'multiselect', array( 'Bluetooth' ) );
		$this->mapCategory( $clothing, array( array( 'attribute_id' => $material ), array( 'attribute_id' => $features ) ) );
		$vendor        = $this->vendorWithStore();
		$this->created = array();

		$product = $this->createProduct(
			array(
				'categories'     => array( $clothing ),
				'specifications' => array(
					$material => 'cotton',
					$features => array( 'bluetooth', 'Wi-Fi <b>6</b>' ),
				),
			)
		);

		$names = array();
		foreach ( $product['specifications'] as $entry ) {
			$names[ $entry['attribute_id'] ] = array_column( $entry['values'], 'name' );
		}
		$this->assertSame( array( 'Cotton' ), $names[ $material ], 'Found ignoring case; nothing new.' );
		$this->assertSame( array( 'Bluetooth', 'Wi-Fi 6' ), $names[ $features ] );
		$created = $this->createdValues();
		$this->assertCount( 1, $created );
		$this->assertSame( array( $features, $vendor['vendor_id'] ), array( $created[0][0] ?? null, $created[0][2] ?? null ) );
		$added = $this->asAdmin( fn(): array => $this->data( $this->request( 'GET', '/attributes/' . $features . '/values', array( 'search' => 'Wi' ) ), 200 )['items'][0] );
		$this->assertSame( array( 'Wi-Fi 6', $vendor['vendor_id'] ), array( $added['name'], $added['added_by_vendor_id'] ), 'Marked for administrators.' );
	}

	public function testOnlySelectsTakeTypedValues(): void {
		$clothing   = self::productCategory( 'Clothing' );
		$waterproof = $this->tier2( 'Waterproof', 'boolean' );
		$this->mapCategory( $clothing, array( array( 'attribute_id' => $waterproof ) ) );
		$this->vendorWithStore();
		$this->created = array();

		$response = $this->request(
			'POST',
			'/me/products',
			self::simple() + array(
				'categories'     => array( $clothing ),
				'specifications' => array( $waterproof => 'Mostly' ),
			),
			array( 'Idempotency-Key' => wp_generate_uuid4() )
		);

		$this->assertSame( array( 'mercatus_product_invalid', 'specifications' ), $this->refusal( $response, 422 ) );
		$this->assertSame( array(), $this->createdValues() );
	}

	/**
	 * The values created so far.
	 *
	 * @return list<array{0: mixed, 1: mixed, 2: mixed}>
	 */
	private function createdValues(): array {
		return $this->created;
	}
}
