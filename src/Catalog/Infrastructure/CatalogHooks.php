<?php
/**
 * core.catalog's WordPress and WooCommerce hooks (CTL-11 to CTL-14, CTL-20, CTL-23, CTL-26).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Infrastructure\Email\ProductApprovedEmail;
use Mercatus\Core\Catalog\Infrastructure\Email\ProductRejectedEmail;
use Mercatus\Core\Catalog\Infrastructure\Email\ProductTakenDownEmail;
use Mercatus\Core\Contracts\Module\ModuleHooks;
use Mercatus\Core\Store\Infrastructure\Stores;
use WC_Product;
use WP_Post;

/**
 * The per-seller SKU rule, the vendor's moderation emails, forgetting a vendor's image however it's deleted,
 * adopting changes made in WooCommerce, purchasability, the marketplace's location, and the reconciler.
 */
final class CatalogHooks implements ModuleHooks {

	/**
	 * WooCommerce's store address options, which the marketplace's location follows (CTL-23).
	 */
	private const STORE_ADDRESS = array( 'woocommerce_store_address', 'woocommerce_store_address_2', 'woocommerce_store_city', 'woocommerce_store_postcode', 'woocommerce_default_country' );

	/**
	 * Creates the hooks.
	 *
	 * @param SkuRule           $skus           The SKU rule.
	 * @param MediaLibrary      $media          Vendors' images.
	 * @param OutsideEdits      $edits          Adopting changes made in WooCommerce.
	 * @param CatalogStorefront $storefront     Purchasability.
	 * @param CatalogReconciler $reconciler     The nightly reconciler.
	 * @param Stores            $stores         Stores, for the marketplace's location.
	 * @param CatalogBlocks     $blocks         The storefront's blocks.
	 * @param CategoryIndex     $categories     The category index.
	 * @param SpecificationsTab $specifications WooCommerce's product editor's Specifications tab.
	 * @param VariationFilters  $variations     Shared variation attributes as filters.
	 * @param CatalogPage       $page           The Catalog page.
	 */
	public function __construct( private SkuRule $skus, private MediaLibrary $media, private OutsideEdits $edits, private CatalogStorefront $storefront, private CatalogReconciler $reconciler, private Stores $stores, private CatalogBlocks $blocks, private CategoryIndex $categories, private SpecificationsTab $specifications, private VariationFilters $variations, private CatalogPage $page ) {}

	public function register(): void {
		add_filter( 'wc_product_has_unique_sku', array( $this->skus, 'taken' ), 10, 3 );
		add_filter( 'woocommerce_get_product_id_by_sku', array( $this->skus, 'lookup' ), 10, 2 );
		add_filter( 'woocommerce_email_classes', array( $this, 'emails' ) );
		add_action( 'delete_attachment', array( $this, 'attachmentDeleted' ) );
		foreach ( array( 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_new_product_variation', 'woocommerce_update_product_variation' ) as $saved ) {
			add_action( $saved, array( $this, 'saved' ) );
		}
		add_action( 'woocommerce_before_product_object_save', array( $this->edits, 'saveStarts' ) );
		add_action( 'woocommerce_after_product_object_save', array( $this->edits, 'saveEnds' ) );
		add_action( 'woocommerce_product_set_stock', array( $this, 'stockSet' ) );
		add_action( 'woocommerce_variation_set_stock', array( $this, 'stockSet' ) );
		add_action( 'transition_post_status', array( $this, 'transitioned' ), 10, 3 );
		add_action( 'before_delete_post', array( $this->edits, 'deleted' ) );
		add_filter( 'woocommerce_can_reduce_order_stock', array( $this->edits, 'orderStockStarts' ), PHP_INT_MAX );
		add_filter( 'woocommerce_can_restore_order_stock', array( $this->edits, 'orderStockStarts' ), PHP_INT_MAX );
		add_action( 'woocommerce_reduce_order_stock', array( $this->edits, 'orderStockEnds' ) );
		add_action( 'woocommerce_restore_order_stock', array( $this->edits, 'orderStockEnds' ) );
		add_filter( 'woocommerce_is_purchasable', array( $this->storefront, 'purchasable' ), 10, 2 );
		add_filter( 'woocommerce_variation_is_purchasable', array( $this->storefront, 'purchasable' ), 10, 2 );
		add_filter( 'the_posts', array( $this->storefront, 'prefetch' ) );
		add_action( 'woocommerce_single_product_summary', array( $this->storefront, 'printSoldBy' ), 6 );
		add_action( 'woocommerce_after_shop_loop_item_title', array( $this->storefront, 'printSoldBy' ), 7 );
		add_filter( 'hooked_block_types', array( $this->storefront, 'hookedBlocks' ), 10, 4 );
		add_action( 'init', array( $this->blocks, 'register' ) );
		foreach ( self::STORE_ADDRESS as $option ) {
			add_action( 'update_option_' . $option, array( $this->stores, 'syncMarketplaceLocation' ) );
		}
		add_action( CatalogReconciler::HOOK, array( $this->reconciler, 'start' ) );
		add_action( CatalogReconciler::HOOK, array( $this->categories, 'queueSync' ) );
		add_action( 'mercatus_activated', array( $this, 'activated' ) );
		add_action( 'created_' . CategoryIndex::TAXONOMY, array( $this, 'categorySaved' ) );
		add_action( 'edited_' . CategoryIndex::TAXONOMY, array( $this, 'categorySaved' ) );
		add_action( 'delete_' . CategoryIndex::TAXONOMY, array( $this, 'categoryDeleted' ) );
		foreach ( array( 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $meta ) {
			add_action( $meta, array( $this, 'termMetaChanged' ), 10, 3 );
		}
		foreach ( array( 'woocommerce_attribute_added', 'woocommerce_attribute_updated', 'woocommerce_attribute_deleted' ) as $changed ) {
			add_action( $changed, array( $this, 'sharedAttributeChanged' ) );
		}
		foreach ( array( 'created_term', 'edited_term', 'delete_term' ) as $changed ) {
			add_action( $changed, array( $this, 'termChanged' ), 10, 3 );
		}
		add_action( CatalogReconciler::HOOK, array( $this->variations, 'queueSync' ) );
		add_filter( 'woocommerce_product_data_tabs', array( $this->specifications, 'tabs' ) );
		add_action( 'woocommerce_product_data_panels', array( $this->specifications, 'panel' ) );
		// After WooCommerce saved the product, so its categories are the new ones.
		add_action( 'woocommerce_process_product_meta', array( $this->specifications, 'save' ), 20 );
		add_action( 'admin_init', array( $this->page, 'ensurePage' ) );
	}

	/**
	 * A category was created or changed (CTL-30).
	 *
	 * @param mixed $term_id Term.
	 */
	public function categorySaved( mixed $term_id ): void {
		if ( self::wooInstalling() ) {
			return;
		}
		$this->categories->index( (int) $term_id );
		$this->categories->queueSync();
	}

	/**
	 * A category was deleted (CTL-30).
	 *
	 * @param mixed $term_id Term.
	 */
	public function categoryDeleted( mixed $term_id ): void {
		if ( self::wooInstalling() ) {
			return;
		}
		$this->categories->remove( (int) $term_id );
		$this->categories->queueSync();
	}

	/**
	 * Whether WooCommerce is installing, creating its default category among its own tables. The sync that
	 * activation and the nightly reconciler queue indexes it then.
	 */
	private static function wooInstalling(): bool {
		return 'yes' === get_transient( 'wc_installing' );
	}

	/**
	 * WooCommerce keeps a category's place among its siblings in the term meta `order`.
	 *
	 * @param mixed $meta_id   Meta ID or IDs.
	 * @param mixed $object_id Term.
	 * @param mixed $meta_key  Meta key.
	 */
	public function termMetaChanged( mixed $meta_id, mixed $object_id, mixed $meta_key ): void {
		if ( 'order' === $meta_key && is_numeric( $object_id ) && null !== ( $this->categories->rows( array( (int) $object_id ) )[ (int) $object_id ] ?? null ) ) {
			$this->categories->index( (int) $object_id );
		}
	}

	/**
	 * A product or variation was saved through WooCommerce (CTL-11).
	 *
	 * @param mixed $id Product or variation ID.
	 */
	public function saved( mixed $id ): void {
		$this->edits->adopt( (int) $id );
	}

	/**
	 * WooCommerce changed a product's stock, for an order or otherwise (CTL-11).
	 *
	 * @param mixed $product Product or variation.
	 */
	public function stockSet( mixed $product ): void {
		if ( $product instanceof WC_Product ) {
			$this->edits->adopt( $product->get_id() );
		}
	}

	/**
	 * A product's status changed outside WooCommerce's CRUD, as trashing and restoring do (CTL-11). A new post is
	 * left alone: WooCommerce fires this before it has saved the product's type, meta and Mercatus's marker, and
	 * `woocommerce_new_product` follows once it has; a product made without CRUD waits for the reconciler.
	 *
	 * @param mixed $after  New status.
	 * @param mixed $before Old status.
	 * @param mixed $post   Post.
	 */
	public function transitioned( mixed $after, mixed $before, mixed $post ): void {
		if ( $after !== $before && 'new' !== $before && $post instanceof WP_Post && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			$this->edits->adopt( $post->ID );
		}
	}

	/**
	 * Mercatus was activated: the nightly reconciler is scheduled, and its first walk adopts the marketplace's
	 * existing products (CTL-12, CTL-23).
	 */
	public function activated(): void {
		CatalogReconciler::schedule();
		$this->reconciler->start();
		$this->categories->queueSync();
		$this->variations->queueSync();
	}

	/**
	 * A shared variation attribute was added, changed or deleted (CTL-42).
	 *
	 * @param mixed $attribute_id WooCommerce attribute.
	 */
	public function sharedAttributeChanged( mixed $attribute_id ): void {
		if ( ! self::wooInstalling() && is_numeric( $attribute_id ) ) {
			$this->variations->syncAttribute( (int) $attribute_id );
		}
	}

	/**
	 * A term changed: a shared variation attribute's mirror follows (CTL-42).
	 *
	 * @param mixed $term_id  Term, or the deleted term.
	 * @param mixed $tt_id    Term taxonomy.
	 * @param mixed $taxonomy Taxonomy.
	 */
	public function termChanged( mixed $term_id, mixed $tt_id, mixed $taxonomy ): void {
		if ( is_string( $taxonomy ) && str_starts_with( $taxonomy, 'pa_' ) && ! self::wooInstalling() ) {
			$this->variations->syncTaxonomy( $taxonomy );
		}
	}

	/**
	 * An attachment is being deleted, from the dashboard or from WordPress's media library (CTL-14).
	 *
	 * @param mixed $post_id Attachment ID.
	 */
	public function attachmentDeleted( mixed $post_id ): void {
		$this->media->forget( (int) $post_id );
	}

	/**
	 * Adds the moderation emails to WooCommerce's (CTL-20, ARCH-12).
	 *
	 * @param array<string, mixed> $emails Email objects by class.
	 * @return array<string, mixed>
	 */
	public function emails( array $emails ): array {
		$emails[ ProductApprovedEmail::class ]  = new ProductApprovedEmail();
		$emails[ ProductRejectedEmail::class ]  = new ProductRejectedEmail();
		$emails[ ProductTakenDownEmail::class ] = new ProductTakenDownEmail();

		return $emails;
	}
}
