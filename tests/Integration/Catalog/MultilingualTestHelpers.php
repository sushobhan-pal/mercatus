<?php
/**
 * A multilingual plugin for catalog tests (PLAT-11, CTL-25).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Catalog;

use Mercatus\Core\Tests\Integration\Support\FakePolylang;
use Mercatus\Core\Tests\Integration\Support\FakeWpml;

require_once dirname( __DIR__ ) . '/Support/polylang-functions.php';

/**
 * WPML or Polylang, as their documented APIs answer, on for one test.
 */
trait MultilingualTestHelpers {

	private ?FakeWpml $wpml = null;

	/**
	 * The plugins each test runs with.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function plugins(): array {
		return array(
			'WPML'     => array( 'wpml' ),
			'Polylang' => array( 'polylang' ),
		);
	}

	/**
	 * Turns a plugin on: English by default, and French.
	 *
	 * @param string $plugin wpml or polylang.
	 */
	private function multilingual( string $plugin ): void {
		if ( 'wpml' === $plugin ) {
			$this->wpml = new FakeWpml();
			$this->wpml->on();

			return;
		}
		FakePolylang::on();
	}

	/**
	 * Turns the plugin off again.
	 */
	private function monolingual(): void {
		$this->wpml?->off();
		$this->wpml = null;
		FakePolylang::off();
	}

	/**
	 * Links a product as another's translation, as the plugin's own tools do.
	 *
	 * @param int    $original_id    Product it translates.
	 * @param int    $translation_id Translation.
	 * @param string $language       Language.
	 */
	private function linkInPlugin( int $original_id, int $translation_id, string $language ): void {
		if ( null !== $this->wpml ) {
			$this->wpml->link( $original_id, $translation_id, $language );

			return;
		}
		pll_set_post_language( $translation_id, $language );
		pll_save_post_translations( pll_get_post_translations( $original_id ) + array( $language => $translation_id ) );
	}

	/**
	 * Sets the language the visitor reads.
	 *
	 * @param string $language Language.
	 */
	private function reading( string $language ): void {
		if ( null !== $this->wpml ) {
			$this->wpml->current = $language;

			return;
		}
		FakePolylang::$current = $language;
	}
}
