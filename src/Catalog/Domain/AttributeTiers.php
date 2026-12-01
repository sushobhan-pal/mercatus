<?php
/**
 * The two-tier attribute rule (CAT-2, CTL-31).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

/**
 * Tier 1 attributes are WooCommerce's own and only make a variable product's variations. Everything buyers
 * filter by or read as a specification is Tier 2: rows in Mercatus's tables, never a global `pa_*` taxonomy
 * (G-DB-2). A Tier 2 slug is lower-case letters, digits and hyphens, so it can never be taken for one.
 */
final class AttributeTiers {

	public const TIER_1 = 1;

	public const TIER_2 = 2;

	public const SLUG_MAX = 100;

	/**
	 * The tier an attribute belongs to.
	 *
	 * @param bool $makes_variations Whether it makes a product's purchasable variations.
	 */
	public static function tierOf( bool $makes_variations ): int {
		return $makes_variations ? self::TIER_1 : self::TIER_2;
	}

	/**
	 * Whether a slug can be a Tier 2 attribute's or value's.
	 *
	 * @param string $slug Slug.
	 */
	public static function validSlug( string $slug ): bool {
		return strlen( $slug ) <= self::SLUG_MAX && 1 === preg_match( '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $slug );
	}

	/**
	 * Whether a Tier 2 attribute mirrors a shared variation attribute (CTL-42). It's still a Tier 2 row: its
	 * values mirror WooCommerce's terms, and administrators change those in WooCommerce.
	 *
	 * @param int $woo_attribute_id WooCommerce attribute, or 0.
	 */
	public static function linked( int $woo_attribute_id ): bool {
		return $woo_attribute_id > 0;
	}
}
