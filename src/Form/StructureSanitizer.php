<?php
/**
 * Sanitizzazione lato server della struttura di un formulario prima del salvataggio.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\RepeaterField;
use LogicooForm\Fields\SectionField;
use LogicooForm\Support\EntryDataKeys;

/**
 * Applicata da `FormRepository::save_structure()`, unico punto di scrittura
 * della struttura: la attraversano il salvataggio del builder,
 * l'importazione e qualunque addon (A-03, B-02 — docs/ARCHITECTURE.md §26.2).
 *
 * Regole:
 * - chiavi: solo `[A-Za-z0-9_-]` (1–64 caratteri) o indici numerici; le altre
 *   si scartano con il loro valore;
 * - stringhe: UTF-8 valido, caratteri di controllo tolti (tranne tab e a capo).
 *   I tag **non** si tolgono dal testo semplice: etichette, segnaposto,
 *   descrizioni e titoli di pagina si stampano sempre con `esc_html()`/`esc_attr()`,
 *   e togliere i tag cancellerebbe contenuto legittimo (`x<3`, la lookbehind
 *   `(?<!…)` di un'espressione regolare);
 * - contenuto del campo HTML: `wp_kses_post()`; titolo di un campo Sezione:
 *   lo stesso HTML in linea ammesso in output (`SectionField::allowed_inline_html()`);
 * - il tipo non si confronta con il registro: il campo di un addon disattivato
 *   si conserva e resta inerte finché il tipo non torna registrato;
 * - id dei campi e dei sotto-campi unici nel formulario: ogni duplicato dopo
 *   il primo riceve un id nuovo (le condizioni che citano quell'id restano
 *   sul primo, quello che finora "vinceva").
 * - figli di un gruppo ripetibile (`fields[]`): stesse regole, id unici in tutto
 *   il formulario (`docs/ARCHITECTURE.md` §31.2).
 */
final class StructureSanitizer {

	/**
	 * Profondità massima dei valori di un campo (opzioni → fasce → valori).
	 */
	private const MAX_DEPTH = 8;

	/**
	 * Formato ammesso per una chiave stringa.
	 */
	private const KEY_PATTERN = '/^[A-Za-z0-9_\-]{1,64}$/';

	/**
	 * @param FormStructure $structure Struttura già normalizzata nella forma.
	 * @return FormStructure
	 */
	public static function sanitize( FormStructure $structure ): FormStructure {
		$pages = array();
		$used  = array();

		foreach ( $structure->pages() as $page ) {
			$fields = array();

			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				$field = self::sanitize_field( (array) $field );
				$field = self::with_unique_ids( $field, $used );

				$fields[] = $field;
			}

			$page['title']  = self::clean_text( (string) ( $page['title'] ?? '' ) );
			$page['fields'] = $fields;
			$pages[]        = $page;
		}

		return FormStructure::from_array( array( 'pages' => $pages ) );
	}

	/**
	 * @param array<string, mixed> $field Campo.
	 * @return array<string, mixed>
	 */
	private static function sanitize_field( array $field ): array {
		$type     = (string) ( $field['type'] ?? '' );
		$children = RepeaterField::TYPE === $type ? (array) ( $field['fields'] ?? array() ) : null;

		// I figli di un gruppo seguono le stesse regole dei campi di primo livello (HTML, Sezione), una per una.
		unset( $field['fields'] );

		$clean = self::clean_value( $field, 0 );
		$clean = is_array( $clean ) ? $clean : array();

		if ( null !== $children ) {
			$clean['fields'] = array_values( array_map( array( self::class, 'sanitize_field' ), array_filter( $children, 'is_array' ) ) );
		}

		if ( 'html' === $type && isset( $field['content'] ) && is_string( $field['content'] ) ) {
			$clean['content'] = wp_kses_post( self::clean_text( $field['content'] ) );
		}

		if ( 'section' === $type && isset( $field['label'] ) && is_string( $field['label'] ) ) {
			$clean['label'] = wp_kses( self::clean_text( $field['label'] ), SectionField::allowed_inline_html() );
		}

		return $clean;
	}

	/**
	 * @param mixed $value Valore grezzo.
	 * @param int   $depth Profondità corrente.
	 * @return mixed
	 */
	private static function clean_value( $value, int $depth ) {
		if ( is_string( $value ) ) {
			return self::clean_text( $value );
		}

		if ( is_array( $value ) ) {
			if ( $depth >= self::MAX_DEPTH ) {
				return array();
			}

			$clean = array();

			foreach ( $value as $key => $item ) {
				if ( is_string( $key ) && 1 !== preg_match( self::KEY_PATTERN, $key ) ) {
					continue;
				}

				$clean[ $key ] = self::clean_value( $item, $depth + 1 );
			}

			return $clean;
		}

		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
			return $value;
		}

		return null;
	}

	/**
	 * @param string $text Testo grezzo.
	 * @return string
	 */
	private static function clean_text( string $text ): string {
		$text = wp_check_invalid_utf8( $text, true );

		return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
	}

	/**
	 * B-02: rinomina l'id del campo (e dei sotto-campi) se è già usato.
	 *
	 * @param array<string, mixed> $field Campo sanitizzato.
	 * @param array<string, bool>  $used  Id già usati nel formulario (aggiornato).
	 * @return array<string, mixed>
	 */
	private static function with_unique_ids( array $field, array &$used ): array {
		$field['id'] = self::claim( (string) ( $field['id'] ?? '' ), $used );

		if ( isset( $field['sub'] ) && is_array( $field['sub'] ) ) {
			foreach ( $field['sub'] as $index => $sub ) {
				if ( is_array( $sub ) ) {
					$field['sub'][ $index ]['id'] = self::claim( (string) ( $sub['id'] ?? '' ), $used );
				}
			}
		}

		if ( RepeaterField::TYPE === ( $field['type'] ?? '' ) && isset( $field['fields'] ) && is_array( $field['fields'] ) ) {
			foreach ( $field['fields'] as $index => $child ) {
				$field['fields'][ $index ] = self::with_unique_ids( $child, $used );
			}
		}

		return $field;
	}

	/**
	 * @param string              $id   Id proposto.
	 * @param array<string, bool> $used Id già usati (aggiornato).
	 * @return string L'id stesso se libero, altrimenti uno nuovo nello stesso formato del builder. Anche le chiavi
	 *                riservate dei dati di una risposta (`_reference`, `_accessory`) contano come già usate (AP-002), e
	 *                così gli id con la forma dei campi virtuali delle righe (`C__r3`, RP-011).
	 */
	private static function claim( string $id, array &$used ): string {
		while ( '' === $id || isset( $used[ $id ] ) || EntryDataKeys::is_reserved( $id ) || RepeaterField::is_virtual_id( $id ) ) {
			$id = 'f' . wp_rand( 1, 99999 );
		}

		$used[ $id ] = true;

		return $id;
	}
}
