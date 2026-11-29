<?php
/**
 * core.catalog's scale scenarios (core.catalog §9, PLAT-10).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Scale\Scenarios;

use Mercatus\Core\Catalog\Infrastructure\CatalogReconciler;
use Mercatus\Core\Catalog\Infrastructure\CatalogStorefront;
use Mercatus\Core\Catalog\Infrastructure\ProductRepository;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Kernel\Container;
use Mercatus\Core\Kernel\Kernel;
use Mercatus\Core\Shared\Http\ETag;
use Mercatus\Core\Store\Infrastructure\StoreRepository;
use Mercatus\Core\Tests\Scale\Support\ScaleScenario;
use Mercatus\Core\Vendor\Infrastructure\VendorStore;
use RuntimeException;
use WC_Product;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_User;

/**
 * With the seeded catalog, from the vendor who holds the most products: a page of a store's products and a
 * product's offers cost no query warm and one cold; a vendor's list is one query, and the moderators' two (the
 * products, then their rows); saving a product is a fixed number, whatever the catalog's size, WooCommerce's
 * CRUD on Mercatus's behalf included; a WooCommerce product list with "Sold by" and the purchasability check
 * costs nothing warm and one query cold for the whole page; and a reconciler batch of a hundred products is a
 * fixed number.
 */
final class CatalogScenarios {

	/**
	 * The scenarios.
	 *
	 * @return list<ScaleScenario>
	 * @throws RuntimeException When the site's kernel didn't boot or wasn't seeded with products.
	 */
	public static function all(): array {
		$services = ( Kernel::instance() ?? throw new RuntimeException( 'The kernel did not boot on the scale site.' ) )->container();
		$user     = get_user_by( 'login', 'seed-vendor-0001' );
		$vendor   = $user instanceof WP_User ? $services->get( VendorStore::class )->byUserId( $user->ID ) : null;
		$pair     = null === $vendor ? null : $services->get( StoreRepository::class )->byVendorId( $vendor->id );
		$product  = null === $vendor ? null : ( $services->get( ProductRepository::class )->ofVendor( $vendor->id, 0, 1 )[0] ?? null );
		if ( ! $user instanceof WP_User || null === $pair || null === $product ) {
			throw new RuntimeException( 'The scale site has no seeded products; rebuild the dump with bin/scale.sh dump.' );
		}
		$slug  = $pair[0]->slug;
		$id    = $product->wooProductId;
		$cache = $services->get( CachePort::class );
		$cold  = static function () use ( $cache ): void {
			$cache->flushGroup( 'mercatus_availability' );
		};

		return array(
			new ScaleScenario( 'catalog.store_offers', 0, static fn(): mixed => self::get( 0, '/catalog/offers', array( 'store' => $slug ) ) ),
			new ScaleScenario(
				'catalog.store_offers.cold',
				1,
				static function () use ( $cold, $slug ): mixed {
					$cold();

					return self::get( 0, '/catalog/offers', array( 'store' => $slug ) );
				}
			),
			new ScaleScenario(
				'catalog.store_offers.by_price',
				1,
				static function () use ( $cold, $slug ): mixed {
					$cold();

					return self::get(
						0,
						'/catalog/offers',
						array(
							'store'   => $slug,
							'orderby' => 'price',
						)
					);
				}
			),
			new ScaleScenario( 'catalog.product_offers', 0, static fn(): mixed => self::get( 0, '/catalog/products/' . $id . '/offers' ) ),
			new ScaleScenario(
				'catalog.product_offers.cold',
				1,
				static function () use ( $cold, $id ): mixed {
					$cold();

					return self::get( 0, '/catalog/products/' . $id . '/offers' );
				}
			),
			new ScaleScenario( 'catalog.me_products.page', 1, static fn(): mixed => self::get( $user->ID, '/me/products' ) ),
			new ScaleScenario( 'catalog.moderation.page', 2, static fn(): mixed => self::get( 1, '/products' ) ),
			new ScaleScenario( 'catalog.product.save', 55, static fn(): mixed => self::rename( $user->ID, $id ) ),
			new ScaleScenario( 'catalog.woocommerce_list', 0, static fn(): mixed => self::wooList( $services ) ),
			new ScaleScenario(
				'catalog.woocommerce_list.cold',
				1,
				static function () use ( $cold, $services ): mixed {
					$cold();

					return self::wooList( $services );
				}
			),
			new ScaleScenario(
				'catalog.reconcile.batch',
				1100,
				static function () use ( $services ): mixed {
					$services->get( CatalogReconciler::class )->batch( 'products', 0 );

					return null;
				}
			),
		);
	}

	/**
	 * A GET as a user, or as a visitor.
	 *
	 * @param int                  $user_id User; 0 for a visitor.
	 * @param string               $route   Route below the namespace.
	 * @param array<string, mixed> $query   Query.
	 */
	private static function get( int $user_id, string $route, array $query = array() ): mixed {
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( 'GET', '/mercatus/v1' . $route );
		$request->set_query_params( $query );

		return rest_do_request( $request );
	}

	/**
	 * A vendor renames one of their products, on top of the version they read.
	 *
	 * @param int $user_id The vendor's user.
	 * @param int $id      WooCommerce product.
	 */
	private static function rename( int $user_id, int $id ): mixed {
		wp_set_current_user( $user_id );
		$read    = rest_do_request( new WP_REST_Request( 'GET', '/mercatus/v1/me/products/' . $id ) );
		$data    = (array) $read->get_data();
		$request = new WP_REST_Request( 'PATCH', '/mercatus/v1/me/products/' . $id );
		$request->set_header( 'If-Match', ETag::forVersion( (int) ( $data['version'] ?? 0 ) ) );
		$request->set_body_params( array( 'name' => str_ends_with( (string) ( $data['name'] ?? '' ), ' again' ) ? substr( (string) $data['name'], 0, -6 ) : $data['name'] . ' again' ) );

		return rest_do_request( $request );
	}

	/**
	 * A page of WooCommerce's shop: 24 products, each with "Sold by" and the purchasability check, as a page
	 * load with a fresh storefront does them.
	 *
	 * @param Container $services Services.
	 * @return list<bool>
	 */
	private static function wooList( Container $services ): array {
		wp_set_current_user( 0 );
		$storefront = new CatalogStorefront(
			$services->get( \Mercatus\Core\Catalog\Infrastructure\Products::class ),
			$services->get( \Mercatus\Core\Catalog\Infrastructure\AvailabilityRepository::class ),
			$services->get( \Mercatus\Core\Store\Infrastructure\Stores::class ),
			$services->get( \Mercatus\Core\Contracts\Settings\SettingsReader::class ),
			$services->get( CachePort::class ),
			$services->get( \Mercatus\Core\Catalog\Infrastructure\ProductTranslations::class )
		);
		$query      = new WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => 24,
				'orderby'        => 'ID',
				'order'          => 'DESC',
			)
		);
		$posts      = array_values( array_filter( (array) $query->posts, static fn( mixed $post ): bool => $post instanceof WP_Post ) );
		$products   = array_values( array_filter( array_map( 'wc_get_product', $posts ), static fn( mixed $product ): bool => $product instanceof WC_Product ) );
		$storefront->prefetch( $posts );
		$sellable = array();
		foreach ( $products as $product ) {
			$storefront->soldBy( $product->get_id() );
			$sellable[] = $storefront->purchasable( true, $product );
		}

		return $sellable;
	}
}
