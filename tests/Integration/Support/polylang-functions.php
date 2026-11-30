<?php
/**
 * Polylang's public functions for the tests, answered by FakePolylang; inert while it's off (PLAT-11).
 *
 * @package Mercatus\Core\Tests
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Universal.Files.SeparateFunctionsFromOO, Generic.CodeAnalysis.UnusedFunctionParameter -- Polylang's own names and signatures.

declare( strict_types=1 );

use Mercatus\Core\Tests\Integration\Support\FakePolylang;

if ( function_exists( 'pll_languages_list' ) ) {
	return;
}

/**
 * The languages.
 *
 * @param array<string, mixed> $args Arguments.
 * @return list<string>
 */
function pll_languages_list( array $args = array() ): array {
	return FakePolylang::$on ? array( 'en', 'fr' ) : array();
}

/**
 * The default language.
 */
function pll_default_language(): string|false {
	return FakePolylang::$on ? 'en' : false;
}

/**
 * The current language.
 */
function pll_current_language(): string|false {
	return FakePolylang::$on ? FakePolylang::$current : false;
}

/**
 * A post's language.
 *
 * @param int $id Post.
 */
function pll_get_post_language( int $id ): string|false {
	return FakePolylang::language( $id );
}

/**
 * A post's translations.
 *
 * @param int $id Post.
 * @return array<string, int>
 */
function pll_get_post_translations( int $id ): array {
	return FakePolylang::group( $id );
}

/**
 * A post's translation into a language.
 *
 * @param int         $id       Post.
 * @param string|null $language Language.
 */
function pll_get_post( int $id, ?string $language = null ): int|false {
	return FakePolylang::group( $id )[ $language ?? FakePolylang::$current ] ?? false;
}

/**
 * Sets a post's language.
 *
 * @param int    $id       Post.
 * @param string $language Language.
 */
function pll_set_post_language( int $id, string $language ): void {
	if ( FakePolylang::$on && 'product' === get_post_type( $id ) ) {
		FakePolylang::$languages[ $id ] = $language;
	}
}

/**
 * Saves a translation group.
 *
 * @param array<string, int> $group Posts by language.
 */
function pll_save_post_translations( array $group ): void {
	FakePolylang::save( $group );
}

/**
 * A term's translation; a term no test linked stays itself.
 *
 * @param int    $id       Term.
 * @param string $language Language.
 */
function pll_get_term( int $id, string $language = '' ): int|false {
	if ( ! FakePolylang::$on ) {
		return false;
	}
	$group = FakePolylang::$termGroups[ $id ] ?? null;

	return null === $group ? $id : $group[ '' === $language ? FakePolylang::$current : $language ] ?? false;
}

/**
 * A term's language: a term no test linked is in the default language.
 *
 * @param int    $id    Term.
 * @param string $field What to answer with; only the slug here.
 */
function pll_get_term_language( int $id, string $field = 'slug' ): string|false {
	return FakePolylang::$on ? FakePolylang::$termLanguages[ $id ] ?? 'en' : false;
}

/**
 * Registers a string.
 *
 * @param string $name     Name.
 * @param string $value    Text.
 * @param string $context  Group.
 * @param bool   $multiline Multiline.
 */
function pll_register_string( string $name, string $value, string $context = 'polylang', bool $multiline = false ): void {
}

/**
 * A string in the current language.
 *
 * @param string $value Text.
 */
function pll__( string $value ): string {
	return $value;
}

/**
 * A string in a language.
 *
 * @param string $value    Text.
 * @param string $language Language.
 */
function pll_translate_string( string $value, string $language ): string {
	return $value;
}
