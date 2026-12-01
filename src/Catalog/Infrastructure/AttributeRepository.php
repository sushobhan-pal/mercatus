<?php
/**
 * The Tier 2 attributes and values tables (DATA-2, CAT-2, CTL-31, CTL-37, CTL-38).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use DateTimeImmutable;
use Mercatus\Core\Catalog\Domain\Attribute;
use Mercatus\Core\Catalog\Domain\AttributeValue;
use Mercatus\Core\Infrastructure\Database\PreparesQueries;
use Mercatus\Core\Infrastructure\Outbox\EventPayloadSerializer;
use Mercatus\Core\Shared\Http\ListRequest;
use RuntimeException;
use wpdb;

/**
 * Changes are optimistic on each row's version (PLAT-9).
 */
final class AttributeRepository {

	use PreparesQueries;

	private const ATTRIBUTE = 'id, slug, name, i18n, type, unit, is_filterable, woo_attribute_id, sort_order, version';

	private const VALUE = 'id, attribute_id, slug, name, i18n, term_id, created_by, sort_order, version';

	/**
	 * Creates the repository.
	 *
	 * @param wpdb $db WordPress database.
	 */
	public function __construct( private wpdb $db ) {}

	/**
	 * Creates an attribute and returns its ID.
	 *
	 * @param array{name: string, slug: string, type: string, unit: string, is_filterable: bool, sort_order: int, woo_attribute_id?: int, i18n?: array<string, string>} $fields Fields.
	 * @param DateTimeImmutable                                                                                                                                         $now    Current time.
	 * @throws RuntimeException When the database refuses it.
	 */
	public function insert( array $fields, DateTimeImmutable $now ): int {
		$time = EventPayloadSerializer::format( $now );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$inserted = $this->db->query( self::prepared( $this->db, 'INSERT INTO %i (slug, name, i18n, type, unit, is_filterable, woo_attribute_id, sort_order, created_at, updated_at) VALUES (%s, %s, %s, %s, %s, %d, %d, %d, %s, %s)', $this->attributes(), $fields['slug'], $fields['name'], self::json( $fields['i18n'] ?? array() ), $fields['type'], $fields['unit'], (int) $fields['is_filterable'], $fields['woo_attribute_id'] ?? 0, $fields['sort_order'], $time, $time ) );
		if ( 1 !== $inserted ) {
			throw new RuntimeException( 'The attribute could not be created.' );
		}

		return (int) $this->db->insert_id;
	}

	/**
	 * Changes an attribute if it's still at the expected version.
	 *
	 * @param Attribute         $attribute The attribute as it should be.
	 * @param int               $expected  Version the change was based on.
	 * @param DateTimeImmutable $now       Current time.
	 */
	public function update( Attribute $attribute, int $expected, DateTimeImmutable $now ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$updated = $this->db->query( self::prepared( $this->db, 'UPDATE %i SET slug = %s, name = %s, i18n = %s, unit = %s, is_filterable = %d, sort_order = %d, updated_at = %s, version = version + 1 WHERE id = %d AND version = %d', $this->attributes(), $attribute->slug, $attribute->name, self::json( $attribute->i18n ), $attribute->unit, (int) $attribute->filterable, $attribute->sortOrder, EventPayloadSerializer::format( $now ), $attribute->id, $expected ) );

		return 1 === $updated;
	}

	/**
	 * Deletes an attribute and its values.
	 *
	 * @param int $id Attribute.
	 */
	public function delete( int $id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE attribute_id = %d', $this->values(), $id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE id = %d', $this->attributes(), $id ) );
	}

	/**
	 * An attribute.
	 *
	 * @param int $id Attribute.
	 */
	public function byId( int $id ): ?Attribute {
		return $this->byIds( array( $id ) )[ $id ] ?? null;
	}

	/**
	 * Some attributes, by ID.
	 *
	 * @param list<int> $ids Attributes.
	 * @return array<int, Attribute>
	 */
	public function byIds( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs; prepared by the helper.
		$rows       = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::ATTRIBUTE . ' FROM %i WHERE id IN (', $this->attributes() ) . self::idList( $ids ) . ')', ARRAY_A );
		$attributes = array();
		foreach ( $rows as $row ) {
			$attributes[ (int) $row['id'] ] = Attribute::fromArray( $row );
		}

		return $attributes;
	}

	/**
	 * The attribute that mirrors a shared variation attribute (CTL-42).
	 *
	 * @param int $woo_attribute_id WooCommerce attribute.
	 */
	public function byWooAttribute( int $woo_attribute_id ): ?Attribute {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$row = $this->db->get_row( self::prepared( $this->db, 'SELECT ' . self::ATTRIBUTE . ' FROM %i WHERE woo_attribute_id = %d LIMIT 1', $this->attributes(), $woo_attribute_id ), ARRAY_A );

		return is_array( $row ) ? Attribute::fromArray( $row ) : null;
	}

	/**
	 * Every attribute that mirrors a shared variation attribute.
	 *
	 * @return list<Attribute>
	 */
	public function linked(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::ATTRIBUTE . ' FROM %i WHERE woo_attribute_id > 0', $this->attributes() ), ARRAY_A );

		return array_map( static fn( array $row ): Attribute => Attribute::fromArray( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Every value of an attribute.
	 *
	 * @param int $attribute_id Attribute.
	 * @return list<AttributeValue>
	 */
	public function valuesOf( int $attribute_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::VALUE . ' FROM %i WHERE attribute_id = %d ORDER BY id', $this->values(), $attribute_id ), ARRAY_A );

		return array_map( static fn( array $row ): AttributeValue => AttributeValue::fromArray( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The values that mirror some WooCommerce terms, by term.
	 *
	 * @param list<int> $term_ids Terms.
	 * @return array<int, AttributeValue>
	 */
	public function valuesByTermIds( array $term_ids ): array {
		if ( array() === $term_ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs; prepared by the helper.
		$rows   = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::VALUE . ' FROM %i WHERE term_id IN (', $this->values() ) . self::idList( $term_ids ) . ')', ARRAY_A );
		$values = array();
		foreach ( $rows as $row ) {
			$value                    = AttributeValue::fromArray( $row );
			$values[ $value->termId ] = $value;
		}

		return $values;
	}

	/**
	 * Whether another attribute uses a slug.
	 *
	 * @param string $slug   Slug.
	 * @param int    $except Attribute to ignore, or 0.
	 */
	public function slugTaken( string $slug, int $except ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		return null !== $this->db->get_var( self::prepared( $this->db, 'SELECT id FROM %i WHERE slug = %s AND id <> %d LIMIT 1', $this->attributes(), $slug, $except ) );
	}

	/**
	 * A page of attributes by name, after a cursor.
	 *
	 * @param string      $search  Text the name contains, or ''.
	 * @param ListRequest $request Page.
	 * @return list<Attribute>
	 */
	public function page( string $search, ListRequest $request ): array {
		$where  = '1 = 1';
		$values = array();
		if ( '' !== $search ) {
			$where   .= ' AND name LIKE %s';
			$values[] = '%' . $this->db->esc_like( $search ) . '%';
		}
		if ( null !== $request->afterId ) {
			$where   .= ' AND ( name > %s OR ( name = %s AND id > %d ) )';
			$values[] = (string) $request->afterValue;
			$values[] = (string) $request->afterValue;
			$values[] = $request->afterId;
		}
		$values[] = $request->perPage + 1;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL from allow-listed parts; prepared by the helper.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::ATTRIBUTE . " FROM %i WHERE {$where} ORDER BY name ASC, id ASC LIMIT %d", $this->attributes(), ...$values ), ARRAY_A );

		return array_map( static fn( array $row ): Attribute => Attribute::fromArray( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Creates a value and returns its ID.
	 *
	 * @param int               $attribute_id Attribute.
	 * @param string            $slug         Slug.
	 * @param string            $name         Name.
	 * @param int               $created_by   The vendor who added it, or 0.
	 * @param int               $sort_order   Place.
	 * @param DateTimeImmutable $now          Current time.
	 * @param int               $term_id      The WooCommerce term it mirrors, or 0 (CTL-42).
	 * @param array<string, string> $i18n Names in other languages (CTL-45).
	 * @throws RuntimeException When the database refuses it.
	 */
	public function insertValue( int $attribute_id, string $slug, string $name, int $created_by, int $sort_order, DateTimeImmutable $now, int $term_id = 0, array $i18n = array() ): int {
		$time = EventPayloadSerializer::format( $now );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$inserted = $this->db->query( self::prepared( $this->db, 'INSERT INTO %i (attribute_id, slug, name, i18n, term_id, created_by, sort_order, created_at, updated_at) VALUES (%d, %s, %s, %s, %d, %d, %d, %s, %s)', $this->values(), $attribute_id, $slug, $name, self::json( $i18n ), $term_id, $created_by, $sort_order, $time, $time ) );
		if ( 1 !== $inserted ) {
			throw new RuntimeException( 'The value could not be created.' );
		}

		return (int) $this->db->insert_id;
	}

	/**
	 * Changes a value if it's still at the expected version.
	 *
	 * @param AttributeValue    $value    The value as it should be.
	 * @param int               $expected Version the change was based on.
	 * @param DateTimeImmutable $now      Current time.
	 */
	public function updateValue( AttributeValue $value, int $expected, DateTimeImmutable $now ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$updated = $this->db->query( self::prepared( $this->db, 'UPDATE %i SET slug = %s, name = %s, i18n = %s, sort_order = %d, updated_at = %s, version = version + 1 WHERE id = %d AND version = %d', $this->values(), $value->slug, $value->name, self::json( $value->i18n ), $value->sortOrder, EventPayloadSerializer::format( $now ), $value->id, $expected ) );

		return 1 === $updated;
	}

	/**
	 * Deletes a value.
	 *
	 * @param int $id Value.
	 */
	public function deleteValue( int $id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$this->db->query( self::prepared( $this->db, 'DELETE FROM %i WHERE id = %d', $this->values(), $id ) );
	}

	/**
	 * A value.
	 *
	 * @param int $id Value.
	 */
	public function value( int $id ): ?AttributeValue {
		return $this->valuesByIds( array( $id ) )[ $id ] ?? null;
	}

	/**
	 * Some values, by ID.
	 *
	 * @param list<int> $ids Values.
	 * @return array<int, AttributeValue>
	 */
	public function valuesByIds( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs; prepared by the helper.
		$rows   = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::VALUE . ' FROM %i WHERE id IN (', $this->values() ) . self::idList( $ids ) . ')', ARRAY_A );
		$values = array();
		foreach ( $rows as $row ) {
			$values[ (int) $row['id'] ] = AttributeValue::fromArray( $row );
		}

		return $values;
	}

	/**
	 * An attribute's value with a slug, or a name matched ignoring case (CTL-38).
	 *
	 * @param int    $attribute_id Attribute.
	 * @param string $slug         Slug.
	 * @param string $name         Name.
	 * @param string $language     A language whose names match too, or ''.
	 */
	public function matching( int $attribute_id, string $slug, string $name, string $language = '' ): ?AttributeValue {
		$translated = '' === $language ? '' : self::prepared( $this->db, ' OR LOWER( JSON_UNQUOTE( JSON_EXTRACT( i18n, %s ) ) ) = LOWER( %s )', self::path( $language ), $name );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- the module's own table, the collation ignores case; every part prepared.
		$row = $this->db->get_row( self::prepared( $this->db, 'SELECT ' . self::VALUE . ' FROM %i WHERE attribute_id = %d AND ( slug = %s OR name = %s', $this->values(), $attribute_id, $slug, $name ) . $translated . ' ) ORDER BY id LIMIT 1', ARRAY_A );

		return is_array( $row ) ? AttributeValue::fromArray( $row ) : null;
	}

	/**
	 * An attribute's value with a slug.
	 *
	 * @param int    $attribute_id Attribute.
	 * @param string $slug         Slug.
	 */
	public function valueBySlug( int $attribute_id, string $slug ): ?AttributeValue {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		$row = $this->db->get_row( self::prepared( $this->db, 'SELECT ' . self::VALUE . ' FROM %i WHERE attribute_id = %d AND slug = %s LIMIT 1', $this->values(), $attribute_id, $slug ), ARRAY_A );

		return is_array( $row ) ? AttributeValue::fromArray( $row ) : null;
	}

	/**
	 * Whether one of an attribute's values uses a slug.
	 *
	 * @param int    $attribute_id Attribute.
	 * @param string $slug         Slug.
	 */
	public function valueSlugTaken( int $attribute_id, string $slug ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own table.
		return null !== $this->db->get_var( self::prepared( $this->db, 'SELECT id FROM %i WHERE attribute_id = %d AND slug = %s LIMIT 1', $this->values(), $attribute_id, $slug ) );
	}

	/**
	 * A page of an attribute's values by name, after a cursor.
	 *
	 * @param int         $attribute_id Attribute.
	 * @param string      $search       The start of the name, or ''.
	 * @param ListRequest $request      Page.
	 * @param string      $language     A language whose names the search matches too, or ''.
	 * @return list<AttributeValue>
	 */
	public function valuePage( int $attribute_id, string $search, ListRequest $request, string $language = '' ): array {
		$where  = 'attribute_id = %d';
		$values = array( $attribute_id );
		if ( '' !== $search && '' !== $language ) {
			// The visitor's names match too; pages keep the original names' order (CTL-45).
			$where   .= ' AND ( name LIKE %s OR LOWER( JSON_UNQUOTE( JSON_EXTRACT( i18n, %s ) ) ) LIKE LOWER( %s ) )';
			$values[] = $this->db->esc_like( $search ) . '%';
			$values[] = self::path( $language );
			$values[] = $this->db->esc_like( $search ) . '%';
		} elseif ( '' !== $search ) {
			$where   .= ' AND name LIKE %s';
			$values[] = $this->db->esc_like( $search ) . '%';
		}
		if ( null !== $request->afterId ) {
			$where   .= ' AND ( name > %s OR ( name = %s AND id > %d ) )';
			$values[] = (string) $request->afterValue;
			$values[] = (string) $request->afterValue;
			$values[] = $request->afterId;
		}
		$values[] = $request->perPage + 1;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL from allow-listed parts; prepared by the helper.
		$rows = $this->db->get_results( self::prepared( $this->db, 'SELECT ' . self::VALUE . " FROM %i WHERE {$where} ORDER BY name ASC, id ASC LIMIT %d", $this->values(), ...$values ), ARRAY_A );

		return array_map( static fn( array $row ): AttributeValue => AttributeValue::fromArray( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Each attribute's first values in their order, and how many it has, in one query.
	 *
	 * @param list<int> $attribute_ids Attributes.
	 * @param int       $limit         Most values each.
	 * @return array<int, array{values: list<AttributeValue>, total: int}>
	 */
	public function firstValues( array $attribute_ids, int $limit ): array {
		if ( array() === $attribute_ids ) {
			return array();
		}
		$query = self::prepared( $this->db, 'SELECT ' . self::VALUE . ', total FROM (SELECT ' . self::VALUE . ', ROW_NUMBER() OVER (PARTITION BY attribute_id ORDER BY sort_order, name, id) AS position, COUNT(*) OVER (PARTITION BY attribute_id) AS total FROM %i WHERE attribute_id IN (', $this->values() ) . self::idList( $attribute_ids ) . self::prepared( $this->db, ')) ranked WHERE position <= %d ORDER BY attribute_id, position', $limit );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs appended between prepared parts.
		$rows  = $this->db->get_results( $query, ARRAY_A );
		$found = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$id                       = (int) $row['attribute_id'];
			$found[ $id ]           ??= array(
				'values' => array(),
				'total'  => (int) $row['total'],
			);
			$found[ $id ]['values'][] = AttributeValue::fromArray( $row );
		}

		return $found;
	}

	/**
	 * The attributes table.
	 */
	private function attributes(): string {
		return $this->db->prefix . 'mercatus_attributes';
	}

	/**
	 * The values table.
	 */
	private function values(): string {
		return $this->db->prefix . 'mercatus_attribute_values';
	}

	/**
	 * Names by language as stored: a JSON object, `{}` when there are none.
	 *
	 * @param array<string, string> $names Names by language.
	 */
	private static function json( array $names ): string {
		return array() === $names ? '{}' : (string) wp_json_encode( $names, JSON_UNESCAPED_UNICODE );
	}

	/**
	 * The JSON path to a language's name in `i18n`.
	 *
	 * @param string $language Language.
	 */
	private static function path( string $language ): string {
		return '$."' . str_replace( array( '\\', '"' ), '', $language ) . '"';
	}
}
