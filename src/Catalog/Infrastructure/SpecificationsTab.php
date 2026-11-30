<?php
/**
 * A Specifications tab in WooCommerce's product editor, for administrators (CTL-23, CTL-36, CTL-39).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Catalog\Domain\Attribute;
use Mercatus\Core\Contracts\Identity\CurrentActor;
use Mercatus\Core\Shared\Errors\DomainError;
use WC_Admin_Meta_Boxes;
use WC_Product;

/**
 * Administrators manage the marketplace's own products in WooCommerce, so this is where those get their Tier 2
 * values; any product's values can be changed here, through the same checks as the dashboard. The tab lists the
 * attributes its categories' schema holds, with every select's values up to a limit. A product that hasn't
 * joined the catalog yet, as a new one hasn't until it's adopted, gets its values once it has.
 */
final class SpecificationsTab {

	public const NONCE = 'mercatus_specifications';

	private const FIELD = 'mercatus_specifications';

	private const OPTIONS_MAX = 500;

	/**
	 * Creates the tab.
	 *
	 * @param Products            $products       Products.
	 * @param Specifications      $specifications Products' Tier 2 values.
	 * @param AttributeRepository $attributes     Attributes' values.
	 * @param WooCatalog          $woo            WooCommerce, for the product's categories.
	 * @param CurrentActor        $actors         The current actor.
	 */
	public function __construct( private Products $products, private Specifications $specifications, private AttributeRepository $attributes, private WooCatalog $woo, private CurrentActor $actors ) {}

	/**
	 * Adds the tab, for administrators.
	 *
	 * @param mixed $tabs WooCommerce's product data tabs.
	 * @return mixed
	 */
	public function tabs( mixed $tabs ): mixed {
		if ( ! is_array( $tabs ) || ! $this->actors->identity()->isAdministrator() ) {
			return $tabs;
		}
		$tabs['mercatus_specifications'] = array(
			'label'    => __( 'Specifications', 'mercatus' ),
			'target'   => 'mercatus_specifications_data',
			'class'    => array(),
			'priority' => 75,
		);

		return $tabs;
	}

	/**
	 * Prints the tab's panel.
	 */
	public function panel(): void {
		if ( ! $this->actors->identity()->isAdministrator() ) {
			return;
		}
		$product = $GLOBALS['product_object'] ?? null;
		$woo_id  = $product instanceof WC_Product ? $product->get_id() : 0;
		echo '<div id="mercatus_specifications_data" class="panel woocommerce_options_panel hidden">';
		$form = $woo_id > 0 ? $this->form( $woo_id ) : null;
		if ( null === $form ) {
			echo '<p>' . esc_html__( 'The product joins the marketplace’s catalog once it’s saved; its specifications can be set then.', 'mercatus' ) . '</p></div>';

			return;
		}
		if ( array() === $form['attributes'] ) {
			echo '<p>' . esc_html__( 'This product’s categories have no specifications. Map attributes to categories on the dashboard’s Attributes screen.', 'mercatus' ) . '</p></div>';

			return;
		}
		wp_nonce_field( self::NONCE, self::NONCE . '_nonce' );
		foreach ( $form['attributes'] as $attribute ) {
			$this->field( $attribute, in_array( $attribute->id, $form['required'], true ), $form['values'][ $attribute->id ] ?? array(), $form['options'][ $attribute->id ] ?? array() );
		}
		echo '</div>';
	}

	/**
	 * Saves the panel's values after WooCommerce saved the product, so its categories are the new ones.
	 * WooCommerce has checked the user may edit the product before this runs; the nonce shows the values came
	 * from this panel, and the command itself takes an administrator.
	 *
	 * @param mixed $post_id Product.
	 */
	public function save( mixed $post_id ): void {
		$nonce = isset( $_POST[ self::NONCE . '_nonce' ] ) ? sanitize_key( wp_unslash( $_POST[ self::NONCE . '_nonce' ] ) ) : '';
		if ( ! is_numeric( $post_id ) || '' === $nonce || false === wp_verify_nonce( $nonce, self::NONCE ) ) {
			return;
		}
		$form = $this->form( (int) $post_id );
		if ( null === $form || array() === $form['attributes'] ) {
			return;
		}
		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_text_field' ) : array();
		$values = array();
		foreach ( $form['attributes'] as $attribute ) {
			// The form shows every attribute the schema holds, so one left empty is removed.
			$values[ $attribute->id ] = self::posted( $attribute, $posted[ $attribute->id ] ?? null );
		}
		try {
			$this->products->specifyInWooCommerce( (int) $post_id, $values );
		} catch ( DomainError $error ) {
			if ( class_exists( WC_Admin_Meta_Boxes::class ) ) {
				WC_Admin_Meta_Boxes::add_error( __( 'The product’s specifications weren’t saved: check the values.', 'mercatus' ) );
			}
		}
	}

	/**
	 * What the panel shows: the schema of the product's categories, its values and each select's options.
	 *
	 * @param int $woo_id WooCommerce product.
	 * @return array{attributes: list<Attribute>, required: list<int>, values: array<int, array{values: list<int>, number: string|null}>, options: array<int, list<array{id: int, name: string}>>}|null Null when it's not in the catalog.
	 */
	private function form( int $woo_id ): ?array {
		$product_id = $this->products->catalogId( $woo_id );
		$content    = $product_id > 0 ? $this->woo->read( $woo_id ) : null;
		if ( null === $content ) {
			return null;
		}
		$categories = array_values( array_filter( array_map( 'intval', is_array( $content['categories'] ?? null ) ? $content['categories'] : array() ) ) );
		$schema     = $this->specifications->schemaOf( $categories );
		$attributes = array_values( $schema['attributes'] );
		usort( $attributes, static fn( Attribute $a, Attribute $b ): int => array( $a->sortOrder, $a->name, $a->id ) <=> array( $b->sortOrder, $b->name, $b->id ) );
		$values = array();
		foreach ( $this->specifications->forProduct( $product_id ) as $entry ) {
			$values[ $entry['attribute_id'] ] = array(
				'values' => array_column( $entry['values'], 'id' ),
				'number' => $entry['number'],
			);
		}
		$lists   = array_map( static fn( Attribute $attribute ): int => $attribute->id, array_filter( $attributes, static fn( Attribute $attribute ): bool => $attribute->type()->hasValues() ) );
		$options = array();
		foreach ( $this->attributes->firstValues( array_values( $lists ), self::OPTIONS_MAX ) as $attribute_id => $first ) {
			foreach ( $first['values'] as $value ) {
				$options[ $attribute_id ][] = array(
					'id'   => $value->id,
					'name' => $value->name,
				);
			}
		}

		return array(
			'attributes' => $attributes,
			'required'   => $schema['required'],
			'values'     => $values,
			'options'    => $options,
		);
	}

	/**
	 * Prints one attribute's field.
	 *
	 * @param Attribute                                  $attribute Attribute.
	 * @param bool                                       $required  Whether publishing needs it.
	 * @param array{values?: list<int>, number?: string|null} $current   The product's value.
	 * @param list<array{id: int, name: string}>         $options   Its values to choose from.
	 */
	private function field( Attribute $attribute, bool $required, array $current, array $options ): void {
		$id    = 'mercatus_specification_' . $attribute->id;
		$name  = self::FIELD . '[' . $attribute->id . ']';
		$label = $attribute->name . ( '' !== $attribute->unit ? ' (' . $attribute->unit . ')' : '' ) . ( $required ? ' *' : '' );
		echo '<p class="form-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		if ( ! $attribute->type()->hasValues() ) {
			echo '<input type="text" class="short" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) ( $current['number'] ?? '' ) ) . '" inputmode="decimal" />';
		} else {
			$chosen   = $current['values'] ?? array();
			$multiple = $attribute->type()->multiple();
			echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . ( $multiple ? '[]' : '' ) ) . '"' . ( $multiple ? ' multiple="multiple" class="wc-enhanced-select"' : '' ) . '>';
			if ( ! $multiple ) {
				echo '<option value="">' . esc_html__( '—', 'mercatus' ) . '</option>';
			}
			foreach ( $options as $option ) {
				echo '<option value="' . esc_attr( (string) $option['id'] ) . '"' . selected( in_array( $option['id'], $chosen, true ), true, false ) . '>' . esc_html( $option['name'] ) . '</option>';
			}
			echo '</select>';
		}
		echo '</p>';
	}

	/**
	 * A posted field as a value: value IDs, a number, or null to remove it.
	 *
	 * @param Attribute $attribute Attribute.
	 * @param mixed     $posted    What the form sent.
	 * @return int|string|list<int>|null
	 */
	private static function posted( Attribute $attribute, mixed $posted ): int|string|array|null {
		if ( ! $attribute->type()->hasValues() ) {
			return is_string( $posted ) && '' !== trim( $posted ) ? trim( $posted ) : null;
		}
		$ids = array_values( array_filter( array_map( 'intval', is_array( $posted ) ? $posted : array( $posted ) ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return null;
		}

		return $attribute->type()->multiple() ? $ids : $ids[0];
	}
}
