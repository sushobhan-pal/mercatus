<?php
/**
 * What WooCommerce's storefront asks the catalog: whether a product sells, and who sells it (CTL-13, CTL-16).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Application\CatalogSettings;
use Mercatus\Core\Catalog\Domain\Product;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Contracts\Settings\SettingsReader;
use Mercatus\Core\Store\Infrastructure\Stores;
use WC_Product;
use WC_Product_Variation;
use WP_Block;
use WP_Block_Template;
use WP_Post;

/**
 * A catalog product is purchasable only while buyers may see it: approved, its offer active and its store
 * open, and a variation only while it's enabled; WooCommerce's own answer still has to be yes. "Sold by" names
 * the product's store with a link to its page, or the site for the marketplace's own products, through
 * WooCommerce's template hooks in classic themes and the `mercatus/sold-by` block in block themes.
 *
 * A list's products are loaded together: each one's row and its store's status in one query on a miss, and
 * from the cache afterwards, under the product's revision. The store's status from that query answers once;
 * after that it's read from the store, whose cache changes at once, so a store that closes stops selling at
 * once even in a long-running process.
 */
final class CatalogStorefront {

	private const GROUP = 'mercatus_availability';

	private const TTL = 3600;

	/**
	 * Rows by WooCommerce product, for this request: empty for a product that isn't the catalog's.
	 *
	 * @var array<int, array<string, string|null>>
	 */
	private array $known = array();

	/**
	 * Creates the service.
	 *
	 * @param Products               $products     Products, for variations.
	 * @param AvailabilityRepository $availability The projection.
	 * @param Stores                 $stores       Stores, for whether a cached product's store is open.
	 * @param SettingsReader         $settings     Settings.
	 * @param CachePort              $cache        Cache.
	 * @param ProductTranslations    $translations Translations, whose pages show their family's product (CTL-25).
	 */
	public function __construct( private Products $products, private AvailabilityRepository $availability, private Stores $stores, private SettingsReader $settings, private CachePort $cache, private ProductTranslations $translations ) {}

	/**
	 * For `the_posts`: loads a front-end list's products together.
	 *
	 * @param mixed $posts Posts.
	 * @return mixed
	 */
	public function prefetch( mixed $posts ): mixed {
		if ( is_array( $posts ) && ! is_admin() ) {
			$this->load( array_values( array_map( static fn( WP_Post $post ): int => $post->ID, array_filter( $posts, static fn( mixed $post ): bool => $post instanceof WP_Post && 'product' === $post->post_type ) ) ) );
		}

		return $posts;
	}

	/**
	 * For `woocommerce_is_purchasable` and `woocommerce_variation_is_purchasable`.
	 *
	 * @param mixed $purchasable WooCommerce's answer.
	 * @param mixed $product     The product or variation.
	 */
	public function purchasable( mixed $purchasable, mixed $product ): bool {
		if ( ! $purchasable || ! $product instanceof WC_Product ) {
			return (bool) $purchasable;
		}
		if ( $product instanceof WC_Product_Variation ) {
			return $this->products->sellable( $product->get_parent_id(), $product->get_id() ) ?? true;
		}
		$row = $this->row( $product->get_id() );

		return array() === $row || ( 'published' === $row['status'] && $this->open( $product->get_id() ) );
	}

	/**
	 * The "Sold by" line for a product, as HTML, or '' when it has none or the line is off.
	 *
	 * @param int $woo_id WooCommerce product.
	 */
	public function soldBy( int $woo_id ): string {
		$row = $this->settings->bool( CatalogSettings::SHOW_SOLD_BY ) && $woo_id > 0 ? $this->row( $woo_id ) : array();
		if ( array() === $row ) {
			return '';
		}
		$card = json_decode( (string) $row['card'], true );

		return self::line( is_array( $card ) && is_array( $card['store'] ?? null ) ? $card['store'] : null );
	}

	/**
	 * The "Sold by" line for a card's store, as HTML: the store's name linked to its page, or the site's name
	 * for the marketplace's own products.
	 *
	 * @param array<mixed>|null $store The card's store, or null.
	 */
	public static function line( ?array $store ): string {
		$name = null === $store
			? esc_html( (string) get_bloginfo( 'name' ) )
			: '<a href="' . esc_url( (string) ( $store['url'] ?? '' ) ) . '">' . esc_html( (string) ( $store['name'] ?? '' ) ) . '</a>';

		/* translators: %s: the store's name, or the site's for the marketplace's own products. */
		return sprintf( esc_html__( 'Sold by %s', 'mercatus' ), $name );
	}

	/**
	 * For WooCommerce's template hooks in classic themes: prints the current product's line.
	 */
	public function printSoldBy(): void {
		$line = wp_is_block_theme() ? '' : $this->soldBy( (int) get_the_ID() );
		if ( '' !== $line ) {
			echo '<p class="mercatus-sold-by">' . $line . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- soldBy() escapes its parts.
		}
	}

	/**
	 * The `mercatus/sold-by` block: the line for the product in its context, such as a product template's.
	 *
	 * @param mixed $attributes Attributes.
	 * @param mixed $content    Content.
	 * @param mixed $block      Block.
	 */
	public function soldByBlock( mixed $attributes = array(), mixed $content = '', mixed $block = null ): string {
		$id   = $block instanceof WP_Block && is_numeric( $block->context['postId'] ?? null ) ? (int) $block->context['postId'] : (int) get_the_ID();
		$line = 'product' === get_post_type( $id ) ? $this->soldBy( $id ) : '';

		return '' === $line ? '' : '<p ' . get_block_wrapper_attributes( array( 'class' => 'mercatus-sold-by' ) ) . '>' . $line . '</p>';
	}

	/**
	 * For `hooked_block_types`: places `mercatus/sold-by` after the product title in WooCommerce's block
	 * templates.
	 *
	 * @param mixed $hooked   Block types to insert.
	 * @param mixed $position before, after, first_child or last_child.
	 * @param mixed $anchor   The anchor block's type.
	 * @param mixed $context  The template, template part or pattern.
	 * @return mixed
	 */
	public function hookedBlocks( mixed $hooked, mixed $position, mixed $anchor, mixed $context ): mixed {
		if ( is_array( $hooked ) && 'after' === $position && 'core/post-title' === $anchor && $context instanceof WP_Block_Template && str_contains( $context->slug, 'product' ) && $this->settings->bool( CatalogSettings::SHOW_SOLD_BY ) ) {
			$hooked[] = 'mercatus/sold-by';
		}

		return $hooked;
	}

	/**
	 * A product's row, loading it when this request hasn't.
	 *
	 * @param int $woo_id WooCommerce product.
	 * @return array<string, string|null>
	 */
	private function row( int $woo_id ): array {
		$known = $this->known[ $woo_id ] ?? null;
		if ( null === $known || ( array() !== $known && ! $this->current( $known ) ) ) {
			unset( $this->known[ $woo_id ] );
			$this->load( array( $woo_id ) );
		}

		return $this->known[ $woo_id ] ?? array();
	}

	/**
	 * Whether a loaded row is still the product's current one.
	 *
	 * @param array<string, string|null> $row Row, with the revision it was loaded under.
	 */
	private function current( array $row ): bool {
		return (string) $this->cache->revision( AvailabilityProjector::productScope( (int) $row['catalog_product_id'] ) ) === $row['revision'];
	}

	/**
	 * Loads products' rows: from the cache under each product's revision, and the rest in one query.
	 *
	 * @param list<int> $woo_ids WooCommerce products.
	 */
	private function load( array $woo_ids ): void {
		$missing = array();
		foreach ( $woo_ids as $woo_id ) {
			if ( isset( $this->known[ $woo_id ] ) ) {
				continue;
			}
			$cached = $this->cache->get( self::GROUP, 'storefront:' . $woo_id );
			if ( is_array( $cached ) && $this->current( $cached ) ) {
				$this->known[ $woo_id ] = $cached;
				continue;
			}
			$missing[] = $woo_id;
		}
		$rows   = $this->availability->storefront( $missing );
		$family = array();
		foreach ( array() === $this->translations->languages() ? array() : array_diff( $missing, array_keys( $rows ) ) as $woo_id ) {
			$catalog_id = $this->translations->catalogIdOf( $woo_id );
			if ( $catalog_id > 0 ) {
				$family[ $woo_id ] = $catalog_id;
			}
		}
		$originals = $this->availability->storefrontOf( array_values( array_unique( $family ) ) );
		foreach ( $family as $woo_id => $catalog_id ) {
			if ( isset( $originals[ $catalog_id ] ) ) {
				$rows[ $woo_id ] = $originals[ $catalog_id ];
			}
		}
		foreach ( $missing as $woo_id ) {
			$row = $rows[ $woo_id ] ?? array();
			if ( array() !== $row ) {
				$row['revision'] = (string) $this->cache->revision( AvailabilityProjector::productScope( (int) $row['catalog_product_id'] ) );
				$cached          = $row;
				// The store's status is read from the store whenever the row comes from the cache.
				unset( $cached['store_status'], $cached['store_visibility'] );
				$this->cache->set( self::GROUP, 'storefront:' . $woo_id, $cached, self::TTL );
				$row['fresh'] = '1';
			}
			$this->known[ $woo_id ] = $row;
		}
	}

	/**
	 * Whether a loaded product's store is open: the marketplace always is (CTL-13).
	 *
	 * @param int $woo_id WooCommerce product, loaded.
	 */
	private function open( int $woo_id ): bool {
		$row       = $this->known[ $woo_id ] ?? array();
		$vendor_id = (int) ( $row['vendor_id'] ?? 0 );
		if ( Product::MARKETPLACE === $vendor_id ) {
			return true;
		}
		if ( isset( $row['fresh'] ) ) {
			// The query's answer is used once; later checks ask the store, which may have closed since.
			unset( $this->known[ $woo_id ]['fresh'] );

			return 'active' === $row['store_status'] && 'public' === $row['store_visibility'];
		}
		$pair = $this->stores->ofVendor( $vendor_id );

		return null !== $pair && $pair[0]->isListed();
	}
}
