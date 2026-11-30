<?php
/**
 * A product's translations (PLAT-11, CTL-25).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Domain\Product;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Infrastructure\I18n\Multilingual;

/**
 * One family: the catalog product's WooCommerce product, in its original language, and its translations, which
 * are WooCommerce products of their own linked through the multilingual plugin. They share one offer and one
 * stock. A translation holds its own name, descriptions and slug and its variations' descriptions; everything
 * else, the price and stock copies and the status included, is copied from the original after every change.
 * Without a multilingual plugin, a product has no translations.
 */
final class ProductTranslations {

	private const GROUP = 'mercatus_offers';

	private const TTL = 3600;

	/**
	 * Creates the service.
	 *
	 * @param Multilingual      $languages The multilingual plugin.
	 * @param WooCatalog        $woo       WooCommerce.
	 * @param ProductRepository $products  Catalog products.
	 * @param CachePort         $cache     Cache.
	 */
	public function __construct( private Multilingual $languages, private WooCatalog $woo, private ProductRepository $products, private CachePort $cache ) {}

	/**
	 * The active languages; empty without a multilingual plugin.
	 *
	 * @return list<string>
	 */
	public function languages(): array {
		return $this->languages->languages();
	}

	/**
	 * The language the visitor reads, or ''.
	 */
	public function current(): string {
		return $this->languages->currentLanguage();
	}

	/**
	 * A product's language, or ''.
	 *
	 * @param int $woo_id WooCommerce product.
	 */
	public function languageOf( int $woo_id ): string {
		return $this->languages->postLanguage( $woo_id, 'product' );
	}

	/**
	 * The family a product belongs to, by language, itself included.
	 *
	 * @param int $woo_id WooCommerce product.
	 * @return array<string, int>
	 */
	public function family( int $woo_id ): array {
		$family = array() === $this->languages() ? array() : $this->languages->postTranslations( $woo_id, 'product' );

		return array() === $family ? array( $this->languageOf( $woo_id ) => $woo_id ) : $family;
	}

	/**
	 * The catalog product a translation belongs to, or 0 for a product that isn't one (CTL-3).
	 *
	 * @param int $woo_id WooCommerce product.
	 */
	public function catalogIdOf( int $woo_id ): int {
		if ( array() === $this->languages() ) {
			return 0;
		}
		$key    = 'translation:' . $woo_id;
		$cached = $this->cache->get( self::GROUP, $key );
		if ( is_int( $cached ) && $cached > 0 ) {
			return $cached;
		}
		foreach ( $this->family( $woo_id ) as $member ) {
			$product = $member === $woo_id ? null : $this->products->byWooId( $member );
			if ( null !== $product ) {
				$this->cache->set( self::GROUP, $key, $product->id, self::TTL );

				return $product->id;
			}
		}

		return 0;
	}

	/**
	 * Each other language's translation, for the product form: its ID once it exists, its own text, and its
	 * variations' descriptions by the original variation's ID.
	 *
	 * @param Product $product Catalog product.
	 * @return array<string, array<string, mixed>>
	 */
	public function read( Product $product ): array {
		$family   = $this->family( $product->wooProductId );
		$original = (string) array_search( $product->wooProductId, $family, true );
		$texts    = array();
		foreach ( $this->languages() as $language ) {
			if ( $language === $original ) {
				continue;
			}
			$id         = $family[ $language ] ?? 0;
			$content    = $id > 0 ? $this->woo->read( $id ) : null;
			$map        = $id > 0 ? $this->woo->variationMap( $id, $product->wooProductId, $this->linked() ) : array();
			$own        = array();
			$variations = is_array( $content['variations'] ?? null ) ? $content['variations'] : array();
			foreach ( $variations as $variation ) {
				$own[ (int) $variation['id'] ] = (string) $variation['description'];
			}
			$texts[ $language ] = array(
				'id'                => $id > 0 ? $id : null,
				'name'              => (string) ( $content['name'] ?? '' ),
				'short_description' => (string) ( $content['short_description'] ?? '' ),
				'description'       => (string) ( $content['description'] ?? '' ),
				'slug'              => (string) ( $content['slug'] ?? '' ),
				'variations'        => array_map(
					static fn( int $original_id, int $translation_id ): array => array(
						'id'          => $original_id,
						'description' => $own[ $translation_id ] ?? '',
					),
					array_keys( $map ),
					$map
				),
			);
		}

		return $texts;
	}

	/**
	 * Creates or changes translations from a product form (CTL-25), then brings them in step with the original.
	 *
	 * @param Product                             $product      Catalog product.
	 * @param int                                 $seller       Its seller.
	 * @param array<string, array<string, mixed>> $translations Valid translations by language.
	 */
	public function save( Product $product, int $seller, array $translations ): void {
		$family = $this->family( $product->wooProductId );
		foreach ( $translations as $language => $text ) {
			$descriptions = is_array( $text['variations'] ?? null ) ? $text['variations'] : array();
			unset( $text['variations'] );
			$id = $family[ $language ] ?? 0;
			if ( 0 === $id ) {
				$id = $this->woo->createTranslation( $product->wooProductId, $product->id, $seller, $text, $this->term( $language ) );
				$this->languages->linkTranslation( $product->wooProductId, $id, $language, 'product' );
				foreach ( $this->woo->syncTranslation( $id, $product->wooProductId, $product->id, $seller, $this->term( $language ), array(), $descriptions ) as $original => $variation ) {
					$this->languages->linkTranslation( $original, $variation, $language, 'product_variation' );
				}
				continue;
			}
			$map  = $this->woo->variationMap( $id, $product->wooProductId, $this->linked() );
			$mine = array();
			foreach ( $descriptions as $original => $description ) {
				if ( isset( $map[ $original ] ) ) {
					$mine[ $map[ $original ] ] = $description;
				}
			}
			$this->woo->updateTranslation( $id, $product->id, $seller, $text, $mine );
		}
	}

	/**
	 * Brings every translation in step with the original after a change to it (CTL-25).
	 *
	 * @param Product $product Catalog product.
	 * @param int     $seller  Its seller.
	 */
	public function sync( Product $product, int $seller ): void {
		if ( array() === $this->languages() ) {
			return;
		}
		foreach ( $this->family( $product->wooProductId ) as $language => $id ) {
			if ( $id === $product->wooProductId ) {
				continue;
			}
			$known = $this->woo->variationMap( $id, $product->wooProductId, $this->linked() );
			foreach ( array_diff_key( $this->woo->syncTranslation( $id, $product->wooProductId, $product->id, $seller, $this->term( $language ), $known ), $known ) as $original => $variation ) {
				$this->languages->linkTranslation( $original, $variation, $language, 'product_variation' );
			}
		}
	}

	/**
	 * A translation's variations by the original's.
	 *
	 * @param int     $woo_id  The translation.
	 * @param Product $product Its catalog product.
	 * @return array<int, int>
	 */
	public function variationsOf( int $woo_id, Product $product ): array {
		return $this->woo->variationMap( $woo_id, $product->wooProductId, $this->linked() );
	}

	/**
	 * Each language's name and link, for the cards (CTL-9, CTL-25); empty without translations.
	 *
	 * @param Product $product Catalog product.
	 * @return array<string, array{name: string, url: string}>
	 */
	public function cards( Product $product ): array {
		$family = array() === $this->languages() ? array() : $this->family( $product->wooProductId );
		$cards  = array();
		foreach ( count( $family ) > 1 ? $family : array() as $language => $id ) {
			$content = $this->woo->read( $id );
			if ( null !== $content ) {
				$cards[ $language ] = array(
					'name' => (string) $content['name'],
					'url'  => (string) $content['url'],
				);
			}
		}

		return $cards;
	}

	/**
	 * Translates a term into a language, by ID and taxonomy.
	 *
	 * @param string $language Language.
	 * @return callable(int, string): int
	 */
	private function term( string $language ): callable {
		return fn( int $id, string $taxonomy ): int => $this->languages->translatedTerm( $id, $taxonomy, $language );
	}

	/**
	 * A variation's translations, by language.
	 *
	 * @return callable(int): array<string, int>
	 */
	private function linked(): callable {
		return fn( int $variation_id ): array => $this->languages->postTranslations( $variation_id, 'product_variation' );
	}
}
