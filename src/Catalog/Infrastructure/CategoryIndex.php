<?php
/**
 * The category index, kept in step with WooCommerce's product categories (CAT-3, CTL-17, CTL-30).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Domain\CategoryPath;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Infrastructure\Database\PreparesQueries;
use Mercatus\Core\Infrastructure\I18n\Multilingual;
use Mercatus\Core\Shared\Clock\Clock;
use Mercatus\Core\Shared\Events\EventLane;
use Mercatus\Core\Shared\Events\EventPublisher;
use Mercatus\Core\Shared\Http\ListRequest;
use Mercatus\Core\Shared\Persistence\TransactionRunner;
use wpdb;

/**
 * Administrators keep managing categories in WooCommerce; Mercatus indexes every one of them, in every
 * language. A row names its original, the category in the site's default language (or itself), and its path
 * holds originals, so branches, filters and attribute maps are the same in every language while lists show
 * the visitor's own categories.
 *
 * A category that's created, renamed, moved or reordered is indexed at once, and a moved branch's paths
 * change in one statement. Every change also queues a full sync on the bulk lane, coalesced, which catches
 * what no hook reports: a multilingual plugin linking translations after the category is saved, and children
 * WordPress moves up when their parent is deleted. The nightly reconciler queues one too (CTL-12).
 *
 * @phpstan-import-type CategoryRow from CategoryRepository
 */
final class CategoryIndex {

	use PreparesQueries;

	public const TAXONOMY = 'product_cat';

	/**
	 * The cache revision every change to the index bumps (PLAT-5).
	 */
	public const SCOPE = 'catalog-categories';

	private const GROUP = 'mercatus_categories';

	private const TTL = 3600;

	/**
	 * Creates the index.
	 *
	 * @param CategoryRepository $categories   The index's table.
	 * @param CategoryMapRepository $maps       Attribute maps, which follow their categories (CTL-33).
	 * @param Multilingual       $languages    The multilingual plugin, if any.
	 * @param TransactionRunner  $transactions Transactions.
	 * @param EventPublisher     $events       Events.
	 * @param Clock              $clock        Clock.
	 * @param CachePort          $cache        Cache.
	 * @param wpdb               $db           WordPress database, for its terms.
	 * @param FacetWalk          $walk         A moved branch's products, whose facets name its ancestors.
	 */
	public function __construct(
		private CategoryRepository $categories,
		private CategoryMapRepository $maps,
		private Multilingual $languages,
		private TransactionRunner $transactions,
		private EventPublisher $events,
		private Clock $clock,
		private CachePort $cache,
		private wpdb $db,
		private FacetWalk $walk,
	) {}

	/**
	 * Rebuilds the whole index from WooCommerce's categories and writes only what changed. Returns how many
	 * rows changed.
	 */
	public function sync(): int {
		$terms            = $this->terms( null );
		$default_language = $this->languages->defaultLanguage();
		$language         = array();
		$original         = array();
		foreach ( array_keys( $terms ) as $id ) {
			$language[ $id ] = $this->languages->termLanguage( $id, self::TAXONOMY );
			$original[ $id ] = $this->original( $id, $default_language, $terms );
		}
		// The tree of originals: each one's parent, as an original too.
		$parents = array();
		foreach ( $terms as $id => $term ) {
			if ( $original[ $id ] === $id ) {
				$parents[ $id ] = isset( $terms[ $term['parent'] ] ) ? $original[ $term['parent'] ] : 0;
			}
		}
		$paths  = CategoryPath::forest( $parents );
		$leaves = CategoryPath::leaves( array_map( static fn( array $term ): int => $term['parent'], $terms ) );
		$rows   = array();
		foreach ( $terms as $id => $term ) {
			$rows[ $id ] = self::row( $id, $term, $original[ $id ], $language[ $id ], $paths[ $original[ $id ] ] ?? CategoryPath::of( array(), $original[ $id ] ), $leaves[ $id ] ?? true );
		}
		$existing = $this->categories->all();
		$gone     = array_values( array_diff( array_keys( $existing ), array_keys( $rows ) ) );
		$moved    = array();
		foreach ( $rows as $id => $row ) {
			if ( $row['original_id'] === $id && isset( $existing[ $id ] ) && $existing[ $id ]['path'] !== $row['path'] ) {
				$moved[ $id ] = $row['path'];
			}
		}
		$changed = (int) $this->transactions->run(
			function () use ( $rows, $existing, $gone, $moved ): int {
				$changed = $this->categories->save( $rows, $existing, $gone, $this->clock->now() );
				if ( $changed > 0 ) {
					$this->maps->repath();
				}
				foreach ( $moved as $id => $path ) {
					// The top of each moved branch: its products' facets name the branch's new ancestors.
					$parent = CategoryPath::ids( $path );
					array_pop( $parent );
					if ( ! isset( $moved[ (int) end( $parent ) ] ) ) {
						$this->walk->queue( FacetRepository::CATEGORY, $id );
					}
				}

				return $changed;
			}
		);
		if ( $changed > 0 ) {
			$this->cache->bumpRevision( self::SCOPE );
		}

		return $changed;
	}

	/**
	 * Indexes one category as WooCommerce has it now; a category that's gone is forgotten.
	 *
	 * @param int $term_id The category's term.
	 */
	public function index( int $term_id ): void {
		$term = $this->terms( array( $term_id ) )[ $term_id ] ?? null;
		if ( null === $term ) {
			$this->remove( $term_id );

			return;
		}
		$default_language = $this->languages->defaultLanguage();
		$original         = $this->original( $term_id, $default_language, null );
		$parent           = $term['parent'];
		$parent_row       = $parent > 0 ? ( $this->categories->byIds( array( $parent ) )[ $parent ] ?? null ) : null;
		$parent_original  = $parent > 0 ? ( $parent_row['original_id'] ?? $this->original( $parent, $default_language, null ) ) : 0;
		$known            = $this->categories->byIds( array_values( array_unique( array( $term_id, $original, $parent_original ) ) ) );
		if ( $original !== $term_id && isset( $known[ $original ] ) ) {
			// A translation shares its original's place in the tree.
			$path = $known[ $original ]['path'];
		} else {
			$path = ( $parent_original > 0 && isset( $known[ $parent_original ] ) ? $known[ $parent_original ]['path'] : '/' ) . $original . '/';
		}
		$language = $this->languages->termLanguage( $term_id, self::TAXONOMY );
		$this->transactions->run(
			function () use ( $term_id, $term, $original, $language, $path, $known ): void {
				$now = $this->clock->now();
				$old = $known[ $term_id ] ?? null;
				if ( null !== $old && $original === $term_id && $old['path'] !== $path ) {
					// The branch moved: its paths, and its translations', change in one statement.
					$this->categories->moveBranch( $old['path'], $path, CategoryPath::depth( $path ) - CategoryPath::depth( $old['path'] ), $now );
					$this->maps->moveBranch( $old['path'], $path );
					$this->walk->queue( FacetRepository::CATEGORY, $term_id );
					$old = $this->categories->byIds( array( $term_id ) )[ $term_id ] ?? null;
				}
				$leaf = array() === $this->categories->childIds( array( $term_id ) );
				$this->categories->save( array( $term_id => self::row( $term_id, $term, $original, $language, $path, $leaf ) ), null === $old ? array() : array( $term_id => $old ), array(), $now );
				$this->categories->refreshLeaves( array( $term['parent'], $old['parent_id'] ?? 0 ), $now );
			}
		);
		$this->cache->bumpRevision( self::SCOPE );
	}

	/**
	 * Forgets a deleted category. WordPress has already moved its children up to its parent, so they're
	 * indexed again.
	 *
	 * @param int $term_id The category's term.
	 */
	public function remove( int $term_id ): void {
		$old = $this->categories->byIds( array( $term_id ) )[ $term_id ] ?? null;
		if ( null === $old ) {
			return;
		}
		$children = $this->categories->childIds( array( $term_id ) );
		$this->transactions->run(
			function () use ( $term_id, $old ): void {
				$now = $this->clock->now();
				$this->categories->save( array(), array(), array( $term_id ), $now );
				$this->categories->refreshLeaves( array( $old['parent_id'] ), $now );
				$this->maps->forgetCategory( $term_id );
			}
		);
		foreach ( $children as $child ) {
			$this->index( $child );
		}
		$this->cache->bumpRevision( self::SCOPE );
	}

	/**
	 * Queues a full sync on the bulk lane, coalesced, so a burst of changes syncs once.
	 */
	public function queueSync(): void {
		$this->transactions->run( fn() => $this->events->publish( 'catalog.categories.sync', 'category', 0, 0, array(), 1, EventLane::Bulk, 'catalog_categories' ) );
	}

	/**
	 * One level of the tree in the visitor's language, by name (CTL-17). A parent named in another language
	 * means its translation in this one.
	 *
	 * @param int         $parent_id Parent category, 0 for the top level.
	 * @param string      $search    Text the name contains, or ''.
	 * @param ListRequest $request   Page.
	 * @return list<CategoryRow>
	 */
	public function children( int $parent_id, string $search, ListRequest $request ): array {
		$language = $this->languages->currentLanguage();
		$page     = implode( '|', array( $request->perPage, $request->afterId ?? 0, (string) ( $request->afterValue ?? '' ), $search ) );

		return $this->cache->remember(
			self::GROUP,
			'children:' . $language . ':' . $parent_id . ':r' . $this->cache->revision( self::SCOPE ) . ':' . md5( $page ),
			self::TTL,
			function () use ( $parent_id, $language, $search, $request ): array {
				$row = $parent_id > 0 && '' !== $language ? ( $this->categories->byIds( array( $parent_id ) )[ $parent_id ] ?? null ) : null;
				if ( null !== $row && '' !== $row['language'] && $language !== $row['language'] ) {
					$parent_id = $this->categories->inLanguage( $row['original_id'], $language ) ?? $parent_id;
				}

				return $this->categories->children( $parent_id, $language, $search, $request );
			}
		);
	}

	/**
	 * A category's original, the category in the site's default language, or null when it's no category.
	 * Cached under the index's revision, so a catalog page resolves it without a query once warm.
	 *
	 * @param int $category_id Category, in any language.
	 */
	public function originalOf( int $category_id ): ?int {
		$original = $this->cache->remember(
			self::GROUP,
			'original:' . $category_id . ':r' . $this->cache->revision( self::SCOPE ),
			self::TTL,
			fn(): int => $this->categories->byIds( array( $category_id ) )[ $category_id ]['original_id'] ?? 0
		);

		return $original > 0 ? $original : null;
	}

	/**
	 * Original categories as the visitor's language has them: each one's translation, or itself where it has
	 * none (CTL-47). A language's whole map is cached under the index's revision, so this costs no query once
	 * warm, and none at all in the site's default language.
	 *
	 * @param list<int> $originals Original categories.
	 * @return array<int, int> Category in the visitor's language, by original.
	 */
	public function forVisitor( array $originals ): array {
		$language = $this->languages->currentLanguage();
		$map      = array();
		if ( array() !== $originals && '' !== $language && $language !== $this->languages->defaultLanguage() ) {
			$map = $this->cache->remember(
				self::GROUP,
				'translations:' . $language . ':r' . $this->cache->revision( self::SCOPE ),
				self::TTL,
				fn(): array => $this->categories->translationsIn( $language )
			);
		}
		$visitor = array();
		foreach ( $originals as $original ) {
			$visitor[ $original ] = $map[ $original ] ?? $original;
		}

		return $visitor;
	}

	/**
	 * A category's row, or null when it's no category. Cached under the index's revision, as `originalOf()` is.
	 *
	 * @param int $category_id Category, in any language.
	 * @return CategoryRow|null
	 */
	public function byId( int $category_id ): ?array {
		$row = $this->cache->remember(
			self::GROUP,
			'row:' . $category_id . ':r' . $this->cache->revision( self::SCOPE ),
			self::TTL,
			fn(): array|false => $this->categories->byIds( array( $category_id ) )[ $category_id ] ?? false
		);

		return false === $row ? null : $row;
	}

	/**
	 * Some categories' rows, by category.
	 *
	 * @param list<int> $ids Categories, in any language.
	 * @return array<int, CategoryRow>
	 */
	public function rows( array $ids ): array {
		return $this->categories->byIds( $ids );
	}

	/**
	 * The row a category should have.
	 *
	 * @param int                                                       $id       Category.
	 * @param array{name: string, slug: string, parent: int, order: int} $term     Its term.
	 * @param int                                                       $original Its original.
	 * @param string                                                    $language Its language, or ''.
	 * @param string                                                    $path     Its path, of originals.
	 * @param bool                                                      $leaf     Whether it has no children.
	 * @return CategoryRow
	 */
	private static function row( int $id, array $term, int $original, string $language, string $path, bool $leaf ): array {
		return array(
			'category_id' => $id,
			'original_id' => $original,
			'language'    => $language,
			'parent_id'   => $term['parent'],
			'path'        => $path,
			'depth'       => CategoryPath::depth( $path ),
			'is_leaf'     => $leaf,
			'sort_order'  => $term['order'],
			'name'        => $term['name'],
			'slug'        => $term['slug'],
			'version'     => 1,
		);
	}

	/**
	 * A category's original: its translation in the site's default language, or itself.
	 *
	 * @param int                                                                  $term_id          Category.
	 * @param string                                                               $default_language The default language, or ''.
	 * @param array<int, array{name: string, slug: string, parent: int, order: int}>|null $terms            Every category, to check the original is one, or null.
	 */
	private function original( int $term_id, string $default_language, ?array $terms ): int {
		if ( '' === $default_language ) {
			return $term_id;
		}
		$original = $this->languages->translatedTerm( $term_id, self::TAXONOMY, $default_language );

		return $original > 0 && ( null === $terms || isset( $terms[ $original ] ) ) ? $original : $term_id;
	}

	/**
	 * WooCommerce's product categories with their order, read from WordPress's term tables in one query, past
	 * any multilingual plugin's language filter.
	 *
	 * @param list<int>|null $ids Categories, or null for all.
	 * @return array<int, array{name: string, slug: string, parent: int, order: int}>
	 */
	private function terms( ?array $ids ): array {
		$query = self::prepared( $this->db, 'SELECT t.term_id, t.name, t.slug, tt.parent, (SELECT m.meta_value FROM %i m WHERE m.term_id = t.term_id AND m.meta_key = %s ORDER BY m.meta_id LIMIT 1) AS sort_order FROM %i t JOIN %i tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s', $this->db->termmeta, 'order', $this->db->terms, $this->db->term_taxonomy, self::TAXONOMY );
		if ( null !== $ids ) {
			if ( array() === $ids ) {
				return array();
			}
			$query .= ' AND t.term_id IN (' . self::idList( $ids ) . ')';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- a read of WordPress's term tables; integer IDs appended after preparing.
		$rows  = $this->db->get_results( $query, ARRAY_A );
		$terms = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$terms[ (int) $row['term_id'] ] = array(
				'name'   => (string) $row['name'],
				'slug'   => (string) $row['slug'],
				'parent' => (int) $row['parent'],
				'order'  => is_numeric( $row['sort_order'] ) ? (int) $row['sort_order'] : 0,
			);
		}

		return $terms;
	}
}
