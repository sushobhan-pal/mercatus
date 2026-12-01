<?php
/**
 * Setting up Tier 2 attributes, values, categories and maps in tests (CTL-33, CTL-37).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

/**
 * Each helper acts as an administrator and then restores the current user.
 */
trait Tier2TestHelpers {

	/**
	 * Creates an attribute and returns its ID.
	 *
	 * @param string               $name   Name.
	 * @param string               $type   Type.
	 * @param list<string>         $values Values to add, in order.
	 * @param array<string, mixed> $extra  More fields.
	 */
	private function tier2( string $name, string $type, array $values = array(), array $extra = array() ): int {
		return $this->asAdmin(
			function () use ( $name, $type, $values, $extra ): int {
				$attribute = $this->data(
					$this->request(
						'POST',
						'/attributes',
						array(
							'name' => $name,
							'type' => $type,
						) + $extra
					),
					201
				);
				foreach ( $values as $order => $value ) {
					$this->data(
						$this->request(
							'POST',
							'/attributes/' . (string) $attribute['id'] . '/values',
							array(
								'name'       => $value,
								'sort_order' => $order,
							)
						),
						201
					);
				}

				return (int) $attribute['id'];
			}
		);
	}

	/**
	 * Replaces a category's map.
	 *
	 * @param int                        $category_id Category.
	 * @param list<array<string, mixed>> $entries     Map.
	 */
	private function mapCategory( int $category_id, array $entries ): void {
		$this->asAdmin(
			function () use ( $category_id, $entries ): void {
				$etag = $this->etag( $this->request( 'GET', '/categories/' . $category_id . '/attributes' ) );
				$this->data( $this->request( 'PUT', '/categories/' . $category_id . '/attributes', array( 'attributes' => $entries ), array( 'If-Match' => $etag ) ), 200 );
			}
		);
	}

	/**
	 * A product category, indexed at once.
	 *
	 * @param string $name      Name.
	 * @param int    $parent_id Parent, or 0.
	 */
	private static function productCategory( string $name, int $parent_id = 0 ): int {
		$term = wp_insert_term( $name, 'product_cat', array( 'parent' => absint( $parent_id ) ) );
		if ( ! is_array( $term ) ) {
			self::fail( 'The category could not be created.' );
		}

		return (int) $term['term_id'];
	}

	/**
	 * Runs work as an administrator.
	 *
	 * @template T
	 * @param callable(): T $work Work.
	 * @return T
	 */
	private function asAdmin( callable $work ): mixed {
		$current = get_current_user_id();
		wp_set_current_user( $this->userAs( 'administrator' ) );
		try {
			return $work();
		} finally {
			wp_set_current_user( $current );
		}
	}
}
