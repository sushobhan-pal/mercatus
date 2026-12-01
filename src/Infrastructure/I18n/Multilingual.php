<?php
/**
 * Multilingual plugins, through their documented APIs (PLAT-11, VEN-15).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Infrastructure\I18n;

/**
 * WPML through its public hooks (`wpml_object_id`, `wpml_default_language`, `wpml_register_single_string`,
 * `wpml_translate_single_string`, and for products `wpml_active_languages`, `wpml_current_language`,
 * `wpml_element_language_details`, `wpml_element_trid`, `wpml_get_element_translations`,
 * `wpml_set_element_language_details`), Polylang through its public functions (`pll_get_post`,
 * `pll_default_language`, `pll_register_string`, `pll__`, and for products `pll_languages_list`,
 * `pll_current_language`, `pll_get_post_language`, `pll_get_post_translations`, `pll_set_post_language`,
 * `pll_save_post_translations`, `pll_get_term`). Without either, every method falls back to the original, so
 * neither is ever a dependency.
 */
final class Multilingual {

	/**
	 * The string-translation context, WPML's "domain" and Polylang's group.
	 */
	private const CONTEXT = 'Mercatus';

	/**
	 * Whether a page is another page or one of its translations.
	 *
	 * @param int $post_id     The page shown.
	 * @param int $original_id The page it might translate.
	 */
	public function isTranslationOf( int $post_id, int $original_id ): bool {
		if ( $post_id <= 0 || $original_id <= 0 ) {
			return false;
		}

		return $post_id === $original_id || $this->inDefaultLanguage( $post_id ) === $this->inDefaultLanguage( $original_id );
	}

	/**
	 * A page's translation in the current language, or the page itself.
	 *
	 * @param int $post_id Page.
	 */
	public function inCurrentLanguage( int $post_id ): int {
		$translated = (int) apply_filters( 'wpml_object_id', $post_id, 'page', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
		$polylang   = self::polylang( 'pll_get_post', $post_id );

		return is_numeric( $polylang ) && (int) $polylang > 0 ? (int) $polylang : $translated;
	}

	/**
	 * Registers a string the administrator entered, so it can be translated.
	 *
	 * @param string $name  Unique name, for example core.vendor.question.shop_type.
	 * @param string $value The administrator's text.
	 */
	public function register( string $name, string $value ): void {
		do_action( 'wpml_register_single_string', self::CONTEXT, $name, $value ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
		self::polylang( 'pll_register_string', $name, $value, self::CONTEXT, true );
	}

	/**
	 * A registered string in the current language.
	 *
	 * @param string $name  Its name.
	 * @param string $value The administrator's text.
	 */
	public function translate( string $name, string $value ): string {
		if ( has_filter( 'wpml_translate_single_string' ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
			$translated = apply_filters( 'wpml_translate_single_string', $value, self::CONTEXT, $name ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
		} else {
			$translated = self::polylang( 'pll__', $value );
		}

		return is_string( $translated ) && '' !== $translated ? $translated : $value;
	}

	/**
	 * A registered string in every active language, the original included, without repeats.
	 *
	 * @param string $name  Its name.
	 * @param string $value The administrator's text.
	 * @return list<string>
	 */
	public function translations( string $name, string $value ): array {
		$values    = array( $value );
		$languages = apply_filters( 'wpml_active_languages', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
		foreach ( is_array( $languages ) ? array_keys( $languages ) : array() as $code ) {
			$values[] = apply_filters( 'wpml_translate_single_string', $value, self::CONTEXT, $name, (string) $code ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
		}
		$codes = self::polylang( 'pll_languages_list' );
		foreach ( is_array( $codes ) ? $codes : array() as $code ) {
			$values[] = self::polylang( 'pll_translate_string', $value, $code );
		}

		return array_values( array_unique( array_filter( $values, static fn( mixed $text ): bool => is_string( $text ) && '' !== $text ) ) );
	}

	/**
	 * The active languages' codes; empty without a multilingual plugin (CTL-25).
	 *
	 * @return list<string>
	 */
	public function languages(): array {
		if ( has_filter( 'wpml_active_languages' ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
			$languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.

			return is_array( $languages ) ? array_map( 'strval', array_keys( $languages ) ) : array();
		}
		$codes = self::polylang( 'pll_languages_list', array( 'fields' => 'slug' ) );

		return is_array( $codes ) ? array_values( array_map( 'strval', $codes ) ) : array();
	}

	/**
	 * The language the visitor reads, or '' without a multilingual plugin.
	 */
	public function currentLanguage(): string {
		$language = $this->wpml() ? apply_filters( 'wpml_current_language', null ) : self::polylang( 'pll_current_language' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.

		return is_string( $language ) ? $language : '';
	}

	/**
	 * A post's language, or ''.
	 *
	 * @param int    $post_id   Post.
	 * @param string $post_type Its type, such as product or product_variation.
	 */
	public function postLanguage( int $post_id, string $post_type ): string {
		if ( $this->wpml() ) {
			$element = array(
				'element_id'   => $post_id,
				'element_type' => $post_type,
			);
			$details = apply_filters( 'wpml_element_language_details', null, $element ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.

			return is_object( $details ) && isset( $details->language_code ) && is_string( $details->language_code ) ? $details->language_code : '';
		}
		$language = self::polylang( 'pll_get_post_language', $post_id );

		return is_string( $language ) ? $language : '';
	}

	/**
	 * A post's translations, itself included, by language; empty when it has none.
	 *
	 * @param int    $post_id   Post.
	 * @param string $post_type Its type.
	 * @return array<string, int>
	 */
	public function postTranslations( int $post_id, string $post_type ): array {
		$found = array();
		if ( $this->wpml() ) {
			$trid         = apply_filters( 'wpml_element_trid', null, $post_id, 'post_' . $post_type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
			$translations = null === $trid ? null : apply_filters( 'wpml_get_element_translations', null, $trid, 'post_' . $post_type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
			foreach ( is_array( $translations ) ? $translations : array() as $language => $translation ) {
				if ( is_object( $translation ) && isset( $translation->element_id ) && is_numeric( $translation->element_id ) ) {
					$found[ (string) $language ] = (int) $translation->element_id;
				}
			}

			return $found;
		}
		$translations = self::polylang( 'pll_get_post_translations', $post_id );
		foreach ( is_array( $translations ) ? $translations : array() as $language => $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$found[ (string) $language ] = (int) $id;
			}
		}

		return $found;
	}

	/**
	 * Links a new post as another's translation into a language.
	 *
	 * @param int    $original_id    The post it translates.
	 * @param int    $translation_id The translation.
	 * @param string $language       Its language.
	 * @param string $post_type      Their type.
	 */
	public function linkTranslation( int $original_id, int $translation_id, string $language, string $post_type ): void {
		if ( $this->wpml() ) {
			$details = array(
				'element_id'           => $translation_id,
				'element_type'         => 'post_' . $post_type,
				'trid'                 => apply_filters( 'wpml_element_trid', null, $original_id, 'post_' . $post_type ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
				'language_code'        => $language,
				'source_language_code' => $this->postLanguage( $original_id, $post_type ),
			);
			do_action( 'wpml_set_element_language_details', $details ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.

			return;
		}
		self::polylang( 'pll_set_post_language', $translation_id, $language );
		$group              = $this->postTranslations( $original_id, $post_type );
		$group[ $language ] = $translation_id;
		self::polylang( 'pll_save_post_translations', $group );
	}

	/**
	 * The site's default language, or '' without a multilingual plugin.
	 */
	public function defaultLanguage(): string {
		$language = $this->wpml() ? apply_filters( 'wpml_default_language', null ) : self::polylang( 'pll_default_language' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.

		return is_string( $language ) ? $language : '';
	}

	/**
	 * A term's language, or '' (CTL-30). For WPML it's the language whose translation of the term is the term
	 * itself, through `wpml_object_id`, the documented way to map terms.
	 *
	 * @param int    $term_id  Term.
	 * @param string $taxonomy Its taxonomy.
	 */
	public function termLanguage( int $term_id, string $taxonomy ): string {
		if ( $this->wpml() ) {
			foreach ( $this->languages() as $language ) {
				if ( (int) apply_filters( 'wpml_object_id', $term_id, $taxonomy, false, $language ) === $term_id ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
					return $language;
				}
			}

			return '';
		}
		$language = self::polylang( 'pll_get_term_language', $term_id );

		return is_string( $language ) ? $language : '';
	}

	/**
	 * A term's translation into a language, or the term itself.
	 *
	 * @param int    $term_id  Term.
	 * @param string $taxonomy Its taxonomy.
	 * @param string $language Language.
	 */
	public function translatedTerm( int $term_id, string $taxonomy, string $language ): int {
		if ( $this->wpml() ) {
			return (int) apply_filters( 'wpml_object_id', $term_id, $taxonomy, true, $language ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
		}
		$translated = self::polylang( 'pll_get_term', $term_id, $language );

		return is_numeric( $translated ) && (int) $translated > 0 ? (int) $translated : $term_id;
	}

	/**
	 * Whether WPML answers.
	 */
	private function wpml(): bool {
		return has_filter( 'wpml_active_languages' ) || has_filter( 'wpml_element_trid' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hooks.
	}

	/**
	 * A page's translation in the site's default language, or the page itself.
	 *
	 * @param int $post_id Page.
	 */
	private function inDefaultLanguage( int $post_id ): int {
		$translated = (int) apply_filters( 'wpml_object_id', $post_id, 'page', true, apply_filters( 'wpml_default_language', null ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
		$default    = self::polylang( 'pll_default_language' );
		$polylang   = is_string( $default ) ? self::polylang( 'pll_get_post', $post_id, $default ) : null;

		return is_numeric( $polylang ) && (int) $polylang > 0 ? (int) $polylang : $translated;
	}

	/**
	 * Calls a Polylang function when Polylang is active.
	 *
	 * @param string $function_name Function.
	 * @param mixed  ...$args       Arguments.
	 * @return mixed Its result, or null without Polylang.
	 */
	private static function polylang( string $function_name, mixed ...$args ): mixed {
		return function_exists( $function_name ) ? call_user_func_array( $function_name, $args ) : null;
	}
}
