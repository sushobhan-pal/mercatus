<?php
/**
 * The Catalog page and its block (ARCH-9, SCOPE-3, CTL-44).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Application\AttributeDirectory;
use Mercatus\Core\Catalog\Application\CatalogOffers;
use Mercatus\Core\Catalog\Application\CatalogSettings;
use Mercatus\Core\Catalog\Domain\AttributeValue;
use Mercatus\Core\Catalog\Domain\NumberAttributeType;
use Mercatus\Core\Contracts\Cache\CachePort;
use Mercatus\Core\Contracts\Settings\SettingsReader;
use Mercatus\Core\Contracts\Settings\SettingsWriter;
use Mercatus\Core\Shared\Errors\DomainError;
use Mercatus\Core\Shared\Http\ListRequest;

/**
 * The `mercatus/catalog` block renders on the server from the projections, through the catalog read the API
 * uses: a search form, the browsed category's subcategories with their counts, the filters of its schema with
 * theirs, the matching products with "Sold by", and the next page. Each filter is a plain link carrying the
 * filters in its query string, so the page works without JavaScript and can be cached, and value links carry
 * `rel="nofollow"` so crawlers don't walk every combination. Mercatus makes the page on the first wp-admin load
 * by someone who can publish pages, as it does the store list page (STO-10).
 */
final class CatalogPage {

	/**
	 * Products per page.
	 */
	private const PER_PAGE = 24;

	/**
	 * How many of an attribute's values its filter shows besides the chosen ones: those with the most products.
	 */
	private const VALUES_SHOWN = 20;

	/**
	 * How long values' names stay cached; a change to attributes renews them.
	 */
	private const TTL = 3600;

	/**
	 * The query string's names for the catalog read's filters. They're prefixed, as the store blocks' are, so
	 * WordPress's `search` and `orderby` and WooCommerce's `min_price` and `max_price` keep their own meaning.
	 */
	private const PARAMS = array(
		'search'     => 'catalog_search',
		'category'   => 'catalog_category',
		'attributes' => 'catalog_filters',
		'min_price'  => 'catalog_min_price',
		'max_price'  => 'catalog_max_price',
		'orderby'    => 'catalog_order',
		'cursor'     => 'catalog_cursor',
	);

	/**
	 * Creates the page.
	 *
	 * @param CatalogOffers       $offers     The catalog read.
	 * @param AttributeDirectory  $attributes Category schemas, for the filters.
	 * @param AttributeRepository $values     Values, for the names of those past a schema's first ones.
	 * @param CategoryIndex       $categories The category index, for the tree.
	 * @param CachePort           $cache      Cache.
	 * @param SettingsReader      $settings   Settings.
	 * @param SettingsWriter      $writer     Records the page Mercatus makes.
	 */
	public function __construct(
		private CatalogOffers $offers,
		private AttributeDirectory $attributes,
		private AttributeRepository $values,
		private CategoryIndex $categories,
		private CachePort $cache,
		private SettingsReader $settings,
		private SettingsWriter $writer,
	) {}

	/**
	 * Makes the Catalog page once. A page the administrator chose instead, or deleted later, is left alone.
	 */
	public function ensurePage(): void {
		if ( 0 !== $this->settings->int( CatalogSettings::CATALOG_PAGE ) || ! current_user_can( 'publish_pages' ) ) {
			return;
		}
		$page_id = wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_title'     => __( 'Catalog', 'mercatus' ),
				'post_name'      => 'catalog',
				'post_content'   => '<!-- wp:mercatus/catalog /-->',
				'comment_status' => 'closed',
			),
			true
		);
		if ( ! is_wp_error( $page_id ) ) {
			$this->writer->set( CatalogSettings::CATALOG_PAGE, $page_id );
		}
	}

	/**
	 * The block.
	 */
	public function render(): string {
		$filters = self::filters();
		$notice  = '';
		try {
			$page = $this->offers->catalog( $filters + array( 'per_page' => self::PER_PAGE ) );
		} catch ( DomainError ) {
			// A stale or edited address: the whole catalog, said so.
			$notice  = '<p class="mercatus-catalog__notice" role="status">' . esc_html__( 'Those filters don’t fit the catalog, so here is all of it.', 'mercatus' ) . '</p>';
			$filters = array();
			$page    = $this->offers->catalog( array( 'per_page' => self::PER_PAGE ) );
		}
		list( $categories, $values, $ranges ) = self::facets( $page['facets'] );
		$category                             = (int) ( $filters['category'] ?? 0 );
		$schema                               = 0 === $category ? array() : $this->schema( $category );

		$html = $notice . $this->form( $filters, $schema, $ranges ) . $this->categoryLinks( $filters, $category, $categories ) . $this->valueLinks( $filters, $schema, $values );
		if ( array() === $page['items'] ) {
			$html .= '<p class="mercatus-catalog__empty">' . esc_html( array() === $filters ? __( 'Nothing is for sale yet.', 'mercatus' ) : __( 'Nothing matches these filters.', 'mercatus' ) ) . '</p>';
		} else {
			$sold_by = $this->settings->bool( CatalogSettings::SHOW_SOLD_BY );
			$html   .= '<ul class="mercatus-catalog__list">';
			foreach ( $page['items'] as $item ) {
				$html .= CatalogBlocks::card( $item, 'mercatus-catalog', $sold_by ? ' <span class="mercatus-catalog__sold-by">' . CatalogStorefront::line( is_array( $item['store'] ?? null ) ? $item['store'] : null ) . '</span>' : '' );
			}
			$html .= '</ul>';
		}
		if ( is_string( $page['next_cursor'] ) ) {
			$html .= '<p class="mercatus-catalog__more"><a href="' . esc_url( self::link( array( 'cursor' => $page['next_cursor'] ) + $filters ) ) . '">' . esc_html__( 'More products', 'mercatus' ) . '</a></p>';
		}

		return '<div ' . get_block_wrapper_attributes( array( 'class' => 'mercatus-catalog' ) ) . '>' . $html . '</div>';
	}

	/**
	 * The catalog read's filters from the query string, cleaned; the read checks the rest.
	 *
	 * @return array<string, mixed>
	 */
	private static function filters(): array {
		$filters = array();
		foreach ( array( 'search', 'min_price', 'max_price', 'cursor' ) as $filter ) {
			$given = self::given( self::PARAMS[ $filter ] );
			if ( '' !== $given ) {
				$filters[ $filter ] = 'search' === $filter ? mb_substr( $given, 0, 100 ) : $given;
			}
		}
		$category = absint( self::given( self::PARAMS['category'] ) );
		if ( $category > 0 ) {
			$filters['category'] = $category;
		}
		$order = sanitize_key( self::given( self::PARAMS['orderby'] ) );
		if ( in_array( $order, array( 'id', 'price' ), true ) ) {
			$filters['orderby'] = $order;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a public search; nothing changes.
		$given = isset( $_GET[ self::PARAMS['attributes'] ] ) && is_array( $_GET[ self::PARAMS['attributes'] ] ) ? map_deep( wp_unslash( $_GET[ self::PARAMS['attributes'] ] ), 'sanitize_text_field' ) : array();
		// phpcs:enable
		$attributes = array();
		foreach ( $given as $attribute_id => $value ) {
			if ( ! is_int( $attribute_id ) || $attribute_id <= 0 ) {
				continue;
			}
			if ( is_string( $value ) ) {
				if ( '' !== $value ) {
					$attributes[ $attribute_id ] = $value;
				}
				continue;
			}
			// A number's range: either end may be left empty.
			$range = array();
			foreach ( array( 'min', 'max' ) as $end ) {
				if ( is_array( $value ) && is_string( $value[ $end ] ?? null ) && '' !== $value[ $end ] ) {
					$range[ $end ] = $value[ $end ];
				}
			}
			if ( array() !== $range ) {
				$attributes[ $attribute_id ] = $range;
			}
		}
		if ( array() !== $attributes ) {
			$filters['attributes'] = $attributes;
		}

		return $filters;
	}

	/**
	 * A query string value, cleaned, or ''.
	 *
	 * @param string $name Its name.
	 */
	private static function given( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public search; nothing changes.
		return isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? trim( sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) ) : '';
	}

	/**
	 * The read's facets by ID: products by category, by attribute and value, and each number's range.
	 *
	 * @param array<string, mixed> $facets The read's facets.
	 * @return array{0: array<int, int>, 1: array<int, array<int, int>>, 2: array<int, string>}
	 */
	private static function facets( array $facets ): array {
		$categories = array();
		foreach ( is_array( $facets['categories'] ?? null ) ? $facets['categories'] : array() as $entry ) {
			$categories[ (int) $entry['category_id'] ] = (int) $entry['count'];
		}
		$values = array();
		$ranges = array();
		foreach ( is_array( $facets['attributes'] ?? null ) ? $facets['attributes'] : array() as $facet ) {
			$attribute_id = (int) $facet['attribute_id'];
			foreach ( $facet['values'] as $value ) {
				$values[ $attribute_id ][ (int) $value['value_id'] ] = (int) $value['count'];
			}
			if ( null !== $facet['min'] ) {
				$ranges[ $attribute_id ] = $facet['min'] . '–' . $facet['max'];
			}
		}

		return array( $categories, $values, $ranges );
	}

	/**
	 * The browsed category's filterable attributes, from its schema.
	 *
	 * @param int $category Category.
	 * @return list<array<string, mixed>>
	 */
	private function schema( int $category ): array {
		try {
			$schema = $this->attributes->schema( $category );
		} catch ( DomainError ) {
			return array();
		}
		$filterable = array();
		foreach ( is_array( $schema['attributes'] ?? null ) ? $schema['attributes'] : array() as $attribute ) {
			if ( is_array( $attribute ) && true === ( $attribute['is_filterable'] ?? null ) ) {
				$filterable[] = $attribute;
			}
		}

		return $filterable;
	}

	/**
	 * The search form: words, a price range, each number's range, and the order. A GET form replaces the
	 * query string, so it carries the browsed category, the chosen values, and the rest of the address's query,
	 * such as `page_id` or a language.
	 *
	 * @param array<string, mixed>       $filters Filters.
	 * @param list<array<string, mixed>> $schema  The browsed category's filterable attributes.
	 * @param array<int, string>         $ranges  Each number's range among the matches.
	 */
	private function form( array $filters, array $schema, array $ranges ): string {
		$html = '<form class="mercatus-catalog__search" role="search" method="get">';
		foreach ( self::kept() as $name => $value ) {
			$html .= self::hidden( $name, $value );
		}
		if ( isset( $filters['category'] ) ) {
			$html .= self::hidden( self::PARAMS['category'], (string) $filters['category'] );
		}
		foreach ( is_array( $filters['attributes'] ?? null ) ? $filters['attributes'] : array() as $attribute_id => $given ) {
			if ( is_string( $given ) ) {
				$html .= self::hidden( self::PARAMS['attributes'] . '[' . $attribute_id . ']', $given );
			}
		}
		$text  = (string) ( $filters['search'] ?? '' );
		$html .= '<label>' . esc_html__( 'Search products', 'mercatus' ) . ' <input type="search" name="' . esc_attr( self::PARAMS['search'] ) . '" maxlength="100" value="' . esc_attr( $text ) . '"></label>';
		$html .= self::field( __( 'Lowest price', 'mercatus' ), self::PARAMS['min_price'], (string) ( $filters['min_price'] ?? '' ) );
		$html .= self::field( __( 'Highest price', 'mercatus' ), self::PARAMS['max_price'], (string) ( $filters['max_price'] ?? '' ) );
		foreach ( $schema as $attribute ) {
			if ( NumberAttributeType::NAME !== $attribute['type'] ) {
				continue;
			}
			$id     = (int) $attribute['id'];
			$given  = $filters['attributes'][ $id ] ?? array();
			$given  = is_array( $given ) ? $given : array();
			$unit   = (string) $attribute['unit'];
			$legend = (string) $attribute['name'] . ( '' === $unit ? '' : ' (' . $unit . ')' ) . ( isset( $ranges[ $id ] ) ? ': ' . $ranges[ $id ] : '' );
			$html  .= ' <fieldset class="mercatus-catalog__range"><legend>' . esc_html( $legend ) . '</legend>'
				. self::field( __( 'From', 'mercatus' ), self::PARAMS['attributes'] . '[' . $id . '][min]', (string) ( $given['min'] ?? '' ) )
				. self::field( __( 'To', 'mercatus' ), self::PARAMS['attributes'] . '[' . $id . '][max]', (string) ( $given['max'] ?? '' ) )
				. '</fieldset>';
		}
		$orders = array( '' => '' === $text ? __( 'Newest', 'mercatus' ) : __( 'Best match', 'mercatus' ) );
		if ( '' !== $text ) {
			$orders['id'] = __( 'Newest', 'mercatus' );
		}
		$orders['price'] = __( 'Price: low to high', 'mercatus' );
		$order           = (string) ( $filters['orderby'] ?? '' );
		$html           .= ' <label>' . esc_html__( 'Sort by', 'mercatus' ) . ' <select name="' . esc_attr( self::PARAMS['orderby'] ) . '">';
		foreach ( $orders as $value => $label ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $order, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}

		return $html . '</select></label> <button type="submit">' . esc_html__( 'Search', 'mercatus' ) . '</button></form>';
	}

	/**
	 * The category tree by level: the way back up, then the browsed category's subcategories in the visitor's
	 * language with their counts. Going down keeps the filters; going up drops the values, which belong to the
	 * branch.
	 *
	 * @param array<string, mixed> $filters  Filters.
	 * @param int                  $category The browsed category, or 0.
	 * @param array<int, int>      $counts   Products by original category; empty when not counted.
	 */
	private function categoryLinks( array $filters, int $category, array $counts ): string {
		$down = $filters;
		unset( $down['cursor'] );
		$up = $down;
		unset( $up['category'], $up['attributes'] );
		$trail = '';
		if ( 0 !== $category ) {
			$row    = $this->categories->byId( $category );
			$parent = null === $row || 0 === $row['parent_id'] ? null : $this->categories->byId( $row['parent_id'] );
			$trail  = '<p class="mercatus-catalog__trail"><a href="' . esc_url( self::link( $up ) ) . '">' . esc_html__( 'All categories', 'mercatus' ) . '</a>'
				. ( null === $parent ? '' : ' › <a href="' . esc_url( self::link( array( 'category' => $parent['category_id'] ) + $up ) ) . '">' . esc_html( $parent['name'] ) . '</a>' )
				. ( null === $row ? '' : ' › <span aria-current="page">' . esc_html( $row['name'] ) . '</span>' ) . '</p>';
		}
		$links = '';
		foreach ( $this->categories->children( $category, '', new ListRequest( 'name', 'asc', 100 ) ) as $child ) {
			$count = $counts[ $child['original_id'] ] ?? 0;
			if ( 0 === $count && array() !== $counts ) {
				continue;
			}
			$label  = array() === $counts ? $child['name'] : sprintf( '%s (%d)', $child['name'], $count );
			$links .= '<li><a href="' . esc_url( self::link( array( 'category' => $child['category_id'] ) + $down ) ) . '">' . esc_html( $label ) . '</a></li>';
		}

		return '<nav class="mercatus-catalog__categories" aria-label="' . esc_attr__( 'Categories', 'mercatus' ) . '">' . $trail . ( '' === $links ? '' : '<ul>' . $links . '</ul>' ) . '</nav>';
	}

	/**
	 * Each of the schema's attributes with values, as links that add or remove a value, with its count: the
	 * values with the most products, and the chosen ones.
	 *
	 * @param array<string, mixed>        $filters Filters.
	 * @param list<array<string, mixed>>  $schema  The browsed category's filterable attributes.
	 * @param array<int, array<int, int>> $values  Products by attribute and value.
	 */
	private function valueLinks( array $filters, array $schema, array $values ): string {
		$chosen = array();
		$shown  = array();
		foreach ( $schema as $attribute ) {
			$id = (int) $attribute['id'];
			if ( NumberAttributeType::NAME === $attribute['type'] ) {
				continue;
			}
			$given         = $filters['attributes'][ $id ] ?? '';
			$chosen[ $id ] = array_values( array_filter( array_map( 'intval', explode( ',', is_string( $given ) ? $given : '' ) ) ) );
			$counts        = $values[ $id ] ?? array();
			arsort( $counts );
			$shown[ $id ] = array_values( array_unique( array( ...array_slice( array_keys( $counts ), 0, self::VALUES_SHOWN ), ...$chosen[ $id ] ) ) );
		}
		$names = $this->names( $schema, $shown );
		$html  = '';
		foreach ( $schema as $attribute ) {
			$id = (int) $attribute['id'];
			if ( array() === ( $shown[ $id ] ?? array() ) ) {
				continue;
			}
			$html .= '<div class="mercatus-catalog__filter"><h3>' . esc_html( (string) $attribute['name'] ) . '</h3><ul>';
			foreach ( $shown[ $id ] as $value_id ) {
				$is_chosen = in_array( $value_id, $chosen[ $id ], true );
				$next      = $is_chosen ? array_diff( $chosen[ $id ], array( $value_id ) ) : array( ...$chosen[ $id ], $value_id );
				$changed   = $filters;
				unset( $changed['cursor'] );
				$changed['attributes'] = is_array( $changed['attributes'] ?? null ) ? $changed['attributes'] : array();
				if ( array() === $next ) {
					unset( $changed['attributes'][ $id ] );
				} else {
					$changed['attributes'][ $id ] = implode( ',', $next );
				}
				$label = sprintf( '%s (%d)', $names[ $value_id ] ?? '#' . $value_id, $values[ $id ][ $value_id ] ?? 0 );
				$html .= '<li' . ( $is_chosen ? ' class="is-chosen"' : '' ) . '><a rel="nofollow" href="' . esc_url( self::link( $changed ) ) . '"' . ( $is_chosen ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
			}
			$html .= '</ul></div>';
		}

		return '' === $html ? '' : '<div class="mercatus-catalog__filters">' . $html . '</div>';
	}

	/**
	 * Values' names: the schema's first values, then the others shown, read once and cached.
	 *
	 * @param list<array<string, mixed>> $schema The browsed category's filterable attributes.
	 * @param array<int, list<int>>      $shown  The values shown, by attribute.
	 * @return array<int, string> By value.
	 */
	private function names( array $schema, array $shown ): array {
		$names = array();
		foreach ( $schema as $attribute ) {
			foreach ( is_array( $attribute['values'] ?? null ) ? $attribute['values'] : array() as $value ) {
				$names[ (int) $value['id'] ] = (string) $value['name'];
			}
		}
		$missing = array_values( array_diff( array_merge( array(), ...array_values( $shown ) ), array_keys( $names ) ) );
		if ( array() === $missing ) {
			return $names;
		}
		sort( $missing );
		$found = $this->cache->remember(
			'mercatus_facets',
			'value_names:' . md5( implode( ',', $missing ) ) . ':r' . $this->cache->revision( Attributes::SCOPE ),
			self::TTL,
			fn(): array => array_map( static fn( AttributeValue $value ): string => $value->name, $this->values->valuesByIds( $missing ) )
		);

		return $names + $found;
	}

	/**
	 * The address's query values that aren't the catalog's, such as `page_id` or a language, for the form.
	 *
	 * @return array<string, string>
	 */
	private static function kept(): array {
		$kept = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- carried over, each value cleaned below; nothing changes.
		foreach ( $_GET as $name => $value ) {
			if ( is_string( $name ) && is_string( $value ) && ! in_array( $name, self::PARAMS, true ) ) {
				$kept[ $name ] = sanitize_text_field( wp_unslash( $value ) );
			}
		}

		return $kept;
	}

	/**
	 * A hidden field.
	 *
	 * @param string $name  Name.
	 * @param string $value Value.
	 */
	private static function hidden( string $name, string $value ): string {
		return '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
	}

	/**
	 * A short number field with its label.
	 *
	 * @param string $label Label.
	 * @param string $name  Name.
	 * @param string $value Value.
	 */
	private static function field( string $label, string $name, string $value ): string {
		return ' <label>' . esc_html( $label ) . ' <input type="text" inputmode="decimal" size="6" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"></label>';
	}

	/**
	 * This page's address with filters, keeping the rest of its query.
	 *
	 * @param array<string, mixed> $filters Filters, by the read's names.
	 */
	private static function link( array $filters ): string {
		$args = array();
		foreach ( $filters as $filter => $value ) {
			if ( isset( self::PARAMS[ $filter ] ) && '' !== $value && array() !== $value ) {
				$args[ self::PARAMS[ $filter ] ] = $value;
			}
		}

		// add_query_arg() takes new values as they are, so they're encoded first.
		return add_query_arg( rawurlencode_deep( $args ), remove_query_arg( array_values( self::PARAMS ) ) );
	}
}
