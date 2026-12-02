<?php
/**
 * Lettura dei testi tradotti.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Un testo di un form in una lingua data (docs/ARCHITECTURE.md §62.1, §62.10): la lingua è sempre esplicita; nella
 * lingua del sito, senza plugin multilingue o senza traduzione si restituisce l'originale. Ogni lettura si memorizza
 * per richiesta (form, lingua, nome). Una traduzione passa dalla stessa ripulitura dell'originale (ML-011): HTML ammesso
 * solo con `wp_kses_post()`; un testo semplice che contiene `<` passa anche lui da `wp_kses_post()`, poi l'uscita lo
 * escapa come sempre.
 */
final class Texts {

	/**
	 * Letture già fatte.
	 *
	 * @var array<string, string>
	 */
	private static $memo = array();

	/**
	 * Testo nella lingua data.
	 *
	 * @param int    $form_id  Id del form.
	 * @param string $name     Nome stabile (`TextInventory`).
	 * @param string $original Testo salvato, nella lingua del sito.
	 * @param string $locale   Lingua di WordPress.
	 * @param string $kind     `TextInventory::LINE`, `AREA` o `HTML`.
	 * @return string
	 */
	public static function get( int $form_id, string $name, string $original, string $locale, string $kind = TextInventory::LINE ): string {
		if ( '' === trim( $original ) || ! Backends::is_multilingual() || Locale::site() === $locale || ! Locale::is_active( $locale ) ) {
			return $original;
		}

		// La composizione (email, PDF, dentro `Locale::run_in()`) a parte: un motore come TranslatePress traduce solo lì.
		$key = $form_id . '|' . $locale . '|' . ( '' !== Locale::composing() ? 'c' : 'p' ) . '|' . $name . '|' . md5( $original );

		if ( ! isset( self::$memo[ $key ] ) ) {
			$translated         = Backends::active()->translate( $form_id, $name, $original, $locale );
			self::$memo[ $key ] = null === $translated || '' === trim( $translated ) ? $original : self::clean( $translated, $kind );
		}

		return self::$memo[ $key ];
	}

	/**
	 * Solo per i test.
	 *
	 * @internal
	 * @return void
	 */
	public static function reset(): void {
		self::$memo = array();
	}

	/**
	 * Ripulitura di una traduzione.
	 *
	 * @param string $text Traduzione.
	 * @param string $kind Tipo di testo.
	 * @return string
	 */
	private static function clean( string $text, string $kind ): string {
		if ( TextInventory::HTML === $kind || false !== strpos( $text, '<' ) ) {
			return wp_kses_post( $text );
		}

		return $text;
	}
}
