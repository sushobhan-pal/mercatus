<?php
/**
 * Creates the facet index: each product's attribute values and categories, per location (DATA-2, CAT-4, CTL-32).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

use Mercatus\Core\Contracts\Database\Migration;
use Mercatus\Core\Contracts\Database\MigrationContext;

return new class() implements Migration {

	public function up( MigrationContext $db ): void {
		$db->statement(
			"CREATE TABLE IF NOT EXISTS {$db->table( 'mercatus_catalog_facets' )} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				catalog_product_id BIGINT UNSIGNED NOT NULL,
				attribute_id BIGINT UNSIGNED NOT NULL,
				value_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				numeric_value DECIMAL(20,6) NULL,
				location_id BIGINT UNSIGNED NOT NULL,
				is_purchasable TINYINT(1) NOT NULL DEFAULT 0,
				updated_at DATETIME(3) NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY product_attribute_value_location (catalog_product_id, attribute_id, value_id, location_id),
				KEY idx_facet_filter (attribute_id, value_id, is_purchasable, catalog_product_id),
				KEY idx_num_filter (attribute_id, numeric_value, is_purchasable, catalog_product_id)
			) {$db->charsetCollate()}"
		);
	}
};
