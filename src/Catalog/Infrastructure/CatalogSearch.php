<?php
/**
 * Core's catalog search, over the projections only (ARCH-3, CAT-4, CAT-5, CTL-34, CTL-40, CTL-41).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Contracts\Catalog\CatalogQuery;
use Mercatus\Core\Contracts\Catalog\CatalogSearchPort;
use Mercatus\Core\Contracts\Catalog\CatalogSearchResult;
use Mercatus\Core\Infrastructure\Database\PreparesQueries;
use Mercatus\Core\Shared\Errors\DomainError;
use wpdb;

/**
 * One query finds a page: the purchasable product rows, joined with the facet index for a category branch and
 * filtered by attribute values and numbers through it, by seller and price on the rows themselves, and matched
 * against the search text when there is some, with each row's card. One more counts the facets: the counts kept
 * per category when the query only browses a category, or the whole catalog, and those of the first 1,000
 * matches otherwise, marked approximate. Nothing reads `wp_postmeta`, `wp_term_relationships` or WooCommerce's
 * product queries. Whole results are cached under the revision every product change bumps.
 *
 * Core's projections are rebuilt as products change (CTL-32), so `index()` has nothing more to do; external
 * engines, which replace this port, index then.
 */
final class CatalogSearch implements CatalogSearchPort {

	use PreparesQueries;

	/**
	 * How many matches approximate counts and relevance see.
	 */
	public const MATCHES_MAX = 1000;

	private const GROUP = 'mercatus_facets';

	private const TTL = 300;

	private ?int $shortest = null;

	/**
	 * Creates the search.
	 *
	 * @param wpdb            $db     WordPress database.
	 * @param FacetCounts     $counts The counts kept per category.
	 * @param FacetRepository $facets The facet index.
	 * @param SearchRepository $search The search text.
	 * @param CachePort       $cache  Cache.
	 */
	public function __construct( private wpdb $db, private FacetCounts $counts, private FacetRepository $facets, private SearchRepository $search, private CachePort $cache ) {}

	public function search( CatalogQuery $query ): CatalogSearchResult {
		return $this->page( $query )['result'];
	}

	public function index( array $catalog_product_ids ): void {
		// Core's rows follow their products already (CTL-32).
	}

	public function remove( array $catalog_product_ids ): void {
		$ids = array_values( array_filter( array_map( 'intval', $catalog_product_ids ), static fn( int $id ): bool => $id > 0 ) );
		$this->facets->remove( $ids );
		$this->search->remove( $ids );
		$this->cache->bumpRevision( CatalogProjection::SEARCH_SCOPE );
	}

	/**
	 * A page with its rows, which Core's lists render from without another query.
	 *
	 * @param CatalogQuery $query Query.
	 * @return array{result: CatalogSearchResult, rows: list<array<string, string|null>>}
	 * @throws DomainError When the cursor isn't one this search gave (mercatus_catalog_query_invalid).
	 */
	public function page( CatalogQuery $query ): array {
		$cached = $this->cache->remember(
			self::GROUP,
			'search:r' . $this->cache->revision( CatalogProjection::SEARCH_SCOPE ) . ':' . md5( serialize( $query ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- a cache key from a readonly value.
			self::TTL,
			fn(): array => $this->compute( $query )
		);

		return array(
			'result' => new CatalogSearchResult( $cached['ids'], $cached['next'], $cached['counts'], $cached['approximate'], $cached['ranges'] ),
			'rows'   => $cached['rows'],
		);
	}

	/**
	 * Finds a page and counts its facets.
	 *
	 * @param CatalogQuery $query Query.
	 * @return array{ids: list<int>, next: string|null, counts: array<int, array<int, int>>, approximate: bool, ranges: array<int, array{min: string, max: string}>, rows: list<array<string, string|null>>}
	 * @throws DomainError When the cursor doesn't fit.
	 */
	private function compute( CatalogQuery $query ): array {
		$availability = $this->db->prefix . 'mercatus_offer_availability';
		$facets       = $this->facets->table();
		$from         = self::prepared( $this->db, ' FROM %i a', $availability );
		$where        = array( 'a.variation_id = 0', 'a.is_purchasable = 1' );
		$score        = '0';
		if ( null !== $query->categoryId ) {
			$from .= self::prepared( $this->db, ' JOIN %i c ON c.catalog_product_id = a.catalog_product_id AND c.location_id = a.location_id AND c.attribute_id = 0 AND c.value_id = %d AND c.is_purchasable = 1', $facets, $query->categoryId );
		}
		$text = trim( $query->text );
		if ( '' !== $text ) {
			$words = $this->indexedWords( $text );
			if ( '' === $words ) {
				// Too short for the index: names that start with the search.
				$from .= self::prepared( $this->db, ' JOIN %i s ON s.catalog_product_id = a.catalog_product_id AND s.language = %s AND s.text LIKE %s', $this->search->table(), $query->language, $this->db->esc_like( $text ) . '%' );
			} else {
				$from .= self::prepared( $this->db, ' JOIN %i s ON s.catalog_product_id = a.catalog_product_id AND s.language = %s AND MATCH(s.text) AGAINST(%s IN NATURAL LANGUAGE MODE)', $this->search->table(), $query->language, $words );
				$score = self::prepared( $this->db, 'MATCH(s.text) AGAINST(%s IN NATURAL LANGUAGE MODE)', $words );
			}
		}
		if ( null !== $query->vendorId ) {
			$where[] = self::prepared( $this->db, 'a.vendor_id = %d', $query->vendorId );
		}
		if ( null !== $query->minPrice ) {
			$where[] = self::prepared( $this->db, 'a.max_price >= %s', $query->minPrice );
		}
		if ( null !== $query->maxPrice ) {
			$where[] = self::prepared( $this->db, 'a.min_price <= %s', $query->maxPrice );
		}
		foreach ( $query->attributeValues as $attribute_id => $value_ids ) {
			$where[] = self::prepared( $this->db, 'EXISTS (SELECT 1 FROM %i v WHERE v.catalog_product_id = a.catalog_product_id AND v.attribute_id = %d AND v.is_purchasable = 1 AND v.value_id IN (', $facets, (int) $attribute_id ) . self::idList( array() === $value_ids ? array( 0 ) : $value_ids ) . '))';
		}
		foreach ( $query->numberRanges as $attribute_id => $range ) {
			$condition = self::prepared( $this->db, 'EXISTS (SELECT 1 FROM %i n WHERE n.catalog_product_id = a.catalog_product_id AND n.attribute_id = %d AND n.value_id = 0 AND n.is_purchasable = 1', $facets, (int) $attribute_id );
			if ( isset( $range['min'] ) ) {
				$condition .= self::prepared( $this->db, ' AND n.numeric_value >= %s', $range['min'] );
			}
			if ( isset( $range['max'] ) ) {
				$condition .= self::prepared( $this->db, ' AND n.numeric_value <= %s', $range['max'] );
			}
			$where[] = $condition . ')';
		}
		$filters               = implode( ' AND ', $where );
		list( $after, $order ) = $this->order( $query, $score );
		$columns               = 'a.' . implode( ', a.', explode( ', ', AvailabilityRepository::SELECT ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- every part prepared above.
		$rows = $this->db->get_results( 'SELECT ' . $columns . ', ' . $score . ' AS score' . $from . ' WHERE ' . $filters . ( '' === $after ? '' : ' AND ' . $after ) . ' ORDER BY ' . $order . self::prepared( $this->db, ' LIMIT %d', $query->perPage + 1 ), ARRAY_A );
		$rows = array_map( static fn( array $row ): array => array_map( static fn( mixed $value ): ?string => null === $value ? null : (string) $value, $row ), $rows );
		$more = count( $rows ) > $query->perPage;
		$rows = array_slice( $rows, 0, $query->perPage );
		$last = end( $rows );

		list( $counts, $approximate, $ranges ) = $this->facetCounts( $query, $from, $filters );

		return array(
			'ids'         => array_map( static fn( array $row ): int => (int) $row['catalog_product_id'], $rows ),
			'next'        => $more && false !== $last ? self::cursor( $query->sort, $last ) : null,
			'counts'      => $counts,
			'approximate' => $approximate,
			'ranges'      => $ranges,
			'rows'        => $rows,
		);
	}

	/**
	 * The page's order, and where it starts after a cursor.
	 *
	 * @param CatalogQuery $query Query.
	 * @param string       $score The relevance expression, or '0'.
	 * @return array{0: string, 1: string} The cursor's condition, or '', and the ORDER BY.
	 * @throws DomainError When the cursor doesn't fit the sort.
	 */
	private function order( CatalogQuery $query, string $score ): array {
		$cursor = null === $query->cursor ? null : self::decode( $query->cursor, $query->sort );

		return match ( $query->sort ) {
			CatalogQuery::PRICE     => array(
				null === $cursor ? '' : self::prepared( $this->db, '( a.min_price > %s OR ( a.min_price = %s AND a.catalog_product_id > %d ) )', $cursor[0], $cursor[0], $cursor[1] ),
				'a.min_price ASC, a.catalog_product_id ASC',
			),
			CatalogQuery::RELEVANCE => array(
				null === $cursor ? '' : '( ' . $score . self::prepared( $this->db, ' < %s OR ( ', $cursor[0] ) . $score . self::prepared( $this->db, ' = %s AND a.catalog_product_id < %d ) )', $cursor[0], $cursor[1] ),
				'score DESC, a.catalog_product_id DESC',
			),
			default                 => array(
				null === $cursor ? '' : self::prepared( $this->db, 'a.catalog_product_id < %d', $cursor[1] ),
				'a.catalog_product_id DESC',
			),
		};
	}

	/**
	 * The facet counts: kept per category when the query only browses, of the first matches otherwise.
	 *
	 * @param CatalogQuery $query   Query.
	 * @param string       $from    The query's FROM and joins.
	 * @param string       $filters Its conditions.
	 * @return array{0: array<int, array<int, int>>, 1: bool, 2: array<int, array{min: string, max: string}>}
	 */
	private function facetCounts( CatalogQuery $query, string $from, string $filters ): array {
		if ( $query->onlyBrowses() ) {
			$kept = $this->counts->forCategory( $query->categoryId ?? 0 );
			if ( null !== $kept ) {
				return array( $kept['values'], false, $kept['ranges'] );
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- every part prepared.
		$rows   = $this->db->get_results( self::prepared( $this->db, 'SELECT f.attribute_id, f.value_id, COUNT(DISTINCT f.catalog_product_id) AS products, MIN(f.numeric_value) AS low, MAX(f.numeric_value) AS high FROM %i f JOIN (SELECT DISTINCT a.catalog_product_id', $this->facets->table() ) . $from . ' WHERE ' . $filters . self::prepared( $this->db, ' LIMIT %d) m ON m.catalog_product_id = f.catalog_product_id WHERE f.is_purchasable = 1 GROUP BY f.attribute_id, f.value_id', self::MATCHES_MAX ), ARRAY_A );
		$counts = array();
		$ranges = array();
		foreach ( $rows as $row ) {
			$attribute = (int) $row['attribute_id'];
			$value     = (int) $row['value_id'];
			if ( 0 === $value && null !== $row['low'] ) {
				$ranges[ $attribute ] = array(
					'min' => (string) $row['low'],
					'max' => (string) $row['high'],
				);
				continue;
			}
			$counts[ $attribute ][ $value ] = (int) $row['products'];
		}

		return array( $counts, true, $ranges );
	}

	/**
	 * The words the full-text index holds, joined; '' when every word is shorter than its minimum.
	 *
	 * @param string $text The search.
	 */
	private function indexedWords( string $text ): string {
		if ( null === $this->shortest ) {
			$size           = $this->db->get_var( 'SELECT @@innodb_ft_min_token_size' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a server setting.
			$this->shortest = is_numeric( $size ) ? max( 1, (int) $size ) : 3;
		}
		$parts = preg_split( '/[\s\p{P}]+/u', $text );

		return implode( ' ', array_filter( false === $parts ? array() : $parts, fn( string $word ): bool => mb_strlen( $word ) >= $this->shortest ) );
	}

	/**
	 * The cursor for the page after a row.
	 *
	 * @param string                      $sort Sort.
	 * @param array<string, string|null> $row  The page's last row.
	 */
	private static function cursor( string $sort, array $row ): string {
		$value = match ( $sort ) {
			CatalogQuery::PRICE     => (string) $row['min_price'],
			CatalogQuery::RELEVANCE => (string) $row['score'],
			default                 => '',
		};

		return rtrim( strtr( base64_encode( (string) wp_json_encode( array( $sort, $value, (int) $row['catalog_product_id'] ) ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- an opaque URL-safe cursor.
	}

	/**
	 * A cursor's sort value and product.
	 *
	 * @param string $cursor Cursor.
	 * @param string $sort   The query's sort.
	 * @return array{0: string, 1: int}
	 * @throws DomainError When it isn't a cursor for this sort.
	 */
	private static function decode( string $cursor, string $sort ): array {
		$decoded = json_decode( (string) base64_decode( strtr( $cursor, '-_', '+/' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reads the cursor back; every value is then checked.
		if ( ! is_array( $decoded ) || array( 0, 1, 2 ) !== array_keys( $decoded ) || $sort !== $decoded[0] || ! is_string( $decoded[1] ) || ! is_int( $decoded[2] ) || ( '' !== $decoded[1] && ! is_numeric( $decoded[1] ) ) ) {
			throw DomainError::of( 'mercatus_catalog_query_invalid', array( 'field' => 'cursor' ) );
		}

		return array( $decoded[1], $decoded[2] );
	}
}
