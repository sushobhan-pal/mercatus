<?php
/**
 * A store's products follow it (STO-2, STO-13, CTL-13).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Domain\WooStatus;
use Mercatus\Core\Shared\Errors\DomainError;
use Mercatus\Core\Shared\Events\EventLane;
use Mercatus\Core\Shared\Events\EventPublisher;
use Mercatus\Core\Shared\Persistence\TransactionRunner;
use Mercatus\Core\Shared\Projection\ProjectionRunner;
use Mercatus\Core\Store\Infrastructure\Stores;

/**
 * When a store opens, closes, is suspended or is renamed, its vendor's products get the WooCommerce status
 * CTL-13's table gives them, and their rows and cards are rebuilt: on the bulk lane, in batches by ID,
 * coalesced per vendor, so a newer change restarts the walk. Sales stop before the walk ends, since the
 * purchasability check reads the store itself (`Products::sellable()`).
 */
final class StoreFollowing {

	public const BATCH = 100;

	/**
	 * Creates the service.
	 *
	 * @param ProductRepository     $products     Catalog products.
	 * @param OfferRepository       $offers       Offers.
	 * @param WooCatalog            $woo          WooCommerce.
	 * @param AvailabilityProjector $projector    The projection.
	 * @param ProjectionRunner      $runner       The projection runner.
	 * @param Stores                $stores       Stores.
	 * @param TransactionRunner     $transactions Transactions.
	 * @param EventPublisher        $events       Events.
	 */
	public function __construct(
		private ProductRepository $products,
		private OfferRepository $offers,
		private WooCatalog $woo,
		private AvailabilityProjector $projector,
		private ProjectionRunner $runner,
		private Stores $stores,
		private TransactionRunner $transactions,
		private EventPublisher $events,
	) {}

	/**
	 * A store changed: queues its products' walk.
	 *
	 * @param int $store_id Store.
	 */
	public function queue( int $store_id ): void {
		$pair = $this->stores->byId( $store_id );
		if ( null !== $pair ) {
			$this->next( $pair[0]->vendorId, 0 );
		}
	}

	/**
	 * One batch of the walk, then the next.
	 *
	 * @param int $vendor_id Vendor.
	 * @param int $after     The last catalog product already handled.
	 */
	public function batch( int $vendor_id, int $after ): void {
		$pair  = $this->stores->ofVendor( $vendor_id );
		$open  = null !== $pair && $pair[0]->isListed();
		$batch = $this->products->ofVendor( $vendor_id, $after, self::BATCH );
		foreach ( $batch as $product ) {
			$offer = $this->offers->forProduct( $product->id )[0] ?? null;
			try {
				if ( null !== $offer ) {
					$this->woo->setStatus( $product->wooProductId, WooStatus::for( $product->status, $offer->status, $open ) );
				}
			} catch ( DomainError ) {
				// Its WooCommerce product is gone: the reconciler marks it (CTL-12).
				continue;
			}
			$this->runner->rebuild( $this->projector, $product->id );
		}
		$last = end( $batch );
		if ( self::BATCH === count( $batch ) && false !== $last ) {
			$this->next( $vendor_id, $last->id );
		}
	}

	/**
	 * Queues a batch.
	 *
	 * @param int $vendor_id Vendor.
	 * @param int $after     The last catalog product already handled.
	 */
	private function next( int $vendor_id, int $after ): void {
		$this->transactions->run(
			fn() => $this->events->publish(
				'catalog.store.follow',
				'vendor',
				$vendor_id,
				0,
				array(
					'vendor_id' => $vendor_id,
					'after'     => $after,
				),
				1,
				EventLane::Bulk,
				'catalog_follow:' . $vendor_id
			)
		);
	}
}
