<?php
/**
 * Creates the product specifications table: each product's Tier 2 values (DATA-2, CAT-2, CTL-36).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

use Mercatus\Core\Contracts\Database\Migration;
use Mercatus\Core\Contracts\Database\MigrationContext;

return new class() implements Migration {

	public function up( MigrationContext $db ): void {
		$db->statement(
			"CREATE TABLE IF NOT EXISTS {$db->table( 'mercatus_product_specifications' )} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				catalog_product_id BIGINT UNSIGNED NOT NULL,
				attribute_id BIGINT UNSIGNED NOT NULL,
				value_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				numeric_value DECIMAL(20,6) NULL,
				updated_at DATETIME(3) NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY product_attribute_value (catalog_product_id, attribute_id, value_id),
				KEY attribute_value (attribute_id, value_id)
			) {$db->charsetCollate()}"
		);
	}
};
