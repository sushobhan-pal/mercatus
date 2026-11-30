<?php
/**
 * Full-text search over the search text, in each language (CTL-40).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Infrastructure\SearchRepository;
use Mercatus\Core\Kernel\Kernel;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Words match in any order and rank by relevance; words shorter than the index's minimum match names by
 * prefix; each language searches its own text. The rows are committed, since InnoDB's full-text index only
 * sees committed rows, and go when the class ends.
 */
final class CatalogFullTextSearchTest extends WP_UnitTestCase {

	private const ROWS = array(
		9101 => array( '', 'Cotton shirt, blue LS-1 Shirts Clothing Cotton' ),
		9102 => array( '', 'Denim jacket, blue DJ-7 Jackets Clothing Denim' ),
		9103 => array( '', 'TV stand in oak TVS-2 Furniture Oak' ),
		9104 => array( 'fr', 'Chemise en coton bleue LS-1 Chemises Vêtements Coton' ),
	);

	public static function wpSetUpBeforeClass(): void {
		global $wpdb;
		self::clear();
		foreach ( self::ROWS as $id => list( $language, $text ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the fixture.
			$wpdb->insert(
				$wpdb->prefix . 'mercatus_catalog_search',
				array(
					'catalog_product_id' => $id,
					'language'           => $language,
					'text'               => $text,
					'updated_at'         => '2026-11-30 12:00:00.000',
				)
			);
		}
	}

	public static function wpTearDownAfterClass(): void {
		self::clear();
		self::commit_transaction();
	}

	public function testWordsMatchInAnyOrderBestFirst(): void {
		$matches = self::search()->matching( '', 'blue cotton shirt', 10 );

		$this->assertSame( array( 9101, 9102 ), array_keys( $matches ), 'The shirt has every word; the jacket only "blue".' );
		$this->assertGreaterThan( $matches[9102], $matches[9101] );
	}

	public function testWordsTooShortForTheIndexMatchNamesByPrefix(): void {
		$this->assertSame( array( 9103 ), array_keys( self::search()->matching( '', 'TV', 10 ) ) );
	}

	public function testEachLanguageSearchesItsOwnText(): void {
		$this->assertSame( array( 9104 ), array_keys( self::search()->matching( 'fr', 'chemise coton', 10 ) ) );
		$this->assertSame( array(), self::search()->matching( '', 'chemise', 10 ) );
	}

	/**
	 * The search text.
	 *
	 * @throws RuntimeException When the kernel didn't boot.
	 */
	private static function search(): SearchRepository {
		return ( Kernel::instance() ?? throw new RuntimeException( 'The site kernel did not boot.' ) )->container()->get( SearchRepository::class );
	}

	/**
	 * Deletes the fixture's rows.
	 */
	private static function clear(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- the fixture's own integer IDs.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE catalog_product_id IN (', $wpdb->prefix . 'mercatus_catalog_search' ) . implode( ',', array_keys( self::ROWS ) ) . ')' );
	}
}
