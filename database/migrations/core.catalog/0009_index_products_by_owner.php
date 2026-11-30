<?php
/**
 * Lets a store's change walk its vendor's products in batches by ID (CTL-13).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

use Mercatus\Core\Contracts\Database\Migration;
use Mercatus\Core\Contracts\Database\MigrationContext;

return new class() implements Migration {

	public function up( MigrationContext $db ): void {
		$db->statement( "ALTER TABLE {$db->table( 'mercatus_catalog_products' )} ADD KEY owner_id (owner_vendor_id, id)" );
	}
};
