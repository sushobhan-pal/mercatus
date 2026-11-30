<?php
/**
 * core.catalog's bulk-lane work and the store events it follows (API-3, CTL-9, CTL-12, CTL-13, CTL-22, CTL-30).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Contracts\Events\EventSubscriber;
use Mercatus\Core\Shared\Events\DomainEvent;

/**
 * A product's refresh (a scheduled sale's start or end, or an outside edit) re-applies its copies and rebuilds
 * its rows; a store's change walks its vendor's products; the reconciler's batches continue its walks.
 */
final class CatalogEventSubscriber implements EventSubscriber {

	/**
	 * Creates the subscriber.
	 *
	 * @param Products          $products   Products.
	 * @param StoreFollowing    $following  Products following their store.
	 * @param CatalogReconciler $reconciler The reconciler.
	 * @param OutsideEdits      $edits      Adopting new products (CTL-23).
	 * @param CategoryIndex     $categories The category index (CTL-30).
	 * @param FacetWalk         $walk       Products a value or category change touched (CTL-36).
	 * @param FacetCounts       $counts     Counts per category (CTL-41).
	 * @param VariationFilters  $variations Shared variation attributes as filters (CTL-42).
	 */
	public function __construct( private Products $products, private StoreFollowing $following, private CatalogReconciler $reconciler, private OutsideEdits $edits, private CategoryIndex $categories, private FacetWalk $walk, private FacetCounts $counts, private VariationFilters $variations ) {}

	public function subscribedEvents(): array {
		return array( 'catalog.product.refresh', 'catalog.product.adopt', 'catalog.store.follow', 'catalog.reconcile.batch', 'catalog.categories.sync', 'catalog.facets.walk', 'catalog.facet_counts.refresh', 'catalog.variation_filters.sync', 'store.store.visibility_changed', 'store.store.status_changed', 'store.store.updated' );
	}

	public function handle( DomainEvent $event ): void {
		$payload = $event->payload;
		$int     = static fn( string $key ): int => is_int( $payload[ $key ] ?? null ) ? $payload[ $key ] : 0;
		match ( $event->name ) {
			'catalog.product.refresh' => $this->products->refresh( $int( 'product_id' ) ),
			'catalog.product.adopt'   => $this->edits->adopt( $int( 'product_id' ), '', true ),
			'catalog.store.follow'    => $this->following->batch( $int( 'vendor_id' ), $int( 'after' ) ),
			'catalog.reconcile.batch' => $this->reconciler->batch( is_string( $payload['walk'] ?? null ) ? $payload['walk'] : 'products', $int( 'after' ) ),
			'catalog.categories.sync' => $this->categories->sync(),
			'catalog.facets.walk'     => $this->walk->batch( $int( 'attribute_id' ), $int( 'value_id' ), $int( 'after' ) ),
			'catalog.facet_counts.refresh' => $this->counts->refresh( $int( 'category_id' ) ),
			'catalog.variation_filters.sync' => $this->variations->syncAll(),
			// Cards carry the store's name and link (CTL-9); its logo and banner don't reach them.
			'store.store.updated'     => array() !== array_intersect( (array) ( $payload['fields'] ?? array() ), array( 'name', 'slug' ) ) ? $this->following->queue( $int( 'store_id' ) ) : null,
			default                   => $this->following->queue( $int( 'store_id' ) ),
		};
	}
}
