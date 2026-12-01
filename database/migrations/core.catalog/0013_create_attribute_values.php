<?php
/**
 * Creates the Tier 2 attribute values table (DATA-2, CAT-2, CTL-38).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

use Mercatus\Core\Contracts\Database\Migration;
use Mercatus\Core\Contracts\Database\MigrationContext;

return new class() implements Migration {

	public function up( MigrationContext $db ): void {
		$db->statement(
			"CREATE TABLE IF NOT EXISTS {$db->table( 'mercatus_attribute_values' )} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				attribute_id BIGINT UNSIGNED NOT NULL,
				slug VARCHAR(100) NOT NULL,
				name VARCHAR(100) NOT NULL,
				i18n LONGTEXT NOT NULL,
				term_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				sort_order INT NOT NULL DEFAULT 0,
				created_at DATETIME(3) NOT NULL,
				updated_at DATETIME(3) NOT NULL,
				version BIGINT UNSIGNED NOT NULL DEFAULT 1,
				PRIMARY KEY (id),
				UNIQUE KEY attribute_slug (attribute_id, slug),
				KEY attribute_sort (attribute_id, sort_order),
				KEY attribute_name (attribute_id, name(100))
			) {$db->charsetCollate()}"
		);
	}
};
