<?php
/**
 * Polylang's public functions, answered from memory (PLAT-11).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Support;

/**
 * Off until a test turns it on, so the functions polylang-functions.php defines answer as if Polylang weren't
 * there. On: English by default and French, and each product's translations. Variations aren't translatable, as
 * in Polylang without its WooCommerce add-on, and a term only once a test links it, as with that add-on's
 * categories.
 */
final class FakePolylang {

	public static bool $on = false;

	public static string $current = 'en';

	/**
	 * Language by post.
	 *
	 * @var array<int, string>
	 */
	public static array $languages = array();

	/**
	 * Translation group by post.
	 *
	 * @var array<int, array<string, int>>
	 */
	public static array $groups = array();

	/**
	 * Language by linked term.
	 *
	 * @var array<int, string>
	 */
	public static array $termLanguages = array();

	/**
	 * Translation group by linked term.
	 *
	 * @var array<int, array<string, int>>
	 */
	public static array $termGroups = array();

	/**
	 * Turns it on, empty.
	 */
	public static function on(): void {
		self::$on            = true;
		self::$current       = 'en';
		self::$languages     = array();
		self::$groups        = array();
		self::$termLanguages = array();
		self::$termGroups    = array();
	}

	/**
	 * Links a term as another's translation into a language; the original is in the default language.
	 *
	 * @param int    $original_id    Term it translates.
	 * @param int    $translation_id Translation.
	 * @param string $language       Language.
	 */
	public static function linkTerm( int $original_id, int $translation_id, string $language ): void {
		$group                                  = self::$termGroups[ $original_id ] ?? array( 'en' => $original_id );
		$group[ $language ]                     = $translation_id;
		self::$termLanguages[ $original_id ]  ??= 'en';
		self::$termLanguages[ $translation_id ] = $language;
		foreach ( $group as $member ) {
			self::$termGroups[ $member ] = $group;
		}
	}

	/**
	 * Turns it off.
	 */
	public static function off(): void {
		self::$on = false;
	}

	/**
	 * A post's language: a product nobody assigned is in the default language.
	 *
	 * @param int $id Post.
	 */
	public static function language( int $id ): string|false {
		if ( ! self::$on || 'product' !== get_post_type( $id ) ) {
			return false;
		}

		return self::$languages[ $id ] ??= 'en';
	}

	/**
	 * A post's translations, itself included.
	 *
	 * @param int $id Post.
	 * @return array<string, int>
	 */
	public static function group( int $id ): array {
		$language = self::language( $id );
		if ( false === $language ) {
			return array();
		}

		return array_filter( self::$groups[ $id ] ?? array( $language => $id ), static fn( int $member ): bool => null !== get_post( $member ) );
	}

	/**
	 * Saves a translation group.
	 *
	 * @param array<string, int> $group Posts by language.
	 */
	public static function save( array $group ): void {
		foreach ( self::$on ? $group : array() as $id ) {
			self::$groups[ $id ] = $group;
		}
	}
}
