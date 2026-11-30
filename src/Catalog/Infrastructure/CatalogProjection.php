<?php
/**
 * A product's projections, rebuilt together (CAT-5, DRY-2, CTL-9, CTL-32, CTL-40).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Shared\Projection\ProjectionRunner;

/**
 * The availability rows first, then the facets built from them, then the search text, each written only where
 * it changed. Any change bumps the revision catalog searches are cached under; a rebuild inside a transaction
 * bumps it again once the command has committed (settle()), as the availability rows' vendor pages do.
 */
final class CatalogProjection {

	/**
	 * The cache revision every change to a product's rows bumps.
	 */
	public const SEARCH_SCOPE = 'catalog-search';

	private bool $touched = false;

	/**
	 * Creates the projection.
	 *
	 * @param ProjectionRunner      $runner       The shared runner.
	 * @param AvailabilityProjector $availability The availability rows.
	 * @param FacetProjector        $facets       The facet index.
	 * @param SearchProjector       $search       The search text.
	 * @param CachePort             $cache        Cache.
	 */
	public function __construct( private ProjectionRunner $runner, private AvailabilityProjector $availability, private FacetProjector $facets, private SearchProjector $search, private CachePort $cache ) {}

	/**
	 * Rebuilds a product's rows; returns whether any changed.
	 *
	 * @param int  $product_id Catalog product.
	 * @param bool $bump       Whether to bump the product's revision now, as outside a command.
	 */
	public function rebuild( int $product_id, bool $bump = true ): bool {
		$changed = $this->runner->rebuild( $this->availability, $product_id, $bump );
		$changed = $this->runner->rebuild( $this->facets, $product_id, false ) || $changed;
		$changed = $this->runner->rebuild( $this->search, $product_id, false ) || $changed;
		if ( $changed ) {
			$this->touched = true;
			$this->cache->bumpRevision( self::SEARCH_SCOPE );
		}

		return $changed;
	}

	/**
	 * Bumps the revisions again once a command has committed.
	 */
	public function settle(): void {
		$this->availability->settle();
		if ( $this->touched ) {
			$this->cache->bumpRevision( self::SEARCH_SCOPE );
			$this->touched = false;
		}
	}
}
