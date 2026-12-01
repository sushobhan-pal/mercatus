<?php
/**
 * Rebuilds the products a change to values, attributes or categories touched, in batches (CTL-30, CTL-36).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Shared\Clock\Clock;
use Mercatus\Core\Shared\Events\EventLane;
use Mercatus\Core\Shared\Events\EventPublisher;
use Mercatus\Core\Shared\Persistence\TransactionRunner;

/**
 * A merged or deleted value, a deleted attribute or a moved category leaves products' facet rows behind, and
 * those rows are the list of products to rebuild: each one's version moves on (CTL-7) and its rows are rebuilt,
 * a batch of 100 at a time on the bulk lane, coalesced per value. A rebuilt product no longer has the stale row,
 * or still has it under the same category, so the walk goes by product ID.
 */
final class FacetWalk {

	public const BATCH = 100;

	/**
	 * Creates the walk.
	 *
	 * @param FacetRepository   $facets       The facet index.
	 * @param ProductRepository $products     Catalog products.
	 * @param CatalogProjection $projection   Products' rows.
	 * @param TransactionRunner $transactions Transactions.
	 * @param EventPublisher    $events       Events.
	 * @param Clock             $clock        Clock.
	 * @param CachePort         $cache        Cache.
	 */
	public function __construct(
		private FacetRepository $facets,
		private ProductRepository $products,
		private CatalogProjection $projection,
		private TransactionRunner $transactions,
		private EventPublisher $events,
		private Clock $clock,
		private CachePort $cache,
	) {}

	/**
	 * Queues a walk over the products with a facet row.
	 *
	 * @param int $attribute_id Attribute, or 0 for a category.
	 * @param int $value_id     Value or category, or 0 for any of the attribute's.
	 */
	public function queue( int $attribute_id, int $value_id ): void {
		$this->next( $attribute_id, $value_id, 0 );
	}

	/**
	 * Rebuilds one batch and queues the next.
	 *
	 * @param int $attribute_id Attribute, or 0 for a category.
	 * @param int $value_id     Value or category, or 0 for any.
	 * @param int $after        The last product of the batch before.
	 */
	public function batch( int $attribute_id, int $value_id, int $after ): void {
		$batch = $this->facets->productsWith( $attribute_id, $value_id, $after, self::BATCH );
		foreach ( $batch as $product_id ) {
			$this->transactions->run(
				function () use ( $product_id ): void {
					$this->products->bump( $product_id, $this->clock->now() );
					$this->projection->rebuild( $product_id, false );
				}
			);
			$this->cache->bumpRevision( AvailabilityProjector::productScope( $product_id ) );
		}
		$this->projection->settle();
		$last = end( $batch );
		if ( self::BATCH === count( $batch ) && false !== $last ) {
			$this->next( $attribute_id, $value_id, $last );
		}
	}

	/**
	 * Queues a batch.
	 *
	 * @param int $attribute_id Attribute.
	 * @param int $value_id     Value, or 0.
	 * @param int $after        Product to start after.
	 */
	private function next( int $attribute_id, int $value_id, int $after ): void {
		$this->transactions->run(
			fn() => $this->events->publish(
				'catalog.facets.walk',
				'attribute',
				$attribute_id,
				0,
				array(
					'attribute_id' => $attribute_id,
					'value_id'     => $value_id,
					'after'        => $after,
				),
				1,
				EventLane::Bulk,
				'facets_walk:' . $attribute_id . ':' . $value_id
			)
		);
	}
}
