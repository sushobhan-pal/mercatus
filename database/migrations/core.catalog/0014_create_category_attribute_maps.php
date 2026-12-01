<?php
/**
 * Creates the category attribute maps table (DATA-2, CAT-3, CTL-33).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

use Mercatus\Core\Contracts\Database\Migration;
use Mercatus\Core\Contracts\Database\MigrationContext;

return new class() implements Migration {

	public function up( MigrationContext $db ): void {
		$db->statement(
			"CREATE TABLE IF NOT EXISTS {$db->table( 'mercatus_category_attribute_maps' )} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				category_id BIGINT UNSIGNED NOT NULL,
				category_path VARCHAR(1000) NOT NULL,
				attribute_id BIGINT UNSIGNED NOT NULL,
				is_required TINYINT(1) NOT NULL DEFAULT 0,
				sort_order INT NOT NULL DEFAULT 0,
				created_at DATETIME(3) NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY category_attribute (category_id, attribute_id),
				KEY category_sort (category_id, sort_order),
				KEY category_path (category_path(64)),
				KEY attribute (attribute_id)
			) {$db->charsetCollate()}"
		);
	}
};
