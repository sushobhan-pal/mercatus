<?php
/**
 * core.catalog's scale scenarios (core.catalog §9, PLAT-10).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Scale\Scenarios;

use Closure;
use Mercatus\Core\Catalog\Application\AttributeDirectory;
use Mercatus\Core\Catalog\Infrastructure\CatalogProjection;
use Mercatus\Core\Catalog\Infrastructure\CatalogReconciler;
use Mercatus\Core\Catalog\Infrastructure\CategoryIndex;
use Mercatus\Core\Catalog\Infrastructure\CatalogStorefront;
use Mercatus\Core\Catalog\Infrastructure\ProductRepository;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Kernel\Container;
use Mercatus\Core\Kernel\Kernel;
use Mercatus\Core\Shared\Http\ETag;
use Mercatus\Core\Shared\Http\ListRequest;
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
 * fixed number. For discovery (5b): a page of the whole catalog with its facets, browsed, filtered or searched,
 * costs at most one query warm and three cold (PLAT-10); a category's schema none warm and two cold; a page of an
 * attribute's terms none warm and one cold; and a product's rebuild, its facets and search text included, a fixed
 * number. HundredThousandProductFacetBenchmarkTest runs the wider set of filters.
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
		$slug     = $pair[0]->slug;
		$id       = $product->wooProductId;
		$cache    = $services->get( CachePort::class );
		$cold     = static function () use ( $cache ): void {
			$cache->flushGroup( 'mercatus_availability' );
		};
		$branch   = self::branch( $services );
		$schema   = $services->get( AttributeDirectory::class )->schema( $branch );
		$select   = self::firstOfType( $schema, 'select' );
		$value    = (int) ( $select['values'][0]['id'] ?? 0 );
		$facets   = static function () use ( $cache ): void {
			foreach ( array( 'mercatus_facets', 'mercatus_categories', 'mercatus_availability' ) as $group ) {
				$cache->flushGroup( $group );
			}
		};
		$cold_get = static function ( array $query, string $route = '/catalog/offers' ) use ( $facets ): Closure {
			return static function () use ( $facets, $query, $route ): mixed {
				$facets();

				return self::get( 0, $route, $query );
			};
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
			new ScaleScenario( 'catalog.product.save', 70, static fn(): mixed => self::rename( $user->ID, $id ) ),
			new ScaleScenario( 'catalog.catalog_offers', 1, static fn(): mixed => self::get( 0, '/catalog/offers' ) ),
			new ScaleScenario( 'catalog.catalog_offers.cold', 3, $cold_get( array() ) ),
			new ScaleScenario( 'catalog.catalog_offers.category.cold', 3, $cold_get( array( 'category' => $branch ) ) ),
			new ScaleScenario(
				'catalog.catalog_offers.filtered.cold',
				3,
				$cold_get(
					array(
						'category'   => $branch,
						'attributes' => array( (int) ( $select['id'] ?? 0 ) => (string) $value ),
						'min_price'  => '10',
						'max_price'  => '400',
					)
				)
			),
			new ScaleScenario( 'catalog.catalog_offers.search.cold', 3, $cold_get( array( 'search' => 'Seed product 4242' ) ) ),
			new ScaleScenario( 'catalog.category_schema', 0, static fn(): mixed => self::get( 0, '/catalog/categories/' . $branch . '/schema' ) ),
			new ScaleScenario( 'catalog.category_schema.cold', 2, $cold_get( array(), '/catalog/categories/' . $branch . '/schema' ) ),
			new ScaleScenario( 'catalog.attribute_terms', 0, static fn(): mixed => self::get( 0, '/catalog/attributes/' . (int) ( $select['id'] ?? 0 ) . '/terms' ) ),
			new ScaleScenario( 'catalog.attribute_terms.cold', 1, $cold_get( array(), '/catalog/attributes/' . (int) ( $select['id'] ?? 0 ) . '/terms' ) ),
			new ScaleScenario( 'catalog.product.rebuild', 18, static fn(): mixed => $services->get( CatalogProjection::class )->rebuild( $product->id, false ) ),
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
				2300,
				static function () use ( $services ): mixed {
					$services->get( CatalogReconciler::class )->batch( 'products', 0 );

					return null;
				}
			),
		);
	}

	/**
	 * The first top-level category, which the seeder maps a branch of attributes to.
	 *
	 * @param Container $services Services.
	 * @throws RuntimeException When the site has no categories.
	 */
	private static function branch( Container $services ): int {
		$top = $services->get( CategoryIndex::class )->children( 0, '', new ListRequest( 'name', 'asc', 1 ) )[0] ?? null;

		return null === $top ? throw new RuntimeException( 'The scale site has no categories; rebuild the dump with bin/scale.sh dump.' ) : $top['category_id'];
	}

	/**
	 * A schema's first attribute of a type.
	 *
	 * @param array<string, mixed> $schema A category's schema.
	 * @param string               $type   Type.
	 * @return array<string, mixed>
	 * @throws RuntimeException When it has none.
	 */
	private static function firstOfType( array $schema, string $type ): array {
		foreach ( is_array( $schema['attributes'] ?? null ) ? $schema['attributes'] : array() as $attribute ) {
			if ( is_array( $attribute ) && $type === $attribute['type'] ) {
				return $attribute;
			}
		}

		throw new RuntimeException( 'The seeded branch maps no ' . $type . '; rebuild the dump with bin/scale.sh dump.' );
	}

	/**
	 * A GET as a user, or as a visitor.
	 *
	 * @param int                  $user_id User; 0 for a visitor.
	 * @param string               $route   Route below the namespace.
	 * @param array<string, mixed> $query   Query.
	 * @throws RuntimeException When it's refused.
	 */
	private static function get( int $user_id, string $route, array $query = array() ): mixed {
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( 'GET', '/mercatus/v1' . $route );
		$request->set_query_params( $query );
		$response = rest_do_request( $request );
		if ( $response->get_status() >= 400 ) {
			// A refused request does no work, and would pass any ceiling.
			throw new RuntimeException( $route . ' was refused: ' . (string) wp_json_encode( $response->get_data() ) );
		}

		return $response;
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
