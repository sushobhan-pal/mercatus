<?php
/**
 * Whether the nightly reconciler runs, and what it found (CTL-12).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Infrastructure;

use Mercatus\Core\Contracts\Health\HealthCheck;
use Mercatus\Core\Contracts\Health\HealthResult;
use Mercatus\Core\Contracts\Health\HealthStatus;
use Mercatus\Core\Shared\Clock\Clock;

/**
 * A warning when no run has finished in two days, since then WooCommerce changes the hooks missed wait.
 */
final class CatalogReconcilerHealthCheck implements HealthCheck {

	private const LATE = 2 * 86400;

	/**
	 * Creates the check.
	 *
	 * @param Clock $clock Clock.
	 */
	public function __construct( private Clock $clock ) {}

	public function id(): string {
		return 'catalog.reconciler';
	}

	public function check(): HealthResult {
		$report = get_option( CatalogReconciler::REPORT );
		if ( ! is_array( $report ) ) {
			return new HealthResult( HealthStatus::Warning, 'mercatus_catalog_reconciler_never_ran', array( 'advice' => 'It runs nightly through Action Scheduler. Check that WooCommerce\'s scheduled actions run.' ) );
		}
		$finished = is_string( $report['finished_at'] ?? null ) ? strtotime( $report['finished_at'] ) : false;
		if ( false === $finished || $finished < $this->clock->now()->getTimestamp() - self::LATE ) {
			return new HealthResult( HealthStatus::Warning, 'mercatus_catalog_reconciler_late', $report );
		}

		return new HealthResult( HealthStatus::Ok, 'mercatus_catalog_reconciler_ran', $report );
	}
}
