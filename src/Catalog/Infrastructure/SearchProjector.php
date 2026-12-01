<?php
/**
 * The search text, a projection rebuilt with the availability rows (CAT-5, DRY-2, CTL-40).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Domain\Product;
use Mercatus\Core\Infrastructure\Outbox\EventPayloadSerializer;
use Mercatus\Core\Shared\Clock\Clock;
use Mercatus\Core\Shared\Projection\Projector;

/**
 * One row per language: the product's name in that language, its SKUs, the names of its categories and their
 * ancestors in that language, and the names in that language of the values its facets hold, its variations'
 * included. Without a multilingual plugin there's one row, with no language.
 */
final class SearchProjector implements Projector {

	private const TEXT_MAX = 60000;

	/**
	 * Creates the projector.
	 *
	 * @param ProductRepository       $products       Catalog products.
	 * @param SearchRepository        $search         The search text.
	 * @param CategoryRepository      $categories     The category index.
	 * @param FacetRepository         $facets         The facet index, built just before: the product's values.
	 * @param AttributeRepository     $attributes     Values' names.
	 * @param ProductTranslations     $translations   Languages and translated names (CTL-25).
	 * @param WooCatalog              $woo            WooCommerce.
	 * @param Clock                   $clock          Clock.
	 */
	public function __construct(
		private ProductRepository $products,
		private SearchRepository $search,
		private CategoryRepository $categories,
		private FacetRepository $facets,
		private AttributeRepository $attributes,
		private ProductTranslations $translations,
		private WooCatalog $woo,
		private Clock $clock,
	) {}

	public function desired( int $key ): array {
		$product = $this->products->byId( $key );
		$content = null === $product || Product::DELETED === $product->status ? null : $this->woo->read( $product->wooProductId );
		if ( null === $product || null === $content ) {
			return array();
		}
		$skus = array( (string) ( $content['sku'] ?? '' ) );
		foreach ( is_array( $content['variations'] ?? null ) ? $content['variations'] : array() as $variation ) {
			$skus[] = is_array( $variation ) ? (string) ( $variation['sku'] ?? '' ) : '';
		}
		$value_ids = array();
		foreach ( $this->facets->rows( $key ) as $row ) {
			if ( '0' !== (string) $row['attribute_id'] && '0' !== (string) $row['value_id'] ) {
				$value_ids[] = (int) $row['value_id'];
			}
		}
		$values    = array_values( $this->attributes->valuesByIds( array_values( array_unique( $value_ids ) ) ) );
		$originals = $this->categories->ancestorsOf( array_values( array_filter( array_map( 'intval', is_array( $content['categories'] ?? null ) ? $content['categories'] : array() ) ) ) );
		$rows      = $this->categories->byOriginals( $originals );
		$cards     = $this->translations->cards( $product );
		$languages = $this->translations->languages();
		$desired   = array();
		foreach ( array() === $languages ? array( '' ) : $languages as $language ) {
			$names = array( (string) ( $cards[ $language ]['name'] ?? $content['name'] ) );
			foreach ( $originals as $original ) {
				$names[] = self::categoryName( $rows, $original, $language );
			}
			// Each language's values read in it, falling back to their own names (CTL-45).
			$value_names          = array_map( static fn( $value ): string => $value->nameIn( $language ), $values );
			$text                 = implode( ' ', array_unique( array_filter( array_merge( $names, $skus, $value_names ), static fn( string $part ): bool => '' !== trim( $part ) ) ) );
			$desired[ $language ] = array(
				'catalog_product_id' => (string) $key,
				'language'           => $language,
				'text'               => mb_substr( $text, 0, self::TEXT_MAX ),
			);
		}

		return $desired;
	}

	public function stored( int $key ): array {
		return $this->search->rows( $key );
	}

	public function write( int $key, array $upserts, array $deletes ): void {
		$this->search->write( $key, $upserts, $deletes, EventPayloadSerializer::format( $this->clock->now() ) );
	}

	public function scope( int $key ): string {
		return AvailabilityProjector::productScope( $key );
	}

	/**
	 * A category's name in a language: its translation's, or its own.
	 *
	 * @param array<int, array{category_id: int, original_id: int, language: string, name: string}> $rows     Every language's rows of the categories.
	 * @param int                                                                                    $original The category, as an original.
	 * @param string                                                                                 $language Language.
	 */
	private static function categoryName( array $rows, int $original, string $language ): string {
		$fallback = '';
		foreach ( $rows as $row ) {
			if ( $row['original_id'] !== $original ) {
				continue;
			}
			if ( $row['language'] === $language ) {
				return $row['name'];
			}
			if ( $row['category_id'] === $original ) {
				$fallback = $row['name'];
			}
		}

		return $fallback;
	}
}
