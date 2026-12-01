<?php
/**
 * Creates the Tier 2 attributes table (DATA-2, CAT-2, CTL-31, CTL-37).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

use Mercatus\Core\Contracts\Database\Migration;
use Mercatus\Core\Contracts\Database\MigrationContext;

return new class() implements Migration {

	public function up( MigrationContext $db ): void {
		$db->statement(
			"CREATE TABLE IF NOT EXISTS {$db->table( 'mercatus_attributes' )} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				slug VARCHAR(100) NOT NULL,
				name VARCHAR(100) NOT NULL,
				i18n LONGTEXT NOT NULL,
				type VARCHAR(20) NOT NULL,
				unit VARCHAR(20) NOT NULL DEFAULT '',
				is_filterable TINYINT(1) NOT NULL DEFAULT 1,
				woo_attribute_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				sort_order INT NOT NULL DEFAULT 0,
				created_at DATETIME(3) NOT NULL,
				updated_at DATETIME(3) NOT NULL,
				version BIGINT UNSIGNED NOT NULL DEFAULT 1,
				PRIMARY KEY (id),
				UNIQUE KEY slug (slug),
				KEY type_filterable (type, is_filterable),
				KEY woo_attribute (woo_attribute_id)
			) {$db->charsetCollate()}"
		);
	}
};
