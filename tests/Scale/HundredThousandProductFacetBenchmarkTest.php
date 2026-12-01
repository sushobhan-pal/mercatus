<?php
/**
 * The facet ceilings on the seeded catalog (TEST-3 row 6, PLAT-10, CTL-34, CTL-41).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Scale;

use Closure;
use Mercatus\Core\Catalog\Application\AttributeDirectory;
use Mercatus\Core\Catalog\Infrastructure\CategoryIndex;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Database\Seeders\ScaleBenchmarkSeeder;
use Mercatus\Core\Kernel\Kernel;
use Mercatus\Core\Shared\Http\ListRequest;
use Mercatus\Core\Tests\Scale\Support\ScaleReport;
use Mercatus\Core\Tests\Scale\Support\ScaleScenario;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_REST_Request;

/**
 * Each way of filtering `GET /catalog/offers` — the whole catalog, a branch at each depth, values, a number's
 * range, a price range, words, and the next page — stays within PLAT-10's ceilings with its facets: at most
 * three of Mercatus's queries cold and one warm. None of them reads `wp_postmeta` or `wp_term_relationships`,
 * only Mercatus's projections. On the full data set this is Phase 3's exit gate; a smaller dump runs the same
 * checks, and the report says which it ran on.
 */
final class HundredThousandProductFacetBenchmarkTest extends TestCase {

	private const RUNS = 15;

	private const COLD = 3;

	private const WARM = 1;

	/**
	 * Results for the report.
	 *
	 * @var list<array{id: string, ceiling: int, queries: int, median_ms: float, p95_ms: float}>
	 */
	private static array $results = array();

	public static function setUpBeforeClass(): void {
		self::assertIsArray( get_option( ScaleBenchmarkSeeder::OPTION ), 'This site was not built by wp mercatus seed:scale; run bin/scale.sh.' );
	}

	public static function tearDownAfterClass(): void {
		ScaleReport::write( self::$results, 'facets', 'Facet benchmark' );
	}

	/**
	 * The filters, from the seeded catalog.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 * @throws RuntimeException When the site has no seeded catalog.
	 */
	public static function filters(): array {
		$services = ( Kernel::instance() ?? throw new RuntimeException( 'The kernel did not boot on the scale site.' ) )->container();
		$index    = $services->get( CategoryIndex::class );
		$first    = static fn( int $above ): ?int => $index->children( $above, '', new ListRequest( 'name', 'asc', 1 ) )[0]['category_id'] ?? null;
		$top      = $first( 0 ) ?? throw new RuntimeException( 'The scale site has no categories; rebuild the dump with bin/scale.sh dump.' );
		$middle   = $first( $top ) ?? $top;
		$leaf     = $first( $middle ) ?? $middle;
		$types    = array();
		foreach ( (array) ( $services->get( AttributeDirectory::class )->schema( $top )['attributes'] ?? array() ) as $attribute ) {
			if ( is_array( $attribute ) ) {
				$types[ (string) $attribute['type'] ] ??= $attribute;
			}
		}
		$select = $types['select'] ?? throw new RuntimeException( 'The seeded branch maps no select; rebuild the dump with bin/scale.sh dump.' );
		$values = array( (int) $select['id'] => (string) ( $select['values'][0]['id'] ?? 0 ) );
		if ( isset( $types['multiselect'] ) ) {
			$values[ (int) $types['multiselect']['id'] ] = implode( ',', array_slice( array_column( (array) $types['multiselect']['values'], 'id' ), 0, 2 ) );
		}
		$filters = array(
			'whole catalog'        => array(),
			'whole catalog, price' => array( 'orderby' => 'price' ),
			'top-level branch'     => array( 'category' => $top ),
			'middle branch'        => array( 'category' => $middle ),
			'leaf category'        => array( 'category' => $leaf ),
			'a value'              => array(
				'category'   => $top,
				'attributes' => array_slice( $values, 0, 1, true ),
			),
			'values of two'        => array(
				'category'   => $top,
				'attributes' => $values,
			),
			'price range'          => array(
				'min_price' => '50',
				'max_price' => '250',
			),
			'words'                => array( 'search' => 'Seed product 4242' ),
			'words in a branch'    => array(
				'search'   => 'Seed product 4242',
				'category' => $top,
			),
			'next page'            => array(
				'category' => $top,
				'cursor'   => true,
			),
		);
		if ( isset( $types['number'] ) ) {
			$filters['a number range'] = array(
				'category'   => $top,
				'attributes' => array(
					(int) $types['number']['id'] => array(
						'min' => '50',
						'max' => '150',
					),
				),
			);
		}
		$cases = array();
		foreach ( $filters as $id => $query ) {
			$cases[ $id ] = array( $id, $query );
		}

		return $cases;
	}

	/**
	 * A filter stays within its ceilings, cold and warm, reading only the projections.
	 *
	 * @dataProvider filters
	 *
	 * @param string               $id    The filter.
	 * @param array<string, mixed> $query Its query; a cursor of true asks for the second page.
	 */
	public function testStaysWithinTheCeilingsReadingOnlyTheProjections( string $id, array $query ): void {
		if ( true === ( $query['cursor'] ?? null ) ) {
			$first           = self::offers( array( 'cursor' => null ) + $query );
			$query['cursor'] = $first['next_cursor'] ?? null;
			$this->assertIsString( $query['cursor'], 'The seeded branch has a second page.' );
		}
		$services = ( Kernel::instance() ?? throw new RuntimeException( 'The kernel did not boot on the scale site.' ) )->container();
		$cache    = $services->get( CachePort::class );
		$cold     = static function () use ( $cache, $query ): mixed {
			foreach ( array( 'mercatus_facets', 'mercatus_categories', 'mercatus_availability' ) as $group ) {
				$cache->flushGroup( $group );
			}

			return self::offers( $query );
		};
		$warm     = static fn(): mixed => self::offers( $query );

		$cold_queries = self::mercatusQueries( $cold );
		$this->assertLessThanOrEqual( self::COLD, count( $cold_queries ), $id . ", cold:\n" . implode( "\n", $cold_queries ) );
		foreach ( $cold_queries as $sql ) {
			$this->assertDoesNotMatchRegularExpression( '/postmeta|term_relationships/i', $sql, $id . ' reads only Mercatus\'s projections.' );
		}
		$warm_queries = self::mercatusQueries( $warm );
		$this->assertLessThanOrEqual( self::WARM, count( $warm_queries ), $id . ", warm:\n" . implode( "\n", $warm_queries ) );

		self::$results[] = ScaleReport::row( new ScaleScenario( $id . ' (cold)', self::COLD, $cold ), count( $cold_queries ), self::timings( $cold ) );
		self::$results[] = ScaleReport::row( new ScaleScenario( $id . ' (warm)', self::WARM, $warm ), count( $warm_queries ), self::timings( $warm ) );
	}

	/**
	 * A page of the catalog, as a visitor.
	 *
	 * @param array<string, mixed> $query Query.
	 * @return array<string, mixed>
	 * @throws RuntimeException When the catalog refuses it.
	 */
	private static function offers( array $query ): array {
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'GET', '/mercatus/v1/catalog/offers' );
		$request->set_query_params( array_filter( $query, static fn( mixed $value ): bool => null !== $value ) );
		$response = rest_do_request( $request );
		if ( 200 !== $response->get_status() ) {
			throw new RuntimeException( 'The catalog refused the query: ' . wp_json_encode( $response->get_data() ) );
		}

		return (array) $response->get_data();
	}

	/**
	 * Milliseconds per run.
	 *
	 * @param Closure $work Work.
	 * @return list<float>
	 */
	private static function timings( Closure $work ): array {
		global $wpdb;
		$timings = array();
		for ( $run = 0; $run < self::RUNS; $run++ ) {
			$wpdb->queries = array();
			$started       = hrtime( true );
			$work();
			$timings[] = ( hrtime( true ) - $started ) / 1e6;
		}

		return $timings;
	}

	/**
	 * The queries Mercatus's own code made while work ran.
	 *
	 * @param Closure $work Work.
	 * @return list<string>
	 */
	private static function mercatusQueries( Closure $work ): array {
		global $wpdb;
		$start = count( $wpdb->queries );
		$work();

		$queries = array();
		foreach ( array_slice( $wpdb->queries, $start ) as $query ) {
			if ( 1 === preg_match( '/Mercatus\\\\Core\\\\(?!Tests\\\\)/', (string) $query[2] ) ) {
				$queries[] = (string) $query[0];
			}
		}

		return $queries;
	}
}
