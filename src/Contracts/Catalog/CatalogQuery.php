<?php
/**
 * A catalog search (CAT-3, CAT-5, CTL-34).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Contracts\Catalog;

use InvalidArgumentException;

/**
 * Text, a category branch, attribute values, number ranges, a seller and a price range, sorted, with cursor
 * pagination (API-1). Every filter given must match; within one attribute, any of its values does.
 */
final readonly class CatalogQuery {

	public const MAX_PER_PAGE = 100;

	public const NEWEST = 'newest';

	public const PRICE = 'price';

	public const RELEVANCE = 'relevance';

	public const SORTS = array( self::NEWEST, self::PRICE, self::RELEVANCE );

	/**
	 * Creates a query.
	 *
	 * @param string                                      $text            Free text; empty for none.
	 * @param int|null                                    $categoryId      Category branch to search in, as the category in the site's default language.
	 * @param array<int, list<int>>                       $attributeValues Tier 2 attribute ID => value IDs, any of which matches.
	 * @param string|null                                 $cursor          Opaque cursor from a previous result.
	 * @param int                                         $perPage         Results per page, 1 to MAX_PER_PAGE.
	 * @param int|null                                    $vendorId        One seller's offers, 0 for the marketplace's own; null for all.
	 * @param string|null                                 $minPrice        Lowest price, an exact decimal; null for none.
	 * @param string|null                                 $maxPrice        Highest price, an exact decimal; null for none.
	 * @param array<int, array{min?: string, max?: string}> $numberRanges    Number attribute ID => its range, exact decimals.
	 * @param string                                      $sort            One of SORTS; relevance needs text.
	 * @param string                                      $language        The visitor's language, '' without a multilingual plugin.
	 * @throws InvalidArgumentException When the page size or the sort doesn't fit.
	 */
	public function __construct(
		public string $text = '',
		public ?int $categoryId = null,
		public array $attributeValues = array(),
		public ?string $cursor = null,
		public int $perPage = 24,
		public ?int $vendorId = null,
		public ?string $minPrice = null,
		public ?string $maxPrice = null,
		public array $numberRanges = array(),
		public string $sort = self::NEWEST,
		public string $language = '',
	) {
		if ( $perPage < 1 || $perPage > self::MAX_PER_PAGE ) {
			throw new InvalidArgumentException( 'A catalog page size is from 1 to 100.' );
		}
		if ( ! in_array( $sort, self::SORTS, true ) || ( self::RELEVANCE === $sort && '' === trim( $text ) ) ) {
			throw new InvalidArgumentException( 'A catalog sort is newest, price, or relevance with text.' );
		}
	}

	/**
	 * Whether it's only a category's, or the whole catalog's, list: the counts kept per category answer it.
	 */
	public function onlyBrowses(): bool {
		return '' === trim( $this->text ) && array() === $this->attributeValues && array() === $this->numberRanges && null === $this->vendorId && null === $this->minPrice && null === $this->maxPrice;
	}
}
