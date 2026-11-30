<?php
/**
 * The public catalog reads of 5a (API-2, CTL-15).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Application;

use Mercatus\Core\Shared\Errors\DomainError;
use Mercatus\Core\Shared\Http\ListRequest;

/**
 * What buyers may see, read from the projection and the cache, never from WooCommerce (CTL-9, CTL-10).
 */
interface CatalogOffers {

	/**
	 * One page of a store's purchasable products, with one extra row when more follow.
	 *
	 * @param string      $store   The store's slug or ID.
	 * @param ListRequest $request Validated list request, sorted by id or price.
	 * @return list<array{id: int, version: int, price: string|null, offer: array<string, mixed>}>
	 * @throws DomainError When there's no such store buyers may see (mercatus_store_unknown).
	 */
	public function ofStore( string $store, ListRequest $request ): array;

	/**
	 * A product's purchasable offers, one in Free, with its variations'.
	 *
	 * @param int $woo_id WooCommerce product, or one of its variations.
	 * @return array{offers: list<array<string, mixed>>, version: int}
	 * @throws DomainError When buyers may not see it (mercatus_product_unknown).
	 */
	public function ofProduct( int $woo_id ): array;
}
