<?php
/**
 * The search text, one row per catalog product and language (DATA-2, CAT-5, CTL-40).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Infrastructure\Database\PreparesQueries;
use wpdb;

/**
 * Words are matched through the table's FULLTEXT index in natural-language mode, ranked by relevance. A search
 * whose words are all shorter than the index takes matches names by prefix instead. InnoDB updates the index
 * when a transaction commits, so text written in an open transaction isn't found until then.
 */
final class SearchRepository {

	use PreparesQueries;

	private ?int $shortest = null;

	/**
	 * Creates the repository.
	 *
	 * @param wpdb $db WordPress database.
	 */
	public function __construct( private wpdb $db ) {}

	/**
	 * A product's rows by language, as strings.
	 *
	 * @param int $catalog_product_id Catalog product.
	 * @return array<string, array<string, string|null>>
	 */
	public function rows( int $catalog_product_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$rows  = $this->db->get_results( self::prepared( $this->db, 'SELECT catalog_product_id, language, text FROM %i WHERE catalog_product_id = %d', $this->table(), $catalog_product_id ), ARRAY_A );
		$keyed = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$keyed[ (string) $row['language'] ] = array_map( static fn( mixed $value ): ?string => null === $value ? null : (string) $value, $row );
		}

		return $keyed;
	}

	/**
	 * Writes a product's changed rows and deletes the languages that went.
	 *
	 * @param int                                       $catalog_product_id Catalog product.
	 * @param array<string, array<string, string|null>> $upserts            Rows by language.
	 * @param list<string>                              $deletes            Languages.
	 * @param string                                    $time               Current time, for the database.
	 */
	public function write( int $catalog_product_id, array $upserts, array $deletes, string $time ): void {
		foreach ( $upserts as $language => $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
			$this->db->query( self::prepared( $this->db, 'INSERT INTO %i (catalog_product_id, language, text, updated_at) VALUES (%d, %s, %s, %s) ON DUPLICATE KEY UPDATE text = %s, updated_at = %s', $this->table(), $catalog_product_id, (string) $language, (string) $row['text'], $time, (string) $row['text'], $time ) );
		}
		foreach ( $deletes as $language ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
			$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE catalog_product_id = %d AND language = %s', $this->table(), $catalog_product_id, $language ) );
		}
	}

	/**
	 * Products whose text matches a search in a language, best first, with their relevance.
	 *
	 * @param string $language Language, or ''.
	 * @param string $text     The search.
	 * @param int    $limit    Most matches.
	 * @return array<int, float> Relevance by catalog product, in order.
	 */
	public function matching( string $language, string $text, int $limit ): array {
		$parts = preg_split( '/[\s\p{P}]+/u', trim( $text ) );
		$words = array_values( array_filter( false === $parts ? array() : $parts, static fn( string $word ): bool => '' !== $word ) );
		if ( array() === $words ) {
			return array();
		}
		$long = array_filter( $words, fn( string $word ): bool => mb_strlen( $word ) >= $this->shortest() );
		if ( array() === $long ) {
			// Too short for the index: names that start with the search.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
			$ids = $this->db->get_col( self::prepared( $this->db, 'SELECT catalog_product_id FROM %i WHERE language = %s AND text LIKE %s ORDER BY catalog_product_id DESC LIMIT %d', $this->table(), $language, $this->db->esc_like( trim( $text ) ) . '%', $limit ) );

			return array_fill_keys( array_map( 'intval', $ids ), 0.0 );
		}
		$search = implode( ' ', $long );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$rows    = $this->db->get_results( self::prepared( $this->db, 'SELECT catalog_product_id, MATCH(text) AGAINST(%s IN NATURAL LANGUAGE MODE) AS score FROM %i WHERE language = %s AND MATCH(text) AGAINST(%s IN NATURAL LANGUAGE MODE) ORDER BY score DESC, catalog_product_id DESC LIMIT %d', $search, $this->table(), $language, $search, $limit ), ARRAY_A );
		$matches = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$matches[ (int) $row['catalog_product_id'] ] = (float) $row['score'];
		}

		return $matches;
	}

	/**
	 * Forgets products' rows.
	 *
	 * @param list<int> $catalog_product_ids Catalog products.
	 */
	public function remove( array $catalog_product_ids ): void {
		if ( array() !== $catalog_product_ids ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs appended after preparing.
			$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE catalog_product_id IN (', $this->table() ) . self::idList( $catalog_product_ids ) . ')' );
		}
	}

	/**
	 * The shortest word the index holds: the server's innodb_ft_min_token_size, 3 by default.
	 */
	private function shortest(): int {
		if ( null === $this->shortest ) {
			$size           = $this->db->get_var( 'SELECT @@innodb_ft_min_token_size' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a server setting.
			$this->shortest = is_numeric( $size ) ? max( 1, (int) $size ) : 3;
		}

		return $this->shortest;
	}

	/**
	 * The table.
	 */
	public function table(): string {
		return $this->db->prefix . 'mercatus_catalog_search';
	}
}
