<?php
/**
 * A category's schema is the union of the maps on its path (CAT-3, CTL-33, CTL-39).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Unit\Catalog;

use Mercatus\Core\Catalog\Domain\CategorySchema;
use PHPUnit\Framework\TestCase;

/**
 * Pure merging: which attributes, in what order, and which are required.
 */
final class CategorySchemaTest extends TestCase {

	public function testABranchInheritsItsParentsMapsAndAnyRequirementWins(): void {
		$schema = CategorySchema::merge(
			array(
				self::map( 30, false, 0, 1 ),
				self::map( 10, false, 0, 0 ),
				self::map( 20, false, 1, 0 ),
				self::map( 10, true, 5, 1 ),
			)
		);

		$this->assertSame(
			array(
				array(
					'attribute_id' => 10,
					'required'     => true,
				),
				array(
					'attribute_id' => 20,
					'required'     => false,
				),
				array(
					'attribute_id' => 30,
					'required'     => false,
				),
			),
			$schema,
			'The parent\'s attributes first, in its order; the child requires 10.'
		);
	}

	public function testMissingListsTheRequiredAttributesWithoutAValue(): void {
		$schema = array(
			array(
				'attribute_id' => 10,
				'required'     => true,
			),
			array(
				'attribute_id' => 20,
				'required'     => false,
			),
			array(
				'attribute_id' => 30,
				'required'     => true,
			),
		);

		$this->assertSame( array( 30 ), CategorySchema::missing( $schema, array( 10, 20 ) ) );
		$this->assertSame( array(), CategorySchema::missing( $schema, array( 10, 30 ) ) );
	}

	/**
	 * A map entry.
	 *
	 * @param int  $attribute_id Attribute.
	 * @param bool $required     Whether it's required.
	 * @param int  $sort_order   Place.
	 * @param int  $depth        Depth of the category it's on.
	 * @return array{attribute_id: int, is_required: bool, sort_order: int, depth: int}
	 */
	private static function map( int $attribute_id, bool $required, int $sort_order, int $depth ): array {
		return array(
			'attribute_id' => $attribute_id,
			'is_required'  => $required,
			'sort_order'   => $sort_order,
			'depth'        => $depth,
		);
	}
}
