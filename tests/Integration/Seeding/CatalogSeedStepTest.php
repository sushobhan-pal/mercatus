<?php
/**
 * core.catalog's scale seed step (core.catalog §9, PLAT-10, KER-12).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Seeding;

use Mercatus\Core\Catalog\Infrastructure\AvailabilityRepository;
use Mercatus\Core\Database\Seeders\ScaleBenchmarkSeeder;
use Mercatus\Core\Database\Seeders\SeedContext;
use Mercatus\Core\Database\Seeders\SeedStep;
use Mercatus\Core\Kernel\Kernel;
use RuntimeException;
use WP_UnitTestCase;

/**
 * After core.vendor's and core.store's steps: the categories, the vendors' products spread unevenly, a fifth of
 * them variable, SKUs repeating across vendors, the marketplace's own, and every product published and in the
 * projection.
 */
final class CatalogSeedStepTest extends WP_UnitTestCase {

	public function tear_down(): void {
		$this->remove_added_uploads();
		parent::tear_down();
	}

	public function testFillsTheCatalogUnevenlyWithRepeatedSkusAndTheMarketplacesOwn(): void {
		global $wpdb;
		$context = static fn( string $module ): SeedContext => new SeedContext( $module, ScaleBenchmarkSeeder::SEED, 0.001, static function (): void {}, static function (): void {} );
		foreach ( array( 'core.vendor', 'core.store', 'core.catalog' ) as $module ) {
			self::step( $module )->run( $context( $module ) );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- counting what the step made.
		$this->assertSame( 5, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i t JOIN %i x ON x.term_id = t.term_id WHERE x.taxonomy = %s AND t.name LIKE %s', $wpdb->terms, $wpdb->term_taxonomy, 'product_cat', 'Seed category %' ) ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT scope, owner_vendor_id, product_type, status, COUNT(*) AS products FROM %i GROUP BY scope, owner_vendor_id, product_type, status', $wpdb->prefix . 'mercatus_catalog_products' ), ARRAY_A );
		// phpcs:enable
		$counts = array();
		foreach ( (array) $rows as $row ) {
			$key            = $row['scope'] . ':' . $row['owner_vendor_id'];
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + (int) $row['products'];
			$this->assertSame( 'approved', $row['status'], 'Every product is published.' );
		}
		ksort( $counts );
		$this->assertSame( 100, array_sum( $counts ) );
		$this->assertSame( 1, $counts['marketplace:0'] ?? null, 'A hundredth is the marketplace\'s own.' );
		$vendors = array_values( array_diff_key( $counts, array( 'marketplace:0' => true ) ) );
		$this->assertCount( 2, $vendors );
		$this->assertSame( 99, array_sum( $vendors ) );
		sort( $vendors );
		$this->assertGreaterThan( ( $vendors[0] ?? 0 ) * 1.5, $vendors[1] ?? 0, 'Unevenly.' );
		$variable = array_sum( array_map( static fn( array $row ): int => 'variable' === $row['product_type'] ? (int) $row['products'] : 0, (array) $rows ) );
		$this->assertGreaterThanOrEqual( 15, $variable, 'About a fifth are variable.' );
		$this->assertCount( 2, self::kernel()->container()->get( AvailabilityRepository::class )->sellersWithSku( 'SEED-1' ), 'SKUs repeat across vendors (CTL-26).' );
		$this->assertSame( 0, get_current_user_id() );

		// 5b: the attributes, the top-level branch's map, and every vendor's product with its required values.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- counting what the step made.
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE name LIKE %s', $wpdb->prefix . 'mercatus_attributes', 'Seed attribute %' ) ) );
		$this->assertGreaterThanOrEqual( 8, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE name LIKE %s', $wpdb->prefix . 'mercatus_attribute_values', 'Value %' ) ), 'Four to twelve values each.' );
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_required = 1', $wpdb->prefix . 'mercatus_category_attribute_maps' ) ) );
		$this->assertSame(
			0,
			(int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i p WHERE p.scope = %s AND ( SELECT COUNT(*) FROM %i s WHERE s.catalog_product_id = p.id ) < 2', $wpdb->prefix . 'mercatus_catalog_products', 'vendor', $wpdb->prefix . 'mercatus_product_specifications' ) ),
			'Every vendor\'s product has its required values.'
		);
		$this->assertGreaterThanOrEqual( 99 * 2, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT catalog_product_id, attribute_id) FROM %i WHERE attribute_id > 0', $wpdb->prefix . 'mercatus_catalog_facets' ) ), 'The facets hold them.' );
		// phpcs:enable
	}

	/**
	 * A step file.
	 *
	 * @param string $module Module ID.
	 * @throws RuntimeException When it isn't a step.
	 */
	private static function step( string $module ): SeedStep {
		$step = require dirname( __DIR__, 3 ) . '/database/seeders/steps/' . $module . '.php';

		return $step instanceof SeedStep ? $step : throw new RuntimeException( 'Not a step.' );
	}

	/**
	 * The site's booted kernel.
	 *
	 * @throws RuntimeException When it didn't boot.
	 */
	private static function kernel(): Kernel {
		return Kernel::instance() ?? throw new RuntimeException( 'The site kernel did not boot.' );
	}
}
