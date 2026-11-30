<?php
/**
 * What administrators may send for attributes, values and maps (CTL-33, CTL-37, CTL-38).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Unit\Catalog;

use Mercatus\Core\Catalog\Domain\AttributeInput;
use Mercatus\Core\Shared\Errors\DomainError;
use PHPUnit\Framework\TestCase;

/**
 * Refusals name the field.
 */
final class AttributeInputTest extends TestCase {

	public function testCreatingAnAttributeNeedsANameAndAType(): void {
		$this->assertSame(
			array(
				'name' => 'Material',
				'type' => 'select',
			),
			AttributeInput::attribute(
				array(
					'name' => ' Material ',
					'type' => 'select',
				),
				true
			)
		);
		$this->assertRefused( 'name', static fn() => AttributeInput::attribute( array( 'type' => 'select' ), true ) );
		$this->assertRefused( 'type', static fn() => AttributeInput::attribute( array( 'name' => 'Material' ), true ) );
		$this->assertRefused(
			'type',
			static fn() => AttributeInput::attribute(
				array(
					'name' => 'Notes',
					'type' => 'text',
				),
				true
			)
		);
	}

	public function testATypeNeverChanges(): void {
		$this->assertRefused( 'type', static fn() => AttributeInput::attribute( array( 'type' => 'number' ), false ) );
		$this->assertSame( array( 'is_filterable' => false ), AttributeInput::attribute( array( 'is_filterable' => '0' ), false ) );
	}

	public function testAMapNamesEachAttributeOnce(): void {
		$this->assertSame(
			array(
				array(
					'attribute_id' => 4,
					'is_required'  => true,
					'sort_order'   => 0,
				),
				array(
					'attribute_id' => 9,
					'is_required'  => false,
					'sort_order'   => 5,
				),
			),
			AttributeInput::map(
				array(
					array(
						'attribute_id' => 4,
						'is_required'  => true,
					),
					array(
						'attribute_id' => '9',
						'sort_order'   => '5',
					),
				)
			),
			'Form fields arrive as strings.'
		);
		$this->assertRefused( 'attributes', static fn() => AttributeInput::map( array( array( 'attribute_id' => 4 ), array( 'attribute_id' => 4 ) ) ) );
		$this->assertRefused( 'attributes', static fn() => AttributeInput::map( array( array( 'attribute_id' => 0 ) ) ) );
		$this->assertRefused( 'attributes', static fn() => AttributeInput::map( 'all' ) );
	}

	/**
	 * Asserts work is refused for a field.
	 *
	 * @param string   $field Field.
	 * @param callable $work  Work.
	 */
	private function assertRefused( string $field, callable $work ): void {
		try {
			$work();
			$this->fail( 'Expected a refusal for ' . $field );
		} catch ( DomainError $error ) {
			$this->assertSame( array( 'mercatus_attribute_invalid', $field ), array( $error->errorCode, $error->details['field'] ?? null ) );
		}
	}
}
