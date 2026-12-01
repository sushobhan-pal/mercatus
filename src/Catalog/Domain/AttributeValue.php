<?php
/**
 * A Tier 2 attribute value (DATA-2, CAT-2, CTL-38).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

/**
 * A value a vendor added names them, so administrators can find and tidy it.
 */
final readonly class AttributeValue {

	/**
	 * Creates the value.
	 *
	 * @param int                   $id          Value.
	 * @param int                   $attributeId Its attribute.
	 * @param string                $slug        Slug.
	 * @param string                $name        Name, in the language it was created in.
	 * @param array<string, string> $i18n        Name by language (CTL-45).
	 * @param int                   $termId      The WooCommerce term it mirrors, or 0 (CTL-42).
	 * @param int                   $createdBy   The vendor who added it, or 0.
	 * @param int                   $sortOrder   Place among its attribute's values.
	 * @param int                   $version     Version (PLAT-9).
	 */
	public function __construct(
		public int $id,
		public int $attributeId,
		public string $slug,
		public string $name,
		public array $i18n,
		public int $termId,
		public int $createdBy,
		public int $sortOrder,
		public int $version,
	) {}

	/**
	 * Its name in a language, falling back to its own (CTL-45).
	 *
	 * @param string $language Language, or '' for its own.
	 */
	public function nameIn( string $language ): string {
		return $this->i18n[ $language ] ?? $this->name;
	}

	/**
	 * From a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function fromArray( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['attribute_id'],
			(string) $row['slug'],
			(string) $row['name'],
			Attribute::names( $row['i18n'] ?? '' ),
			(int) $row['term_id'],
			(int) $row['created_by'],
			(int) $row['sort_order'],
			(int) $row['version'],
		);
	}
}
