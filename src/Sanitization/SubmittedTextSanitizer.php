<?php
/**
 * Sanitizzazione dei testi inviati dai visitatori che conserva un "<" isolato.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Sanitization;

defined( 'ABSPATH' ) || exit;

/**
 * `sanitize_text_field()`/`sanitize_textarea_field()` con una differenza (P-19): un tratto che inizia con `<` e non
 * si chiude con `>` ("< 18 anni", "meno di <5 kg", "a<b") resta testo letterale. WordPress lo riconosce come non-tag
 * (`wp_pre_kses_less_than()`) ma lo converte con `esc_html()`, così `<`, `&` e le virgolette di quel tratto venivano
 * salvati come entità e comparivano tali nelle email, nel CSV e in Risposte. Qui lo stesso tratto viene riconosciuto
 * con la stessa espressione e il solo `<` è sostituito da un segnaposto prima della sanitizzazione, poi ripristinato.
 * I tag veri (`<b>…</b>`) sono tolti come prima; ogni uscita del plugin escapa il valore salvato.
 */
final class SubmittedTextSanitizer {

	/**
	 * Carattere dell'area privata Unicode usato come segnaposto: tolto dal testo in ingresso, quindi mai ambiguo.
	 */
	private const MARK = "\u{F8FF}";

	/**
	 * Testo su una riga (come `sanitize_text_field()`).
	 *
	 * @param string $value Testo inviato.
	 * @return string
	 */
	public static function text( string $value ): string {
		return self::restore( sanitize_text_field( self::mask( $value ) ) );
	}

	/**
	 * Testo su più righe (come `sanitize_textarea_field()`).
	 *
	 * @param string $value Testo inviato.
	 * @return string
	 */
	public static function textarea( string $value ): string {
		return self::restore( sanitize_textarea_field( self::mask( $value ) ) );
	}

	/**
	 * @param string $value Testo inviato.
	 * @return string
	 */
	private static function mask( string $value ): string {
		$value = str_replace( self::MARK, '', $value );

		if ( false === strpos( $value, '<' ) ) {
			return $value;
		}

		// Stessa espressione di `wp_pre_kses_less_than()`: un tratto senza `>` non è un tag.
		return (string) preg_replace_callback(
			'%<[^>]*?((?=<)|>|$)%',
			static function ( array $matches ): string {
				return false === strpos( $matches[0], '>' ) ? str_replace( '<', self::MARK, $matches[0] ) : $matches[0];
			},
			$value
		);
	}

	/**
	 * @param string $value Testo sanitizzato con i segnaposto.
	 * @return string
	 */
	private static function restore( string $value ): string {
		return str_replace( self::MARK, '<', $value );
	}
}
