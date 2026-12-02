<?php
/**
 * Lingue: forma, nome e codice eseguito in una lingua data.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Funzioni comuni della traccia ML (docs/ARCHITECTURE.md §62.5, §62.7).
 */
final class Locale {

	/**
	 * Forma di un codice di WordPress: `fr`, `fr_FR`, `de_DE_formal`, `pt_PT_ao90`.
	 */
	private const PATTERN = '/^[a-z]{2,3}(?:_[A-Z]{2})?(?:_[a-z0-9]{1,12})?$/';

	/**
	 * Lingue di `run_in()` in corso, la più interna in fondo.
	 *
	 * @var string[]
	 */
	private static $stack = array();

	/**
	 * Un codice di WordPress ben formato, o stringa vuota.
	 *
	 * @param mixed $raw Valore grezzo.
	 * @return string
	 */
	public static function normalize( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}

		$raw = trim( str_replace( '-', '_', $raw ) );

		// `fr-fr` di un browser o di un attributo `lang`: lingua minuscola, paese maiuscolo.
		$parts = explode( '_', $raw );

		if ( isset( $parts[1] ) && 2 === strlen( $parts[1] ) ) {
			$parts[1] = strtoupper( $parts[1] );
		}

		$parts[0] = strtolower( $parts[0] );
		$locale   = implode( '_', $parts );

		return 1 === preg_match( self::PATTERN, $locale ) ? $locale : '';
	}

	/**
	 * La lingua è una delle lingue attive del sito.
	 *
	 * @param string $locale Codice.
	 * @return bool
	 */
	public static function is_active( string $locale ): bool {
		return '' !== $locale && array_key_exists( $locale, Backends::active()->languages() );
	}

	/**
	 * Lingua principale del sito.
	 *
	 * @return string
	 */
	public static function site(): string {
		return Backends::active()->site_locale();
	}

	/**
	 * Nome da mostrare per una lingua (quello del plugin multilingue, altrimenti il codice).
	 *
	 * @param string $locale Codice.
	 * @return string
	 */
	public static function label( string $locale ): string {
		$languages = Backends::active()->languages();

		return isset( $languages[ $locale ] ) && '' !== $languages[ $locale ] ? $languages[ $locale ] : $locale;
	}

	/**
	 * Esegue `$callback` nella lingua data: testi `__()` (`switch_to_locale()`) e motore di traduzione, poi ripristina
	 * sempre, anche dopo un'eccezione e con chiamate annidate. Una lingua vuota o non attiva esegue senza cambiare.
	 *
	 * @param string   $locale   Codice di WordPress.
	 * @param callable $callback Codice da eseguire.
	 * @return mixed Risultato di `$callback`.
	 */
	public static function run_in( string $locale, callable $callback ) {
		if ( ! Backends::is_multilingual() || ! self::is_active( $locale ) ) {
			return $callback();
		}

		$backend = Backends::active();

		// M6 — già in quella lingua, scelta da un `run_in()` più esterno o adottata dalla richiesta (che ha già portato il
		// motore lì): nessun cambio, solo la lingua in composizione per chi la legge. Negli altri casi il motore si porta
		// comunque nella lingua chiesta: con WPML la sua lingua nel pannello può differire da quella di WordPress.
		if ( self::composing() === $locale || RequestLocale::adopted() === $locale ) {
			self::$stack[] = $locale;

			try {
				return $callback();
			} finally {
				array_pop( self::$stack );
			}
		}

		$switched = determine_locale() !== $locale && switch_to_locale( $locale );

		$backend->switch_to( $locale );
		self::$stack[] = $locale;

		try {
			return $callback();
		} finally {
			array_pop( self::$stack );
			$backend->restore();

			if ( $switched ) {
				restore_previous_locale();
				// Fase TEST — WordPress torna alla lingua dell'avvio; la richiesta può essere in un'altra (TranslatePress).
				RequestLocale::realign();
			}
		}
	}

	/**
	 * ML-006 (M4) — lingua del `run_in()` più interno in corso, vuota fuori da `run_in()`. Il PDF la usa per etichette e
	 * testi tradotti solo quando una notifica lo compone in una lingua scelta; fuori (download dall'amministrazione)
	 * resta com'è.
	 *
	 * @return string
	 */
	public static function composing(): string {
		return array() !== self::$stack ? (string) end( self::$stack ) : '';
	}
}
