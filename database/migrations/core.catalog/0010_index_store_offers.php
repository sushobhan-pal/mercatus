<?php
/**
 * A store's purchasable products, newest first and by price (CTL-15).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

use Mercatus\Core\Contracts\Database\Migration;
use Mercatus\Core\Contracts\Database\MigrationContext;

return new class() implements Migration {

	public function up( MigrationContext $db ): void {
		$db->statement( "ALTER TABLE {$db->table( 'mercatus_offer_availability' )} ADD KEY store_newest (vendor_id, is_purchasable, variation_id, catalog_product_id), ADD KEY store_price (vendor_id, is_purchasable, variation_id, min_price, catalog_product_id)" );
	}
};
