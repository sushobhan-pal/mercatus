<?php
/**
 * Publishing needs the attributes a product's categories require (CTL-39).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use WP_UnitTestCase;

/**
 * Drafts may be incomplete. A published product can't lose a required value, and a requirement added later
 * unpublishes nothing: it applies the next time the product is published.
 */
final class RequiredAttributesTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use Tier2TestHelpers;

	private int $clothing;

	private int $material;

	private int $cotton;

	public function set_up(): void {
		parent::set_up();
		$this->clothing = self::productCategory( 'Clothing' );
		$this->material = $this->tier2( 'Material', 'select', array( 'Cotton' ) );
		$this->cotton   = (int) $this->data( $this->request( 'GET', '/catalog/attributes/' . $this->material . '/terms' ), 200 )['items'][0]['id'];
	}

	public function testPublishingNeedsEveryRequiredAttributeAndDraftsMayLackThem(): void {
		$this->requireMaterial();
		$this->vendorWithStore();
		$product = $this->createProduct( array( 'categories' => array( $this->clothing ) ) );
		$id      = (int) $product['id'];
		$this->assertSame( 'draft', $product['status'] );

		$refused = $this->request( 'POST', '/me/products/' . $id . '/publish' );
		$this->assertSame( array( 'mercatus_product_specifications_missing', 'specifications' ), $this->refusal( $refused, 422 ) );
		$this->assertSame( array( $this->material ), ( (array) ( $refused->get_data()['details'] ?? array() ) )['attributes'] ?? null, 'The refusal names what\'s missing.' );

		$this->changeProduct( $id, array( 'specifications' => array( $this->material => $this->cotton ) ) );
		$this->assertSame( 'published', $this->act( $id, 'publish' )['status'] );
	}

	public function testAPublishedProductCantLoseARequiredValue(): void {
		$this->requireMaterial();
		$this->vendorWithStore();
		$product = $this->createProduct(
			array(
				'categories'     => array( $this->clothing ),
				'specifications' => array( $this->material => $this->cotton ),
			)
		);
		$id      = (int) $product['id'];
		$this->act( $id, 'publish' );

		$etag = $this->etag( $this->request( 'GET', '/me/products/' . $id ) );
		$this->assertSame( 'mercatus_product_specifications_missing', $this->refusal( $this->request( 'PATCH', '/me/products/' . $id, array( 'specifications' => array( $this->material => null ) ), array( 'If-Match' => $etag ) ), 422 )[0] );
		$this->assertSame( 'Renamed', $this->changeProduct( $id, array( 'name' => 'Renamed' ) )['name'], 'Other changes go through.' );
	}

	public function testARequirementAddedLaterAppliesTheNextTimeItsPublished(): void {
		$this->vendorWithStore();
		$id = (int) $this->createProduct( array( 'categories' => array( $this->clothing ) ) )['id'];
		$this->act( $id, 'publish' );

		$this->requireMaterial();

		$this->assertSame( 'published', $this->data( $this->request( 'GET', '/me/products/' . $id ), 200 )['status'], 'Nothing is unpublished.' );
		$this->assertSame( 'published', $this->act( $id, 'publish' )['status'], 'Publishing it again changes nothing.' );
		$this->act( $id, 'unpublish' );
		$this->assertSame( 422, $this->request( 'POST', '/me/products/' . $id . '/publish' )->get_status() );
	}

	/**
	 * Clothing requires a material.
	 */
	private function requireMaterial(): void {
		$this->mapCategory(
			$this->clothing,
			array(
				array(
					'attribute_id' => $this->material,
					'is_required'  => true,
				),
			)
		);
	}
}
