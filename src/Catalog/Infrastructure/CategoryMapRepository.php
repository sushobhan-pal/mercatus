<?php
/**
 * The category attribute maps table (DATA-2, CAT-3, CTL-33).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use DateTimeImmutable;
use Mercatus\Core\Catalog\Domain\Attribute;
use Mercatus\Core\Catalog\Domain\CategoryPath;
use Mercatus\Core\Infrastructure\Database\PreparesQueries;
use Mercatus\Core\Infrastructure\Outbox\EventPayloadSerializer;
use wpdb;

/**
 * Maps sit on original categories, with their path, so a branch's maps are a prefix and a moved branch takes
 * its maps along. Maps are few, a few dozen per top-level branch, so a category's schema is one join on path
 * prefixes.
 */
final class CategoryMapRepository {

	use PreparesQueries;

	/**
	 * Creates the repository.
	 *
	 * @param wpdb $db WordPress database.
	 */
	public function __construct( private wpdb $db ) {}

	/**
	 * A category's own map, in order, with each attribute's name and type.
	 *
	 * @param int $category_id Original category.
	 * @return list<array{attribute_id: int, name: string, type: string, is_required: bool, sort_order: int}>
	 */
	public function forCategory( int $category_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own tables.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT m.attribute_id, a.name, a.type, m.is_required, m.sort_order FROM %i m JOIN %i a ON a.id = m.attribute_id WHERE m.category_id = %d ORDER BY m.sort_order, m.attribute_id', $this->table(), $this->db->prefix . 'mercatus_attributes', $category_id ), ARRAY_A );

		return array_map(
			static fn( array $row ): array => array(
				'attribute_id' => (int) $row['attribute_id'],
				'name'         => (string) $row['name'],
				'type'         => (string) $row['type'],
				'is_required'  => '1' === (string) $row['is_required'],
				'sort_order'   => (int) $row['sort_order'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Replaces a category's map.
	 *
	 * @param int                                                                $category_id Original category.
	 * @param string                                                             $path        Its path.
	 * @param list<array{attribute_id: int, is_required: bool, sort_order: int}> $entries     The whole map.
	 * @param DateTimeImmutable                                                  $now         Current time.
	 */
	public function replace( int $category_id, string $path, array $entries, DateTimeImmutable $now ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE category_id = %d', $this->table(), $category_id ) );
		$time = EventPayloadSerializer::format( $now );
		foreach ( $entries as $entry ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
			$this->db->query( self::prepared( $this->db, 'INSERT INTO %i (category_id, category_path, attribute_id, is_required, sort_order, created_at) VALUES (%d, %s, %d, %d, %d, %s)', $this->table(), $category_id, $path, $entry['attribute_id'], (int) $entry['is_required'], $entry['sort_order'], $time ) );
		}
	}

	/**
	 * A category's schema in one query: its row, and every map on its path with the mapped attribute. A
	 * translated category shares its original's path, so it shares its schema.
	 *
	 * @param int $category_id Category, in any language.
	 * @return array{category_id: int, version: int, maps: list<array{attribute: Attribute, is_required: bool, sort_order: int, depth: int}>}|null Null when it's no category.
	 */
	public function schemaRows( int $category_id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own tables.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT c.category_id AS category, c.version AS category_version, m.category_path AS map_path, m.is_required, m.sort_order AS map_sort, a.id, a.slug, a.name, a.i18n, a.type, a.unit, a.is_filterable, a.woo_attribute_id, a.sort_order, a.version FROM %i c LEFT JOIN %i m ON c.path LIKE CONCAT(m.category_path, %s) LEFT JOIN %i a ON a.id = m.attribute_id WHERE c.category_id = %d', $this->db->prefix . 'mercatus_categories', $this->table(), '%', $this->db->prefix . 'mercatus_attributes', $category_id ), ARRAY_A );
		if ( ! is_array( $rows ) || array() === $rows ) {
			return null;
		}
		$maps = array();
		foreach ( $rows as $row ) {
			if ( null === $row['id'] ) {
				continue;
			}
			$maps[] = array(
				'attribute'   => Attribute::fromArray( $row ),
				'is_required' => '1' === (string) $row['is_required'],
				'sort_order'  => (int) $row['map_sort'],
				'depth'       => CategoryPath::depth( (string) $row['map_path'] ),
			);
		}

		return array(
			'category_id' => (int) $rows[0]['category'],
			'version'     => (int) $rows[0]['category_version'],
			'maps'        => $maps,
		);
	}

	/**
	 * The maps on several categories' paths, with their attributes: the schema of a product in all of them.
	 *
	 * @param list<int> $category_ids Categories, in any language.
	 * @return list<array{attribute: Attribute, is_required: bool}>
	 */
	public function forCategories( array $category_ids ): array {
		if ( array() === $category_ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs appended after preparing.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT DISTINCT m.attribute_id, m.is_required, a.id, a.slug, a.name, a.i18n, a.type, a.unit, a.is_filterable, a.woo_attribute_id, a.sort_order, a.version FROM %i c JOIN %i m ON c.path LIKE CONCAT(m.category_path, %s) JOIN %i a ON a.id = m.attribute_id WHERE c.category_id IN (', $this->db->prefix . 'mercatus_categories', $this->table(), '%', $this->db->prefix . 'mercatus_attributes' ) . self::idList( $category_ids ) . ')', ARRAY_A );

		return array_map(
			static fn( array $row ): array => array(
				'attribute'   => Attribute::fromArray( $row ),
				'is_required' => '1' === (string) $row['is_required'],
			),
			$rows
		);
	}

	/**
	 * Takes a moved branch's maps along.
	 *
	 * @param string $from The branch's old path.
	 * @param string $to   Its new path.
	 */
	public function moveBranch( string $from, string $to ): void {
		if ( $from === $to ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$this->db->query( self::prepared( $this->db, 'UPDATE %i SET category_path = CONCAT(%s, SUBSTRING(category_path, %d)) WHERE category_path LIKE %s', $this->table(), $to, strlen( $from ) + 1, $this->db->esc_like( $from ) . '%' ) );
	}

	/**
	 * After a full sync: every map takes its category's path, and maps on categories that are gone go.
	 */
	public function repath(): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own tables.
		$this->db->query( self::prepared( $this->db, 'UPDATE %i m JOIN %i c ON c.category_id = m.category_id SET m.category_path = c.path WHERE m.category_path <> c.path', $this->table(), $this->db->prefix . 'mercatus_categories' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own tables.
		$this->db->query( self::prepared( $this->db, 'DELETE m FROM %i m LEFT JOIN %i c ON c.category_id = m.category_id WHERE c.category_id IS NULL', $this->table(), $this->db->prefix . 'mercatus_categories' ) );
	}

	/**
	 * Forgets a deleted category's map.
	 *
	 * @param int $category_id Category.
	 */
	public function forgetCategory( int $category_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE category_id = %d', $this->table(), $category_id ) );
	}

	/**
	 * Removes an attribute from every map.
	 *
	 * @param int $attribute_id Attribute.
	 */
	public function forgetAttribute( int $attribute_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE attribute_id = %d', $this->table(), $attribute_id ) );
	}

	/**
	 * The table.
	 */
	private function table(): string {
		return $this->db->prefix . 'mercatus_category_attribute_maps';
	}
}
