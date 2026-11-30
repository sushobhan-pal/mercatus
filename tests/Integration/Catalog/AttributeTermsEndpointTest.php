<?php
/**
 * GET /catalog/attributes/{id}/terms: an attribute's values, searched with cursors (CAT-3).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use WP_UnitTestCase;

/**
 * Anyone reads them, by name; a search matches the start of a name.
 */
final class AttributeTermsEndpointTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use Tier2TestHelpers;

	public function testValuesComeByNameWithCursors(): void {
		$material = $this->tier2( 'Material', 'select', array( 'Wool', 'Cotton', 'Linen' ) );
		wp_set_current_user( 0 );

		$first = $this->data( $this->request( 'GET', '/catalog/attributes/' . $material . '/terms', array( 'per_page' => 2 ) ), 200 );
		$this->assertSame( array( 'Cotton', 'Linen' ), array_column( $first['items'], 'name' ) );
		$this->assertSame( array( 'id', 'slug', 'name' ), array_keys( $first['items'][0] ), 'Who added a value is for administrators only.' );
		$rest = $this->data(
			$this->request(
				'GET',
				'/catalog/attributes/' . $material . '/terms',
				array(
					'per_page' => 2,
					'cursor'   => $first['next_cursor'],
				)
			),
			200
		);
		$this->assertSame( array( 'Wool' ), array_column( $rest['items'], 'name' ) );
	}

	public function testASearchMatchesTheStartOfAName(): void {
		$material = $this->tier2( 'Material', 'select', array( 'Cotton', 'Corduroy', 'Bamboo cotton' ) );
		wp_set_current_user( 0 );

		$this->assertSame( array( 'Corduroy', 'Cotton' ), array_column( $this->data( $this->request( 'GET', '/catalog/attributes/' . $material . '/terms', array( 'search' => 'co' ) ), 200 )['items'], 'name' ) );
	}

	public function testAnUnknownAttributeIsNotFound(): void {
		$this->assertSame( 404, $this->request( 'GET', '/catalog/attributes/999999/terms' )->get_status() );
	}
}
