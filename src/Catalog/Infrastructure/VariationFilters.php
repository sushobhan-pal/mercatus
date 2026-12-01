<?php
/**
 * Shared variation attributes as filters (CTL-42).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Domain\Attribute;
use Mercatus\Core\Catalog\Domain\AttributeTiers;
use Mercatus\Core\Catalog\Domain\AttributeValue;
use Mercatus\Core\Catalog\Domain\MultiSelectAttributeType;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Infrastructure\Database\PreparesQueries;
use Mercatus\Core\Infrastructure\I18n\Multilingual;
use Mercatus\Core\Shared\Clock\Clock;
use Mercatus\Core\Shared\Events\EventLane;
use Mercatus\Core\Shared\Events\EventPublisher;
use Mercatus\Core\Shared\Persistence\TransactionRunner;
use wpdb;

/**
 * Each shared variation attribute, a `pa_*` taxonomy, gets a linked multi-select in `attributes`, whose values
 * mirror its terms in the site's default language, with their translations' names as theirs in the other
 * languages (CTL-45), since facets reference Tier 2 values (DATA-2). They follow
 * WooCommerce's attribute and term changes, the terms vendors add included (CTL-21); a value whose term is gone
 * goes, and its products are walked (CTL-36). The attribute stays Tier 2: it's never a taxonomy of Mercatus's.
 */
final class VariationFilters {

	use PreparesQueries;

	/**
	 * Creates the mirror.
	 *
	 * @param AttributeRepository   $attributes   Attributes and values.
	 * @param CategoryMapRepository $maps         Category maps.
	 * @param Multilingual          $languages    The multilingual plugin, if any.
	 * @param TransactionRunner     $transactions Transactions.
	 * @param EventPublisher        $events       Events.
	 * @param Clock                 $clock        Clock.
	 * @param CachePort             $cache        Cache.
	 * @param FacetWalk             $walk         Products a gone value touched.
	 * @param wpdb                  $db           WordPress database, for the terms.
	 */
	public function __construct(
		private AttributeRepository $attributes,
		private CategoryMapRepository $maps,
		private Multilingual $languages,
		private TransactionRunner $transactions,
		private EventPublisher $events,
		private Clock $clock,
		private CachePort $cache,
		private FacetWalk $walk,
		private wpdb $db,
	) {}

	/**
	 * Mirrors every shared variation attribute, and forgets the ones WooCommerce no longer has.
	 */
	public function syncAll(): void {
		$seen = array();
		foreach ( array_keys( $this->wooAttributes( null ) ) as $woo_attribute_id ) {
			$seen[ $woo_attribute_id ] = true;
			$this->syncAttribute( $woo_attribute_id );
		}
		foreach ( $this->attributes->linked() as $linked ) {
			if ( ! isset( $seen[ $linked->wooAttributeId ] ) ) {
				$this->syncAttribute( $linked->wooAttributeId );
			}
		}
	}

	/**
	 * Mirrors a shared attribute's taxonomy, after one of its terms changed.
	 *
	 * @param string $taxonomy A `pa_*` taxonomy.
	 */
	public function syncTaxonomy( string $taxonomy ): void {
		foreach ( $this->wooAttributes( null ) as $id => $attribute ) {
			if ( 'pa_' . $attribute['name'] === $taxonomy ) {
				$this->syncAttribute( $id );
			}
		}
	}

	/**
	 * Mirrors one shared attribute and its terms; forgets it when WooCommerce no longer has it.
	 *
	 * @param int $woo_attribute_id WooCommerce attribute.
	 */
	public function syncAttribute( int $woo_attribute_id ): void {
		$woo    = $this->wooAttributes( $woo_attribute_id )[ $woo_attribute_id ] ?? null;
		$linked = $this->attributes->byWooAttribute( $woo_attribute_id );
		if ( null === $woo ) {
			if ( null !== $linked ) {
				$this->transactions->run(
					function () use ( $linked ): void {
						$this->maps->forgetAttribute( $linked->id );
						$this->attributes->delete( $linked->id );
						$this->walk->queue( $linked->id, 0 );
						$this->events->publish( 'catalog.attribute.deleted', 'attribute', $linked->id, $linked->version + 1, array( 'attribute_id' => $linked->id ) );
					}
				);
				$this->cache->bumpRevision( Attributes::SCOPE );
			}

			return;
		}
		$taxonomy = 'pa_' . $woo['name'];
		$label    = $woo['label'];
		$this->transactions->run(
			function () use ( $woo_attribute_id, $taxonomy, $label, $linked ): void {
				$now = $this->clock->now();
				if ( null === $linked ) {
					$id     = $this->attributes->insert(
						array(
							'slug'             => $this->slugFor( $taxonomy ),
							'name'             => $label,
							'type'             => MultiSelectAttributeType::NAME,
							'unit'             => '',
							'is_filterable'    => true,
							'sort_order'       => 0,
							'woo_attribute_id' => $woo_attribute_id,
						),
						$now
					);
					$linked = $this->attributes->byId( $id );
					$this->events->publish( 'catalog.attribute.created', 'attribute', $id, 1, array( 'attribute_id' => $id ) );
				} elseif ( $linked->name !== $label ) {
					$this->attributes->update( new Attribute( $linked->id, $linked->slug, $label, $linked->i18n, $linked->type, $linked->unit, $linked->filterable, $linked->wooAttributeId, $linked->sortOrder, $linked->version ), $linked->version, $now );
				}
				if ( null !== $linked ) {
					$this->syncValues( $linked->id, $taxonomy );
				}
			}
		);
		$this->cache->bumpRevision( Attributes::SCOPE );
	}

	/**
	 * Queues a full mirror on the bulk lane, coalesced: at activation and nightly.
	 */
	public function queueSync(): void {
		$this->transactions->run( fn() => $this->events->publish( 'catalog.variation_filters.sync', 'attribute', 0, 0, array(), 1, EventLane::Bulk, 'catalog_variation_filters' ) );
	}

	/**
	 * Mirrors a taxonomy's terms in the default language as the attribute's values.
	 *
	 * @param int    $attribute_id The linked attribute.
	 * @param string $taxonomy     Its taxonomy.
	 */
	private function syncValues( int $attribute_id, string $taxonomy ): void {
		$terms   = $this->terms( $taxonomy );
		$default = $this->languages->defaultLanguage();
		$others  = array_values( array_filter( $this->languages->languages(), static fn( string $language ): bool => $language !== $default ) );
		$values  = array();
		foreach ( $this->attributes->valuesOf( $attribute_id ) as $value ) {
			$values[ $value->termId ] = $value;
		}
		$now = $this->clock->now();
		foreach ( $terms as $term_id => $term ) {
			if ( '' !== $default && $this->languages->translatedTerm( $term_id, $taxonomy, $default ) !== $term_id ) {
				// A translation filters as its original does.
				continue;
			}
			$names = array();
			foreach ( $others as $language ) {
				$translation = $this->languages->translatedTerm( $term_id, $taxonomy, $language );
				if ( $translation !== $term_id && isset( $terms[ $translation ] ) ) {
					$names[ $language ] = $terms[ $translation ]['name'];
				}
			}
			ksort( $names );
			$value = $values[ $term_id ] ?? null;
			unset( $values[ $term_id ] );
			if ( null === $value ) {
				$this->attributes->insertValue( $attribute_id, $this->valueSlug( $attribute_id, $term['slug'] ), $term['name'], 0, $term['order'], $now, $term_id, $names );
				continue;
			}
			if ( $value->name !== $term['name'] || $value->i18n !== $names ) {
				$this->attributes->updateValue( new AttributeValue( $value->id, $value->attributeId, $value->slug, $term['name'], $names, $value->termId, $value->createdBy, $value->sortOrder, $value->version ), $value->version, $now );
				// Its products' search text holds its names (CTL-40).
				$this->walk->queue( $attribute_id, $value->id );
			}
		}
		foreach ( $values as $gone ) {
			$this->attributes->deleteValue( $gone->id );
			$this->walk->queue( $attribute_id, $gone->id );
		}
	}

	/**
	 * WooCommerce's shared attributes, read from its table: its own list is cached, and its hooks fire before
	 * that cache is cleared.
	 *
	 * @param int|null $id One attribute, or null for all.
	 * @return array<int, array{name: string, label: string}>
	 */
	private function wooAttributes( ?int $id ): array {
		$table = $this->db->prefix . 'woocommerce_attribute_taxonomies';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WooCommerce's attribute table, read past its cache.
		$rows       = null === $id ? $this->db->get_results( self::prepared( $this->db, 'SELECT attribute_id, attribute_name, attribute_label FROM %i', $table ), ARRAY_A ) : $this->db->get_results( self::prepared( $this->db, 'SELECT attribute_id, attribute_name, attribute_label FROM %i WHERE attribute_id = %d', $table, $id ), ARRAY_A );
		$attributes = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$attributes[ (int) $row['attribute_id'] ] = array(
				'name'  => (string) $row['attribute_name'],
				'label' => '' !== (string) $row['attribute_label'] ? (string) $row['attribute_label'] : (string) $row['attribute_name'],
			);
		}

		return $attributes;
	}

	/**
	 * A taxonomy's terms, read past any multilingual plugin's filter.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array<int, array{name: string, slug: string, order: int}>
	 */
	private function terms( string $taxonomy ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a read of WordPress's term tables.
		$rows  = $this->db->get_results( self::prepared( $this->db, 'SELECT t.term_id, t.name, t.slug, (SELECT m.meta_value FROM %i m WHERE m.term_id = t.term_id AND m.meta_key = %s ORDER BY m.meta_id LIMIT 1) AS sort_order FROM %i t JOIN %i tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s', $this->db->termmeta, 'order', $this->db->terms, $this->db->term_taxonomy, $taxonomy ), ARRAY_A );
		$terms = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$terms[ (int) $row['term_id'] ] = array(
				'name'  => (string) $row['name'],
				'slug'  => (string) $row['slug'],
				'order' => is_numeric( $row['sort_order'] ) ? (int) $row['sort_order'] : 0,
			);
		}

		return $terms;
	}

	/**
	 * A linked attribute's slug: `woo-` and its taxonomy's name, free among attributes.
	 *
	 * @param string $taxonomy A `pa_*` taxonomy.
	 */
	private function slugFor( string $taxonomy ): string {
		$base = 'woo-' . self::slug( substr( $taxonomy, 3 ) );
		$slug = $base;
		$n    = 2;
		while ( $this->attributes->slugTaken( $slug, 0 ) ) {
			$slug = $base . '-' . $n;
			++$n;
		}

		return $slug;
	}

	/**
	 * A value's slug from its term's, free among the attribute's values.
	 *
	 * @param int    $attribute_id Attribute.
	 * @param string $term_slug    The term's slug.
	 */
	private function valueSlug( int $attribute_id, string $term_slug ): string {
		$base = self::slug( $term_slug );
		$slug = $base;
		$n    = 2;
		while ( $this->attributes->valueSlugTaken( $attribute_id, $slug ) ) {
			$slug = $base . '-' . $n;
			++$n;
		}

		return $slug;
	}

	/**
	 * A Tier 2 slug from text: lower-case letters, digits and hyphens, or a short hash.
	 *
	 * @param string $text Text.
	 */
	private static function slug( string $text ): string {
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( urldecode( $text ) ) ) ), '-' );
		$slug = trim( substr( $slug, 0, AttributeTiers::SLUG_MAX - 10 ), '-' );

		return AttributeTiers::validSlug( $slug ) ? $slug : 'v-' . substr( md5( $text ), 0, 8 );
	}
}
