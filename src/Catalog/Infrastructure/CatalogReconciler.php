<?php
/**
 * The nightly reconciler (ARCH-12, CTL-8, CTL-12, CTL-23).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use DateTimeInterface;
use Mercatus\Core\Catalog\Domain\Product;
use Mercatus\Core\Shared\Audit\AuditLog;
use Mercatus\Core\Shared\Clock\Clock;
use Mercatus\Core\Shared\Events\EventLane;
use Mercatus\Core\Shared\Events\EventPublisher;
use Mercatus\Core\Shared\Persistence\TransactionRunner;
use Mercatus\Core\Shared\Projection\ProjectionRunner;

/**
 * Two walks in batches by ID on the bulk lane. The first goes through every catalog product: one whose
 * WooCommerce product is gone is marked `deleted`; otherwise what the hooks missed is adopted (CTL-11) and the
 * rows are rebuilt, which repairs any that drifted. The second goes through WooCommerce's products the catalog
 * doesn't know: one Mercatus started but never recorded is moved to the trash once it's old enough not to be a
 * create still running (CTL-8), and any other becomes the marketplace's (CTL-23). The same walk adopts the
 * marketplace's products when Mercatus is activated. What the last run found is kept for the health check.
 */
final class CatalogReconciler {

	public const HOOK = 'mercatus_catalog_reconcile';

	public const REPORT = 'mercatus_catalog_reconcile';

	public const BATCH = 100;

	/**
	 * How old an unrecorded Mercatus product must be before it's trashed, in seconds.
	 */
	private const UNFINISHED_AFTER = 600;

	/**
	 * Creates the reconciler.
	 *
	 * @param ProductRepository     $products     Catalog products.
	 * @param OutsideEdits          $edits        Adopting what WooCommerce holds.
	 * @param WooCatalog            $woo          WooCommerce.
	 * @param AvailabilityProjector $projector    The projection.
	 * @param ProjectionRunner      $runner       The projection runner.
	 * @param TransactionRunner     $transactions Transactions.
	 * @param EventPublisher        $events       Events.
	 * @param AuditLog              $audit        Audit log.
	 * @param Clock                 $clock        Clock.
	 */
	public function __construct(
		private ProductRepository $products,
		private OutsideEdits $edits,
		private WooCatalog $woo,
		private AvailabilityProjector $projector,
		private ProjectionRunner $runner,
		private TransactionRunner $transactions,
		private EventPublisher $events,
		private AuditLog $audit,
		private Clock $clock,
	) {}

	/**
	 * Schedules the nightly run once: one Action Scheduler action, as the outbox poller is (G-DB-6).
	 */
	public static function schedule(): void {
		$schedule = static function (): void {
			if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_cron_action' ) && ! as_has_scheduled_action( self::HOOK ) ) {
				as_schedule_cron_action( time(), '0 3 * * *', self::HOOK, array(), 'mercatus', true );
			}
		};
		if ( did_action( 'action_scheduler_init' ) ) {
			$schedule();
		} else {
			add_action( 'action_scheduler_init', $schedule );
		}
	}

	/**
	 * Starts a run.
	 */
	public function start(): void {
		update_option(
			self::REPORT,
			array(
				'started_at'  => $this->clock->now()->format( DateTimeInterface::ATOM ),
				'finished_at' => null,
				'checked'     => 0,
				'adopted'     => 0,
				'repaired'    => 0,
				'deleted'     => 0,
				'trashed'     => 0,
			),
			false
		);
		$this->next( 'products', 0 );
	}

	/**
	 * One batch of a walk, then the next.
	 *
	 * @param string $walk  `products` or `unadopted`.
	 * @param int    $after The last ID already handled: a catalog product's, or a WooCommerce product's.
	 */
	public function batch( string $walk, int $after ): void {
		$report = get_option( self::REPORT );
		$report = is_array( $report ) ? $report : array();
		$count  = static function ( string $key ) use ( &$report ): void {
			$report[ $key ] = (int) ( $report[ $key ] ?? 0 ) + 1;
		};
		if ( 'products' === $walk ) {
			$batch   = $this->products->after( $after, self::BATCH );
			$present = $this->woo->existing( array_map( static fn( Product $product ): int => $product->wooProductId, $batch ) );
			foreach ( $batch as $product ) {
				$count( 'checked' );
				if ( ! isset( $present[ $product->wooProductId ] ) ) {
					$this->edits->markDeleted( $product );
					$count( 'deleted' );
					continue;
				}
				$adopted = $this->edits->adopt( $product->wooProductId, 'reconcile' );
				if ( $this->runner->rebuild( $this->projector, $product->id ) || $adopted ) {
					$count( 'repaired' );
				}
			}
			$last = end( $batch );
			self::BATCH === count( $batch ) && false !== $last ? $this->next( 'products', $last->id ) : $this->next( 'unadopted', 0 );
		} else {
			$ids = $this->products->unadopted( $after, self::BATCH );
			foreach ( $ids as $id ) {
				$count( 'checked' );
				$snapshot = $this->woo->snapshot( $id );
				if ( null === $snapshot ) {
					continue;
				}
				if ( null !== $snapshot['seller'] ) {
					if ( 'trash' !== $snapshot['status'] && $snapshot['created'] < $this->clock->now()->getTimestamp() - self::UNFINISHED_AFTER ) {
						$this->woo->trashUnfinished( $id );
						$this->transactions->run( fn() => $this->audit->record( 'product.unfinished_trashed', 'product', $id ) );
						$count( 'trashed' );
					}
					continue;
				}
				if ( $this->edits->adopt( $id, 'reconcile' ) ) {
					$count( 'adopted' );
				}
			}
			$last = end( $ids );
			if ( self::BATCH === count( $ids ) && false !== $last ) {
				$this->next( 'unadopted', $last );
			} else {
				$report['finished_at'] = $this->clock->now()->format( DateTimeInterface::ATOM );
			}
		}
		update_option( self::REPORT, $report, false );
	}

	/**
	 * Queues a batch, coalesced, so overlapping runs collapse into one.
	 *
	 * @param string $walk  Walk.
	 * @param int    $after Cursor.
	 */
	private function next( string $walk, int $after ): void {
		$this->transactions->run(
			fn() => $this->events->publish(
				'catalog.reconcile.batch',
				'catalog',
				$walk,
				0,
				array(
					'walk'  => $walk,
					'after' => $after,
				),
				1,
				EventLane::Bulk,
				'catalog_reconcile'
			)
		);
	}
}
