<?php
/**
 * core.catalog's settings (P-1, CTL-16, CTL-20, CTL-24).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Application;

use Mercatus\Core\Contracts\Settings\SettingDefinition;
use Mercatus\Core\Contracts\Settings\SettingsProvider;
use Mercatus\Core\Contracts\Settings\SettingType;

/**
 * Changed by an administrator only.
 */
final class CatalogSettings implements SettingsProvider {

	/**
	 * Whether a vendor's new product waits for review before it's published (CTL-20).
	 */
	public const REVIEW_NEW_PRODUCTS = 'core.catalog.review_new_products';

	/**
	 * The largest image a vendor may upload, in MB (CTL-24).
	 */
	public const UPLOAD_MAX_MB = 'core.catalog.upload_max_mb';

	/**
	 * Each vendor's media space in MB, generated sizes included (CTL-24).
	 */
	public const VENDOR_MEDIA_QUOTA_MB = 'core.catalog.vendor_media_quota_mb';

	/**
	 * Whether WooCommerce's product pages and lists show "Sold by" (CTL-16).
	 */
	public const SHOW_SOLD_BY = 'core.catalog.show_sold_by';

	/**
	 * The page with the catalog block, which Mercatus makes once (CTL-44).
	 */
	public const CATALOG_PAGE = 'core.catalog.catalog_page';

	public function definitions(): array {
		return array(
			new SettingDefinition( self::REVIEW_NEW_PRODUCTS, SettingType::Boolean, false ),
			new SettingDefinition( self::UPLOAD_MAX_MB, SettingType::Integer, 5, minimum: 1, maximum: 100 ),
			new SettingDefinition( self::VENDOR_MEDIA_QUOTA_MB, SettingType::Integer, 500, minimum: 1, maximum: 1000000 ),
			new SettingDefinition( self::SHOW_SOLD_BY, SettingType::Boolean, true ),
			new SettingDefinition( self::CATALOG_PAGE, SettingType::Integer, 0, minimum: 0 ),
		);
	}
}
