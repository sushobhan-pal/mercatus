<?php
/**
 * Facet counts precomputed per category (CAT-4, CTL-41).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use DateInterval;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Infrastructure\Database\PreparesQueries;
use Mercatus\Core\Infrastructure\Outbox\EventPayloadSerializer;
use Mercatus\Core\Shared\Clock\Clock;
use Mercatus\Core\Shared\Events\EventLane;
use Mercatus\Core\Shared\Events\EventPublisher;
use Mercatus\Core\Shared\Persistence\TransactionRunner;
use wpdb;

/**
 * For each category, and for the whole catalog as category 0, the number of purchasable products in its branch
 * with each attribute value, each number attribute's lowest and highest value, and the branch's own total, which
 * also marks the category as counted. A product whose facets change queues a recount of each of its categories
 * on the bulk lane, a few seconds later and coalesced, so a burst of changes recounts once.
 */
final class FacetCounts {

	use PreparesQueries;

	/**
	 * How long a recount waits for more changes.
	 */
	private const DELAY_SECONDS = 10;

	/**
	 * Creates the counts.
	 *
	 * @param wpdb              $db           WordPress database.
	 * @param TransactionRunner $transactions Transactions.
	 * @param EventPublisher    $events       Events.
	 * @param Clock             $clock        Clock.
	 * @param CachePort         $cache        Cache.
	 */
	public function __construct( private wpdb $db, private TransactionRunner $transactions, private EventPublisher $events, private Clock $clock, private CachePort $cache ) {}

	/**
	 * Queues recounts of categories, the whole catalog included.
	 *
	 * @param list<int> $categories Original categories.
	 */
	public function queue( array $categories ): void {
		$available = $this->clock->now()->add( new DateInterval( 'PT' . self::DELAY_SECONDS . 'S' ) );
		$this->transactions->run(
			function () use ( $categories, $available ): void {
				foreach ( array_unique( array( 0, ...$categories ) ) as $category ) {
					$this->events->publish( 'catalog.facet_counts.refresh', 'category', $category, 0, array( 'category_id' => $category ), 1, EventLane::Bulk, 'facet_counts:' . $category, $available );
				}
			}
		);
	}

	/**
	 * Recounts a category's branch, or the whole catalog for 0.
	 *
	 * @param int $category Original category, or 0.
	 */
	public function refresh( int $category ): void {
		$time = EventPayloadSerializer::format( $this->clock->now() );
		$this->transactions->run(
			function () use ( $category, $time ): void {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
				$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE category_id = %d', $this->table(), $category ) );
				if ( 0 === $category ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own tables.
					$this->db->query( self::prepared( $this->db, 'INSERT INTO %i (category_id, attribute_id, value_id, product_count, min_value, max_value, updated_at) SELECT 0, attribute_id, value_id, COUNT(DISTINCT catalog_product_id), MIN(numeric_value), MAX(numeric_value), %s FROM %i WHERE is_purchasable = 1 AND NOT (attribute_id = 0 AND value_id = 0) GROUP BY attribute_id, value_id', $this->table(), $time, $this->facets() ) );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own tables.
					$this->db->query( self::prepared( $this->db, 'INSERT INTO %i (category_id, attribute_id, value_id, product_count, updated_at) SELECT 0, 0, 0, COUNT(DISTINCT catalog_product_id), %s FROM %i WHERE is_purchasable = 1', $this->table(), $time, $this->facets() ) );

					return;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own tables.
				$this->db->query( self::prepared( $this->db, 'INSERT INTO %i (category_id, attribute_id, value_id, product_count, min_value, max_value, updated_at) SELECT %d, f.attribute_id, f.value_id, COUNT(DISTINCT f.catalog_product_id), MIN(f.numeric_value), MAX(f.numeric_value), %s FROM %i f JOIN %i c ON c.catalog_product_id = f.catalog_product_id AND c.attribute_id = 0 AND c.value_id = %d AND c.is_purchasable = 1 WHERE f.is_purchasable = 1 GROUP BY f.attribute_id, f.value_id', $this->table(), $category, $time, $this->facets(), $this->facets(), $category ) );
				// An empty branch still gets its total, which marks it as counted.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
				$this->db->query( self::prepared( $this->db, 'INSERT IGNORE INTO %i (category_id, attribute_id, value_id, product_count, updated_at) VALUES (%d, 0, %d, 0, %s)', $this->table(), $category, $category, $time ) );
			}
		);
		$this->cache->bumpRevision( CatalogProjection::SEARCH_SCOPE );
	}

	/**
	 * A category's counts, or null when it hasn't been counted yet.
	 *
	 * @param int $category Original category, or 0 for the whole catalog.
	 * @return array{total: int, values: array<int, array<int, int>>, ranges: array<int, array{min: string, max: string}>}|null
	 */
	public function forCategory( int $category ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT attribute_id, value_id, product_count, min_value, max_value FROM %i WHERE category_id = %d', $this->table(), $category ), ARRAY_A );
		if ( ! is_array( $rows ) || array() === $rows ) {
			return null;
		}
		$counts = array(
			'total'  => 0,
			'values' => array(),
			'ranges' => array(),
		);
		foreach ( $rows as $row ) {
			$attribute = (int) $row['attribute_id'];
			$value     = (int) $row['value_id'];
			if ( 0 === $attribute && $value === $category ) {
				// The branch's total, which the categories' counts show too.
				$counts['total'] = (int) $row['product_count'];
				if ( 0 === $category ) {
					continue;
				}
			}
			if ( 0 === $value && null !== $row['min_value'] ) {
				$counts['ranges'][ $attribute ] = array(
					'min' => (string) $row['min_value'],
					'max' => (string) $row['max_value'],
				);
				continue;
			}
			$counts['values'][ $attribute ][ $value ] = (int) $row['product_count'];
		}

		return $counts;
	}

	/**
	 * The counts table.
	 */
	private function table(): string {
		return $this->db->prefix . 'mercatus_catalog_facet_counts';
	}

	/**
	 * The facet index.
	 */
	private function facets(): string {
		return $this->db->prefix . 'mercatus_catalog_facets';
	}
}
