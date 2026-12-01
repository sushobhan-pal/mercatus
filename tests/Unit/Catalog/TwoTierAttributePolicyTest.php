<?php
/**
 * TEST-3 row 6: what's Tier 1 and Tier 2, and that a Tier 2 attribute is never a `pa_*` taxonomy (CAT-2,
 * CTL-31, CTL-37).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Unit\Catalog;

use Mercatus\Core\Catalog\Domain\Attribute;
use Mercatus\Core\Catalog\Domain\AttributeTiers;
use Mercatus\Core\Catalog\Domain\AttributeTypes;
use Mercatus\Core\Catalog\Domain\MultiSelectAttributeType;
use Mercatus\Core\Catalog\Domain\SelectAttributeType;
use PHPUnit\Framework\TestCase;

/**
 * The rule itself is pure; the integration tests check no taxonomy appears.
 */
final class TwoTierAttributePolicyTest extends TestCase {

	public function testOnlyAnAttributeThatMakesVariationsIsTier1(): void {
		$this->assertSame( AttributeTiers::TIER_1, AttributeTiers::tierOf( true ) );
		$this->assertSame( AttributeTiers::TIER_2, AttributeTiers::tierOf( false ), 'Filters and specifications.' );
	}

	public function testATier2SlugCanNeverBeTakenForAWooCommerceTaxonomy(): void {
		foreach ( array( 'material', 'screen-size', 'usb-c-ports', '4k' ) as $slug ) {
			$this->assertTrue( AttributeTiers::validSlug( $slug ), $slug );
		}
		foreach ( array( 'pa_color', 'pa-color_x', 'Material', '-size', 'size-', '', 'two words', str_repeat( 'a', 101 ) ) as $slug ) {
			$this->assertFalse( AttributeTiers::validSlug( $slug ), $slug );
		}
	}

	public function testALinkedFilterIsStillATier2Row(): void {
		$this->assertFalse( AttributeTiers::linked( 0 ) );
		$linked = new Attribute( 7, 'size', 'Size', array(), MultiSelectAttributeType::NAME, '', true, 3, 0, 1 );

		$this->assertTrue( $linked->linked(), 'It mirrors WooCommerce attribute 3 without being its taxonomy.' );
		$this->assertTrue( $linked->type()->multiple() );
	}

	public function testCoreOffersFourTypesAndNoFreeText(): void {
		$this->assertSame( array( 'select', 'multiselect', 'number', 'boolean' ), AttributeTypes::names() );
		$this->assertNull( AttributeTypes::of( 'text' ) );

		$yes_no = AttributeTypes::of( 'boolean' );
		$this->assertNotNull( $yes_no );
		$this->assertSame( array( 'yes', 'no' ), array_column( $yes_no->fixedValues(), 'slug' ) );
		$this->assertFalse( $yes_no->open(), 'Its two values are all it has.' );
		$number = AttributeTypes::of( 'number' );
		$this->assertNotNull( $number );
		$this->assertFalse( $number->hasValues() );
		$this->assertTrue( ( new SelectAttributeType() )->open(), 'Vendors may add to a select (CTL-38).' );
	}

	public function testAnUnknownTypeReadsAsASelect(): void {
		$this->assertSame( 'select', ( new Attribute( 1, 'x', 'X', array(), 'dates', '', true, 0, 0, 1 ) )->type()->name() );
	}
}
