<?php
/**
 * Creates the search text, one row per catalog product and language (DATA-2, CAT-5, CTL-40).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

use Mercatus\Core\Contracts\Database\Migration;
use Mercatus\Core\Contracts\Database\MigrationContext;

return new class() implements Migration {

	public function up( MigrationContext $db ): void {
		$db->statement(
			"CREATE TABLE IF NOT EXISTS {$db->table( 'mercatus_catalog_search' )} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				catalog_product_id BIGINT UNSIGNED NOT NULL,
				language VARCHAR(20) NOT NULL DEFAULT '',
				text TEXT NOT NULL,
				updated_at DATETIME(3) NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY product_language (catalog_product_id, language),
				FULLTEXT KEY text (text)
			) {$db->charsetCollate()}"
		);
	}
};
