<?php
/**
 * WPML's documented hooks, answered from memory (PLAT-11).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Support;

use stdClass;

/**
 * English by default and French, with each post's translation group (trid) and language. A post nobody
 * assigned is in the default language, as WPML assigns it on save. Terms aren't translated.
 */
final class FakeWpml {

	/**
	 * Language and trid by element type and ID.
	 *
	 * @var array<string, array<int, array{lang: string, trid: int}>>
	 */
	private array $elements = array();

	private int $trids = 0;

	/**
	 * The language the visitor reads.
	 */
	public string $current = 'en';

	/**
	 * Answers WPML's hooks until off().
	 */
	public function on(): void {
		add_filter( 'wpml_active_languages', array( $this, 'languages' ) );
		add_filter( 'wpml_default_language', array( $this, 'defaultLanguage' ) );
		add_filter( 'wpml_current_language', array( $this, 'current' ) );
		add_filter( 'wpml_element_language_details', array( $this, 'details' ), 10, 2 );
		add_filter( 'wpml_element_trid', array( $this, 'trid' ), 10, 3 );
		add_filter( 'wpml_get_element_translations', array( $this, 'translations' ), 10, 3 );
		add_filter( 'wpml_object_id', array( $this, 'objectId' ), 10, 4 );
		add_action( 'wpml_set_element_language_details', array( $this, 'set' ) );
	}

	/**
	 * Stops answering.
	 */
	public function off(): void {
		remove_filter( 'wpml_active_languages', array( $this, 'languages' ) );
		remove_filter( 'wpml_default_language', array( $this, 'defaultLanguage' ) );
		remove_filter( 'wpml_current_language', array( $this, 'current' ) );
		remove_filter( 'wpml_element_language_details', array( $this, 'details' ) );
		remove_filter( 'wpml_element_trid', array( $this, 'trid' ) );
		remove_filter( 'wpml_get_element_translations', array( $this, 'translations' ) );
		remove_filter( 'wpml_object_id', array( $this, 'objectId' ) );
		remove_action( 'wpml_set_element_language_details', array( $this, 'set' ) );
	}

	/**
	 * Links a post into a language as the plugin's own tools do.
	 *
	 * @param int    $original_id    Post it translates.
	 * @param int    $translation_id Translation.
	 * @param string $language       Language.
	 * @param string $type           Post type.
	 */
	public function link( int $original_id, int $translation_id, string $language, string $type = 'product' ): void {
		$this->set(
			array(
				'element_id'    => $translation_id,
				'element_type'  => 'post_' . $type,
				'trid'          => $this->element( $original_id, 'post_' . $type )['trid'],
				'language_code' => $language,
			)
		);
	}

	/**
	 * Links a term into a language as the plugin's own tools do.
	 *
	 * @param int    $original_id    Term it translates.
	 * @param int    $translation_id Translation.
	 * @param string $language       Language.
	 * @param string $taxonomy       Taxonomy.
	 */
	public function linkTerm( int $original_id, int $translation_id, string $language, string $taxonomy = 'product_cat' ): void {
		$this->set(
			array(
				'element_id'    => $translation_id,
				'element_type'  => 'tax_' . $taxonomy,
				'trid'          => $this->element( $original_id, 'tax_' . $taxonomy )['trid'],
				'language_code' => $language,
			)
		);
	}

	/**
	 * The active languages.
	 *
	 * @return array<string, array{code: string}>
	 */
	public function languages(): array {
		return array(
			'en' => array( 'code' => 'en' ),
			'fr' => array( 'code' => 'fr' ),
		);
	}

	/**
	 * The default language.
	 */
	public function defaultLanguage(): string {
		return 'en';
	}

	/**
	 * The current language.
	 */
	public function current(): string {
		return $this->current;
	}

	/**
	 * For wpml_element_language_details.
	 *
	 * @param mixed $details Null.
	 * @param mixed $args    element_id and element_type (a post type).
	 */
	public function details( mixed $details, mixed $args ): ?stdClass {
		$args = (array) $args;
		$id   = (int) ( $args['element_id'] ?? 0 );
		if ( $id <= 0 ) {
			return null;
		}
		$element                     = $this->element( $id, 'post_' . (string) ( $args['element_type'] ?? 'post' ) );
		$found                       = new stdClass();
		$found->language_code        = $element['lang'];
		$found->trid                 = $element['trid'];
		$found->element_id           = $id;
		$found->source_language_code = null;

		return $found;
	}

	/**
	 * For wpml_element_trid.
	 *
	 * @param mixed $trid Null.
	 * @param mixed $id   Element ID.
	 * @param mixed $type Element type, such as post_product.
	 */
	public function trid( mixed $trid, mixed $id, mixed $type ): ?int {
		return (int) $id > 0 ? $this->element( (int) $id, (string) $type )['trid'] : null;
	}

	/**
	 * For wpml_get_element_translations.
	 *
	 * @param mixed $translations Null.
	 * @param mixed $trid         Translation group.
	 * @param mixed $type         Element type.
	 * @return array<string, stdClass>
	 */
	public function translations( mixed $translations, mixed $trid, mixed $type ): array {
		$found = array();
		foreach ( $this->elements[ (string) $type ] ?? array() as $id => $element ) {
			if ( (int) $trid === $element['trid'] && ( str_starts_with( (string) $type, 'tax_' ) ? null !== term_exists( (int) $id ) : null !== get_post( $id ) ) ) {
				$member                    = new stdClass();
				$member->element_id        = $id;
				$member->language_code     = $element['lang'];
				$found[ $element['lang'] ] = $member;
			}
		}

		return $found;
	}

	/**
	 * For wpml_object_id: a post's or linked term's translation into a language, or itself.
	 *
	 * @param mixed $id       Object ID.
	 * @param mixed $type     Post type or taxonomy.
	 * @param mixed $original Whether to return the original when there's no translation.
	 * @param mixed $language Language, or null for the current one.
	 */
	public function objectId( mixed $id, mixed $type, mixed $original = false, mixed $language = null ): mixed {
		$key = ( taxonomy_exists( (string) $type ) ? 'tax_' : 'post_' ) . (string) $type;
		if ( ! isset( $this->elements[ $key ][ (int) $id ] ) ) {
			return $id;
		}
		$language = is_string( $language ) ? $language : $this->current;
		foreach ( $this->translations( null, $this->elements[ $key ][ (int) $id ]['trid'], $key ) as $code => $member ) {
			if ( $code === $language ) {
				return $member->element_id;
			}
		}

		return $original ? $id : null;
	}

	/**
	 * For wpml_set_element_language_details.
	 *
	 * @param mixed $args element_id, element_type, trid and language_code.
	 */
	public function set( mixed $args ): void {
		$args = (array) $args;
		$this->elements[ (string) $args['element_type'] ][ (int) $args['element_id'] ] = array(
			'lang' => (string) $args['language_code'],
			'trid' => is_numeric( $args['trid'] ?? null ) ? (int) $args['trid'] : ++$this->trids,
		);
	}

	/**
	 * An element's language and trid, in the default language when nobody assigned one.
	 *
	 * @param int    $id   Element ID.
	 * @param string $type Element type.
	 * @return array{lang: string, trid: int}
	 */
	private function element( int $id, string $type ): array {
		$this->elements[ $type ][ $id ] ??= array(
			'lang' => 'en',
			'trid' => ++$this->trids,
		);

		return $this->elements[ $type ][ $id ];
	}
}
