<?php
/**
 * Creates the category index (DATA-2, CAT-3, CTL-30).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

use Mercatus\Core\Contracts\Database\Migration;
use Mercatus\Core\Contracts\Database\MigrationContext;

return new class() implements Migration {

	public function up( MigrationContext $db ): void {
		$db->statement(
			"CREATE TABLE IF NOT EXISTS {$db->table( 'mercatus_categories' )} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				category_id BIGINT UNSIGNED NOT NULL,
				original_id BIGINT UNSIGNED NOT NULL,
				language VARCHAR(20) NOT NULL DEFAULT '',
				parent_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				path VARCHAR(1000) NOT NULL,
				depth SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				is_leaf TINYINT(1) NOT NULL DEFAULT 1,
				sort_order INT NOT NULL DEFAULT 0,
				name VARCHAR(200) NOT NULL,
				slug VARCHAR(200) NOT NULL,
				updated_at DATETIME(3) NOT NULL,
				version BIGINT UNSIGNED NOT NULL DEFAULT 1,
				PRIMARY KEY (id),
				UNIQUE KEY category_id (category_id),
				KEY parent_sort (parent_id, sort_order),
				KEY path (path(64)),
				KEY parent_language_name (parent_id, language, name(100)),
				KEY original_id (original_id)
			) {$db->charsetCollate()}"
		);
	}
};
