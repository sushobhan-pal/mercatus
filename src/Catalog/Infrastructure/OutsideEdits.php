<?php
/**
 * Changes made in WooCommerce, adopted (ARCH-12, CTL-11, CTL-23).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use DateTimeImmutable;
use Mercatus\Core\Catalog\Domain\Balance;
use Mercatus\Core\Catalog\Domain\Offer;
use Mercatus\Core\Catalog\Domain\OfferVariation;
use Mercatus\Core\Catalog\Domain\Prices;
use Mercatus\Core\Catalog\Domain\Product;
use Mercatus\Core\Catalog\Domain\ProductLifecycle;
use Mercatus\Core\Catalog\Domain\WooStatus;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Contracts\Identity\CurrentActor;
use Mercatus\Core\Shared\Audit\AuditLog;
use Mercatus\Core\Shared\Clock\Clock;
use Mercatus\Core\Shared\Events\EventLane;
use Mercatus\Core\Shared\Events\EventPublisher;
use Mercatus\Core\Shared\Id\Uuid;
use Mercatus\Core\Shared\Money\Decimal;
use Mercatus\Core\Shared\Persistence\TransactionRunner;
use Mercatus\Core\Shared\Projection\ProjectionRunner;
use Mercatus\Core\Store\Infrastructure\Stores;
use Throwable;

/**
 * An administrator's change in wp-admin, another plugin's or WooCommerce's REST API, and WooCommerce reducing
 * stock for an order update the offer and the balances at once, with an audit entry and a movement marked
 * `outside` or `order`; the projection follows on the bulk lane (CTL-9). Status changes are adopted too:
 * publishing approves and publishes, trashing trashes, and taking a published product out of `publish` takes
 * it down. Mercatus then applies the WooCommerce status its own rules give a vendor's product (CTL-13); the
 * marketplace's own products keep the status their administrators chose (CTL-23).
 *
 * While WooCommerce is saving a product, its hooks see it half saved (its type, meta or Mercatus's marker may
 * not be stored yet), so adoption waits for the save to end and then runs once.
 *
 * Mercatus's own writes are never adopted back (`WooCatalog::writing()`). A WooCommerce product no vendor
 * created through Mercatus becomes the marketplace's, on the bulk lane, once a multilingual plugin has had
 * the chance to link it as a translation, which belongs to its original's offer instead (CTL-25); one
 * Mercatus started but never recorded is left to the reconciler (CTL-8, CTL-12).
 */
final class OutsideEdits {

	/**
	 * Why WooCommerce is changing stock now: `order` while it reduces or restores an order's stock.
	 */
	private string $reason = 'outside';

	/**
	 * How many WooCommerce product saves are running now.
	 */
	private int $saving = 0;

	/**
	 * Products and variations to adopt once the running saves end.
	 *
	 * @var array<int, true>
	 */
	private array $pending = array();

	/**
	 * Creates the service.
	 *
	 * @param ProductRepository     $products     Catalog products.
	 * @param OfferRepository       $offers       Offers.
	 * @param InventoryRepository   $inventory    Stock.
	 * @param WooCatalog            $woo          WooCommerce.
	 * @param AvailabilityProjector $projector    The projection.
	 * @param ProjectionRunner      $runner       The projection runner.
	 * @param TransactionRunner     $transactions Transactions.
	 * @param EventPublisher        $events       Events.
	 * @param AuditLog              $audit        Audit log.
	 * @param CurrentActor          $actors       Who made the change.
	 * @param Clock                 $clock        Clock.
	 * @param CachePort             $cache        Cache.
	 * @param Stores                $stores       Stores: whether a vendor's is open, and the marketplace's location.
	 * @param ProductTranslations   $translations Translations, which belong to their original's offer (CTL-25).
	 */
	public function __construct(
		private ProductRepository $products,
		private OfferRepository $offers,
		private InventoryRepository $inventory,
		private WooCatalog $woo,
		private AvailabilityProjector $projector,
		private ProjectionRunner $runner,
		private TransactionRunner $transactions,
		private EventPublisher $events,
		private AuditLog $audit,
		private CurrentActor $actors,
		private Clock $clock,
		private CachePort $cache,
		private Stores $stores,
		private ProductTranslations $translations,
	) {}

	/**
	 * For `woocommerce_can_reduce_order_stock` and `woocommerce_can_restore_order_stock`: when WooCommerce goes
	 * on to change an order's stock, the movements it causes are marked `order`. Passes the answer through.
	 *
	 * @param mixed $can WooCommerce's answer.
	 * @return mixed
	 */
	public function orderStockStarts( mixed $can ): mixed {
		if ( true === $can ) {
			$this->reason = 'order';
		}

		return $can;
	}

	/**
	 * For `woocommerce_reduce_order_stock` and `woocommerce_restore_order_stock`: the order's stock is done.
	 */
	public function orderStockEnds(): void {
		$this->reason = 'outside';
	}

	/**
	 * For `woocommerce_before_product_object_save`: a product or variation save starts.
	 */
	public function saveStarts(): void {
		++$this->saving;
	}

	/**
	 * For `woocommerce_after_product_object_save`: a save ended; once none runs, what it touched is adopted.
	 */
	public function saveEnds(): void {
		$this->saving = max( 0, $this->saving - 1 );
		if ( 0 === $this->saving && array() !== $this->pending ) {
			$pending       = array_keys( $this->pending );
			$this->pending = array();
			foreach ( $pending as $post_id ) {
				$this->adopt( $post_id );
			}
		}
	}

	/**
	 * Adopts what WooCommerce now holds for a product or one of its variations.
	 *
	 * @param int    $post_id Product or variation.
	 * @param string $reason  The movements' reason; '' for `outside`, or `order` during an order's stock change.
	 * @param bool   $now     Whether a product new to the catalog is adopted now rather than on the bulk lane.
	 * @return bool Whether anything changed.
	 */
	public function adopt( int $post_id, string $reason = '', bool $now = false ): bool {
		if ( $this->woo->writing() ) {
			return false;
		}
		if ( $this->saving > 0 ) {
			$this->pending[ $post_id ] = true;

			return false;
		}
		$woo_id   = $post_id > 0 ? $this->woo->parentOf( $post_id ) : 0;
		$snapshot = $woo_id > 0 ? $this->woo->snapshot( $woo_id ) : null;
		if ( null === $snapshot || 'auto-draft' === $snapshot['status'] ) {
			return false;
		}
		$reason  = '' === $reason ? $this->reason : $reason;
		$product = $this->products->byWooId( $woo_id );
		$family  = null === $product ? $this->translations->catalogIdOf( $woo_id ) : 0;
		if ( $family > 0 ) {
			// A translation: its prices and stock are its family's offer's (CTL-25).
			$original = $this->products->byId( $family );

			return null !== $original && Product::DELETED !== $original->status && $this->apply( $original, $this->asOriginal( $woo_id, $original, $snapshot ), $reason, true );
		}
		if ( null === $product ) {
			// A product Mercatus started but never recorded is the reconciler's to finish or trash (CTL-8).
			if ( null !== $snapshot['seller'] || ! in_array( $snapshot['type'], Product::TYPES, true ) ) {
				return false;
			}
			if ( $now || 'reconcile' === $reason ) {
				return $this->adoptMarketplace( $woo_id, $snapshot );
			}
			$this->transactions->run(
				fn() => $this->events->publish( 'catalog.product.adopt', 'product', $woo_id, 0, array( 'product_id' => $woo_id ), 1, EventLane::Bulk, 'adopt:' . $woo_id )
			);

			return false;
		}

		return Product::DELETED !== $product->status && $this->apply( $product, $snapshot, $reason );
	}

	/**
	 * For `before_delete_post`: a product deleted for good is marked `deleted`, so orders can still point at
	 * its offer (CTL-5); a deleted variation leaves its offer.
	 *
	 * @param mixed $post_id Post.
	 */
	public function deleted( mixed $post_id ): void {
		$post_id = (int) $post_id;
		if ( $this->woo->writing() || $post_id <= 0 ) {
			return;
		}
		$type    = get_post_type( $post_id );
		$parent  = $this->woo->parentOf( $post_id );
		$product = $parent > 0 ? $this->products->byWooId( $parent ) : null;
		if ( null === $product || Product::DELETED === $product->status ) {
			return;
		}
		if ( 'product' === $type ) {
			$this->markDeleted( $product );

			return;
		}
		$offer = $this->offers->forProduct( $product->id )[0] ?? null;
		if ( null === $offer ) {
			return;
		}
		foreach ( $this->offers->variations( $offer->id ) as $variation ) {
			if ( $variation->variationId === $post_id && OfferVariation::DELETED !== $variation->status ) {
				$this->transactions->run(
					function () use ( $product, $offer, $variation ): void {
						$now = $this->clock->now();
						$this->offers->saveVariation( $variation->offerId, $variation->variationId, OfferVariation::DELETED, $variation->prices, $now );
						$this->products->bump( $product->id, $now );
						$this->publishUpdated( $product, $offer, array( 'variations' ) );
						$this->refresh( $product );
					}
				);
				$this->changed( $product );
			}
		}
	}

	/**
	 * Marks a product whose WooCommerce product is gone `deleted`, with its offer, and removes its rows.
	 *
	 * @param Product $product Catalog product.
	 */
	public function markDeleted( Product $product ): void {
		$offer = $this->offers->forProduct( $product->id )[0] ?? null;
		$this->transactions->run(
			function () use ( $product, $offer ): void {
				$now = $this->clock->now();
				$this->products->moveTo( $product->id, Product::DELETED, '', $now );
				if ( null !== $offer ) {
					$this->offers->update( $offer->id, Offer::DELETED, $offer->prices, $now );
				}
				$this->events->publish(
					'catalog.product.deleted',
					'product',
					$product->wooProductId,
					$product->version + 1,
					array(
						'product_id' => $product->wooProductId,
						'vendor_id'  => $offer->vendorId ?? $product->ownerVendorId,
					)
				);
				$this->audit->record( 'product.deleted', 'product', $product->wooProductId, array( 'outside' => 'yes' ) );
				$this->runner->rebuild( $this->projector, $product->id, false );
			}
		);
		$this->changed( $product );
	}

	/**
	 * Applies the differences between WooCommerce and a product's rows.
	 *
	 * @param Product                                                                  $product  Catalog product.
	 * @param array{status: string, prices: Prices, stock: array<string, mixed>, variations: array<int, array<string, mixed>>} $snapshot WooCommerce now.
	 * @param string                                                                   $reason   The movements' reason.
	 * @param bool                                                                     $translation Whether WooCommerce's side is a translation, whose status follows its original's.
	 */
	private function apply( Product $product, array $snapshot, string $reason, bool $translation = false ): bool {
		$offer = $this->offers->forProduct( $product->id )[0] ?? null;
		if ( null === $offer ) {
			return false;
		}
		$terms = array();
		foreach ( $this->offers->variations( $offer->id ) as $variation ) {
			$terms[ $variation->variationId ] = $variation;
		}
		$balances                            = $this->inventory->forOffer( $offer->id );
		$location                            = $this->offers->locations( $offer->id )[0] ?? 0;
		list( $next, $offer_status, $event ) = $translation ? array( $product->status, $offer->status, null ) : $this->state( $product, $offer, $snapshot['status'] );
		$prices                              = Product::SIMPLE === $product->type && ! $snapshot['prices']->equals( $offer->prices ) ? $snapshot['prices'] : null;
		$variations                          = array();
		$stock                               = array();
		if ( Product::SIMPLE === $product->type ) {
			$change = self::stockChange( $balances[0] ?? null, $snapshot['stock'], $offer->id, 0, $location );
			if ( null !== $change ) {
				$stock[0] = $change;
			}
		}
		foreach ( Product::VARIABLE === $product->type ? $snapshot['variations'] : array() as $variation_id => $woo ) {
			$status = 'publish' === $woo['status'] ? OfferVariation::ENABLED : OfferVariation::DISABLED;
			$own    = $terms[ $variation_id ] ?? null;
			if ( null === $own || $own->status !== $status || ! $own->prices->equals( $woo['prices'] ) ) {
				$variations[ $variation_id ] = array( $status, $woo['prices'] );
			}
			$change = self::stockChange( $balances[ $variation_id ] ?? null, $woo['stock'], $offer->id, $variation_id, $location );
			if ( null !== $change ) {
				$stock[ $variation_id ] = $change;
			}
		}
		foreach ( Product::VARIABLE === $product->type && ! $translation ? $terms : array() as $variation_id => $own ) {
			if ( ! isset( $snapshot['variations'][ $variation_id ] ) && OfferVariation::DELETED !== $own->status ) {
				$variations[ $variation_id ] = array( OfferVariation::DELETED, $own->prices );
			}
		}
		$moved   = $next !== $product->status || $offer_status !== $offer->status;
		$changed = $moved || null !== $prices || array() !== $variations || array() !== $stock;
		if ( $changed ) {
			$this->transactions->run(
				function () use ( $product, $offer, $next, $offer_status, $event, $prices, $variations, $stock, $moved, $reason ): void {
					$now = $this->clock->now();
					if ( $moved ) {
						$this->products->moveTo( $product->id, $next, Product::TAKEN_DOWN === $next ? '' : $product->statusReason, $now );
					} else {
						$this->products->bump( $product->id, $now );
					}
					if ( null !== $prices || $offer_status !== $offer->status ) {
						$this->offers->update( $offer->id, $offer_status, $prices ?? $offer->prices, $now );
					}
					$all = array( $prices ?? $offer->prices );
					foreach ( $variations as $variation_id => list( $status, $variation_prices ) ) {
						$this->offers->saveVariation( $offer->id, $variation_id, $status, $variation_prices, $now );
						$all[] = $variation_prices;
					}
					foreach ( $stock as list( $old, $new ) ) {
						$this->record( $old, $new, $reason, $now );
					}
					if ( $moved && null !== $event ) {
						$this->events->publish(
							$event,
							'product',
							$product->wooProductId,
							$product->version + 1,
							array(
								'product_id' => $product->wooProductId,
								'vendor_id'  => $offer->vendorId,
								'status'     => ProductLifecycle::visible( $next, $offer_status ),
								'outside'    => true,
							)
						);
					}
					if ( null !== $prices || array() !== $variations ) {
						$this->publishUpdated( $product, $offer, null === $prices ? array( 'variations' ) : array( 'prices' ) );
					}
					if ( array() !== $stock ) {
						$this->events->publish(
							'catalog.inventory.adjusted',
							'product',
							$product->wooProductId,
							$product->version + 1,
							array(
								'product_id' => $product->wooProductId,
								'offer_id'   => $offer->id,
								'vendor_id'  => $offer->vendorId,
								'variations' => array_keys( $stock ),
								'reason'     => $reason,
							)
						);
					}
					$this->audit->record( 'product.outside_edit', 'product', $product->wooProductId, array( 'reason' => $reason ) );
					$this->scheduleSales( $product, $all, $now );
					$this->refresh( $product );
				}
			);
			$this->changed( $product );
		}
		// Mercatus's rules decide a vendor's product's WooCommerce status (CTL-13).
		$expected = WooStatus::for( $next, $offer_status, $this->storeOpen( $offer->vendorId ) );
		if ( Product::SCOPE_VENDOR === $product->scope && ! $translation && $expected !== $snapshot['status'] ) {
			$this->woo->setStatus( $product->wooProductId, $expected );
		}

		return $changed;
	}

	/**
	 * A translation's snapshot in its original's terms: its variations under the original's IDs.
	 *
	 * @param int                                                                                                              $woo_id   The translation.
	 * @param Product                                                                                                          $product  Its family's catalog product.
	 * @param array{status: string, prices: Prices, stock: array<string, mixed>, variations: array<int, array<string, mixed>>} $snapshot The translation now.
	 * @return array{status: string, prices: Prices, stock: array<string, mixed>, variations: array<int, array<string, mixed>>}
	 */
	private function asOriginal( int $woo_id, Product $product, array $snapshot ): array {
		$variations = array();
		foreach ( $this->translations->variationsOf( $woo_id, $product ) as $original => $translation ) {
			if ( isset( $snapshot['variations'][ $translation ] ) ) {
				$variations[ $original ] = $snapshot['variations'][ $translation ];
			}
		}
		$snapshot['variations'] = $variations;

		return $snapshot;
	}

	/**
	 * The state a WooCommerce status change moves a product to, with its offer's state and its event; the
	 * current state when WooCommerce holds the status Mercatus's rules give it.
	 *
	 * @param Product $product Catalog product.
	 * @param Offer   $offer   Its offer.
	 * @param string  $woo     WooCommerce's status now.
	 * @return array{0: string, 1: string, 2: string|null}
	 */
	private function state( Product $product, Offer $offer, string $woo ): array {
		$same     = array( $product->status, $offer->status, null );
		$expected = WooStatus::for( $product->status, $offer->status, $this->storeOpen( $offer->vendorId ) );
		if ( $woo === $expected ) {
			return $same;
		}
		if ( 'trash' === $woo ) {
			return array( Product::TRASHED, $offer->status, 'catalog.product.trashed' );
		}
		if ( Product::TRASHED === $product->status ) {
			return array( Product::DRAFT, Offer::PAUSED, 'catalog.product.restored' );
		}
		if ( 'publish' === $woo ) {
			$event = Product::PENDING === $product->status ? 'catalog.product.approved' : 'catalog.product.published';

			return Product::APPROVED === $product->status && Offer::ACTIVE === $offer->status ? $same : array( Product::APPROVED, Offer::ACTIVE, $event );
		}
		if ( Product::SCOPE_MARKETPLACE === $product->scope ) {
			return Product::DRAFT === $product->status ? $same : array( Product::DRAFT, Offer::PAUSED, 'catalog.product.unpublished' );
		}

		return 'publish' === $expected ? array( Product::TAKEN_DOWN, $offer->status, 'catalog.product.taken_down' ) : $same;
	}

	/**
	 * Adopts a WooCommerce product no vendor created as the marketplace's own, at the marketplace's location
	 * (CTL-23).
	 *
	 * @param int                                                                                             $woo_id   WooCommerce product.
	 * @param array{type: string, status: string, category: int|null, prices: Prices, stock: array<string, mixed>, variations: array<int, array<string, mixed>>} $snapshot WooCommerce now.
	 */
	private function adoptMarketplace( int $woo_id, array $snapshot ): bool {
		$location                     = $this->stores->marketplaceLocation();
		$simple                       = Product::SIMPLE === $snapshot['type'];
		list( $state, $offer_status ) = match ( $snapshot['status'] ) {
			'publish' => array( Product::APPROVED, Offer::ACTIVE ),
			'trash'   => array( Product::TRASHED, Offer::PAUSED ),
			default   => array( Product::DRAFT, Offer::PAUSED ),
		};
		try {
			$product_id = (int) $this->transactions->run(
				function () use ( $woo_id, $snapshot, $location, $simple, $state, $offer_status ): int {
					$now        = $this->clock->now();
					$prices     = $simple ? $snapshot['prices'] : Prices::none();
					$product_id = $this->products->insert( $woo_id, Product::SCOPE_MARKETPLACE, Product::MARKETPLACE, $snapshot['type'], $state, $snapshot['category'], $now );
					$offer_id   = $this->offers->insert( $product_id, Product::MARKETPLACE, $offer_status, $prices, $now );
					$this->offers->placeAt( $offer_id, $location, $now );
					$all = array( $prices );
					if ( $simple ) {
						$this->open( $offer_id, 0, $location, $snapshot['stock'], $now );
					}
					foreach ( $simple ? array() : $snapshot['variations'] as $variation_id => $variation ) {
						$this->offers->saveVariation( $offer_id, $variation_id, 'publish' === $variation['status'] ? OfferVariation::ENABLED : OfferVariation::DISABLED, $variation['prices'], $now );
						$this->open( $offer_id, $variation_id, $location, $variation['stock'], $now );
						$all[] = $variation['prices'];
					}
					$this->events->publish(
						'catalog.product.created',
						'product',
						$woo_id,
						1,
						array(
							'product_id'   => $woo_id,
							'vendor_id'    => Product::MARKETPLACE,
							'product_type' => $snapshot['type'],
						)
					);
					$this->audit->record( 'product.adopted', 'product', $woo_id, array( 'scope' => Product::SCOPE_MARKETPLACE ) );
					$product = $this->products->byId( $product_id );
					if ( null !== $product ) {
						$this->scheduleSales( $product, $all, $now );
						$this->refresh( $product );
					}

					return $product_id;
				}
			);
		} catch ( Throwable $error ) {
			if ( null !== $this->products->byWooId( $woo_id ) ) {
				// Another request adopted it first.
				return false;
			}
			throw $error;
		}
		$this->cache->bumpRevision( AvailabilityProjector::productScope( $product_id ) );
		$this->projector->settle();

		return true;
	}

	/**
	 * Opens an adopted product's balance with its first movement.
	 *
	 * @param int                  $offer_id     Offer.
	 * @param int                  $variation_id Variation, or 0.
	 * @param int                  $location     Location.
	 * @param array<string, mixed> $stock        WooCommerce's stock.
	 * @param DateTimeImmutable    $now          Current time.
	 */
	private function open( int $offer_id, int $variation_id, int $location, array $stock, DateTimeImmutable $now ): void {
		$change = self::stockChange( null, $stock, $offer_id, $variation_id, $location );
		if ( null !== $change ) {
			$id = $this->inventory->insert( $change[1], $now );
			$this->inventory->move( Uuid::v7( $this->clock ), $id, $change[1]->quantity, $change[1]->quantity, 'initial', $this->actors->identity()->ref(), $now );
		}
	}

	/**
	 * Records a balance's new state with its movement, or opens it (CTL-6).
	 *
	 * @param Balance|null      $old    The balance, or null when it's new.
	 * @param Balance           $after  Its new state.
	 * @param string            $reason The movement's reason.
	 * @param DateTimeImmutable $now    Current time.
	 */
	private function record( ?Balance $old, Balance $after, string $reason, DateTimeImmutable $now ): void {
		if ( null === $old ) {
			$id = $this->inventory->insert( $after, $now );
			$this->inventory->move( Uuid::v7( $this->clock ), $id, $after->quantity, $after->quantity, $reason, $this->actors->identity()->ref(), $now );

			return;
		}
		if ( $this->inventory->update( $after, $now ) ) {
			$this->inventory->move( Uuid::v7( $this->clock ), $old->id, $after->quantity->subtract( $old->quantity ), $after->quantity, $reason, $this->actors->identity()->ref(), $now );
		}
	}

	/**
	 * A balance's change to what WooCommerce holds, or null when there's none. While WooCommerce doesn't count
	 * stock, the balance keeps its quantity.
	 *
	 * @param Balance|null         $old          The balance, if there is one.
	 * @param array<string, mixed> $stock        WooCommerce's stock.
	 * @param int                  $offer_id     Offer.
	 * @param int                  $variation_id Variation, or 0.
	 * @param int                  $location     Location.
	 * @return array{0: Balance|null, 1: Balance}|null
	 */
	private static function stockChange( ?Balance $old, array $stock, int $offer_id, int $variation_id, int $location ): ?array {
		$quantity = $stock['quantity'] instanceof Decimal ? $stock['quantity'] : ( $old->quantity ?? Decimal::zero() );
		$after    = new Balance( $old->id ?? 0, $offer_id, $variation_id, $old->locationId ?? $location, true === $stock['manage_stock'], $quantity, (string) $stock['stock_status'], (string) $stock['backorders'], $old->version ?? 1 );
		if ( null !== $old && $old->manageStock === $after->manageStock && $old->quantity->equals( $after->quantity ) && $old->stockStatus === $after->stockStatus && $old->backorders === $after->backorders ) {
			return null;
		}

		return array( $old, $after );
	}

	/**
	 * Publishes `catalog.product.updated` for an outside change.
	 *
	 * @param Product      $product Catalog product.
	 * @param Offer        $offer   Its offer.
	 * @param list<string> $fields  The fields that changed.
	 */
	private function publishUpdated( Product $product, Offer $offer, array $fields ): void {
		$this->events->publish(
			'catalog.product.updated',
			'product',
			$product->wooProductId,
			$product->version + 1,
			array(
				'product_id' => $product->wooProductId,
				'vendor_id'  => $offer->vendorId,
				'fields'     => $fields,
				'outside'    => true,
			)
		);
	}

	/**
	 * Queues the product's rows to be rebuilt on the bulk lane, coalesced per product (CTL-9, API-3).
	 *
	 * @param Product $product Catalog product.
	 */
	private function refresh( Product $product ): void {
		$this->events->publish( 'catalog.product.refresh', 'product', $product->wooProductId, 0, array( 'product_id' => $product->wooProductId ), 1, EventLane::Bulk, 'offer_proj:' . $product->id );
	}

	/**
	 * Queues the rebuilds for the start and end of each sale the prices hold (CTL-22).
	 *
	 * @param Product           $product Catalog product.
	 * @param list<Prices>      $prices  The product's and its variations' prices.
	 * @param DateTimeImmutable $now     Current time.
	 */
	private function scheduleSales( Product $product, array $prices, DateTimeImmutable $now ): void {
		$times = array();
		foreach ( $prices as $set ) {
			foreach ( $set->upcomingChanges( $now ) as $at ) {
				$times[ $at->getTimestamp() ] = $at;
			}
		}
		foreach ( $times as $at ) {
			$this->events->publish( 'catalog.product.refresh', 'product', $product->wooProductId, 0, array( 'product_id' => $product->wooProductId ), 1, EventLane::Bulk, 'offer_proj:' . $product->id, $at );
		}
	}

	/**
	 * Whether a seller's store is open; the marketplace always is (CTL-13).
	 *
	 * @param int $vendor_id Seller.
	 */
	private function storeOpen( int $vendor_id ): bool {
		$pair = Product::MARKETPLACE === $vendor_id ? null : $this->stores->ofVendor( $vendor_id );

		return Product::MARKETPLACE === $vendor_id || ( null !== $pair && $pair[0]->isListed() );
	}

	/**
	 * Drops a product's cached copy after a change.
	 *
	 * @param Product $product Catalog product.
	 */
	private function changed( Product $product ): void {
		$this->cache->bumpRevision( AvailabilityProjector::productScope( $product->id ) );
		$this->projector->settle();
	}
}
