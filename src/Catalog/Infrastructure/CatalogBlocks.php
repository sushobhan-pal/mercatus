<?php
/**
 * The catalog's storefront blocks (ARCH-9, CTL-15, CTL-16).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Application\CatalogOffers;
use Mercatus\Core\Shared\Errors\DomainError;
use Mercatus\Core\Shared\Http\Cursor;
use Mercatus\Core\Shared\Http\ListDefinition;
use Mercatus\Core\Store\Infrastructure\StoreBlocks;
use Mercatus\Core\Store\Infrastructure\StorePage;

/**
 * `mercatus/store-products` shows the store page's store's purchasable products, newest first or by price,
 * from the projection and the cache, never from WooCommerce (ARCH-9), with a link to the next page.
 * `mercatus/sold-by` is CatalogStorefront's line in a block. `mercatus/catalog` is the Catalog page's (CTL-44).
 */
final class CatalogBlocks {

	private const PER_PAGE = 24;

	/**
	 * The store products block's sort options: sort, direction.
	 */
	private const ORDERS = array(
		'newest'     => array( 'id', 'desc' ),
		'price'      => array( 'price', 'asc' ),
		'price-desc' => array( 'price', 'desc' ),
	);

	/**
	 * Creates the blocks.
	 *
	 * @param StorePage         $page       The store this request shows.
	 * @param CatalogOffers     $offers     The public catalog.
	 * @param CatalogStorefront $storefront "Sold by".
	 * @param CatalogPage       $catalog    The Catalog page's block.
	 */
	public function __construct( private StorePage $page, private CatalogOffers $offers, private CatalogStorefront $storefront, private CatalogPage $catalog ) {}

	/**
	 * On `init`: the blocks.
	 */
	public function register(): void {
		$common = array(
			'api_version'           => '3',
			'category'              => 'widgets',
			'icon'                  => 'products',
			'supports'              => array( 'html' => false ),
			'editor_script_handles' => array( StoreBlocks::EDITOR_SCRIPT ),
		);
		register_block_type(
			'mercatus/store-products',
			$common + array(
				'title'           => __( 'Store products', 'mercatus' ),
				'description'     => __( 'The store’s products for sale, newest first or by price. Shows on store pages.', 'mercatus' ),
				'render_callback' => array( $this, 'storeProducts' ),
			)
		);
		register_block_type(
			'mercatus/sold-by',
			$common + array(
				'title'           => __( 'Sold by', 'mercatus' ),
				'description'     => __( 'Who sells the product, with a link to their store.', 'mercatus' ),
				'uses_context'    => array( 'postId', 'postType' ),
				'render_callback' => array( $this->storefront, 'soldByBlock' ),
			)
		);
		register_block_type(
			'mercatus/catalog',
			$common + array(
				'title'           => __( 'Catalog', 'mercatus' ),
				'description'     => __( 'Every store’s products for sale, with a search, the categories and filters with their counts.', 'mercatus' ),
				'render_callback' => array( $this->catalog, 'render' ),
			)
		);
	}

	/**
	 * The store products block.
	 */
	public function storeProducts(): string {
		$store = $this->page->current();
		if ( null === $store ) {
			return '';
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public paging; nothing changes.
		$order  = isset( $_GET['products_order'] ) ? sanitize_key( wp_unslash( (string) $_GET['products_order'] ) ) : 'newest';
		$cursor = isset( $_GET['products_cursor'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['products_cursor'] ) ) : '';
		// phpcs:enable
		$order                    = isset( self::ORDERS[ $order ] ) ? $order : 'newest';
		list( $sort, $direction ) = self::ORDERS[ $order ];
		$listing                  = new ListDefinition(
			array(
				'id'    => 'int',
				'price' => 'string',
			),
			array(),
			self::PER_PAGE,
			self::PER_PAGE
		);
		$params                   = array(
			'orderby' => $sort,
			'order'   => $direction,
		);
		try {
			$request = $listing->parse( $params + ( '' === $cursor ? array() : array( 'cursor' => $cursor ) ) );
		} catch ( DomainError ) {
			$request = $listing->parse( $params );
		}
		try {
			$rows = $this->offers->ofStore( (string) $store['id'], $request );
		} catch ( DomainError ) {
			// The owner previewing a hidden store (STO-13): buyers see nothing yet.
			return '<div ' . get_block_wrapper_attributes( array( 'class' => 'mercatus-store-products' ) ) . '><p class="mercatus-store-products__empty">' . esc_html__( 'Buyers see this store’s products once it’s open.', 'mercatus' ) . '</p></div>';
		}
		$more = count( $rows ) > self::PER_PAGE;
		$rows = array_slice( $rows, 0, self::PER_PAGE );

		$html = '<form class="mercatus-store-products__order" method="get"><label>' . esc_html__( 'Sort by', 'mercatus' ) . ' <select name="products_order">';
		foreach ( array(
			'newest'     => __( 'Newest', 'mercatus' ),
			'price'      => __( 'Price: low to high', 'mercatus' ),
			'price-desc' => __( 'Price: high to low', 'mercatus' ),
		) as $value => $label ) {
			$html .= '<option value="' . esc_attr( $value ) . '"' . selected( $order, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$html .= '</select></label> <button type="submit">' . esc_html__( 'Sort', 'mercatus' ) . '</button></form>';
		if ( array() === $rows ) {
			$html .= '<p class="mercatus-store-products__empty">' . esc_html__( 'This store has nothing for sale yet.', 'mercatus' ) . '</p>';
		} else {
			$html .= '<ul class="mercatus-store-products__list">';
			foreach ( $rows as $row ) {
				$html .= self::card( $row['offer'], 'mercatus-store-products' );
			}
			$html .= '</ul>';
		}
		$last = end( $rows );
		if ( $more && false !== $last ) {
			$next  = Cursor::encode( $sort, $direction, 'price' === $sort ? (string) $last['price'] : $last['id'], $last['id'] );
			$html .= '<p class="mercatus-store-products__more"><a href="' . esc_url(
				add_query_arg(
					array(
						'products_order'  => $order,
						'products_cursor' => $next,
					)
				)
			) . '">' . esc_html__( 'More products', 'mercatus' ) . '</a></p>';
		}

		return '<div ' . get_block_wrapper_attributes( array( 'class' => 'mercatus-store-products' ) ) . '>' . $html . '</div>';
	}

	/**
	 * One product in a block's list: its image, name and price, linking to its page.
	 *
	 * @param array<string, mixed> $offer A public list item.
	 * @param string               $block The block's class, which prefixes the card's.
	 * @param string               $extra HTML to end the card with, already escaped, or ''.
	 */
	public static function card( array $offer, string $block, string $extra = '' ): string {
		$url   = esc_url( (string) $offer['url'] );
		$image = is_array( $offer['image'] ) ? '<a class="' . esc_attr( $block ) . '__image" href="' . $url . '"><img src="' . esc_url( (string) ( $offer['image']['thumbnail'] ?? '' ) ) . '" alt="' . esc_attr( (string) ( $offer['image']['alt'] ?? '' ) ) . '" loading="lazy"></a>' : '';
		$min   = (string) ( $offer['min_price'] ?? '' );
		$max   = (string) ( $offer['max_price'] ?? '' );
		$price = '' !== $min && '' !== $max && $min !== $max ? wc_format_price_range( $min, $max ) : wc_price( (float) ( $offer['effective_price'] ?? $min ) );

		return '<li class="' . esc_attr( $block ) . '__item">' . $image . '<a class="' . esc_attr( $block ) . '__name" href="' . $url . '">' . esc_html( (string) $offer['name'] ) . '</a> <span class="' . esc_attr( $block ) . '__price">' . wp_kses_post( $price ) . '</span>' . $extra . '</li>';
	}
}
