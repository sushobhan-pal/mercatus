<?php
/**
 * Tier 2 attribute endpoints: administration, category maps, schemas and values (API-2, CAT-3, CTL-33, CTL-38).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Api;

use Mercatus\Core\Catalog\Application\AttributeDirectory;
use Mercatus\Core\Catalog\Application\AttributeFields;
use Mercatus\Core\Catalog\Application\CatalogAccess;
use Mercatus\Core\Contracts\Http\Access;
use Mercatus\Core\Contracts\Http\RouteRegistrar;
use Mercatus\Core\Shared\Errors\DomainError;
use Mercatus\Core\Shared\Http\ApiError;
use Mercatus\Core\Shared\Http\ETag;
use Mercatus\Core\Shared\Http\ListDefinition;
use Mercatus\Core\Shared\Http\Page;
use Mercatus\Core\Shared\Http\Schema;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Administrators, and managers holding `attributes.manage`, reach the administration routes; anyone reads a
 * category's schema and an attribute's values, which send PLAT-3's L3 headers. Changes need the version in
 * If-Match (PLAT-9); a category map's version is its category's.
 */
final class AttributeRoutes {

	private const ID = '(?P<id>\d+)';

	private const VALUE = '(?P<value_id>\d+)';

	/**
	 * Creates the routes.
	 *
	 * @param AttributeDirectory $attributes Attributes.
	 */
	public function __construct( private AttributeDirectory $attributes ) {}

	/**
	 * Registers the routes.
	 *
	 * @param RouteRegistrar $routes Registrar.
	 */
	public function routes( RouteRegistrar $routes ): void {
		$attribute = static fn(): array => self::attributeSchema();
		$value     = static fn(): array => self::valueSchema();
		$routes->add(
			'/attributes',
			array(
				self::endpoint( $this, 'GET', 'index', Access::Admin, 'Tier 2 attributes, by name', self::listing()->args() + self::searchArg( 'Attributes whose name contains this.' ) ),
				self::endpoint( $this, 'POST', 'create', Access::Admin, 'Create a Tier 2 attribute; a yes-or-no one comes with its two values', self::attributeArgs( true ) ),
			),
			$attribute
		);
		$routes->add(
			'/attributes/' . self::ID,
			array(
				self::endpoint( $this, 'GET', 'show', Access::Admin, 'One Tier 2 attribute' ),
				self::endpoint( $this, 'PATCH', 'update', Access::Admin, 'Change a Tier 2 attribute; its type never changes', self::attributeArgs( false ) ),
				self::endpoint( $this, 'DELETE', 'delete', Access::Admin, 'Delete a Tier 2 attribute, its values, its place in maps and products\' values of it' ),
			),
			$attribute
		);
		$routes->add(
			'/attributes/' . self::ID . '/values',
			array(
				self::endpoint( $this, 'GET', 'values', Access::Admin, 'An attribute\'s values by name, with who added each', self::listing()->args() + self::searchArg( 'Values whose name starts with this.' ), 'attribute_value' ),
				self::endpoint( $this, 'POST', 'createValue', Access::Admin, 'Add a value to a select or multi-select', self::valueArgs( true ), 'attribute_value' ),
			),
			$value
		);
		$routes->add(
			'/attributes/' . self::ID . '/values/' . self::VALUE,
			array(
				self::endpoint( $this, 'GET', 'showValue', Access::Admin, 'One value', array(), 'attribute_value' ),
				self::endpoint( $this, 'PATCH', 'updateValue', Access::Admin, 'Rename or move a value', self::valueArgs( false ), 'attribute_value' ),
				self::endpoint( $this, 'DELETE', 'deleteValue', Access::Admin, 'Delete a value, and products\' use of it', array(), 'attribute_value' ),
			),
			$value
		);
		$routes->add(
			'/attributes/' . self::ID . '/values/' . self::VALUE . '/merge',
			array( self::endpoint( $this, 'POST', 'mergeValue', Access::Admin, 'Merge a value into another of the same attribute', self::mergeArgs(), 'attribute_value' ) ),
			$value
		);
		$routes->add(
			'/categories/' . self::ID . '/attributes',
			array(
				self::endpoint( $this, 'GET', 'map', Access::Admin, 'The attributes a category\'s own map allows or requires', array(), 'category' ),
				self::endpoint( $this, 'PUT', 'replaceMap', Access::Admin, 'Replace a category\'s own map, with the category\'s ETag', self::mapArgs(), 'category' ),
			),
			static fn(): array => self::mapSchema()
		);
		$routes->add(
			'/catalog/categories/' . self::ID . '/schema',
			array( self::endpoint( $this, 'GET', 'schema', Access::Open, 'The attributes a category\'s branch allows or requires, with each select\'s first values', array(), 'category' ) ),
			static fn(): array => self::categorySchemaSchema()
		);
		$routes->add(
			'/catalog/attributes/' . self::ID . '/terms',
			array( self::endpoint( $this, 'GET', 'terms', Access::Open, 'An attribute\'s values by name', self::termListing()->args() + self::searchArg( 'Values whose name starts with this.' ) ) ),
			static fn(): array => self::termSchema()
		);
	}

	/**
	 * GET /attributes.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard(
			function () use ( $request ): WP_REST_Response {
				$list = self::listing()->parse( $request->get_params() );

				return Page::response( $this->attributes->attributes( self::search( $request ), $list ), $list, static fn( array $row ): array => $row['attribute'] );
			}
		);
	}

	/**
	 * GET /attributes/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard( fn(): WP_REST_Response => self::result( $this->attributes->attribute( self::id( $request ) ), 'attribute' ) );
	}

	/**
	 * POST /attributes.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard(
			function () use ( $request ): WP_REST_Response {
				$response = self::result( $this->attributes->createAttribute( self::fields( $request, array( 'name', 'slug', 'type', 'unit', 'is_filterable', 'sort_order', 'i18n' ) ) ), 'attribute' );
				$response->set_status( 201 );

				return $response;
			}
		);
	}

	/**
	 * PATCH /attributes/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard( fn(): WP_REST_Response => self::result( $this->attributes->updateAttribute( self::id( $request ), self::fields( $request, array( 'name', 'slug', 'type', 'unit', 'is_filterable', 'sort_order', 'i18n' ) ), self::expected( $request ) ), 'attribute' ) );
	}

	/**
	 * DELETE /attributes/{id}: answers with what was deleted.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard( fn(): WP_REST_Response => self::result( $this->attributes->deleteAttribute( self::id( $request ) ), 'attribute' ) );
	}

	/**
	 * GET /attributes/{id}/values.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function values( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard(
			function () use ( $request ): WP_REST_Response {
				$list = self::listing()->parse( $request->get_params() );

				return Page::response( $this->attributes->values( self::id( $request ), self::search( $request ), $list ), $list, static fn( array $row ): array => $row['value'] );
			}
		);
	}

	/**
	 * POST /attributes/{id}/values.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function createValue( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard(
			function () use ( $request ): WP_REST_Response {
				$response = self::result( $this->attributes->createValue( self::id( $request ), self::fields( $request, array( 'name', 'slug', 'sort_order', 'i18n' ) ) ), 'value' );
				$response->set_status( 201 );

				return $response;
			}
		);
	}

	/**
	 * GET /attributes/{id}/values/{value_id}.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function showValue( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard( fn(): WP_REST_Response => self::result( $this->attributes->value( self::id( $request ), self::valueId( $request ) ), 'value' ) );
	}

	/**
	 * PATCH /attributes/{id}/values/{value_id}.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function updateValue( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard( fn(): WP_REST_Response => self::result( $this->attributes->updateValue( self::id( $request ), self::valueId( $request ), self::fields( $request, array( 'name', 'slug', 'sort_order', 'i18n' ) ), self::expected( $request ) ), 'value' ) );
	}

	/**
	 * DELETE /attributes/{id}/values/{value_id}: answers with what was deleted.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function deleteValue( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard( fn(): WP_REST_Response => self::result( $this->attributes->deleteValue( self::id( $request ), self::valueId( $request ) ), 'value' ) );
	}

	/**
	 * POST /attributes/{id}/values/{value_id}/merge: answers with the value it became.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function mergeValue( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard( fn(): WP_REST_Response => self::result( $this->attributes->mergeValue( self::id( $request ), self::valueId( $request ), (int) $request->get_param( 'into' ) ), 'value' ) );
	}

	/**
	 * GET /categories/{id}/attributes.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function map( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard( fn(): WP_REST_Response => self::result( $this->attributes->map( self::id( $request ) ), 'map' ) );
	}

	/**
	 * PUT /categories/{id}/attributes.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function replaceMap( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard( fn(): WP_REST_Response => self::result( $this->attributes->replaceMap( self::id( $request ), $request->get_param( 'attributes' ), self::expected( $request ) ), 'map' ) );
	}

	/**
	 * GET /catalog/categories/{id}/schema (CAT-3).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function schema( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard(
			function () use ( $request ): WP_REST_Response {
				$schema = $this->attributes->schema( self::id( $request ) );
				$etag   = is_string( $schema['etag'] ?? null ) ? $schema['etag'] : ETag::forContent( $schema );
				unset( $schema['etag'] );
				$response = new WP_REST_Response( $schema );
				$response->header( 'ETag', $etag );

				return $response;
			}
		);
	}

	/**
	 * GET /catalog/attributes/{id}/terms (CAT-3).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function terms( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->guard(
			function () use ( $request ): WP_REST_Response {
				$list = self::termListing()->parse( $request->get_params() );

				return Page::response( $this->attributes->terms( self::id( $request ), self::search( $request ), $list ), $list, static fn( array $row ): array => $row['term'] );
			}
		);
	}

	/**
	 * Runs work, turning attribute errors into REST errors.
	 *
	 * @param callable(): WP_REST_Response $work Work.
	 */
	private function guard( callable $work ): WP_REST_Response|WP_Error {
		try {
			return $work();
		} catch ( DomainError $error ) {
			return ApiError::from(
				$error,
				array(
					'mercatus_attribute_unknown'       => array( 404, __( 'There is no such attribute.', 'mercatus' ) ),
					'mercatus_attribute_value_unknown' => array( 404, __( 'There is no such value.', 'mercatus' ) ),
					'mercatus_category_unknown'        => array( 404, __( 'There is no such category.', 'mercatus' ) ),
					'mercatus_attribute_invalid'       => array( 422, __( 'Please check the highlighted field.', 'mercatus' ) ),
					'mercatus_attribute_slug_taken'    => array( 409, __( 'Another attribute uses that slug.', 'mercatus' ) ),
					'mercatus_attribute_value_taken'   => array( 409, __( 'The attribute already has that value.', 'mercatus' ) ),
					'mercatus_attribute_values_closed' => array( 409, __( 'This attribute’s values can’t be added, removed or merged.', 'mercatus' ) ),
					'mercatus_attribute_linked'        => array( 409, __( 'This attribute follows a WooCommerce attribute; change it in WooCommerce.', 'mercatus' ) ),
					'mercatus_attribute_management_not_allowed' => array( 403, __( 'You can’t manage attributes.', 'mercatus' ) ),
					'mercatus_version_conflict'        => array( 409, __( 'Someone changed this in the meantime; reload and try again.', 'mercatus' ) ),
				)
			);
		}
	}

	/**
	 * An endpoint's definition.
	 *
	 * @param self                                $routes   The routes.
	 * @param string                              $method   HTTP method.
	 * @param string                              $callback Method on this class.
	 * @param Access                              $access   Who may call it.
	 * @param string                              $summary  Summary.
	 * @param array<string, array<string, mixed>> $args     Arguments.
	 * @param string                              $type     The resource its path names.
	 * @return array<string, mixed>
	 */
	private static function endpoint( self $routes, string $method, string $callback, Access $access, string $summary, array $args = array(), string $type = 'attribute' ): array {
		return array(
			'methods'  => $method,
			'callback' => array( $routes, $callback ),
			'args'     => $args,
			'mercatus' => array_filter(
				array(
					'access'     => $access->value,
					'permission' => Access::Admin === $access ? CatalogAccess::MANAGE_ATTRIBUTES : null,
					'resource'   => $type,
					'summary'    => $summary,
				)
			),
		);
	}

	/**
	 * The named fields of a request, and nothing else (SEC-3).
	 *
	 * @param WP_REST_Request $request Request.
	 * @param list<string>    $allowed Fields.
	 * @return array<string, mixed>
	 */
	private static function fields( WP_REST_Request $request, array $allowed ): array {
		$params = array_merge( $request->get_body_params(), (array) $request->get_json_params() );

		return array_intersect_key( $params, array_flip( $allowed ) );
	}

	/**
	 * The ID in the path.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function id( WP_REST_Request $request ): int {
		return (int) $request->get_param( 'id' );
	}

	/**
	 * The value ID in the path.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function valueId( WP_REST_Request $request ): int {
		return (int) $request->get_param( 'value_id' );
	}

	/**
	 * The search text.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function search( WP_REST_Request $request ): string {
		return trim( (string) $request->get_param( 'search' ) );
	}

	/**
	 * The version If-Match names.
	 *
	 * @param WP_REST_Request $request Request.
	 * @throws DomainError When it names none.
	 */
	private static function expected( WP_REST_Request $request ): int {
		return ETag::version( $request->get_header( 'if_match' ) ) ?? throw DomainError::of( 'mercatus_version_conflict' );
	}

	/**
	 * A response with its ETag.
	 *
	 * @param array<string, mixed> $result Result: the item under `$key`, and its version.
	 * @param string               $key    The item's key.
	 */
	private static function result( array $result, string $key ): WP_REST_Response {
		$response = new WP_REST_Response( $result[ $key ] );
		$response->header( 'ETag', ETag::forVersion( (int) $result['version'] ) );

		return $response;
	}

	/**
	 * Attributes and values for those who manage them: by name.
	 */
	private static function listing(): ListDefinition {
		return new ListDefinition( array( 'name' => 'string' ), array(), 50, 100 );
	}

	/**
	 * An attribute's values for anyone: by name.
	 */
	private static function termListing(): ListDefinition {
		return new ListDefinition( array( 'name' => 'string' ), array(), 24, 100 );
	}

	/**
	 * A search.
	 *
	 * @param string $description What it matches.
	 * @return array<string, array<string, mixed>>
	 */
	private static function searchArg( string $description ): array {
		return array(
			'search' => array(
				'type'        => 'string',
				'maxLength'   => AttributeFields::NAME_MAX,
				'description' => $description,
			),
		);
	}

	/**
	 * An attribute's fields.
	 *
	 * @param bool $creating Whether it creates.
	 * @return array<string, array<string, mixed>>
	 */
	private static function attributeArgs( bool $creating ): array {
		$args = array(
			'name'          => array(
				'type'      => 'string',
				'maxLength' => AttributeFields::NAME_MAX,
				'required'  => $creating,
			),
			'slug'          => array(
				'type'        => 'string',
				'maxLength'   => AttributeFields::SLUG_MAX,
				'description' => 'Lower-case letters, digits and hyphens; made from the name when left out.',
			),
			'unit'          => array(
				'type'        => 'string',
				'maxLength'   => AttributeFields::UNIT_MAX,
				'description' => 'For a number, such as in or kg.',
			),
			'is_filterable' => array(
				'type'        => 'boolean',
				'description' => 'Whether buyers filter by it.',
			),
			'sort_order'    => array( 'type' => 'integer' ),
			'i18n'          => self::i18nArg(),
		);
		if ( $creating ) {
			$args['type'] = array(
				'type'     => 'string',
				'enum'     => AttributeFields::TYPES,
				'required' => true,
			);
		}

		return $args;
	}

	/**
	 * A value's fields.
	 *
	 * @param bool $creating Whether it creates.
	 * @return array<string, array<string, mixed>>
	 */
	private static function valueArgs( bool $creating ): array {
		return array(
			'name'       => array(
				'type'      => 'string',
				'maxLength' => AttributeFields::NAME_MAX,
				'required'  => $creating,
			),
			'slug'       => array(
				'type'      => 'string',
				'maxLength' => AttributeFields::SLUG_MAX,
			),
			'sort_order' => array( 'type' => 'integer' ),
			'i18n'       => self::i18nArg(),
		);
	}

	/**
	 * Names in other languages, for attributes and values (CTL-45).
	 *
	 * @return array<string, mixed>
	 */
	private static function i18nArg(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => array(
				'type'      => array( 'string', 'null' ),
				'maxLength' => AttributeFields::NAME_MAX,
			),
			'description'          => 'With a multilingual plugin: the name in some of the site\'s other languages, by language code. An empty name or null removes one; languages left out keep theirs.',
		);
	}

	/**
	 * Names in other languages, in responses (CTL-45).
	 *
	 * @return array<string, mixed>
	 */
	private static function i18nSchema(): array {
		return array(
			'type'                 => 'object',
			'required'             => false,
			'additionalProperties' => array( 'type' => 'string' ),
			'description'          => 'With a multilingual plugin: the name in each of the site\'s other languages, empty where it has none.',
		);
	}

	/**
	 * The value a merge keeps.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function mergeArgs(): array {
		return array(
			'into' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'required'    => true,
				'description' => 'Another value of the same attribute.',
			),
		);
	}

	/**
	 * A category's whole map.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function mapArgs(): array {
		return array(
			'attributes' => array(
				'type'        => 'array',
				'maxItems'    => AttributeFields::MAP_MAX,
				'required'    => true,
				'items'       => array( 'type' => 'object' ),
				'description' => 'Each attribute once: attribute_id, is_required and sort_order. The map applies to the whole branch.',
			),
		);
	}

	/**
	 * Schema of an attribute.
	 *
	 * @return array<string, mixed>
	 */
	private static function attributeSchema(): array {
		return Schema::object(
			array(
				'id'                  => array( 'type' => 'integer' ),
				'slug'                => array( 'type' => 'string' ),
				'name'                => array( 'type' => 'string' ),
				'type'                => array(
					'type' => 'string',
					'enum' => AttributeFields::TYPES,
				),
				'unit'                => array( 'type' => 'string' ),
				'is_filterable'       => array( 'type' => 'boolean' ),
				'linked_attribute_id' => array(
					'type'        => 'integer',
					'description' => 'The shared variation attribute it mirrors, or 0; a linked one changes in WooCommerce, but its names in other languages change here.',
				),
				'sort_order'          => array( 'type' => 'integer' ),
				'i18n'                => self::i18nSchema(),
			)
		);
	}

	/**
	 * Schema of a value, for those who manage them.
	 *
	 * @return array<string, mixed>
	 */
	private static function valueSchema(): array {
		return Schema::object(
			array(
				'id'                 => array( 'type' => 'integer' ),
				'attribute_id'       => array( 'type' => 'integer' ),
				'slug'               => array( 'type' => 'string' ),
				'name'               => array( 'type' => 'string' ),
				'sort_order'         => array( 'type' => 'integer' ),
				'added_by_vendor_id' => array(
					'type'        => 'integer',
					'description' => 'The vendor who added it from a product, or 0.',
				),
				'i18n'               => self::i18nSchema(),
			)
		);
	}

	/**
	 * Schema of a value, for anyone.
	 *
	 * @return array<string, mixed>
	 */
	private static function termSchema(): array {
		return Schema::object(
			array(
				'id'   => array( 'type' => 'integer' ),
				'slug' => array( 'type' => 'string' ),
				'name' => array( 'type' => 'string' ),
			)
		);
	}

	/**
	 * Schema of a category's own map.
	 *
	 * @return array<string, mixed>
	 */
	private static function mapSchema(): array {
		return Schema::object(
			array(
				'category_id' => array(
					'type'        => 'integer',
					'description' => 'The category in the site\'s default language, which maps sit on.',
				),
				'attributes'  => array(
					'type'  => 'array',
					'items' => Schema::object(
						array(
							'attribute_id' => array( 'type' => 'integer' ),
							'name'         => array( 'type' => 'string' ),
							'type'         => array(
								'type' => 'string',
								'enum' => AttributeFields::TYPES,
							),
							'is_required'  => array( 'type' => 'boolean' ),
							'sort_order'   => array( 'type' => 'integer' ),
						)
					),
				),
			)
		);
	}

	/**
	 * Schema of a category's schema.
	 *
	 * @return array<string, mixed>
	 */
	private static function categorySchemaSchema(): array {
		return Schema::object(
			array(
				'category_id' => array( 'type' => 'integer' ),
				'attributes'  => array(
					'type'  => 'array',
					'items' => Schema::object(
						array(
							'id'              => array( 'type' => 'integer' ),
							'slug'            => array( 'type' => 'string' ),
							'name'            => array( 'type' => 'string' ),
							'type'            => array(
								'type' => 'string',
								'enum' => AttributeFields::TYPES,
							),
							'unit'            => array( 'type' => 'string' ),
							'required'        => array(
								'type'        => 'boolean',
								'description' => 'Whether publishing needs a value.',
							),
							'is_filterable'   => array( 'type' => 'boolean' ),
							'multiple'        => array(
								'type'        => 'boolean',
								'description' => 'Whether a product may have several of its values.',
							),
							'open'            => array(
								'type'        => 'boolean',
								'description' => 'Whether a vendor may add a value by typing its name.',
							),
							'linked'          => array(
								'type'        => 'boolean',
								'description' => 'Whether it mirrors a shared variation attribute, so products get its values from their variations.',
							),
							'values'          => array(
								'type'        => 'array',
								'items'       => self::termSchema(),
								'description' => 'Its first values in order; empty for a number.',
							),
							'values_complete' => array(
								'type'        => 'boolean',
								'description' => 'Whether values lists all of them; otherwise search the rest.',
							),
						)
					),
				),
			)
		);
	}
}
