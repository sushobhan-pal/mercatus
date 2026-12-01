<?php
/**
 * core.catalog's slice of the scale data set (core.catalog §9, PLAT-10, KER-12).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

use Mercatus\Core\Catalog\Application\AttributeDirectory;
use Mercatus\Core\Catalog\Domain\Product;
use Mercatus\Core\Catalog\Infrastructure\MediaLibrary;
use Mercatus\Core\Catalog\Infrastructure\OutsideEdits;
use Mercatus\Core\Catalog\Infrastructure\Products;
use Mercatus\Core\Database\Seeders\SeedContext;
use Mercatus\Core\Database\Seeders\SeedStep;
use Mercatus\Core\Kernel\Kernel;

/**
 * PLAT-10's 5,000 product categories, three levels deep, which the category index takes in as they're made;
 * then its 2,000 Tier 2 attributes, with their values, each top-level branch mapping its own 40, the first two
 * required (5b). Then 100,000 products: 99,000 vendors' products, spread over the seeded vendors as unevenly as
 * real marketplaces are (vendor n gets a share proportional to 1/n, so a few hold thousands), and 1,000 of the
 * marketplace's own (CTL-23). A fifth are variable, with three to five sizes; SKUs repeat across vendors, never
 * within one (CTL-26). Vendors' products are created and published through their own commands, with two small
 * images each vendor uploaded, and fill their branch's required attributes and about a fifth of the others; the
 * marketplace's are made in WooCommerce and adopted. Their facets and search text are built as they're saved,
 * and the counts once the seeder drains the outbox. Pro's seeder step adds the offers PLAT-10 counts beyond one
 * per product.
 */
return new class() implements SeedStep {

	private const SIZES = array( 'XS', 'S', 'M', 'L', 'XL' );

	/**
	 * Attributes each top-level branch maps.
	 */
	private const PER_BRANCH = 40;

	/**
	 * Category term IDs, for products to choose from.
	 *
	 * @var list<int>
	 */
	private array $categories = array();

	/**
	 * Each category's top-level branch.
	 *
	 * @var array<int, int>
	 */
	private array $tops = array();

	/**
	 * The attributes each top-level branch maps, with their values.
	 *
	 * @var array<int, list<array{id: int, type: string, values: list<int>, required: bool}>>
	 */
	private array $schemas = array();

	public function run( SeedContext $context ): void {
		$services = ( Kernel::instance() ?? throw new RuntimeException( 'The site kernel did not boot.' ) )->container();
		$this->categories( $context );
		$this->attributes( $context, $services->get( AttributeDirectory::class ) );
		$products = $context->count( 'products' );
		$own      = max( 1, (int) round( $products / 100 ) );
		$shares   = self::shares( $products - $own, $context->count( 'vendors' ) );
		try {
			foreach ( $shares as $n => $count ) {
				$this->vendor( $context, $services->get( Products::class ), $services->get( MediaLibrary::class ), $n, $count );
			}
			wp_set_current_user( 1 );
			$context->inBatches(
				$own,
				100,
				function ( int $offset, int $size ) use ( $context, $services ): void {
					for ( $n = $offset + 1; $n <= $offset + $size; $n++ ) {
						$this->marketplaceProduct( $context, $services->get( OutsideEdits::class ), $n );
					}
				}
			);
		} finally {
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Each vendor's number of products: proportional to 1/n, at least one, adding up to the total.
	 *
	 * @param int $total   Vendors' products.
	 * @param int $vendors Vendors.
	 * @return array<int, int> Count by vendor number, from 1.
	 */
	private static function shares( int $total, int $vendors ): array {
		$harmonic = 0.0;
		for ( $n = 1; $n <= $vendors; $n++ ) {
			$harmonic += 1 / $n;
		}
		$shares = array();
		for ( $n = 1; $n <= $vendors; $n++ ) {
			$shares[ $n ] = max( 1, (int) floor( $total / ( $n * $harmonic ) ) );
		}
		$shares[1] = max( 1, $shares[1] + $total - array_sum( $shares ) );

		return $shares;
	}

	/**
	 * PLAT-10's categories: a tenth at the top, then two levels below.
	 *
	 * @param SeedContext $context Sizes and batching.
	 */
	private function categories( SeedContext $context ): void {
		$total  = $context->count( 'categories' );
		$top    = max( 1, (int) round( $total / 100 ) );
		$middle = array();
		$context->inBatches(
			$total,
			500,
			function ( int $offset, int $size ) use ( $top, &$middle ): void {
				for ( $n = $offset + 1; $n <= $offset + $size; $n++ ) {
					$parent = match ( true ) {
						$n <= $top      => 0,
						$n <= $top * 10 => $this->categories[ ( $n - 1 ) % $top ] ?? 0,
						default         => $middle[ ( $n - 1 ) % max( 1, count( $middle ) ) ] ?? 0,
					};
					$term = wp_insert_term( 'Seed category ' . $n, 'product_cat', array( 'parent' => max( 0, $parent ) ) );
					if ( is_array( $term ) ) {
						$this->categories[]                   = (int) $term['term_id'];
						$this->tops[ (int) $term['term_id'] ] = $parent > 0 ? ( $this->tops[ $parent ] ?? $parent ) : (int) $term['term_id'];
						if ( $n > $top && $n <= $top * 10 ) {
							$middle[] = (int) $term['term_id'];
						}
					}
				}
			}
		);
	}

	/**
	 * PLAT-10's Tier 2 attributes, made through the administrators' commands: mostly selects with four to twelve
	 * values, and multi-selects, numbers and yes-or-no ones. Each top-level branch maps its own 40.
	 *
	 * @param SeedContext        $context    Sizes, randomness and batching.
	 * @param AttributeDirectory $attributes Attribute commands.
	 */
	private function attributes( SeedContext $context, AttributeDirectory $attributes ): void {
		$made = array();
		wp_set_current_user( 1 );
		try {
			$context->inBatches(
				$context->count( 'attributes' ),
				100,
				function ( int $offset, int $size ) use ( $context, $attributes, &$made ): void {
					for ( $n = $offset + 1; $n <= $offset + $size; $n++ ) {
						$type = match ( true ) {
							0 === $n % 20 => 'boolean',
							0 === $n % 7  => 'number',
							0 === $n % 5  => 'multiselect',
							default       => 'select',
						};
						$id     = (int) $attributes->createAttribute(
							array(
								'name' => 'Seed attribute ' . $n,
								'type' => $type,
							) + ( 'number' === $type ? array( 'unit' => 'cm' ) : array() )
						)['attribute']['id'];
						$values = array();
						if ( 'select' === $type || 'multiselect' === $type ) {
							for ( $k = 1, $last = $context->random->getInt( 4, 12 ); $k <= $last; $k++ ) {
								$values[] = (int) $attributes->createValue(
									$id,
									array(
										'name'       => 'Value ' . $n . '.' . $k,
										'sort_order' => $k,
									)
								)['value']['id'];
							}
						}
						$made[] = array(
							'id'     => $id,
							'type'   => $type,
							'values' => $values,
						);
					}
				}
			);
			$branches = array_values( array_unique( array_filter( $this->tops, static fn( int $top, int $id ): bool => $top === $id, ARRAY_FILTER_USE_BOTH ) ) );
			foreach ( $branches as $b => $branch ) {
				$slice = array_slice( $made, $b * self::PER_BRANCH, self::PER_BRANCH );
				$slice = array() === $slice ? array_slice( $made, 0, self::PER_BRANCH ) : $slice;
				$attributes->replaceMap(
					$branch,
					array_map(
						static fn( int $index, array $attribute ): array => array(
							'attribute_id' => $attribute['id'],
							'is_required'  => $index < 2,
							'sort_order'   => $index,
						),
						array_keys( $slice ),
						$slice
					),
					(int) $attributes->map( $branch )['version']
				);
				$this->schemas[ $branch ] = array_map(
					static fn( int $index, array $attribute ): array => $attribute + array( 'required' => $index < 2 ),
					array_keys( $slice ),
					$slice
				);
			}
		} finally {
			wp_set_current_user( 0 );
		}
	}

	/**
	 * One seeded vendor's images and products, created and published through their own commands.
	 *
	 * @param SeedContext  $context  Randomness and batching.
	 * @param Products     $products Product commands.
	 * @param MediaLibrary $media    Media commands.
	 * @param int          $n        Vendor number, from 1.
	 * @param int          $count    How many products.
	 * @throws RuntimeException When the seeded vendor is missing.
	 */
	private function vendor( SeedContext $context, Products $products, MediaLibrary $media, int $n, int $count ): void {
		$user = get_user_by( 'login', sprintf( 'seed-vendor-%04d', $n ) );
		if ( ! $user instanceof WP_User ) {
			throw new RuntimeException( 'core.vendor\'s step must run first.' );
		}
		wp_set_current_user( $user->ID );
		$images = array();
		foreach ( array( array( 200, 120, 40 ), array( 40, 120, 200 ) ) as $colour ) {
			$images[] = (int) $media->upload( self::image( $colour ) )['id'];
		}
		$context->inBatches(
			$count,
			100,
			function ( int $offset, int $size ) use ( $context, $products, $images, $n ): void {
				for ( $k = $offset + 1; $k <= $offset + $size; $k++ ) {
					$product = $products->create( $this->fields( $context, $n * 100000 + $k, $images ) );
					$products->publish( (int) $product['product']['id'] );
				}
			}
		);
	}

	/**
	 * A product's fields: every fifth one variable.
	 *
	 * @param SeedContext $context Randomness.
	 * @param int         $number  The product's number, unique across the run.
	 * @param list<int>   $images  The vendor's images.
	 * @return array<string, mixed>
	 */
	private function fields( SeedContext $context, int $number, array $images ): array {
		// SKUs repeat across vendors (CTL-26): the same few thousand codes, unique within one vendor.
		$sku      = 'SEED-' . ( $number % 100000 );
		$price    = (string) $context->random->getInt( 1, 500 );
		$category = $this->categories[ $context->random->getInt( 0, max( 0, count( $this->categories ) - 1 ) ) ] ?? 0;
		$fields   = array(
			'name'           => 'Seed product ' . $number,
			'sku'            => $sku,
			'categories'     => $category > 0 ? array( $category ) : array(),
			'images'         => array( $images[ $number % count( $images ) ] ),
			'specifications' => $this->specifications( $context, $category ),
		);
		if ( 0 !== $number % 5 ) {
			return $fields + array(
				'type'          => Product::SIMPLE,
				'regular_price' => $price,
				'stock'         => array(
					'manage_stock' => true,
					'quantity'     => (string) $context->random->getInt( 0, 50 ),
				),
			);
		}
		$sizes = array_slice( self::SIZES, 0, $context->random->getInt( 3, 5 ) );

		return $fields + array(
			'type'       => Product::VARIABLE,
			'attributes' => array(
				array(
					'name'   => 'Size',
					'values' => $sizes,
				),
			),
			'variations' => array_map(
				static fn( string $size ): array => array(
					'attributes'    => array( 'Size' => $size ),
					'sku'           => $sku . '-' . $size,
					'regular_price' => $price,
				),
				$sizes
			),
		);
	}

	/**
	 * A product's values: its branch's required attributes, and about a fifth of the others.
	 *
	 * @param SeedContext $context  Randomness.
	 * @param int         $category The product's category, or 0.
	 * @return array<int, mixed> By attribute.
	 */
	private function specifications( SeedContext $context, int $category ): array {
		$specifications = array();
		foreach ( $this->schemas[ $this->tops[ $category ] ?? 0 ] ?? array() as $attribute ) {
			if ( ! $attribute['required'] && 0 !== $context->random->getInt( 0, 4 ) ) {
				continue;
			}
			$values                             = $attribute['values'];
			$specifications[ $attribute['id'] ] = match ( $attribute['type'] ) {
				'number'      => $context->random->getInt( 1, 200 ) . '.' . $context->random->getInt( 0, 9 ),
				'boolean'     => 1 === $context->random->getInt( 0, 1 ),
				'multiselect' => array_values( array_unique( array( $values[ $context->random->getInt( 0, count( $values ) - 1 ) ], $values[ $context->random->getInt( 0, count( $values ) - 1 ) ] ) ) ),
				default       => $values[ $context->random->getInt( 0, count( $values ) - 1 ) ],
			};
		}

		return $specifications;
	}

	/**
	 * One of the marketplace's own products, made in WooCommerce and adopted (CTL-23).
	 *
	 * @param SeedContext  $context Randomness.
	 * @param OutsideEdits $edits   Adoption.
	 * @param int          $n       Number, from 1.
	 */
	private function marketplaceProduct( SeedContext $context, OutsideEdits $edits, int $n ): void {
		$product = new WC_Product_Simple();
		$product->set_name( 'Marketplace product ' . $n );
		$product->set_sku( 'SHOP-' . $n );
		$product->set_regular_price( (string) $context->random->getInt( 1, 500 ) );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $context->random->getInt( 0, 100 ) );
		$category = $this->categories[ $n % max( 1, count( $this->categories ) ) ] ?? 0;
		$product->set_category_ids( $category > 0 ? array( $category ) : array() );
		$product->set_status( 'publish' );
		$edits->adopt( $product->save(), '', true );
	}

	/**
	 * A small upload, as PHP hands one to WordPress.
	 *
	 * @param array{0: int<0, 255>, 1: int<0, 255>, 2: int<0, 255>} $colour Red, green, blue.
	 * @return array<string, mixed>
	 * @throws RuntimeException When GD can't make it.
	 */
	private static function image( array $colour ): array {
		$image = imagecreatetruecolor( 120, 120 );
		$path  = wp_tempnam( 'mercatus-seed' );
		if ( false === $image || '' === $path ) {
			throw new RuntimeException( 'GD could not make a seed image.' );
		}
		imagefill( $image, 0, 0, (int) imagecolorallocate( $image, $colour[0], $colour[1], $colour[2] ) );
		imagepng( $image, $path );

		return array(
			'name'     => 'seed.png',
			'type'     => 'image/png',
			'tmp_name' => $path,
			'error'    => UPLOAD_ERR_OK,
			'size'     => (int) filesize( $path ),
		);
	}
};
