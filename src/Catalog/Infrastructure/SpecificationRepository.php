<?php
/**
 * The product specifications table: each product's Tier 2 values (DATA-2, CAT-2, CTL-36).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use DateTimeImmutable;
use Mercatus\Core\Infrastructure\Database\PreparesQueries;
use Mercatus\Core\Infrastructure\Outbox\EventPayloadSerializer;
use Mercatus\Core\Shared\Money\Decimal;
use wpdb;

/**
 * One row per catalog product, attribute and value; a number's row has value 0 and the number. One set serves
 * every translation of a product (CTL-25).
 */
final class SpecificationRepository {

	use PreparesQueries;

	/**
	 * Creates the repository.
	 *
	 * @param wpdb $db WordPress database.
	 */
	public function __construct( private wpdb $db ) {}

	/**
	 * A product's values by attribute: value IDs, or a number.
	 *
	 * @param int $catalog_product_id Catalog product.
	 * @return array<int, list<int>|string>
	 */
	public function forProduct( int $catalog_product_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$rows   = $this->db->get_results( self::prepared( $this->db, 'SELECT attribute_id, value_id, numeric_value FROM %i WHERE catalog_product_id = %d ORDER BY attribute_id, id', $this->table(), $catalog_product_id ), ARRAY_A );
		$values = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$attribute_id = (int) $row['attribute_id'];
			if ( null !== $row['numeric_value'] ) {
				$values[ $attribute_id ] = Decimal::of( (string) $row['numeric_value'] )->toString();
				continue;
			}
			$ids                     = $values[ $attribute_id ] ?? array();
			$ids                     = is_array( $ids ) ? $ids : array();
			$ids[]                   = (int) $row['value_id'];
			$values[ $attribute_id ] = $ids;
		}

		return $values;
	}

	/**
	 * Replaces a product's values of some attributes; an attribute set to null loses its values.
	 *
	 * @param int                                $catalog_product_id Catalog product.
	 * @param array<int, list<int>|string|null> $changes            Value IDs or a number, by attribute.
	 * @param DateTimeImmutable                  $now                Current time.
	 */
	public function apply( int $catalog_product_id, array $changes, DateTimeImmutable $now ): void {
		if ( array() === $changes ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs appended after preparing.
		$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE catalog_product_id = %d AND attribute_id IN (', $this->table(), $catalog_product_id ) . self::idList( array_keys( $changes ) ) . ')' );
		$time = EventPayloadSerializer::format( $now );
		foreach ( $changes as $attribute_id => $value ) {
			if ( is_string( $value ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
				$this->db->query( self::prepared( $this->db, 'INSERT INTO %i (catalog_product_id, attribute_id, value_id, numeric_value, updated_at) VALUES (%d, %d, 0, %s, %s)', $this->table(), $catalog_product_id, $attribute_id, $value, $time ) );
				continue;
			}
			foreach ( $value ?? array() as $value_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
				$this->db->query( self::prepared( $this->db, 'INSERT INTO %i (catalog_product_id, attribute_id, value_id, updated_at) VALUES (%d, %d, %d, %s)', $this->table(), $catalog_product_id, $attribute_id, $value_id, $time ) );
			}
		}
	}

	/**
	 * Every product's values of an attribute, or of one of its values, go.
	 *
	 * @param int      $attribute_id Attribute.
	 * @param int|null $value_id     Value, or null for all of them.
	 */
	public function forget( int $attribute_id, ?int $value_id ): void {
		if ( null === $value_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
			$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE attribute_id = %d', $this->table(), $attribute_id ) );

			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE attribute_id = %d AND value_id = %d', $this->table(), $attribute_id, $value_id ) );
	}

	/**
	 * Every product's value moves to another value of the same attribute; a product that already has the
	 * other keeps it once.
	 *
	 * @param int $value_id The value merged away.
	 * @param int $into     The value it becomes.
	 */
	public function merge( int $value_id, int $into ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$this->db->query( self::prepared( $this->db, 'DELETE s FROM %i s JOIN %i t ON t.catalog_product_id = s.catalog_product_id AND t.value_id = %d WHERE s.value_id = %d', $this->table(), $this->table(), $into, $value_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$this->db->query( self::prepared( $this->db, 'UPDATE %i SET value_id = %d WHERE value_id = %d', $this->table(), $into, $value_id ) );
	}

	/**
	 * The table.
	 */
	private function table(): string {
		return $this->db->prefix . 'mercatus_product_specifications';
	}
}
