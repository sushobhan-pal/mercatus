<?php
/**
 * The category index follows WooCommerce's categories, in every language (CAT-3, CTL-30).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Catalog\Infrastructure\CategoryIndex;
use Mercatus\Core\Shared\Events\EventLane;
use Mercatus\Core\Tests\Integration\Support\FakePolylang;
use WP_UnitTestCase;

/**
 * Created, renamed, reordered, moved and deleted categories are indexed at once; the sync repairs what no hook
 * reports, such as translations a multilingual plugin links afterwards.
 */
final class CategoryIndexSyncTest extends WP_UnitTestCase {

	use CatalogTestHelpers;
	use MultilingualTestHelpers;

	public function tear_down(): void {
		$this->monolingual();
		parent::tear_down();
	}

	public function testANewCategoryIsIndexedAtOnceWithItsPlaceInTheTree(): void {
		$maps     = self::category( 'Maps' );
		$charts   = self::category( 'Sea charts', $maps );
		$atlantic = self::category( 'Atlantic', $charts );

		$rows = self::index()->rows( array( $maps, $charts, $atlantic ) );

		$this->assertSame( array( "/{$maps}/", "/{$maps}/{$charts}/", "/{$maps}/{$charts}/{$atlantic}/" ), array( $rows[ $maps ]['path'], $rows[ $charts ]['path'], $rows[ $atlantic ]['path'] ) );
		$this->assertSame( array( 0, 1, 2 ), array( $rows[ $maps ]['depth'], $rows[ $charts ]['depth'], $rows[ $atlantic ]['depth'] ) );
		$this->assertSame( array( false, false, true ), array( $rows[ $maps ]['is_leaf'], $rows[ $charts ]['is_leaf'], $rows[ $atlantic ]['is_leaf'] ) );
		$this->assertSame( array( $maps, '' ), array( $rows[ $maps ]['original_id'], $rows[ $maps ]['language'] ), 'Without a multilingual plugin, each category is its own original.' );
	}

	public function testARenameOrANewPlaceAmongItsSiblingsIsIndexedAtOnce(): void {
		$maps    = self::category( 'Maps' );
		$version = self::index()->rows( array( $maps ) )[ $maps ]['version'];

		wp_update_term( $maps, 'product_cat', array( 'name' => 'Old maps' ) );
		update_term_meta( $maps, 'order', 3 );

		$row = self::index()->rows( array( $maps ) )[ $maps ];
		$this->assertSame( array( 'Old maps', 3 ), array( $row['name'], $row['sort_order'] ) );
		$this->assertGreaterThan( $version, $row['version'] );
	}

	public function testAMovedCategoryTakesItsBranchAlong(): void {
		$maps     = self::category( 'Maps' );
		$prints   = self::category( 'Prints' );
		$charts   = self::category( 'Sea charts', $maps );
		$atlantic = self::category( 'Atlantic', $charts );

		wp_update_term( $charts, 'product_cat', array( 'parent' => absint( $prints ) ) );

		$rows = self::index()->rows( array( $maps, $prints, $charts, $atlantic ) );
		$this->assertSame( "/{$prints}/{$charts}/{$atlantic}/", $rows[ $atlantic ]['path'] );
		$this->assertSame( array( 1, 2 ), array( $rows[ $charts ]['depth'], $rows[ $atlantic ]['depth'] ) );
		$this->assertSame( array( true, false ), array( $rows[ $maps ]['is_leaf'], $rows[ $prints ]['is_leaf'] ), 'Maps lost its only child; Prints gained one.' );
	}

	public function testADeletedCategorysChildrenMoveUpToItsParent(): void {
		$maps     = self::category( 'Maps' );
		$charts   = self::category( 'Sea charts', $maps );
		$atlantic = self::category( 'Atlantic', $charts );

		wp_delete_term( $charts, 'product_cat' );

		$rows = self::index()->rows( array( $maps, $charts, $atlantic ) );
		$this->assertArrayNotHasKey( $charts, $rows );
		$this->assertSame( array( $maps, "/{$maps}/{$atlantic}/", 1 ), array( $rows[ $atlantic ]['parent_id'], $rows[ $atlantic ]['path'], $rows[ $atlantic ]['depth'] ) );
		$this->assertFalse( $rows[ $maps ]['is_leaf'] );
	}

	public function testTheSyncRepairsWhatNoHookReported(): void {
		global $wpdb;
		$maps   = self::category( 'Maps' );
		$charts = self::category( 'Sea charts', $maps );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- changes behind WordPress's back, as a broken import might.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET name = %s WHERE term_id = %d', $wpdb->terms, 'Nautical charts', $charts ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lost row.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE category_id = %d', $wpdb->prefix . 'mercatus_categories', $maps ) );

		$this->assertGreaterThan( 0, self::index()->sync() );

		$rows = self::index()->rows( array( $maps, $charts ) );
		$this->assertSame( array( "/{$maps}/", 'Nautical charts' ), array( $rows[ $maps ]['path'], $rows[ $charts ]['name'] ) );
		$this->assertSame( 0, self::index()->sync(), 'Nothing left to repair.' );
	}

	public function testEveryChangeQueuesASyncUnderOneCoalescingKey(): void {
		self::category( 'Maps' );
		self::category( 'Prints' );

		$this->assertSame( array( array( EventLane::Bulk->value, 'catalog_categories' ) ), self::queued( 'catalog.categories.sync' ), 'However many changes queue it, the bulk lane handles only the newest.' );
	}

	/**
	 * @dataProvider plugins
	 *
	 * @param string $plugin wpml or polylang.
	 */
	public function testATranslationSharesItsOriginalsPlaceAndListsInItsLanguage( string $plugin ): void {
		$this->multilingual( $plugin );
		$maps          = self::category( 'Maps' );
		$charts        = self::category( 'Sea charts', $maps );
		$cartes        = self::category( 'Cartes' );
		$cartes_marine = self::category( 'Cartes marines', $cartes );
		$this->linkTermInPlugin( $maps, $cartes, 'fr' );
		$this->linkTermInPlugin( $charts, $cartes_marine, 'fr' );

		self::index()->sync();

		$rows = self::index()->rows( array( $cartes, $cartes_marine ) );
		$this->assertSame( array( $maps, 'fr', "/{$maps}/" ), array( $rows[ $cartes ]['original_id'], $rows[ $cartes ]['language'], $rows[ $cartes ]['path'] ) );
		$this->assertSame( array( $charts, "/{$maps}/{$charts}/", 1 ), array( $rows[ $cartes_marine ]['original_id'], $rows[ $cartes_marine ]['path'], $rows[ $cartes_marine ]['depth'] ) );
		wp_set_current_user( 0 );
		$this->reading( 'fr' );
		$this->assertSame( array( 'Cartes' ), self::names( $this->data( $this->request( 'GET', '/catalog/categories' ), 200 ) ) );
		$this->assertSame( array( 'Cartes marines' ), self::names( $this->data( $this->request( 'GET', '/catalog/categories', array( 'parent_id' => $maps ) ), 200 ) ), 'A parent named in English means its French translation.' );
		$this->reading( 'en' );
		$english = self::names( $this->data( $this->request( 'GET', '/catalog/categories' ), 200 ) );
		$this->assertContains( 'Maps', $english );
		$this->assertNotContains( 'Cartes', $english );
	}

	/**
	 * Links a category as another's translation, as the plugin's own tools do.
	 *
	 * @param int    $original_id    Category it translates.
	 * @param int    $translation_id Translation.
	 * @param string $language       Language.
	 */
	private function linkTermInPlugin( int $original_id, int $translation_id, string $language ): void {
		if ( null !== $this->wpml ) {
			$this->wpml->linkTerm( $original_id, $translation_id, $language );

			return;
		}
		FakePolylang::linkTerm( $original_id, $translation_id, $language );
	}

	/**
	 * Creates a product category.
	 *
	 * @param string $name      Name.
	 * @param int    $parent_id Parent, or 0.
	 */
	private static function category( string $name, int $parent_id = 0 ): int {
		$term = wp_insert_term( $name, 'product_cat', array( 'parent' => absint( $parent_id ) ) );
		if ( ! is_array( $term ) ) {
			self::fail( 'The category could not be created.' );
		}

		return (int) $term['term_id'];
	}

	/**
	 * The index.
	 */
	private static function index(): CategoryIndex {
		return self::kernel()->container()->get( CategoryIndex::class );
	}

	/**
	 * The lanes and coalescing keys of the events of a name that wait in the outbox.
	 *
	 * @param string $name Event.
	 * @return list<array{0: string, 1: string}>
	 */
	private static function queued( string $name ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading the outbox the commands wrote.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT lane, coalesce_key FROM %i WHERE event_name = %s AND status = %s', $wpdb->prefix . 'mercatus_events_outbox', $name, 'pending' ), ARRAY_A );

		return array_values( array_map( static fn( array $row ): array => array( (string) $row['lane'], (string) $row['coalesce_key'] ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * The names in a list.
	 *
	 * @param array<string, mixed> $page A list response.
	 * @return list<string>
	 */
	private static function names( array $page ): array {
		return array_map( 'strval', array_column( (array) $page['items'], 'name' ) );
	}
}
