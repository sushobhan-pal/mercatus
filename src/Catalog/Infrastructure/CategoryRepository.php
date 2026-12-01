<?php
/**
 * The category index table (DATA-2, CAT-3, CTL-30).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use DateTimeImmutable;
use Mercatus\Core\Catalog\Domain\CategoryPath;
use Mercatus\Core\Infrastructure\Database\PreparesQueries;
use Mercatus\Core\Infrastructure\Outbox\EventPayloadSerializer;
use Mercatus\Core\Shared\Http\ListRequest;
use wpdb;

/**
 * One row per WooCommerce product category, in every language. A row's version moves on whenever the row or
 * its category's attribute map changes (CTL-33).
 *
 * @phpstan-type CategoryRow array{category_id: int, original_id: int, language: string, parent_id: int, path: string, depth: int, is_leaf: bool, sort_order: int, name: string, slug: string, version: int}
 */
final class CategoryRepository {

	use PreparesQueries;

	private const COLUMNS = 'category_id, original_id, language, parent_id, path, depth, is_leaf, sort_order, name, slug, version';

	/**
	 * The columns a sync compares; the rest are derived or bookkeeping.
	 */
	private const COMPARED = array( 'original_id', 'language', 'parent_id', 'path', 'depth', 'is_leaf', 'sort_order', 'name', 'slug' );

	/**
	 * Creates the repository.
	 *
	 * @param wpdb $db WordPress database.
	 */
	public function __construct( private wpdb $db ) {}

	/**
	 * Every row, by category.
	 *
	 * @return array<int, CategoryRow>
	 */
	public function all(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::COLUMNS . ' FROM %i', $this->table() ), ARRAY_A );

		return $this->keyed( $rows );
	}

	/**
	 * Some categories' rows, by category.
	 *
	 * @param list<int> $ids Categories.
	 * @return array<int, CategoryRow>
	 */
	public function byIds( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs; prepared by the helper.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::COLUMNS . ' FROM %i WHERE category_id IN (', $this->table() ) . self::idList( $ids ) . ')', ARRAY_A );

		return $this->keyed( $rows );
	}

	/**
	 * Every category on the paths of these, as originals: the categories themselves and their ancestors. A
	 * category the index doesn't know yet stands for itself.
	 *
	 * @param list<int> $category_ids Categories, in any language.
	 * @return list<int>
	 */
	public function ancestorsOf( array $category_ids ): array {
		$rows      = $this->byIds( $category_ids );
		$ancestors = array();
		foreach ( $category_ids as $id ) {
			foreach ( isset( $rows[ $id ] ) ? CategoryPath::ids( $rows[ $id ]['path'] ) : array( $id ) as $ancestor ) {
				$ancestors[ $ancestor ] = true;
			}
		}

		return array_keys( $ancestors );
	}

	/**
	 * Every language's rows of some original categories.
	 *
	 * @param list<int> $original_ids Originals.
	 * @return array<int, CategoryRow>
	 */
	public function byOriginals( array $original_ids ): array {
		if ( array() === $original_ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs; prepared by the helper.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::COLUMNS . ' FROM %i WHERE original_id IN (', $this->table() ) . self::idList( $original_ids ) . ')', ARRAY_A );

		return $this->keyed( $rows );
	}

	/**
	 * A language's translated categories, by their originals (CTL-47).
	 *
	 * @param string $language Language.
	 * @return array<int, int> Category in that language, by original.
	 */
	public function translationsIn( string $language ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT original_id, category_id FROM %i WHERE language = %s AND category_id <> original_id', $this->table(), $language ), ARRAY_A );
		$map  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$map[ (int) $row['original_id'] ] = (int) $row['category_id'];
		}

		return $map;
	}

	/**
	 * The translation of a category into a language, by its original.
	 *
	 * @param int    $original_id The category in the site's default language, or itself.
	 * @param string $language    Language.
	 */
	public function inLanguage( int $original_id, string $language ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$id = $this->db->get_var( self::prepared( $this->db, 'SELECT category_id FROM %i WHERE original_id = %d AND language = %s ORDER BY category_id LIMIT 1', $this->table(), $original_id, $language ) );

		return is_numeric( $id ) ? (int) $id : null;
	}

	/**
	 * One level of the tree in a language, by name, after a cursor. Rows with no language show in every one.
	 *
	 * @param int         $parent_id Parent category, 0 for the top level.
	 * @param string      $language  Language, or '' without a multilingual plugin.
	 * @param string      $search    Text the name contains, or ''.
	 * @param ListRequest $request   Page.
	 * @return list<CategoryRow>
	 */
	public function children( int $parent_id, string $language, string $search, ListRequest $request ): array {
		$where  = "parent_id = %d AND language IN (%s, '')";
		$values = array( $parent_id, $language );
		if ( '' !== $search ) {
			$where   .= ' AND name LIKE %s';
			$values[] = '%' . $this->db->esc_like( $search ) . '%';
		}
		if ( null !== $request->afterId ) {
			$where   .= ' AND ( name > %s OR ( name = %s AND category_id > %d ) )';
			$values[] = (string) $request->afterValue;
			$values[] = (string) $request->afterValue;
			$values[] = $request->afterId;
		}
		$values[] = $request->perPage + 1;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL from allow-listed parts; prepared by the helper.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::COLUMNS . " FROM %i WHERE {$where} ORDER BY name ASC, category_id ASC LIMIT %d", $this->table(), ...$values ), ARRAY_A );

		return array_values( $this->keyed( $rows ) );
	}

	/**
	 * Writes the rows that differ from what's stored, and deletes the categories that are gone; each changed
	 * row's version moves on. Returns how many rows changed.
	 *
	 * @param array<int, CategoryRow> $rows     The rows as they should be, by category.
	 * @param array<int, CategoryRow> $existing What's stored, by category.
	 * @param list<int>               $gone     Categories to delete.
	 * @param DateTimeImmutable       $now      Current time.
	 */
	public function save( array $rows, array $existing, array $gone, DateTimeImmutable $now ): int {
		$time    = EventPayloadSerializer::format( $now );
		$changed = 0;
		foreach ( $rows as $id => $row ) {
			$old = $existing[ $id ] ?? null;
			if ( null !== $old && ! self::differs( $old, $row ) ) {
				continue;
			}
			++$changed;
			if ( null === $old ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
				$this->db->query( self::prepared( $this->db, 'INSERT INTO %i (category_id, original_id, language, parent_id, path, depth, is_leaf, sort_order, name, slug, updated_at) VALUES (%d, %d, %s, %d, %s, %d, %d, %d, %s, %s, %s) ON DUPLICATE KEY UPDATE original_id = %d, language = %s, parent_id = %d, path = %s, depth = %d, is_leaf = %d, sort_order = %d, name = %s, slug = %s, updated_at = %s, version = version + 1', $this->table(), $id, $row['original_id'], $row['language'], $row['parent_id'], $row['path'], $row['depth'], (int) $row['is_leaf'], $row['sort_order'], $row['name'], $row['slug'], $time, $row['original_id'], $row['language'], $row['parent_id'], $row['path'], $row['depth'], (int) $row['is_leaf'], $row['sort_order'], $row['name'], $row['slug'], $time ) );
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
			$this->db->query( self::prepared( $this->db, 'UPDATE %i SET original_id = %d, language = %s, parent_id = %d, path = %s, depth = %d, is_leaf = %d, sort_order = %d, name = %s, slug = %s, updated_at = %s, version = version + 1 WHERE category_id = %d', $this->table(), $row['original_id'], $row['language'], $row['parent_id'], $row['path'], $row['depth'], (int) $row['is_leaf'], $row['sort_order'], $row['name'], $row['slug'], $time, $id ) );
		}
		if ( array() !== $gone ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs; prepared by the helper.
			$changed += (int) $this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE category_id IN (', $this->table() ) . self::idList( $gone ) . ')' );
		}

		return $changed;
	}

	/**
	 * Moves a branch: every path under the old one gets the new one in its place, in one statement, the
	 * branch's translations included, since paths hold original categories (CTL-30).
	 *
	 * @param string            $from  The branch's old path.
	 * @param string            $to    Its new path.
	 * @param int               $delta How many levels it moved down; negative for up.
	 * @param DateTimeImmutable $now   Current time.
	 */
	public function moveBranch( string $from, string $to, int $delta, DateTimeImmutable $now ): int {
		if ( $from === $to ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$moved = $this->db->query( self::prepared( $this->db, 'UPDATE %i SET path = CONCAT(%s, SUBSTRING(path, %d)), depth = depth + %d, updated_at = %s, version = version + 1 WHERE path LIKE %s', $this->table(), $to, strlen( $from ) + 1, $delta, EventPayloadSerializer::format( $now ), $this->db->esc_like( $from ) . '%' ) );

		return (int) $moved;
	}

	/**
	 * The categories whose parent is one of these.
	 *
	 * @param list<int> $parent_ids Parents.
	 * @return list<int>
	 */
	public function childIds( array $parent_ids ): array {
		if ( array() === $parent_ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs; prepared by the helper.
		$ids = $this->db->get_col( self::prepared( $this->db, 'SELECT category_id FROM %i WHERE parent_id IN (', $this->table() ) . self::idList( $parent_ids ) . ')' );

		return array_map( 'intval', $ids );
	}

	/**
	 * Sets these categories' leaf flags from whether any category names them as its parent.
	 *
	 * @param list<int>         $ids Categories.
	 * @param DateTimeImmutable $now Current time.
	 */
	public function refreshLeaves( array $ids, DateTimeImmutable $now ): void {
		$ids = array_values( array_filter( array_unique( $ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return;
		}
		$parents = array_flip( array_map( 'intval', $this->db->get_col( self::prepared( $this->db, 'SELECT DISTINCT parent_id FROM %i WHERE parent_id IN (', $this->table() ) . self::idList( $ids ) . ')' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs; prepared by the helper.
		foreach ( $ids as $id ) {
			$leaf = isset( $parents[ $id ] ) ? 0 : 1;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
			$this->db->query( self::prepared( $this->db, 'UPDATE %i SET is_leaf = %d, updated_at = %s, version = version + 1 WHERE category_id = %d AND is_leaf <> %d', $this->table(), $leaf, EventPayloadSerializer::format( $now ), $id, $leaf ) );
		}
	}

	/**
	 * Bumps a category's version, as its attribute map changes (CTL-33), if it's still at the expected one.
	 *
	 * @param int               $id       Category.
	 * @param int|null          $expected Expected version, or null for any.
	 * @param DateTimeImmutable $now      Current time.
	 */
	public function bump( int $id, ?int $expected, DateTimeImmutable $now ): bool {
		$time = EventPayloadSerializer::format( $now );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$updated = null === $expected ? $this->db->query( self::prepared( $this->db, 'UPDATE %i SET updated_at = %s, version = version + 1 WHERE category_id = %d', $this->table(), $time, $id ) ) : $this->db->query( self::prepared( $this->db, 'UPDATE %i SET updated_at = %s, version = version + 1 WHERE category_id = %d AND version = %d', $this->table(), $time, $id, $expected ) );

		return 1 === $updated;
	}

	/**
	 * Whether a stored row differs from what it should be.
	 *
	 * @param CategoryRow $old Stored.
	 * @param CategoryRow $wanted Wanted.
	 */
	private static function differs( array $old, array $wanted ): bool {
		foreach ( self::COMPARED as $column ) {
			if ( $old[ $column ] !== $wanted[ $column ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Typed rows by category.
	 *
	 * @param mixed $rows Database rows.
	 * @return array<int, CategoryRow>
	 */
	private function keyed( mixed $rows ): array {
		$keyed = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id           = (int) $row['category_id'];
			$keyed[ $id ] = array(
				'category_id' => $id,
				'original_id' => (int) $row['original_id'],
				'language'    => (string) $row['language'],
				'parent_id'   => (int) $row['parent_id'],
				'path'        => (string) $row['path'],
				'depth'       => (int) $row['depth'],
				'is_leaf'     => '1' === (string) $row['is_leaf'],
				'sort_order'  => (int) $row['sort_order'],
				'name'        => (string) $row['name'],
				'slug'        => (string) $row['slug'],
				'version'     => (int) $row['version'],
			);
		}

		return $keyed;
	}

	/**
	 * The table.
	 */
	private function table(): string {
		return $this->db->prefix . 'mercatus_categories';
	}
}
