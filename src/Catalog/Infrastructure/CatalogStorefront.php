<?php
/**
 * What WooCommerce's storefront asks the catalog (CTL-13).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use WC_Product;
use WC_Product_Variation;

/**
 * A catalog product is purchasable only while buyers may see it: approved, its offer active and its store
 * open, and a variation only while it's enabled. WooCommerce's own answer still has to be yes.
 */
final class CatalogStorefront {

	/**
	 * Creates the service.
	 *
	 * @param Products $products Products.
	 */
	public function __construct( private Products $products ) {}

	/**
	 * For `woocommerce_is_purchasable` and `woocommerce_variation_is_purchasable`.
	 *
	 * @param mixed $purchasable WooCommerce's answer.
	 * @param mixed $product     The product or variation.
	 */
	public function purchasable( mixed $purchasable, mixed $product ): bool {
		if ( ! $purchasable || ! $product instanceof WC_Product ) {
			return (bool) $purchasable;
		}
		$variation = $product instanceof WC_Product_Variation ? $product->get_id() : 0;

		return $this->products->sellable( 0 === $variation ? $product->get_id() : $product->get_parent_id(), $variation ) ?? true;
	}
}
