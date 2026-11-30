<?php
/**
 * Creates the facet counts precomputed per category (DATA-2, CAT-4, CTL-41).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

use Mercatus\Core\Contracts\Database\Migration;
use Mercatus\Core\Contracts\Database\MigrationContext;

return new class() implements Migration {

	public function up( MigrationContext $db ): void {
		$db->statement(
			"CREATE TABLE IF NOT EXISTS {$db->table( 'mercatus_catalog_facet_counts' )} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				category_id BIGINT UNSIGNED NOT NULL,
				attribute_id BIGINT UNSIGNED NOT NULL,
				value_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				product_count INT UNSIGNED NOT NULL DEFAULT 0,
				min_value DECIMAL(20,6) NULL,
				max_value DECIMAL(20,6) NULL,
				updated_at DATETIME(3) NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY category_attribute_value (category_id, attribute_id, value_id)
			) {$db->charsetCollate()}"
		);
	}
};
