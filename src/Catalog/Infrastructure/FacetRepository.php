<?php
/**
 * The facet index (DATA-2, CAT-4, CTL-32).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Infrastructure\Database\PreparesQueries;
use wpdb;

/**
 * One row per product, attribute value and location, in every state but deleted, with whether buyers may buy
 * the product there. A product's categories are rows of the reserved attribute 0, one for each category on
 * the path of each of its categories; a number's row has value 0 and the number.
 */
final class FacetRepository {

	use PreparesQueries;

	/**
	 * The attribute a product's categories are rows of.
	 */
	public const CATEGORY = 0;

	private const COLUMNS = 'catalog_product_id, attribute_id, value_id, numeric_value, location_id, is_purchasable';

	/**
	 * Creates the repository.
	 *
	 * @param wpdb $db WordPress database.
	 */
	public function __construct( private wpdb $db ) {}

	/**
	 * The key a row is stored under in a product's set.
	 *
	 * @param int $attribute_id Attribute, or 0 for a category.
	 * @param int $value_id     Value or category, or 0 for a number.
	 * @param int $location_id  Location.
	 */
	public static function key( int $attribute_id, int $value_id, int $location_id ): string {
		return $attribute_id . ':' . $value_id . ':' . $location_id;
	}

	/**
	 * A product's rows by key, as strings, as the projection runner compares them.
	 *
	 * @param int $catalog_product_id Catalog product.
	 * @return array<string, array<string, string|null>>
	 */
	public function rows( int $catalog_product_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$rows  = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::COLUMNS . ' FROM %i WHERE catalog_product_id = %d', $this->table(), $catalog_product_id ), ARRAY_A );
		$keyed = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$keyed[ self::key( (int) $row['attribute_id'], (int) $row['value_id'], (int) $row['location_id'] ) ] = array_map( static fn( mixed $value ): ?string => null === $value ? null : (string) $value, $row );
		}

		return $keyed;
	}

	/**
	 * Writes a product's changed rows and deletes the ones that went, in two statements.
	 *
	 * @param int                                       $catalog_product_id Catalog product.
	 * @param array<string, array<string, string|null>> $upserts            Rows by key.
	 * @param list<string>                              $deletes            Keys.
	 * @param string                                    $time               Current time, for the database.
	 */
	public function write( int $catalog_product_id, array $upserts, array $deletes, string $time ): void {
		$keys = array_merge( array_keys( $upserts ), $deletes );
		if ( array() === $keys ) {
			return;
		}
		$tuples = array();
		foreach ( $keys as $key ) {
			$parts    = array_map( 'intval', explode( ':', (string) $key ) );
			$tuples[] = '(' . implode( ',', array_pad( $parts, 3, 0 ) ) . ')';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer tuples appended after preparing.
		$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE catalog_product_id = %d AND (attribute_id, value_id, location_id) IN (', $this->table(), $catalog_product_id ) . implode( ',', $tuples ) . ')' );
		if ( array() === $upserts ) {
			return;
		}
		$values = array();
		foreach ( $upserts as $row ) {
			$values[] = self::prepared( $this->db, '(%d, %d, %d, ' . ( null === $row['numeric_value'] ? 'NULL' : '%s' ) . ', %d, %d, %s)', ...array_values( array_filter( array( (int) $row['catalog_product_id'], (int) $row['attribute_id'], (int) $row['value_id'], $row['numeric_value'], (int) $row['location_id'], (int) $row['is_purchasable'], $time ), static fn( mixed $value ): bool => null !== $value ) ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- each row prepared above.
		$this->db->query( self::prepared( $this->db, 'INSERT INTO %i (' . self::COLUMNS . ', updated_at) VALUES ', $this->table() ) . implode( ',', $values ) );
	}

	/**
	 * Products with a row of an attribute, or of one of its values, after a product, in batches.
	 *
	 * @param int $attribute_id Attribute, or 0 for a category.
	 * @param int $value_id     Value or category, or 0 for any of the attribute's.
	 * @param int $after        The last product of the batch before, or 0.
	 * @param int $limit        Most products.
	 * @return list<int>
	 */
	public function productsWith( int $attribute_id, int $value_id, int $after, int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$ids = 0 === $value_id ? $this->db->get_col( self::prepared( $this->db, 'SELECT DISTINCT catalog_product_id FROM %i WHERE attribute_id = %d AND catalog_product_id > %d ORDER BY catalog_product_id LIMIT %d', $this->table(), $attribute_id, $after, $limit ) ) : $this->db->get_col( self::prepared( $this->db, 'SELECT DISTINCT catalog_product_id FROM %i WHERE attribute_id = %d AND value_id = %d AND catalog_product_id > %d ORDER BY catalog_product_id LIMIT %d', $this->table(), $attribute_id, $value_id, $after, $limit ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * Forgets products' rows.
	 *
	 * @param list<int> $catalog_product_ids Catalog products.
	 */
	public function remove( array $catalog_product_ids ): void {
		if ( array() !== $catalog_product_ids ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs appended after preparing.
			$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE catalog_product_id IN (', $this->table() ) . self::idList( $catalog_product_ids ) . ')' );
		}
	}

	/**
	 * The table.
	 */
	public function table(): string {
		return $this->db->prefix . 'mercatus_catalog_facets';
	}
}
