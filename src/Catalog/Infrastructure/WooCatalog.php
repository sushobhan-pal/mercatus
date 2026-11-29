<?php
/**
 * The WooCommerce product adapter (ARCH-12, G-DB-4, CTL-1, CTL-2, CTL-21).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use DateTimeImmutable;
use Mercatus\Core\Catalog\Domain\Balance;
use Mercatus\Core\Catalog\Domain\EffectivePriceResolver;
use Mercatus\Core\Catalog\Domain\Prices;
use Mercatus\Core\Catalog\Domain\Product;
use Mercatus\Core\Shared\Clock\Clock;
use Mercatus\Core\Shared\Errors\DomainError;
use Mercatus\Core\Shared\Money\Decimal;
use Throwable;
use WC_Data_Exception;
use WC_DateTime;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use stdClass;
use WP_Error;
use WP_Term;

/**
 * Content lives in the WooCommerce product and is written only through WooCommerce CRUD; prices and stock are
 * copies of Mercatus's offers and balances (CTL-2). While Mercatus writes, `writing()` is true, so its own
 * saves aren't adopted back as outside edits (CTL-11), and `seller()` names whose SKUs the save is checked
 * against (CTL-26). Tags and attribute values a vendor names are found ignoring case, or created (CTL-21).
 */
final class WooCatalog {

	public const SELLER_META = '_mercatus_seller';

	/**
	 * On a translation Mercatus made, and on its variations: the original product's or variation's ID (CTL-25).
	 */
	public const ORIGINAL_META = '_mercatus_original';

	private const TAGS = 'product_tag';

	private const CATEGORIES = 'product_cat';

	/**
	 * How deep Mercatus's own writes are nested now. Process-wide, like the hooks that read it: a second
	 * kernel in the same request, as a test suite's activation leaves, sees Mercatus writing too.
	 */
	private static int $writing = 0;

	private static ?int $seller = null;

	/**
	 * The catalog product whose translation Mercatus is writing now: its SKUs are the translation's too.
	 */
	private static int $family = 0;

	/**
	 * Terms created during the current write, for the audit log.
	 *
	 * @var list<array{taxonomy: string, term_id: int}>
	 */
	private array $created = array();

	/**
	 * Creates the adapter.
	 *
	 * @param Clock                  $clock    Clock, for the active price.
	 * @param EffectivePriceResolver $resolver Effective prices.
	 */
	public function __construct( private Clock $clock, private EffectivePriceResolver $resolver ) {}

	/**
	 * Whether Mercatus itself is writing to WooCommerce now.
	 */
	public function writing(): bool {
		return self::$writing > 0;
	}

	/**
	 * The seller whose SKUs the current Mercatus write is checked against, if any.
	 */
	public function seller(): ?int {
		return self::$seller;
	}

	/**
	 * The catalog product whose translation Mercatus is writing now, or 0 (CTL-25, CTL-26).
	 */
	public function family(): int {
		return self::$family;
	}

	/**
	 * Creates a product's translation with its own text; its shared content and copies come from
	 * syncTranslation() (CTL-25).
	 *
	 * @param int                                   $original_id The original.
	 * @param int                                   $catalog_id  Its catalog product.
	 * @param int                                   $seller      Its seller, for the SKU rule.
	 * @param array<string, mixed>                  $text        name, short_description, description and slug.
	 * @param callable(int, string): int            $term        A term's translation, by ID and taxonomy.
	 * @return int The translation.
	 */
	public function createTranslation( int $original_id, int $catalog_id, int $seller, array $text, callable $term ): int {
		return $this->translating(
			$catalog_id,
			$seller,
			function () use ( $original_id, $text, $term ): int {
				$original = $this->product( $original_id );
				$copy     = $original instanceof WC_Product_Variable ? new WC_Product_Variable() : new WC_Product_Simple();
				$copy->update_meta_data( self::ORIGINAL_META, (string) $original_id );
				self::text( $copy, $text );
				$this->shared( $original, $copy, $term );
				$copy->set_status( $original->get_status( 'edit' ) );
				$id = $copy->save();
				wp_update_post(
					array(
						'ID'          => $id,
						'post_author' => (int) get_post_field( 'post_author', $original_id ),
					)
				);

				return $id;
			}
		);
	}

	/**
	 * Changes a translation's own text: its name, descriptions and slug, and its variations' descriptions.
	 *
	 * @param int                   $id           The translation.
	 * @param int                   $catalog_id   Its family's catalog product.
	 * @param int                   $seller       The seller.
	 * @param array<string, mixed>  $text         name, short_description, description and slug, as given.
	 * @param array<int, string>    $descriptions Descriptions by the translation's variation ID.
	 */
	public function updateTranslation( int $id, int $catalog_id, int $seller, array $text, array $descriptions ): void {
		$this->translating(
			$catalog_id,
			$seller,
			function () use ( $id, $text, $descriptions ): int {
				$copy = $this->product( $id );
				self::text( $copy, $text );
				$copy->save();
				foreach ( $descriptions as $variation_id => $description ) {
					$variation = wc_get_product( $variation_id );
					if ( $variation instanceof WC_Product_Variation && $variation->get_parent_id() === $id ) {
						$variation->set_description( $description );
						$variation->save();
					}
				}

				return $id;
			}
		);
	}

	/**
	 * Brings a translation in step with its original (CTL-25): the shared content (SKU, images, weight and
	 * dimensions, categories, tags and attributes in its language), the price and stock copies, the status,
	 * and the variations, which are made or removed to match the original's.
	 *
	 * @param int                        $id           The translation.
	 * @param int                        $original_id  The original.
	 * @param int                        $catalog_id   Their catalog product.
	 * @param int                        $seller       The seller.
	 * @param callable(int, string): int $term         A term's translation, by ID and taxonomy.
	 * @param array<int, int>            $variations   The translation's variation by the original's, as known.
	 * @param array<int, string>         $descriptions New variations' descriptions by the original's variation ID.
	 * @return array<int, int> The translation's variation by the original's, after.
	 */
	public function syncTranslation( int $id, int $original_id, int $catalog_id, int $seller, callable $term, array $variations, array $descriptions = array() ): array {
		return $this->translating(
			$catalog_id,
			$seller,
			function () use ( $id, $original_id, $term, $variations, $descriptions ): array {
				$original = $this->product( $original_id );
				$copy     = $this->product( $id );
				$this->shared( $original, $copy, $term );
				$copy->set_status( $original->get_status( 'edit' ) );
				$copy->save();
				if ( ! $original instanceof WC_Product_Variable ) {
					return array();
				}
				$map = array();
				foreach ( $original->get_children() as $child_id ) {
					$source = wc_get_product( $child_id );
					if ( ! $source instanceof WC_Product_Variation ) {
						continue;
					}
					$target = wc_get_product( $variations[ $child_id ] ?? 0 );
					if ( ! $target instanceof WC_Product_Variation || $target->get_parent_id() !== $id ) {
						$target = new WC_Product_Variation();
						$target->set_parent_id( $id );
						$target->update_meta_data( self::ORIGINAL_META, (string) $child_id );
						$target->set_description( $descriptions[ $child_id ] ?? $source->get_description( 'edit' ) );
					}
					$this->shared( $source, $target, $term );
					$target->set_status( $source->get_status( 'edit' ) );
					$map[ (int) $child_id ] = $target->save();
				}
				foreach ( $copy->get_children() as $child_id ) {
					$orphan = wc_get_product( $child_id );
					if ( $orphan instanceof WC_Product && ! in_array( (int) $child_id, $map, true ) ) {
						$orphan->delete( true );
					}
				}
				WC_Product_Variable::sync( $id );

				return $map;
			}
		);
	}

	/**
	 * A translation's variations by the original's: from Mercatus's marker on the ones it made, or else from the
	 * multilingual plugin's links.
	 *
	 * @param int                                    $id          The translation.
	 * @param int                                    $original_id The original.
	 * @param callable(int): array<string, int>      $linked      A variation's translations by language.
	 * @return array<int, int>
	 */
	public function variationMap( int $id, int $original_id, callable $linked ): array {
		$product = wc_get_product( $id );
		$map     = array();
		foreach ( $product instanceof WC_Product_Variable ? $product->get_children() : array() as $child_id ) {
			$child    = wc_get_product( $child_id );
			$original = $child instanceof WC_Product ? (int) $child->get_meta( self::ORIGINAL_META, true, 'edit' ) : 0;
			foreach ( 0 === $original ? $linked( (int) $child_id ) : array() as $member ) {
				if ( wp_get_post_parent_id( $member ) === $original_id ) {
					$original = $member;
				}
			}
			if ( $original > 0 ) {
				$map[ $original ] = (int) $child_id;
			}
		}

		return $map;
	}

	/**
	 * Creates a product with its content, copies and variations.
	 *
	 * @param string                                                                     $type       simple or variable.
	 * @param array<string, mixed>                                                       $content    Valid content (ProductInput).
	 * @param int                                                                        $seller     Seller, for the SKU rule and the marker.
	 * @param string                                                                     $status     WooCommerce status.
	 * @param Prices                                                                     $prices     A simple product's prices.
	 * @param Balance|null                                                               $balance    A simple product's stock.
	 * @param list<array{content: array<string, mixed>, prices: Prices, stock: Balance}> $variations New variations, in order.
	 * @return array{id: int, variations: list<int>, terms: list<array{taxonomy: string, term_id: int}>}
	 * @throws DomainError When WooCommerce refuses a field, such as a taken SKU.
	 */
	public function create( string $type, array $content, int $seller, string $status, Prices $prices, ?Balance $balance, array $variations ): array {
		$result = $this->write(
			$seller,
			function () use ( $type, $content, $seller, $status, $prices, $balance, $variations ): array {
				$product = Product::VARIABLE === $type ? new WC_Product_Variable() : new WC_Product_Simple();
				$product->update_meta_data( self::SELLER_META, (string) $seller );
				$this->apply( $product, $content );
				$product->set_status( $status );
				if ( Product::SIMPLE === $type ) {
					$this->copyPrices( $product, $prices );
					if ( null !== $balance ) {
						self::copyStock( $product, $balance );
					}
				}
				$id  = $product->save();
				$ids = array();
				foreach ( $variations as $variation ) {
					$ids[] = $this->saveVariation( $id, 0, $variation['content'], $variation['prices'], $variation['stock'] );
				}
				if ( array() !== $ids ) {
					WC_Product_Variable::sync( $id );
				}

				return array(
					'id'         => $id,
					'variations' => $ids,
				);
			}
		);

		return array(
			'id'         => $result['id'],
			'variations' => $result['variations'],
			'terms'      => $this->created,
		);
	}

	/**
	 * Changes a product's content, and its variations when they're named: the list is complete, so a
	 * variation it leaves out is deleted.
	 *
	 * @param int                                                                                $id         WooCommerce product.
	 * @param array<string, mixed>                                                               $content    Valid content changes.
	 * @param int                                                                                $seller     Seller.
	 * @param Prices|null                                                                        $prices     A simple product's new prices, if they changed.
	 * @param list<array{id: int, content: array<string, mixed>, prices: Prices, stock: Balance|null}>|null $variations The complete list, or null when unchanged.
	 * @return array{id: int, variations: list<int>, deleted: list<int>, terms: list<array{taxonomy: string, term_id: int}>}
	 * @throws DomainError When the product is gone, a variation isn't its own, or WooCommerce refuses a field.
	 */
	public function update( int $id, array $content, int $seller, ?Prices $prices, ?array $variations ): array {
		$result = $this->write(
			$seller,
			function () use ( $id, $content, $prices, $variations ): array {
				$product = $this->product( $id );
				$this->apply( $product, $content );
				if ( null !== $prices && $product->is_type( 'simple' ) ) {
					$this->copyPrices( $product, $prices );
				}
				$product->save();
				$ids     = array();
				$deleted = array();
				if ( null !== $variations ) {
					$existing = array_map( 'intval', $product->get_children() );
					foreach ( $variations as $variation ) {
						if ( $variation['id'] > 0 && ! in_array( $variation['id'], $existing, true ) ) {
							throw DomainError::of( 'mercatus_product_invalid', array( 'field' => 'variations' ) );
						}
						$ids[] = $this->saveVariation( $id, $variation['id'], $variation['content'], $variation['prices'], $variation['stock'] );
					}
					foreach ( array_diff( $existing, $ids ) as $gone ) {
						$child = wc_get_product( $gone );
						if ( $child instanceof WC_Product_Variation ) {
							$child->delete( true );
							$deleted[] = (int) $gone;
						}
					}
					WC_Product_Variable::sync( $id );
				}

				return array(
					'id'         => $id,
					'variations' => $ids,
					'deleted'    => $deleted,
				);
			}
		);

		return array(
			'id'         => $result['id'],
			'variations' => $result['variations'],
			'deleted'    => $result['deleted'],
			'terms'      => $this->created,
		);
	}

	/**
	 * Writes the copies of prices and stock (ARCH-12): a simple product's, and each variation's.
	 *
	 * @param int                                                    $id         WooCommerce product.
	 * @param Prices|null                                            $prices     A simple product's prices.
	 * @param Balance|null                                           $balance    A simple product's stock.
	 * @param array<int, array{prices?: Prices, stock?: Balance|null}> $variations Copies by variation ID.
	 */
	public function copy( int $id, ?Prices $prices, ?Balance $balance, array $variations = array() ): void {
		$this->write(
			null,
			function () use ( $id, $prices, $balance, $variations ): array {
				$product = $this->product( $id );
				if ( $product->is_type( 'simple' ) ) {
					if ( null !== $prices ) {
						$this->copyPrices( $product, $prices );
					}
					if ( null !== $balance ) {
						self::copyStock( $product, $balance );
					}
					$product->save();
				}
				foreach ( $variations as $variation_id => $copies ) {
					$variation = wc_get_product( $variation_id );
					if ( ! $variation instanceof WC_Product_Variation || $variation->get_parent_id() !== $id ) {
						continue;
					}
					if ( isset( $copies['prices'] ) ) {
						$this->copyPrices( $variation, $copies['prices'] );
					}
					if ( isset( $copies['stock'] ) ) {
						self::copyStock( $variation, $copies['stock'] );
					}
					$variation->save();
				}
				if ( array() !== $variations ) {
					WC_Product_Variable::sync( $id );
				}

				return array();
			}
		);
	}

	/**
	 * Sets a product's WooCommerce status (CTL-13).
	 *
	 * @param int    $id     WooCommerce product.
	 * @param string $status publish, private, draft, pending or trash.
	 */
	public function setStatus( int $id, string $status ): void {
		$this->write(
			null,
			function () use ( $id, $status ): array {
				$product = $this->product( $id );
				$current = $product->get_status( 'edit' );
				if ( $current === $status ) {
					return array();
				}
				if ( 'trash' === $status ) {
					$product->delete( false );

					return array();
				}
				if ( 'trash' === $current ) {
					wp_untrash_post( $id );
					$product = $this->product( $id );
				}
				$product->set_status( $status );
				$product->save();

				return array();
			}
		);
	}

	/**
	 * Removes a product Mercatus created but couldn't finish recording (CTL-8).
	 *
	 * @param int $id WooCommerce product.
	 */
	public function discard( int $id ): void {
		$this->write(
			null,
			function () use ( $id ): array {
				$product = wc_get_product( $id );
				if ( $product instanceof WC_Product_Variable ) {
					foreach ( $product->get_children() as $child ) {
						$variation = wc_get_product( $child );
						if ( $variation instanceof WC_Product ) {
							$variation->delete( true );
						}
					}
				}
				if ( $product instanceof WC_Product ) {
					$product->delete( true );
				}

				return array();
			}
		);
	}

	/**
	 * Moves a product Mercatus started but never recorded to the trash, as the reconciler finds it (CTL-8).
	 *
	 * @param int $id WooCommerce product.
	 */
	public function trashUnfinished( int $id ): void {
		$this->write(
			null,
			function () use ( $id ): array {
				$product = wc_get_product( $id );
				if ( $product instanceof WC_Product && 'trash' !== $product->get_status( 'edit' ) ) {
					$product->delete( false );
				}

				return array();
			}
		);
	}

	/**
	 * The product a post belongs to: a product's own ID, a variation's parent, or 0 for anything else.
	 *
	 * @param int $post_id Post.
	 */
	public function parentOf( int $post_id ): int {
		return match ( get_post_type( $post_id ) ) {
			'product'           => $post_id,
			'product_variation' => (int) wp_get_post_parent_id( $post_id ),
			default             => 0,
		};
	}

	/**
	 * Which of some products exist, with their status, in one query.
	 *
	 * @param list<int> $ids WooCommerce products.
	 * @return array<int, string> Status by ID.
	 */
	public function existing( array $ids ): array {
		global $wpdb;
		if ( array() === $ids ) {
			return array();
		}
		$list = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs; one read per reconciler batch.
		$rows     = $wpdb->get_results( (string) $wpdb->prepare( 'SELECT ID, post_status FROM %i WHERE ID IN (' . $list . ") AND post_type = 'product'", $wpdb->posts ), ARRAY_A );
		$statuses = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$statuses[ (int) $row['ID'] ] = (string) $row['post_status'];
		}

		return $statuses;
	}

	/**
	 * What WooCommerce holds now, for adopting outside edits (CTL-11): the product's type, status and Mercatus
	 * marker, its first category, a simple product's prices and stock, and each variation's.
	 *
	 * @param int $id WooCommerce product.
	 * @return array{type: string, status: string, seller: int|null, created: int, category: int|null, prices: Prices, stock: array{manage_stock: bool, quantity: Decimal|null, stock_status: string, backorders: string}, variations: array<int, array{status: string, prices: Prices, stock: array{manage_stock: bool, quantity: Decimal|null, stock_status: string, backorders: string}}>}|null Null when it's gone or isn't a product.
	 */
	public function snapshot( int $id ): ?array {
		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product || $product instanceof WC_Product_Variation ) {
			return null;
		}
		$variations = array();
		if ( $product instanceof WC_Product_Variable ) {
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child instanceof WC_Product_Variation ) {
					$variations[ (int) $child_id ] = array(
						'status' => $child->get_status( 'edit' ),
						'prices' => self::pricesOf( $child ),
						'stock'  => self::stockOf( $child ),
					);
				}
			}
		}
		$seller     = $product->get_meta( self::SELLER_META, true, 'edit' );
		$categories = array_map( 'intval', $product->get_category_ids( 'edit' ) );
		$created    = $product->get_date_created( 'edit' );

		return array(
			'type'       => $product->get_type(),
			'status'     => $product->get_status( 'edit' ),
			'seller'     => is_numeric( $seller ) ? (int) $seller : null,
			'created'    => $created instanceof WC_DateTime ? $created->getTimestamp() : 0,
			'category'   => $categories[0] ?? null,
			'prices'     => self::pricesOf( $product ),
			'stock'      => self::stockOf( $product ),
			'variations' => $variations,
		);
	}

	/**
	 * A product's or variation's prices as WooCommerce holds them, keeping only what Mercatus's rules accept: a
	 * sale price lower than the regular price, and sale dates only with a sale (CTL-22).
	 *
	 * @param WC_Product $product Product or variation.
	 */
	private static function pricesOf( WC_Product $product ): Prices {
		$price   = static fn( mixed $value ): ?Decimal => is_string( $value ) && '' !== $value && Decimal::valid( wc_format_decimal( $value, false, true ) ) ? Decimal::of( wc_format_decimal( $value, false, true ) ) : null;
		$regular = $price( $product->get_regular_price( 'edit' ) );
		$sale    = $price( $product->get_sale_price( 'edit' ) );
		if ( null !== $regular && $regular->isNegative() ) {
			$regular = null;
		}
		if ( null === $regular || ( null !== $sale && ( $sale->isNegative() || $sale->compare( $regular ) >= 0 ) ) ) {
			$sale = null;
		}
		$time   = static fn( mixed $date ): ?DateTimeImmutable => $date instanceof WC_DateTime ? new DateTimeImmutable( '@' . $date->getTimestamp() ) : null;
		$starts = null === $sale ? null : $time( $product->get_date_on_sale_from( 'edit' ) );
		$ends   = null === $sale ? null : $time( $product->get_date_on_sale_to( 'edit' ) );
		if ( null !== $starts && null !== $ends && $ends <= $starts ) {
			$starts = null;
			$ends   = null;
		}

		return new Prices( $regular, $sale, $starts, $ends );
	}

	/**
	 * A product's or variation's stock as WooCommerce holds it; the quantity only while WooCommerce counts it.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array{manage_stock: bool, quantity: Decimal|null, stock_status: string, backorders: string}
	 */
	private static function stockOf( WC_Product $product ): array {
		$manage   = true === $product->get_manage_stock( 'edit' );
		$quantity = $product->get_stock_quantity( 'edit' );
		$status   = $product->get_stock_status( 'edit' );
		$orders   = $product->get_backorders( 'edit' );

		return array(
			'manage_stock' => $manage,
			'quantity'     => $manage && is_numeric( $quantity ) && Decimal::valid( wc_format_decimal( (string) $quantity, false, true ) ) ? Decimal::of( wc_format_decimal( (string) $quantity, false, true ) ) : null,
			'stock_status' => in_array( $status, Balance::STOCK_STATUSES, true ) ? $status : Balance::IN_STOCK,
			'backorders'   => in_array( $orders, Balance::BACKORDERS, true ) ? $orders : 'no',
		);
	}

	/**
	 * A product's content, for its form and its projection rows; null when it's gone.
	 *
	 * @param int $id WooCommerce product.
	 * @return array<string, mixed>|null
	 */
	public function read( int $id ): ?array {
		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product || $product instanceof WC_Product_Variation ) {
			return null;
		}
		$labels     = array();
		$attributes = array();
		foreach ( $product->get_attributes() as $key => $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}
			$label          = self::label( $attribute );
			$labels[ $key ] = $label;
			$attributes[]   = array(
				'name'   => $label,
				'values' => $attribute->is_taxonomy() ? array_values( array_map( static fn( WP_Term $term ): string => $term->name, $attribute->get_terms() ?? array() ) ) : array_values( array_map( 'strval', $attribute->get_options() ) ),
				'shared' => $attribute->is_taxonomy(),
			);
		}
		$variations = array();
		if ( $product instanceof WC_Product_Variable ) {
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( ! $child instanceof WC_Product_Variation ) {
					continue;
				}
				$chosen = array();
				foreach ( $child->get_attributes() as $key => $value ) {
					$taxonomy                                   = str_starts_with( (string) $key, 'pa_' ) ? (string) $key : '';
					$term                                       = '' === $taxonomy ? null : get_term_by( 'slug', (string) $value, $taxonomy );
					$chosen[ $labels[ $key ] ?? (string) $key ] = $term instanceof WP_Term ? $term->name : (string) $value;
				}
				$variations[] = array(
					'id'          => $child->get_id(),
					'attributes'  => $chosen,
					'sku'         => $child->get_sku( 'edit' ),
					'description' => $child->get_description( 'edit' ),
					'virtual'     => $child->get_virtual( 'edit' ),
					'weight'      => (string) $child->get_weight( 'edit' ),
					'length'      => (string) $child->get_length( 'edit' ),
					'width'       => (string) $child->get_width( 'edit' ),
					'height'      => (string) $child->get_height( 'edit' ),
					'enabled'     => 'publish' === $child->get_status( 'edit' ),
					'image'       => self::image( (int) $child->get_image_id( 'edit' ) ),
				);
			}
		}

		return array(
			'id'                => $product->get_id(),
			'type'              => $product instanceof WC_Product_Variable ? Product::VARIABLE : Product::SIMPLE,
			'name'              => $product->get_name( 'edit' ),
			'description'       => $product->get_description( 'edit' ),
			'short_description' => $product->get_short_description( 'edit' ),
			'sku'               => $product->get_sku( 'edit' ),
			'virtual'           => $product->get_virtual( 'edit' ),
			'weight'            => (string) $product->get_weight( 'edit' ),
			'length'            => (string) $product->get_length( 'edit' ),
			'width'             => (string) $product->get_width( 'edit' ),
			'height'            => (string) $product->get_height( 'edit' ),
			'categories'        => array_values( array_map( 'intval', $product->get_category_ids( 'edit' ) ) ),
			'tags'              => array_values( array_map( array( self::class, 'tagName' ), array_map( 'intval', $product->get_tag_ids( 'edit' ) ) ) ),
			'images'            => array_values( array_filter( array_map( array( self::class, 'image' ), array_merge( array( (int) $product->get_image_id( 'edit' ) ), array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) ) ) ) ) ),
			'attributes'        => $attributes,
			'variations'        => $variations,
			'status'            => $product->get_status( 'edit' ),
			'url'               => (string) get_permalink( $product->get_id() ),
			'slug'              => $product->get_slug( 'edit' ),
		);
	}

	/**
	 * The products whose image, gallery or variation image is an attachment.
	 *
	 * @param int $attachment_id Attachment.
	 * @return list<int> WooCommerce product IDs.
	 */
	public function productsUsingImage( int $attachment_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- a read of WooCommerce's image meta, only when an image is deleted.
		$posts    = $wpdb->get_col( (string) $wpdb->prepare( "SELECT DISTINCT post_id FROM %i WHERE ( meta_key = '_thumbnail_id' AND meta_value = %s ) OR ( meta_key = '_product_image_gallery' AND FIND_IN_SET( %s, meta_value ) > 0 )", $wpdb->postmeta, (string) $attachment_id, (string) $attachment_id ) );
		$products = array();
		foreach ( $posts as $post ) {
			$parent     = wp_get_post_parent_id( (int) $post );
			$products[] = is_int( $parent ) && $parent > 0 && 'product_variation' === get_post_type( (int) $post ) ? $parent : (int) $post;
		}

		return array_values( array_unique( $products ) );
	}

	/**
	 * Removes an image from a product: its image, its gallery and its variations' images.
	 *
	 * @param int $id            WooCommerce product.
	 * @param int $attachment_id Attachment.
	 */
	public function forgetImage( int $id, int $attachment_id ): void {
		$this->write(
			null,
			function () use ( $id, $attachment_id ): array {
				$product = $this->product( $id );
				if ( (int) $product->get_image_id( 'edit' ) === $attachment_id ) {
					$product->set_image_id( '' );
				}
				$product->set_gallery_image_ids( array_values( array_diff( array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) ), array( $attachment_id ) ) ) );
				$product->save();
				foreach ( $product->get_children() as $child_id ) {
					$child = wc_get_product( $child_id );
					if ( $child instanceof WC_Product_Variation && (int) $child->get_image_id( 'edit' ) === $attachment_id ) {
						$child->set_image_id( '' );
						$child->save();
					}
				}

				return array();
			}
		);
	}

	/**
	 * Whether every category exists.
	 *
	 * @param array<mixed> $ids WooCommerce category term IDs.
	 */
	public function categoriesExist( array $ids ): bool {
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || ! term_exists( $id, self::CATEGORIES ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * One level of WooCommerce's product categories by name, after a cursor, through WordPress's term query so
	 * a multilingual plugin's language filter still applies (CTL-17).
	 *
	 * @param int         $parent_id   Parent category.
	 * @param string      $search      Text in the name, or ''.
	 * @param int         $limit       Most categories.
	 * @param string|null $after_name  Name the previous page ended with.
	 * @param int|null    $after_id    Term ID the previous page ended with.
	 * @return list<array{id: int, name: string, slug: string, parent_id: int, has_children: bool}>
	 */
	public function categories( int $parent_id, string $search, int $limit, ?string $after_name, ?int $after_id ): array {
		global $wpdb;
		$after = static function ( array $clauses ) use ( $wpdb, $after_name, $after_id ): array {
			if ( null !== $after_name && null !== $after_id ) {
				$clauses['where'] .= (string) $wpdb->prepare( ' AND ( t.name > %s OR ( t.name = %s AND t.term_id > %d ) )', $after_name, $after_name, $after_id );
			}
			$clauses['orderby'] .= ', t.term_id';

			return $clauses;
		};
		add_filter( 'terms_clauses', $after );
		try {
			$terms = get_terms(
				array(
					'taxonomy'   => self::CATEGORIES,
					'parent'     => $parent_id,
					'hide_empty' => false,
					'orderby'    => 'name',
					'order'      => 'ASC',
					'number'     => $limit,
					'name__like' => $search,
				)
			);
		} finally {
			remove_filter( 'terms_clauses', $after );
		}
		$terms   = is_array( $terms ) ? array_values( $terms ) : array();
		$parents = self::parentsAmong( array_map( static fn( WP_Term $term ): int => $term->term_id, $terms ) );

		return array_map(
			static fn( WP_Term $term ): array => array(
				'id'           => $term->term_id,
				'name'         => $term->name,
				'slug'         => $term->slug,
				'parent_id'    => $term->parent,
				'has_children' => isset( $parents[ $term->term_id ] ),
			),
			$terms
		);
	}

	/**
	 * Runs a Mercatus write, marked as Mercatus's own and checked against a seller's SKUs; the terms it creates
	 * are collected in `$created`.
	 *
	 * @template T
	 * @param int|null      $seller Seller, or null to keep the current one.
	 * @param callable(): T $work   Work.
	 * @return T
	 * @throws DomainError When WooCommerce refuses a field.
	 */
	private function write( ?int $seller, callable $work ): mixed {
		$previous     = self::$seller;
		self::$seller = $seller ?? $previous;
		++self::$writing;
		if ( 1 === self::$writing ) {
			$this->created = array();
		}
		try {
			$result = $work();
		} catch ( WC_Data_Exception $error ) {
			$sku = 'product_invalid_sku' === $error->getErrorCode();
			throw DomainError::of( $sku ? 'mercatus_product_sku_taken' : 'mercatus_product_invalid', array( 'field' => $sku ? 'sku' : 'product' ) );
		} finally {
			--self::$writing;
			self::$seller = $previous;
		}
		return $result;
	}

	/**
	 * Applies content to a product or variation.
	 *
	 * @param WC_Product           $product Product.
	 * @param array<string, mixed> $content Valid content.
	 * @throws WC_Data_Exception When WooCommerce refuses a value.
	 */
	private function apply( WC_Product $product, array $content ): void {
		foreach ( $content as $field => $value ) {
			match ( $field ) {
				'name'              => $product->set_name( (string) $value ),
				'description'       => $product->set_description( (string) $value ),
				'short_description' => $product->set_short_description( (string) $value ),
				'sku'               => $product->set_sku( (string) $value ),
				'virtual'           => $product->set_virtual( (bool) $value ),
				'weight'            => $product->set_weight( (string) $value ),
				'length'            => $product->set_length( (string) $value ),
				'width'             => $product->set_width( (string) $value ),
				'height'            => $product->set_height( (string) $value ),
				'categories'        => $product->set_category_ids( is_array( $value ) ? array_map( 'intval', $value ) : array() ),
				'tags'              => $product->set_tag_ids( $this->tagIds( is_array( $value ) ? array_map( 'strval', $value ) : array() ) ),
				'attributes'        => $product->set_attributes( $this->attributes( is_array( $value ) ? $value : array() ) ),
				'images'            => self::setImages( $product, is_array( $value ) ? array_values( array_map( 'intval', $value ) ) : array() ),
				'image_id'          => $product->set_image_id( is_int( $value ) && $value > 0 ? $value : '' ),
				default             => null,
			};
		}
	}

	/**
	 * Saves one variation with its content and copies, and returns its ID.
	 *
	 * @param int                  $parent_id Variable product.
	 * @param int                  $id        Variation ID, or 0 for a new one.
	 * @param array<string, mixed> $content   Valid variation content.
	 * @param Prices               $prices    Prices.
	 * @param Balance|null         $stock     Stock, for a new variation.
	 * @throws WC_Data_Exception When WooCommerce refuses a value.
	 */
	private function saveVariation( int $parent_id, int $id, array $content, Prices $prices, ?Balance $stock ): int {
		$variation = $id > 0 ? wc_get_product( $id ) : new WC_Product_Variation();
		if ( ! $variation instanceof WC_Product_Variation ) {
			throw DomainError::of( 'mercatus_product_invalid', array( 'field' => 'variations' ) );
		}
		$variation->set_parent_id( $parent_id );
		if ( isset( $content['attributes'] ) && is_array( $content['attributes'] ) ) {
			$variation->set_attributes( $this->chosen( $parent_id, $content['attributes'] ) );
		}
		$this->apply( $variation, array_intersect_key( $content, array_flip( array( 'sku', 'description', 'virtual', 'weight', 'length', 'width', 'height', 'image_id' ) ) ) );
		if ( isset( $content['enabled'] ) ) {
			$variation->set_status( true === $content['enabled'] ? 'publish' : 'private' );
		} elseif ( 0 === $id ) {
			$variation->set_status( 'publish' );
		}
		$this->copyPrices( $variation, $prices );
		if ( null !== $stock ) {
			self::copyStock( $variation, $stock );
		}

		return $variation->save();
	}

	/**
	 * Term IDs for tag names, found ignoring case or created (CTL-21).
	 *
	 * @param array<string> $names Tag names.
	 * @return list<int>
	 */
	private function tagIds( array $names ): array {
		return array_values( array_map( fn( string $name ): int => $this->term( $name, self::TAGS ), $names ) );
	}

	/**
	 * WooCommerce attributes from a vendor's: an attribute named like a shared one uses it, its values found
	 * or added; any other belongs to the product alone (CTL-21). All are used for variations (CAT-2).
	 *
	 * @param array<mixed> $attributes Valid attributes: name and values.
	 * @return array<string, WC_Product_Attribute>
	 */
	private function attributes( array $attributes ): array {
		$result   = array();
		$position = 0;
		foreach ( $attributes as $attribute ) {
			if ( ! is_array( $attribute ) ) {
				continue;
			}
			$name   = (string) ( $attribute['name'] ?? '' );
			$values = array_map( 'strval', is_array( $attribute['values'] ?? null ) ? $attribute['values'] : array() );
			$shared = self::sharedAttribute( $name );
			$object = new WC_Product_Attribute();
			if ( null !== $shared ) {
				$taxonomy = wc_attribute_taxonomy_name( $shared->attribute_name );
				$object->set_id( (int) $shared->attribute_id );
				$object->set_name( $taxonomy );
				$object->set_options( array_map( fn( string $value ): int => $this->term( $value, $taxonomy ), $values ) );
			} else {
				$object->set_id( 0 );
				$object->set_name( $name );
				$object->set_options( $values );
			}
			$object->set_position( $position++ );
			$object->set_visible( true );
			$object->set_variation( true );
			$result[ sanitize_title( $object->get_name() ) ] = $object;
		}

		return $result;
	}

	/**
	 * A variation's attribute values in WooCommerce's form: a shared attribute's by its term slug, the
	 * product's own by its value.
	 *
	 * @param int                   $parent_id Variable product.
	 * @param array<string, string> $chosen    Value by attribute name.
	 * @return array<string, string>
	 */
	private function chosen( int $parent_id, array $chosen ): array {
		$parent = wc_get_product( $parent_id );
		$by     = array();
		foreach ( $parent instanceof WC_Product ? $parent->get_attributes() : array() as $key => $attribute ) {
			if ( $attribute instanceof WC_Product_Attribute ) {
				$by[ mb_strtolower( self::label( $attribute ) ) ] = array( (string) $key, $attribute );
			}
		}
		$values = array();
		foreach ( $chosen as $name => $value ) {
			$match = $by[ mb_strtolower( (string) $name ) ] ?? null;
			if ( null === $match ) {
				throw DomainError::of( 'mercatus_product_invalid', array( 'field' => 'variations' ) );
			}
			list( $key, $attribute ) = $match;
			if ( $attribute->is_taxonomy() ) {
				$term           = get_term_by( 'name', $value, $attribute->get_name() );
				$values[ $key ] = $term instanceof WP_Term ? $term->slug : sanitize_title( $value );
			} else {
				$values[ $key ] = $value;
			}
		}

		return $values;
	}

	/**
	 * A term's ID by name, ignoring case, created when missing and recorded as created.
	 *
	 * @param string $name     Name.
	 * @param string $taxonomy Taxonomy.
	 */
	private function term( string $name, string $taxonomy ): int {
		$term = get_term_by( 'name', $name, $taxonomy );
		if ( $term instanceof WP_Term ) {
			return $term->term_id;
		}
		$created = wp_insert_term( $name, $taxonomy );
		if ( $created instanceof WP_Error ) {
			$existing = $created->get_error_data( 'term_exists' );
			if ( is_numeric( $existing ) ) {
				return (int) $existing;
			}
			throw DomainError::of( 'mercatus_product_invalid', array( 'field' => self::TAGS === $taxonomy ? 'tags' : 'attributes' ) );
		}
		$this->created[] = array(
			'taxonomy' => $taxonomy,
			'term_id'  => (int) $created['term_id'],
		);

		return (int) $created['term_id'];
	}

	/**
	 * An attribute's name as vendors see it: a shared attribute's label, read by its ID so it doesn't depend on
	 * the attributes WooCommerce registered when the request started; the product's own attribute's name.
	 *
	 * @param WC_Product_Attribute $attribute Attribute.
	 */
	private static function label( WC_Product_Attribute $attribute ): string {
		if ( ! $attribute->is_taxonomy() ) {
			return $attribute->get_name();
		}
		$shared = wc_get_attribute( $attribute->get_id() );

		return null === $shared ? wc_attribute_label( $attribute->get_name() ) : (string) $shared->name;
	}

	/**
	 * Sets a product's images: the first is its image, the rest its gallery.
	 *
	 * @param WC_Product $product Product.
	 * @param list<int>  $ids     Attachment IDs.
	 */
	private static function setImages( WC_Product $product, array $ids ): void {
		$product->set_image_id( $ids[0] ?? '' );
		$product->set_gallery_image_ids( array_slice( $ids, 1 ) );
	}

	/**
	 * An image for a form or a card: its ID, its full and thumbnail addresses, and its alt text.
	 *
	 * @param int $id Attachment ID, or 0.
	 * @return array{id: int, url: string, thumbnail: string, alt: string}|null Null when there's none.
	 */
	private static function image( int $id ): ?array {
		$full      = $id > 0 ? wp_get_attachment_image_src( $id, 'full' ) : false;
		$thumbnail = $id > 0 ? wp_get_attachment_image_src( $id, 'woocommerce_thumbnail' ) : false;
		if ( false === $full ) {
			return null;
		}

		return array(
			'id'        => $id,
			'url'       => (string) $full[0],
			'thumbnail' => false === $thumbnail ? (string) $full[0] : (string) $thumbnail[0],
			'alt'       => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
		);
	}

	/**
	 * A tag's name.
	 *
	 * @param int $id Tag term ID.
	 */
	private static function tagName( int $id ): string {
		$name = get_term_field( 'name', $id, self::TAGS );

		return is_string( $name ) ? $name : '';
	}

	/**
	 * The shared attribute with a name or slug, ignoring case.
	 *
	 * @param string $name Attribute name.
	 */
	private static function sharedAttribute( string $name ): ?stdClass {
		$wanted = mb_strtolower( trim( $name ) );
		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			if ( $attribute instanceof stdClass && ( mb_strtolower( (string) $attribute->attribute_label ) === $wanted || sanitize_title( $name ) === (string) $attribute->attribute_name ) ) {
				return $attribute;
			}
		}

		return null;
	}

	/**
	 * The terms among some that have children, in one query.
	 *
	 * @param list<int> $ids Category term IDs.
	 * @return array<int, true>
	 */
	private static function parentsAmong( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- a read of WordPress's term index; integer IDs appended after preparing.
		$parents = $wpdb->get_col( (string) $wpdb->prepare( 'SELECT DISTINCT parent FROM %i WHERE taxonomy = %s AND parent IN (', $wpdb->term_taxonomy, self::CATEGORIES ) . implode( ',', array_map( 'intval', $ids ) ) . ')' );

		return array_fill_keys( array_map( 'intval', $parents ), true );
	}

	/**
	 * A product by ID.
	 *
	 * @param int $id WooCommerce product.
	 * @throws DomainError When it's gone.
	 */
	private function product( int $id ): WC_Product {
		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product ) {
			throw DomainError::of( 'mercatus_product_unknown' );
		}

		return $product;
	}

	/**
	 * Runs a translation's write.
	 *
	 * @template T
	 * @param int           $catalog_id The family's catalog product.
	 * @param int           $seller     The seller.
	 * @param callable(): T $work       Work.
	 * @return T
	 */
	private function translating( int $catalog_id, int $seller, callable $work ): mixed {
		$previous     = self::$family;
		self::$family = $catalog_id;
		try {
			return $this->write( $seller, $work );
		} finally {
			self::$family = $previous;
		}
	}

	/**
	 * A translation's own text.
	 *
	 * @param WC_Product           $product Translation.
	 * @param array<string, mixed> $text    name, short_description, description and slug, as given.
	 */
	private static function text( WC_Product $product, array $text ): void {
		foreach ( $text as $field => $value ) {
			match ( $field ) {
				'name'              => $product->set_name( (string) $value ),
				'short_description' => $product->set_short_description( (string) $value ),
				'description'       => $product->set_description( (string) $value ),
				'slug'              => $product->set_slug( sanitize_title( (string) $value ) ),
				default             => null,
			};
		}
	}

	/**
	 * Copies what translations share from one product or variation to another (CTL-25): the SKU, images,
	 * weight and dimensions, terms and attributes in the target's language, and the price and stock copies.
	 *
	 * @param WC_Product                 $from Original.
	 * @param WC_Product                 $to   Translation.
	 * @param callable(int, string): int $term A term's translation, by ID and taxonomy.
	 */
	private function shared( WC_Product $from, WC_Product $to, callable $term ): void {
		$to->set_sku( $from->get_sku( 'edit' ) );
		$to->set_virtual( $from->get_virtual( 'edit' ) );
		$to->set_weight( $from->get_weight( 'edit' ) );
		$to->set_length( $from->get_length( 'edit' ) );
		$to->set_width( $from->get_width( 'edit' ) );
		$to->set_height( $from->get_height( 'edit' ) );
		$to->set_image_id( $from->get_image_id( 'edit' ) );
		$to->set_regular_price( $from->get_regular_price( 'edit' ) );
		$to->set_sale_price( $from->get_sale_price( 'edit' ) );
		$starts = $from->get_date_on_sale_from( 'edit' );
		$ends   = $from->get_date_on_sale_to( 'edit' );
		$to->set_date_on_sale_from( $starts instanceof WC_DateTime ? (string) $starts->getTimestamp() : null );
		$to->set_date_on_sale_to( $ends instanceof WC_DateTime ? (string) $ends->getTimestamp() : null );
		$to->set_price( $from->get_price( 'edit' ) );
		$to->set_manage_stock( $from->get_manage_stock( 'edit' ) );
		$to->set_stock_quantity( $from->get_stock_quantity( 'edit' ) );
		$to->set_backorders( $from->get_backorders( 'edit' ) );
		$to->set_stock_status( $from->get_stock_status( 'edit' ) );
		if ( $to instanceof WC_Product_Variation ) {
			$attributes = array();
			foreach ( $from->get_attributes( 'edit' ) as $name => $value ) {
				$found = is_string( $value ) && taxonomy_exists( (string) $name ) ? get_term_by( 'slug', $value, (string) $name ) : false;
				$other = $found instanceof WP_Term ? get_term( $term( $found->term_id, (string) $name ), (string) $name ) : null;

				$attributes[ $name ] = $other instanceof WP_Term ? $other->slug : $value;
			}
			$to->set_attributes( $attributes );

			return;
		}
		$to->set_gallery_image_ids( $from->get_gallery_image_ids( 'edit' ) );
		$to->set_category_ids( array_map( static fn( mixed $id ): int => $term( (int) $id, self::CATEGORIES ), $from->get_category_ids( 'edit' ) ) );
		$to->set_tag_ids( array_map( static fn( mixed $id ): int => $term( (int) $id, self::TAGS ), $from->get_tag_ids( 'edit' ) ) );
		$attributes = array();
		foreach ( $from->get_attributes( 'edit' ) as $key => $attribute ) {
			if ( $attribute instanceof WC_Product_Attribute ) {
				$copy = clone $attribute;
				if ( $attribute->is_taxonomy() ) {
					$copy->set_options( array_map( static fn( mixed $id ): int => $term( (int) $id, $attribute->get_name() ), $attribute->get_options() ) );
				}
				$attributes[ $key ] = $copy;
			}
		}
		$to->set_attributes( $attributes );
	}

	/**
	 * Copies prices onto a product or variation (ARCH-12), with the price active now, so a scheduled sale changes WooCommerce's price when it starts or ends.
	 *
	 * @param WC_Product $product Product.
	 * @param Prices     $prices  Prices.
	 */
	private function copyPrices( WC_Product $product, Prices $prices ): void {
		$active = $this->resolver->resolve( $prices, $this->clock->now() );
		$product->set_price( null === $active ? '' : $active->toString() );
		$product->set_regular_price( null === $prices->regular ? '' : $prices->regular->toString() );
		$product->set_sale_price( null === $prices->sale ? '' : $prices->sale->toString() );
		$product->set_date_on_sale_from( null === $prices->saleStartsAt ? null : (string) $prices->saleStartsAt->getTimestamp() );
		$product->set_date_on_sale_to( null === $prices->saleEndsAt ? null : (string) $prices->saleEndsAt->getTimestamp() );
	}

	/**
	 * Copies stock onto a product or variation (ARCH-12).
	 *
	 * @param WC_Product $product Product.
	 * @param Balance    $balance Stock.
	 */
	private static function copyStock( WC_Product $product, Balance $balance ): void {
		$product->set_manage_stock( $balance->manageStock );
		$product->set_stock_quantity( $balance->manageStock ? $balance->quantity->toInt() : null );
		$product->set_backorders( $balance->backorders );
		$product->set_stock_status( $balance->stockStatus );
	}
}
