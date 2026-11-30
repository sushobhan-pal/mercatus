<?php
/**
 * TEST-3 row 6: materialized category paths, depths, leaves and moves (CAT-3, CTL-30).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Unit\Catalog;

use Mercatus\Core\Catalog\Domain\CategoryPath;
use PHPUnit\Framework\TestCase;

/**
 * Paths are pure string work, so a branch is a prefix and a move is one replacement.
 */
final class MaterializedCategoryPathTest extends TestCase {

	public function testAPathListsTheAncestorsAndTheCategoryTopFirst(): void {
		$this->assertSame( '/12/45/301/', CategoryPath::of( array( 12, 45 ), 301 ) );
		$this->assertSame( '/12/', CategoryPath::of( array(), 12 ) );
		$this->assertSame( array( 12, 45, 301 ), CategoryPath::ids( '/12/45/301/' ) );
		$this->assertSame( 0, CategoryPath::depth( '/12/' ), 'A top-level category has no ancestors.' );
		$this->assertSame( 2, CategoryPath::depth( '/12/45/301/' ) );
	}

	public function testABranchIsAPrefixEndingInASlash(): void {
		$this->assertTrue( CategoryPath::within( '/12/45/301/', '/12/45/' ) );
		$this->assertTrue( CategoryPath::within( '/12/45/', '/12/45/' ), 'A branch includes its own category.' );
		$this->assertFalse( CategoryPath::within( '/12/450/', '/12/45/' ), 'Category 450 isn\'t under category 45.' );
		$this->assertFalse( CategoryPath::within( '/12/', '' ) );
	}

	public function testAMovedBranchKeepsWhatLiesBelowIt(): void {
		$this->assertSame( '/7/45/301/', CategoryPath::moved( '/12/45/301/', '/12/45/', '/7/45/' ) );
		$this->assertSame( '/45/301/', CategoryPath::moved( '/12/45/301/', '/12/45/', '/45/' ), 'Moved up to the top level.' );
		$this->assertSame( '/9/', CategoryPath::moved( '/9/', '/12/45/', '/7/45/' ), 'Outside the branch, nothing changes.' );
	}

	public function testAForestGivesEveryCategoryItsPath(): void {
		$paths = CategoryPath::forest(
			array(
				301 => 45,
				45  => 12,
				12  => 0,
				7   => 0,
			)
		);
		ksort( $paths );

		$this->assertSame(
			array(
				7   => '/7/',
				12  => '/12/',
				45  => '/12/45/',
				301 => '/12/45/301/',
			),
			$paths,
			'A child listed before its parent still finds its path.'
		);
	}

	public function testAnUnknownParentOrALoopStartsAtTheTopLevel(): void {
		$paths = CategoryPath::forest(
			array(
				5 => 99,
				6 => 7,
				7 => 6,
			)
		);

		$this->assertSame( '/5/', $paths[5], 'Its parent isn\'t a category.' );
		$this->assertSame( '/7/', $paths[7], 'A loop is broken where it closes.' );
		$this->assertSame( '/7/6/', $paths[6] );
	}

	public function testALeafIsACategoryNoOtherNamesAsItsParent(): void {
		$this->assertSame(
			array(
				12  => false,
				45  => false,
				301 => true,
				7   => true,
			),
			CategoryPath::leaves(
				array(
					12  => 0,
					45  => 12,
					301 => 45,
					7   => 0,
				)
			)
		);
	}
}
