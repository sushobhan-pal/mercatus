<?php
/**
 * A Tier 2 attribute (DATA-2, CAT-2, CTL-31, CTL-37).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

/**
 * Its type is fixed once it's created, since products' values follow it.
 */
final readonly class Attribute {

	/**
	 * Creates the attribute.
	 *
	 * @param int                   $id             Attribute.
	 * @param string                $slug           Slug.
	 * @param string                $name           Name, in the site's language.
	 * @param array<string, string> $i18n           Name by language (CTL-45).
	 * @param string                $type           Type name (CTL-37).
	 * @param string                $unit           Unit, for a number.
	 * @param bool                  $filterable     Whether buyers filter by it.
	 * @param int                   $wooAttributeId The shared variation attribute it mirrors, or 0 (CTL-42).
	 * @param int                   $sortOrder      Place among attributes.
	 * @param int                   $version        Version (PLAT-9).
	 */
	public function __construct(
		public int $id,
		public string $slug,
		public string $name,
		public array $i18n,
		public string $type,
		public string $unit,
		public bool $filterable,
		public int $wooAttributeId,
		public int $sortOrder,
		public int $version,
	) {}

	/**
	 * Its type; an unknown one, such as a type whose module is off, reads as a select.
	 */
	public function type(): AttributeType {
		return AttributeTypes::of( $this->type ) ?? new SelectAttributeType();
	}

	/**
	 * Its name in a language, falling back to its own (CTL-45).
	 *
	 * @param string $language Language, or '' for its own.
	 */
	public function nameIn( string $language ): string {
		return $this->i18n[ $language ] ?? $this->name;
	}

	/**
	 * Whether it mirrors a shared variation attribute (CTL-42).
	 */
	public function linked(): bool {
		return AttributeTiers::linked( $this->wooAttributeId );
	}

	/**
	 * From a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function fromArray( array $row ): self {
		return new self(
			(int) $row['id'],
			(string) $row['slug'],
			(string) $row['name'],
			self::names( $row['i18n'] ?? '' ),
			(string) $row['type'],
			(string) $row['unit'],
			'1' === (string) $row['is_filterable'],
			(int) $row['woo_attribute_id'],
			(int) $row['sort_order'],
			(int) $row['version'],
		);
	}

	/**
	 * Names by language, from their JSON.
	 *
	 * @param mixed $json JSON.
	 * @return array<string, string>
	 */
	public static function names( mixed $json ): array {
		$decoded = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
		$names   = array();
		foreach ( is_array( $decoded ) ? $decoded : array() as $language => $name ) {
			if ( is_string( $name ) && '' !== $name ) {
				$names[ (string) $language ] = $name;
			}
		}

		return $names;
	}
}
