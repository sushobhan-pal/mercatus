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

	/**
	 * The whole catalog's purchasable offers, searched and filtered, with facet counts (CTL-34, CTL-41). A
	 * category may be any of its translations; `attributes` holds value IDs, or a `min` and `max` for a number,
	 * by attribute ID.
	 *
	 * @param array<string, mixed> $filters search, category, attributes, min_price, max_price, store, orderby (id, price or relevance), cursor, per_page.
	 * @return array{items: list<array<string, mixed>>, per_page: int, next_cursor: string|null, has_more: bool, facets: array<string, mixed>, etag: string}
	 * @throws DomainError When a filter doesn't fit (mercatus_catalog_query_invalid), or names no category or store.
	 */
	public function catalog( array $filters ): array;
}
