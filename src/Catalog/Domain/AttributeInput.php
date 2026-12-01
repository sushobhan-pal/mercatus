<?php
/**
 * What administrators may send for attributes, values and category maps (CTL-33, CTL-37, CTL-38).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

use Mercatus\Core\Shared\Errors\DomainError;

/**
 * Names arrive as plain text, already cleaned; slugs follow the Tier 2 rule (CAT-2). An attribute's type is
 * set once, when it's created.
 */
final class AttributeInput {

	public const NAME_MAX = 100;

	public const UNIT_MAX = 20;

	public const MAP_MAX = 200;

	private const SORT_MAX = 1000000;

	/**
	 * An attribute's valid fields; creating one needs a name and a type.
	 *
	 * @param array<string, mixed> $input    Fields.
	 * @param bool                 $creating Whether it creates.
	 * @return array{name?: string, slug?: string, type?: string, unit?: string, is_filterable?: bool, sort_order?: int}
	 * @throws DomainError When a field doesn't fit.
	 */
	public static function attribute( array $input, bool $creating ): array {
		$valid = self::common( $input, $creating );
		if ( $creating ) {
			$type = $input['type'] ?? null;
			if ( ! is_string( $type ) || ! in_array( $type, AttributeTypes::names(), true ) ) {
				throw self::invalid( 'type' );
			}
			$valid['type'] = $type;
		} elseif ( array_key_exists( 'type', $input ) ) {
			// Products' values follow the type, so it never changes.
			throw self::invalid( 'type' );
		}
		if ( array_key_exists( 'unit', $input ) ) {
			$unit = $input['unit'];
			if ( ! is_string( $unit ) || mb_strlen( trim( $unit ) ) > self::UNIT_MAX ) {
				throw self::invalid( 'unit' );
			}
			$valid['unit'] = trim( $unit );
		}
		if ( array_key_exists( 'is_filterable', $input ) ) {
			$valid['is_filterable'] = self::flag( 'is_filterable', $input['is_filterable'] );
		}

		return $valid;
	}

	/**
	 * A value's valid fields; creating one needs a name.
	 *
	 * @param array<string, mixed> $input    Fields.
	 * @param bool                 $creating Whether it creates.
	 * @return array{name?: string, slug?: string, sort_order?: int}
	 * @throws DomainError When a field doesn't fit.
	 */
	public static function value( array $input, bool $creating ): array {
		return self::common( $input, $creating );
	}

	/**
	 * Names in the site's other languages (CTL-45), by language. An empty name or null removes that language's.
	 *
	 * @param mixed        $input     Names by language.
	 * @param list<string> $languages The site's languages besides its default.
	 * @return array<string, string> By language; '' removes one.
	 * @throws DomainError When a language isn't one of them, or a name doesn't fit.
	 */
	public static function names( mixed $input, array $languages ): array {
		if ( ! is_array( $input ) || ( array() !== $input && array_is_list( $input ) ) ) {
			throw self::invalid( 'i18n' );
		}
		$names = array();
		foreach ( $input as $language => $name ) {
			$name = $name ?? '';
			if ( ! in_array( (string) $language, $languages, true ) || ! is_string( $name ) || mb_strlen( trim( $name ) ) > self::NAME_MAX ) {
				throw self::invalid( 'i18n' );
			}
			$names[ (string) $language ] = trim( $name );
		}

		return $names;
	}

	/**
	 * Names by language with changes applied: a name given replaces the old one, and an empty one removes it.
	 *
	 * @param array<string, string> $names   Names by language.
	 * @param array<string, string> $changes Changes by language.
	 * @return array<string, string>
	 */
	public static function withNames( array $names, array $changes ): array {
		$merged = array_merge( $names, $changes );
		ksort( $merged );

		return array_filter( $merged, static fn( string $name ): bool => '' !== $name );
	}

	/**
	 * A category's whole map: each attribute once, whether it's required, and its place.
	 *
	 * @param mixed $input The map's entries.
	 * @return list<array{attribute_id: int, is_required: bool, sort_order: int}>
	 * @throws DomainError When an entry doesn't fit.
	 */
	public static function map( mixed $input ): array {
		if ( ! is_array( $input ) || ! array_is_list( $input ) || count( $input ) > self::MAP_MAX ) {
			throw self::invalid( 'attributes' );
		}
		$map  = array();
		$seen = array();
		foreach ( $input as $index => $entry ) {
			$id = is_array( $entry ) ? self::integer( $entry['attribute_id'] ?? null ) : null;
			if ( null === $id || $id <= 0 || isset( $seen[ $id ] ) ) {
				throw self::invalid( 'attributes' );
			}
			$seen[ $id ] = true;
			$map[]       = array(
				'attribute_id' => $id,
				'is_required'  => array_key_exists( 'is_required', $entry ) ? self::flag( 'attributes', $entry['is_required'] ) : false,
				'sort_order'   => array_key_exists( 'sort_order', $entry ) ? self::sortOrder( 'attributes', $entry['sort_order'] ) : $index,
			);
		}

		return $map;
	}

	/**
	 * The fields attributes and values share.
	 *
	 * @param array<string, mixed> $input    Fields.
	 * @param bool                 $creating Whether it creates.
	 * @return array{name?: string, slug?: string, sort_order?: int}
	 * @throws DomainError When a field doesn't fit.
	 */
	private static function common( array $input, bool $creating ): array {
		$valid = array();
		if ( $creating || array_key_exists( 'name', $input ) ) {
			$name = $input['name'] ?? null;
			if ( ! is_string( $name ) || '' === trim( $name ) || mb_strlen( trim( $name ) ) > self::NAME_MAX ) {
				throw self::invalid( 'name' );
			}
			$valid['name'] = trim( $name );
		}
		if ( array_key_exists( 'slug', $input ) ) {
			$slug = $input['slug'];
			if ( ! is_string( $slug ) || ! AttributeTiers::validSlug( $slug ) ) {
				throw self::invalid( 'slug' );
			}
			$valid['slug'] = $slug;
		}
		if ( array_key_exists( 'sort_order', $input ) ) {
			$valid['sort_order'] = self::sortOrder( 'sort_order', $input['sort_order'] );
		}

		return $valid;
	}

	/**
	 * A yes or no.
	 *
	 * @param string $field Field.
	 * @param mixed  $value Value.
	 * @throws DomainError When it isn't one.
	 */
	private static function flag( string $field, mixed $value ): bool {
		return match ( true ) {
			is_bool( $value )                                  => $value,
			in_array( $value, array( 1, '1', 'true' ), true )  => true,
			in_array( $value, array( 0, '0', 'false' ), true ) => false,
			default                                            => throw self::invalid( $field ),
		};
	}

	/**
	 * A place in a list.
	 *
	 * @param string $field Field.
	 * @param mixed  $value Value.
	 * @throws DomainError When it isn't one.
	 */
	private static function sortOrder( string $field, mixed $value ): int {
		$value = self::integer( $value );
		if ( null === $value || abs( $value ) > self::SORT_MAX ) {
			throw self::invalid( $field );
		}

		return $value;
	}

	/**
	 * A whole number, given as one or as its digits, as form fields send it.
	 *
	 * @param mixed $value Value.
	 */
	private static function integer( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}

		return is_string( $value ) && 1 === preg_match( '/^-?\d{1,9}$/', $value ) ? (int) $value : null;
	}

	/**
	 * The refusal for a field.
	 *
	 * @param string $field Field.
	 */
	private static function invalid( string $field ): DomainError {
		return DomainError::of( 'mercatus_attribute_invalid', array( 'field' => $field ) );
	}
}
