<?php
/**
 * Tier 2 attributes, their values, category maps and schemas (API-2, CAT-2, CAT-3, CTL-31, CTL-33, CTL-37,
 * CTL-38).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Application\AttributeDirectory;
use Mercatus\Core\Catalog\Application\AttributeSerializer;
use Mercatus\Core\Catalog\Application\CatalogAccess;
use Mercatus\Core\Catalog\Domain\Attribute;
use Mercatus\Core\Catalog\Domain\AttributeInput;
use Mercatus\Core\Catalog\Domain\AttributeTiers;
use Mercatus\Core\Catalog\Domain\AttributeTypes;
use Mercatus\Core\Catalog\Domain\AttributeValue;
use Mercatus\Core\Catalog\Domain\CategorySchema;
use Mercatus\Core\Catalog\Domain\NumberAttributeType;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Contracts\Identity\CurrentActor;
use Mercatus\Core\Shared\Audit\AuditLog;
use Mercatus\Core\Shared\Clock\Clock;
use Mercatus\Core\Shared\Errors\DomainError;
use Mercatus\Core\Shared\Events\EventPublisher;
use Mercatus\Core\Shared\Http\ETag;
use Mercatus\Core\Shared\Http\ListRequest;
use Mercatus\Core\Shared\Persistence\TransactionRunner;

/**
 * Every change commits its rows, the audit entry and the event together, then bumps the attributes' cache
 * revision, under which schemas and value pages are cached (PLAT-3, PLAT-5). Attributes that mirror a shared
 * variation attribute (CTL-42) follow WooCommerce, so they can't be changed here, only placed in maps.
 *
 * Deleting or merging a value, or deleting an attribute, changes products' values in one statement, then walks
 * the products whose facet rows still hold it on the bulk lane: their versions move on and their rows are
 * rebuilt (CTL-36).
 */
final class Attributes implements AttributeDirectory {

	/**
	 * The cache revision every change to attributes, values or maps bumps.
	 */
	public const SCOPE = 'catalog-attributes';

	/**
	 * How many of a select's values a schema carries.
	 */
	public const SCHEMA_VALUES = 20;

	private const TTL = 3600;

	/**
	 * Creates the service.
	 *
	 * @param AttributeRepository     $attributes     Attributes and values.
	 * @param CategoryMapRepository   $maps           Category maps.
	 * @param SpecificationRepository $specifications Products' values.
	 * @param CategoryRepository      $categories     The category index.
	 * @param TransactionRunner       $transactions   Transactions.
	 * @param EventPublisher          $events         Events.
	 * @param AuditLog                $audit          Audit log.
	 * @param CurrentActor            $actors         The current actor.
	 * @param Clock                   $clock          Clock.
	 * @param CachePort               $cache          Cache.
	 * @param FacetWalk               $walk           Products a change touched (CTL-36).
	 */
	public function __construct(
		private AttributeRepository $attributes,
		private CategoryMapRepository $maps,
		private SpecificationRepository $specifications,
		private CategoryRepository $categories,
		private TransactionRunner $transactions,
		private EventPublisher $events,
		private AuditLog $audit,
		private CurrentActor $actors,
		private Clock $clock,
		private CachePort $cache,
		private FacetWalk $walk,
	) {}

	public function attributes( string $search, ListRequest $request ): array {
		$this->allow();

		return array_map(
			static fn( Attribute $attribute ): array => array(
				'id'        => $attribute->id,
				'version'   => $attribute->version,
				'name'      => $attribute->name,
				'attribute' => AttributeSerializer::attribute( $attribute ),
			),
			$this->attributes->page( $search, $request )
		);
	}

	public function attribute( int $id ): array {
		$this->allow();

		return self::attributeResult( $this->find( $id ) );
	}

	public function createAttribute( array $input ): array {
		$this->allow();
		$valid = AttributeInput::attribute( $input, true );
		$type  = AttributeTypes::of( $valid['type'] ?? '' ) ?? throw self::invalid( 'type' );
		$slug  = $this->attributeSlug( $valid['slug'] ?? null, $valid['name'] ?? '', 0 );
		$id    = (int) $this->transactions->run(
			function () use ( $valid, $type, $slug ): int {
				$now = $this->clock->now();
				$id  = $this->attributes->insert(
					array(
						'slug'          => $slug,
						'name'          => $valid['name'] ?? '',
						'type'          => $type->name(),
						'unit'          => self::unitFor( $type->name(), $valid['unit'] ?? '' ),
						'is_filterable' => $valid['is_filterable'] ?? true,
						'sort_order'    => $valid['sort_order'] ?? 0,
					),
					$now
				);
				foreach ( $type->fixedValues() as $order => $fixed ) {
					$this->attributes->insertValue( $id, $fixed['slug'], $fixed['name'], 0, $order, $now );
				}
				$this->events->publish( 'catalog.attribute.created', 'attribute', $id, 1, array( 'attribute_id' => $id ) );
				$this->audit->record( 'attribute.created', 'attribute', $id, array( 'type' => $type->name() ) );

				return $id;
			}
		);
		$this->changed();

		return self::attributeResult( $this->find( $id ) );
	}

	public function updateAttribute( int $id, array $changes, int $expected ): array {
		$this->allow();
		$attribute = $this->find( $id );
		$this->assertOwn( $attribute );
		if ( $attribute->version !== $expected ) {
			throw DomainError::of( 'mercatus_version_conflict' );
		}
		$valid   = AttributeInput::attribute( $changes, false );
		$changed = new Attribute(
			$attribute->id,
			isset( $valid['slug'] ) ? $this->attributeSlug( $valid['slug'], '', $attribute->id ) : $attribute->slug,
			$valid['name'] ?? $attribute->name,
			$attribute->i18n,
			$attribute->type,
			isset( $valid['unit'] ) ? self::unitFor( $attribute->type, $valid['unit'] ) : $attribute->unit,
			$valid['is_filterable'] ?? $attribute->filterable,
			$attribute->wooAttributeId,
			$valid['sort_order'] ?? $attribute->sortOrder,
			$attribute->version
		);
		$fields  = array_keys( $valid );
		$this->transactions->run(
			function () use ( $changed, $expected, $fields ): void {
				if ( ! $this->attributes->update( $changed, $expected, $this->clock->now() ) ) {
					throw DomainError::of( 'mercatus_version_conflict' );
				}
				$this->events->publish(
					'catalog.attribute.updated',
					'attribute',
					$changed->id,
					$expected + 1,
					array(
						'attribute_id' => $changed->id,
						'fields'       => $fields,
					)
				);
				$this->audit->record( 'attribute.updated', 'attribute', $changed->id, array( 'fields' => implode( ',', $fields ) ) );
			}
		);
		$this->changed();

		return self::attributeResult( $this->find( $id ) );
	}

	public function deleteAttribute( int $id ): array {
		$this->allow();
		$attribute = $this->find( $id );
		$this->assertOwn( $attribute );
		$this->transactions->run(
			function () use ( $attribute ): void {
				$this->specifications->forget( $attribute->id, null );
				$this->maps->forgetAttribute( $attribute->id );
				$this->attributes->delete( $attribute->id );
				$this->events->publish( 'catalog.attribute.deleted', 'attribute', $attribute->id, $attribute->version + 1, array( 'attribute_id' => $attribute->id ) );
				$this->walk->queue( $attribute->id, 0 );
				$this->audit->record( 'attribute.deleted', 'attribute', $attribute->id, array( 'type' => $attribute->type ) );
			}
		);
		$this->changed();

		return self::attributeResult( $attribute );
	}

	public function values( int $attribute_id, string $search, ListRequest $request ): array {
		$this->allow();
		$this->find( $attribute_id );

		return array_map(
			static fn( AttributeValue $value ): array => array(
				'id'      => $value->id,
				'version' => $value->version,
				'name'    => $value->name,
				'value'   => AttributeSerializer::value( $value ),
			),
			$this->attributes->valuePage( $attribute_id, $search, $request )
		);
	}

	public function value( int $attribute_id, int $value_id ): array {
		$this->allow();

		return self::valueResult( $this->findValue( $this->find( $attribute_id ), $value_id ) );
	}

	public function createValue( int $attribute_id, array $input ): array {
		$this->allow();
		$attribute = $this->find( $attribute_id );
		$this->assertOwn( $attribute );
		if ( ! $attribute->type()->open() ) {
			throw DomainError::of( 'mercatus_attribute_values_closed' );
		}
		$valid = AttributeInput::value( $input, true );
		$name  = $valid['name'] ?? '';
		$slug  = $valid['slug'] ?? self::slugOf( $name );
		if ( null !== $this->attributes->matching( $attribute->id, $slug, $name ) ) {
			throw DomainError::of( 'mercatus_attribute_value_taken', array( 'field' => 'name' ) );
		}
		$value_id = $this->insertValue( $attribute, $slug, $name, 0, $valid['sort_order'] ?? 0 );
		$this->changed();

		return self::valueResult( $this->findValue( $attribute, $value_id ) );
	}

	/**
	 * Adds a value a vendor typed into a product's select, or finds the existing one ignoring case (CTL-38).
	 *
	 * @param Attribute $attribute A select or multi-select.
	 * @param string    $name      The value, cleaned to plain text.
	 * @param int       $vendor_id The vendor.
	 * @return array{0: int, 1: bool} The value's ID, and whether it's new.
	 * @throws DomainError When the attribute takes no new values, or the name doesn't fit.
	 */
	public function addFromVendor( Attribute $attribute, string $name, int $vendor_id ): array {
		if ( $attribute->linked() || ! $attribute->type()->open() ) {
			throw DomainError::of( 'mercatus_product_invalid', array( 'field' => 'specifications' ) );
		}
		$name = trim( $name );
		if ( '' === $name || mb_strlen( $name ) > AttributeInput::NAME_MAX ) {
			throw DomainError::of( 'mercatus_product_invalid', array( 'field' => 'specifications' ) );
		}
		$existing = $this->attributes->matching( $attribute->id, self::slugOf( $name ), $name );
		if ( null !== $existing ) {
			return array( $existing->id, false );
		}

		return array( $this->insertValue( $attribute, $this->valueSlug( $attribute->id, self::slugOf( $name ) ), $name, $vendor_id, 0 ), true );
	}

	public function updateValue( int $attribute_id, int $value_id, array $changes, int $expected ): array {
		$this->allow();
		$attribute = $this->find( $attribute_id );
		$this->assertOwn( $attribute );
		$value = $this->findValue( $attribute, $value_id );
		if ( $value->version !== $expected ) {
			throw DomainError::of( 'mercatus_version_conflict' );
		}
		if ( ! $attribute->type()->open() && isset( $changes['slug'] ) ) {
			// A yes-or-no attribute's values are found by their slugs.
			throw self::invalid( 'slug' );
		}
		$valid   = AttributeInput::value( $changes, false );
		$changed = new AttributeValue( $value->id, $value->attributeId, $valid['slug'] ?? $value->slug, $valid['name'] ?? $value->name, $value->i18n, $value->termId, $value->createdBy, $valid['sort_order'] ?? $value->sortOrder, $value->version );
		$taken   = $this->attributes->matching( $attribute->id, $changed->slug, $changed->name );
		if ( null !== $taken && $taken->id !== $value->id ) {
			throw DomainError::of( 'mercatus_attribute_value_taken', array( 'field' => isset( $valid['slug'] ) ? 'slug' : 'name' ) );
		}
		$fields = array_keys( $valid );
		$this->transactions->run(
			function () use ( $changed, $expected, $fields ): void {
				if ( ! $this->attributes->updateValue( $changed, $expected, $this->clock->now() ) ) {
					throw DomainError::of( 'mercatus_version_conflict' );
				}
				$this->events->publish(
					'catalog.attribute_value.updated',
					'attribute_value',
					$changed->id,
					$expected + 1,
					array(
						'attribute_id' => $changed->attributeId,
						'value_id'     => $changed->id,
						'fields'       => $fields,
					)
				);
				$this->audit->record( 'attribute_value.updated', 'attribute_value', $changed->id, array( 'fields' => implode( ',', $fields ) ) );
			}
		);
		$this->changed();

		return self::valueResult( $this->findValue( $attribute, $value_id ) );
	}

	public function deleteValue( int $attribute_id, int $value_id ): array {
		$this->allow();
		$attribute = $this->find( $attribute_id );
		$this->assertOwn( $attribute );
		$value = $this->findValue( $attribute, $value_id );
		if ( ! $attribute->type()->open() ) {
			throw DomainError::of( 'mercatus_attribute_values_closed' );
		}
		$this->transactions->run(
			function () use ( $attribute, $value ): void {
				$this->specifications->forget( $attribute->id, $value->id );
				$this->attributes->deleteValue( $value->id );
				$this->walk->queue( $attribute->id, $value->id );
				$this->events->publish(
					'catalog.attribute_value.deleted',
					'attribute_value',
					$value->id,
					$value->version + 1,
					array(
						'attribute_id' => $attribute->id,
						'value_id'     => $value->id,
					)
				);
				$this->audit->record( 'attribute_value.deleted', 'attribute_value', $value->id, array( 'attribute_id' => $attribute->id ) );
			}
		);
		$this->changed();

		return self::valueResult( $value );
	}

	public function mergeValue( int $attribute_id, int $value_id, int $into ): array {
		$this->allow();
		$attribute = $this->find( $attribute_id );
		$this->assertOwn( $attribute );
		if ( ! $attribute->type()->open() ) {
			throw DomainError::of( 'mercatus_attribute_values_closed' );
		}
		$value  = $this->findValue( $attribute, $value_id );
		$target = $value_id === $into ? throw self::invalid( 'into' ) : $this->findValue( $attribute, $into, 'into' );
		$this->transactions->run(
			function () use ( $attribute, $value, $target ): void {
				$this->specifications->merge( $value->id, $target->id );
				$this->attributes->deleteValue( $value->id );
				$this->walk->queue( $attribute->id, $value->id );
				$this->events->publish(
					'catalog.attribute_value.merged',
					'attribute_value',
					$value->id,
					$value->version + 1,
					array(
						'attribute_id' => $attribute->id,
						'value_id'     => $value->id,
						'into'         => $target->id,
					)
				);
				$this->audit->record( 'attribute_value.merged', 'attribute_value', $value->id, array( 'into' => $target->id ) );
			}
		);
		$this->changed();

		return self::valueResult( $target );
	}

	public function map( int $category_id ): array {
		$this->allow();
		$category = $this->original( $category_id );

		return array(
			'map'     => array(
				'category_id' => $category['category_id'],
				'attributes'  => $this->maps->forCategory( $category['category_id'] ),
			),
			'version' => $category['version'],
		);
	}

	public function replaceMap( int $category_id, mixed $entries, int $expected ): array {
		$this->allow();
		$category = $this->original( $category_id );
		if ( $category['version'] !== $expected ) {
			throw DomainError::of( 'mercatus_version_conflict' );
		}
		$map   = AttributeInput::map( $entries );
		$known = $this->attributes->byIds( array_column( $map, 'attribute_id' ) );
		foreach ( $map as $entry ) {
			$attribute = $known[ $entry['attribute_id'] ] ?? null;
			// A linked variation attribute filters, but vendors choose it with their variations (CTL-42).
			if ( null === $attribute || ( $entry['is_required'] && $attribute->linked() ) ) {
				throw self::invalid( 'attributes' );
			}
		}
		$this->transactions->run(
			function () use ( $category, $map, $expected ): void {
				$now = $this->clock->now();
				if ( ! $this->categories->bump( $category['category_id'], $expected, $now ) ) {
					throw DomainError::of( 'mercatus_version_conflict' );
				}
				$this->maps->replace( $category['category_id'], $category['path'], $map, $now );
				$this->events->publish( 'catalog.category_map.updated', 'category', $category['category_id'], $expected + 1, array( 'category_id' => $category['category_id'] ) );
				$this->audit->record( 'category_map.updated', 'category', $category['category_id'], array( 'attributes' => implode( ',', array_column( $map, 'attribute_id' ) ) ) );
			}
		);
		$this->changed();
		$this->cache->bumpRevision( CategoryIndex::SCOPE );

		return $this->map( $category['category_id'] );
	}

	public function schema( int $category_id ): array {
		$schema = $this->cache->remember(
			'mercatus_categories',
			'schema:' . $category_id . ':r' . $this->cache->revision( self::SCOPE ) . '.' . $this->cache->revision( CategoryIndex::SCOPE ),
			self::TTL,
			// The cache never holds null, so an unknown category is remembered as false.
			fn(): array|false => $this->buildSchema( $category_id ) ?? false
		);

		return is_array( $schema ) ? $schema : throw DomainError::of( 'mercatus_category_unknown' );
	}

	public function terms( int $attribute_id, string $search, ListRequest $request ): array {
		$page = implode( '|', array( $request->perPage, $request->afterId ?? 0, (string) ( $request->afterValue ?? '' ), $search ) );
		$rows = $this->cache->remember(
			'mercatus_facets',
			'terms:' . $attribute_id . ':r' . $this->cache->revision( self::SCOPE ) . ':' . md5( $page ),
			self::TTL,
			fn(): array|false => null === $this->attributes->byId( $attribute_id ) ? false : array_map(
				static fn( AttributeValue $value ): array => array(
					'id'      => $value->id,
					'version' => $value->version,
					'name'    => $value->name,
					'term'    => AttributeSerializer::term( $value ),
				),
				$this->attributes->valuePage( $attribute_id, $search, $request )
			)
		);

		return is_array( $rows ) ? $rows : throw DomainError::of( 'mercatus_attribute_unknown' );
	}

	/**
	 * A category's schema, read in two queries: the maps on its path with their attributes, then the first
	 * values of its selects.
	 *
	 * @param int $category_id Category, in any language.
	 * @return array<string, mixed>|null Null when it's no category.
	 */
	private function buildSchema( int $category_id ): ?array {
		$rows = $this->maps->schemaRows( $category_id );
		if ( null === $rows ) {
			return null;
		}
		$attributes = array();
		$maps       = array();
		foreach ( $rows['maps'] as $map ) {
			$attributes[ $map['attribute']->id ] = $map['attribute'];
			$maps[]                              = array(
				'attribute_id' => $map['attribute']->id,
				'is_required'  => $map['is_required'],
				'sort_order'   => $map['sort_order'],
				'depth'        => $map['depth'],
			);
		}
		$merged  = CategorySchema::merge( $maps );
		$lists   = array_values( array_filter( array_keys( $attributes ), static fn( int $id ): bool => $attributes[ $id ]->type()->hasValues() ) );
		$values  = $this->attributes->firstValues( $lists, self::SCHEMA_VALUES );
		$entries = array();
		$stamp   = array( $rows['version'] );
		foreach ( $merged as $entry ) {
			$attribute = $attributes[ $entry['attribute_id'] ];
			$type      = $attribute->type();
			$first     = $values[ $attribute->id ] ?? array(
				'values' => array(),
				'total'  => 0,
			);
			$entries[] = array(
				'id'              => $attribute->id,
				'slug'            => $attribute->slug,
				'name'            => $attribute->name,
				'type'            => $attribute->type,
				'unit'            => $attribute->unit,
				'required'        => $entry['required'],
				'is_filterable'   => $attribute->filterable,
				'multiple'        => $type->multiple(),
				'open'            => $type->open() && ! $attribute->linked(),
				'linked'          => $attribute->linked(),
				'values'          => array_map( static fn( AttributeValue $value ): array => AttributeSerializer::term( $value ), $first['values'] ),
				'values_complete' => $first['total'] <= self::SCHEMA_VALUES,
			);
			$stamp[]   = $attribute->id . ':' . $attribute->version;
		}

		return array(
			'category_id' => $category_id,
			'attributes'  => $entries,
			'etag'        => ETag::forContent( $stamp ),
		);
	}

	/**
	 * Checks that the actor manages attributes (CTL-38).
	 *
	 * @throws DomainError When they don't.
	 */
	private function allow(): void {
		$actor = $this->actors->identity();
		if ( ! $actor->isAdministrator() && ! $actor->holds( CatalogAccess::MANAGE_ATTRIBUTES ) ) {
			throw DomainError::of( 'mercatus_attribute_management_not_allowed' );
		}
	}

	/**
	 * An attribute.
	 *
	 * @param int $id Attribute.
	 * @throws DomainError When there's none.
	 */
	private function find( int $id ): Attribute {
		return $this->attributes->byId( $id ) ?? throw DomainError::of( 'mercatus_attribute_unknown' );
	}

	/**
	 * One of an attribute's values.
	 *
	 * @param Attribute $attribute Attribute.
	 * @param int       $value_id  Value.
	 * @param string    $field     The field that named it, for the refusal.
	 * @throws DomainError When it's no value of the attribute.
	 */
	private function findValue( Attribute $attribute, int $value_id, string $field = '' ): AttributeValue {
		$value = $this->attributes->value( $value_id );
		if ( null === $value || $value->attributeId !== $attribute->id ) {
			throw '' === $field ? DomainError::of( 'mercatus_attribute_value_unknown' ) : self::invalid( $field );
		}

		return $value;
	}

	/**
	 * Refuses changes to an attribute that mirrors WooCommerce's (CTL-42).
	 *
	 * @param Attribute $attribute Attribute.
	 * @throws DomainError When it's linked.
	 */
	private function assertOwn( Attribute $attribute ): void {
		if ( $attribute->linked() ) {
			throw DomainError::of( 'mercatus_attribute_linked' );
		}
	}

	/**
	 * A category's original, which maps sit on.
	 *
	 * @param int $category_id Category, in any language.
	 * @return array{category_id: int, path: string, version: int}
	 * @throws DomainError When it's no category.
	 */
	private function original( int $category_id ): array {
		$row      = $this->categories->byIds( array( $category_id ) )[ $category_id ] ?? throw DomainError::of( 'mercatus_category_unknown' );
		$original = $row['original_id'] === $row['category_id'] ? $row : ( $this->categories->byIds( array( $row['original_id'] ) )[ $row['original_id'] ] ?? $row );

		return array(
			'category_id' => $original['category_id'],
			'path'        => $original['path'],
			'version'     => $original['version'],
		);
	}

	/**
	 * Creates a value, with its event and audit entry.
	 *
	 * @param Attribute $attribute  Attribute.
	 * @param string    $slug       Slug, unique in the attribute.
	 * @param string    $name       Name.
	 * @param int       $vendor_id  The vendor who added it, or 0.
	 * @param int       $sort_order Place.
	 */
	private function insertValue( Attribute $attribute, string $slug, string $name, int $vendor_id, int $sort_order ): int {
		return (int) $this->transactions->run(
			function () use ( $attribute, $slug, $name, $vendor_id, $sort_order ): int {
				$id = $this->attributes->insertValue( $attribute->id, $slug, $name, $vendor_id, $sort_order, $this->clock->now() );
				$this->events->publish(
					'catalog.attribute_value.created',
					'attribute_value',
					$id,
					1,
					array(
						'attribute_id' => $attribute->id,
						'value_id'     => $id,
						'vendor_id'    => $vendor_id,
					)
				);
				$this->audit->record( 'attribute_value.created', 'attribute_value', $id, array( 'attribute_id' => $attribute->id ) + ( $vendor_id > 0 ? array( 'vendor_id' => $vendor_id ) : array() ) );

				return $id;
			}
		);
	}

	/**
	 * An attribute's slug: the one given, which must be free, or one made from the name.
	 *
	 * @param string|null $given  The slug asked for, or null.
	 * @param string      $name   The name.
	 * @param int         $except The attribute itself, or 0.
	 * @throws DomainError When the slug asked for is taken.
	 */
	private function attributeSlug( ?string $given, string $name, int $except ): string {
		if ( null !== $given ) {
			if ( $this->attributes->slugTaken( $given, $except ) ) {
				throw DomainError::of( 'mercatus_attribute_slug_taken' );
			}

			return $given;
		}
		$base = self::slugOf( $name );
		$slug = $base;
		$n    = 2;
		while ( $this->attributes->slugTaken( $slug, $except ) ) {
			$slug = substr( $base, 0, AttributeTiers::SLUG_MAX - 6 ) . '-' . $n;
			++$n;
		}

		return $slug;
	}

	/**
	 * A value's slug, free in its attribute.
	 *
	 * @param int    $attribute_id Attribute.
	 * @param string $base         Slug made from the name.
	 */
	private function valueSlug( int $attribute_id, string $base ): string {
		$slug = $base;
		$n    = 2;
		while ( $this->attributes->valueSlugTaken( $attribute_id, $slug ) ) {
			$slug = substr( $base, 0, AttributeTiers::SLUG_MAX - 6 ) . '-' . $n;
			++$n;
		}

		return $slug;
	}

	/**
	 * A Tier 2 slug made from a name: letters without accents, digits and hyphens. A name with none of those,
	 * such as one in Chinese, gets a short hash.
	 *
	 * @param string $name Name.
	 */
	private static function slugOf( string $name ): string {
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( $name ) ) ), '-' );
		$slug = trim( substr( $slug, 0, AttributeTiers::SLUG_MAX - 6 ), '-' );

		return AttributeTiers::validSlug( $slug ) ? $slug : 'v-' . substr( md5( $name ), 0, 8 );
	}

	/**
	 * A unit, which only numbers have.
	 *
	 * @param string $type Type name.
	 * @param string $unit Unit given.
	 */
	private static function unitFor( string $type, string $unit ): string {
		return NumberAttributeType::NAME === $type ? $unit : '';
	}

	/**
	 * The response for an attribute.
	 *
	 * @param Attribute $attribute Attribute.
	 * @return array{attribute: array<string, mixed>, version: int}
	 */
	private static function attributeResult( Attribute $attribute ): array {
		return array(
			'attribute' => AttributeSerializer::attribute( $attribute ),
			'version'   => $attribute->version,
		);
	}

	/**
	 * The response for a value.
	 *
	 * @param AttributeValue $value Value.
	 * @return array{value: array<string, mixed>, version: int}
	 */
	private static function valueResult( AttributeValue $value ): array {
		return array(
			'value'   => AttributeSerializer::value( $value ),
			'version' => $value->version,
		);
	}

	/**
	 * Bumps the revision schemas and value pages are cached under.
	 */
	private function changed(): void {
		$this->cache->bumpRevision( self::SCOPE );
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
