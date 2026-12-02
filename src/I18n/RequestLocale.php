<?php
/**
 * Lingua della richiesta.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ML-003 — la pagina che mostra il form scrive la sua lingua in un campo nascosto (`FIELD`); ogni richiesta che parte
 * da lì (invio AJAX e classico, Salva e continua, nonce, posti) la riporta, e il gestore la adotta prima di tutto il
 * resto. La lingua si accetta solo se è attiva sul sito (ML-011); un valore assente o non valido lascia la lingua che
 * WordPress ha già scelto, senza errore.
 */
final class RequestLocale {

	/**
	 * Nome del campo nascosto e del parametro.
	 */
	public const FIELD = 'logicoo_form_locale';

	/**
	 * Lingua adottata in questa richiesta.
	 *
	 * @var string
	 */
	private static $adopted = '';

	/**
	 * Adotta la lingua inviata dalla pagina, letta da `$_POST` o `$_GET`.
	 *
	 * @return void
	 */
	public static function adopt_from_request(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- solo la lingua dei testi, accettata se è una lingua attiva; ogni gestore verifica poi il proprio nonce o la propria firma.
		$raw = '';

		if ( isset( $_POST[ self::FIELD ] ) && is_string( $_POST[ self::FIELD ] ) ) {
			$raw = Locale::normalize( sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) );
		} elseif ( isset( $_GET[ self::FIELD ] ) && is_string( $_GET[ self::FIELD ] ) ) {
			$raw = Locale::normalize( sanitize_text_field( wp_unslash( $_GET[ self::FIELD ] ) ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended

		self::adopt( $raw );
	}

	/**
	 * Adotta una lingua per il resto della richiesta (testi `__()` e motore di traduzione).
	 *
	 * @param string $locale Codice di WordPress.
	 * @return bool La lingua è stata accettata.
	 */
	public static function adopt( string $locale ): bool {
		$locale = Locale::normalize( $locale );

		if ( ! Backends::is_multilingual() || ! Locale::is_active( $locale ) ) {
			return false;
		}

		self::$adopted = $locale;

		if ( determine_locale() !== $locale ) {
			switch_to_locale( $locale );
		} else {
			self::realign();
		}

		Backends::active()->switch_to( $locale );

		return true;
	}

	/**
	 * Fase TEST della traccia ML — `determine_locale()` dà già la lingua giusta perché un plugin (TranslatePress) la
	 * cambia con il filtro `locale` dopo l'avvio, ma il gestore delle traduzioni di WordPress è rimasto sulla lingua di
	 * partenza e cerca le stringhe in quel catalogo: `__()` darebbe l'inglese anche con il `.mo` della lingua caricato
	 * (e `switch_to_locale()` rifiuta una lingua uguale a `determine_locale()`). Si allinea il gestore, come fa
	 * `switch_to_locale()`, e si ricaricano le traduzioni del plugin alla prossima `__()`.
	 *
	 * Si chiama anche dopo ogni `Locale::run_in()`: `restore_previous_locale()` riporta il gestore alla lingua che
	 * WordPress aveva all'avvio, non a quella della richiesta.
	 *
	 * @return void
	 */
	public static function realign(): void {
		$locale = self::current();

		if ( ! class_exists( 'WP_Translation_Controller' ) || ! Backends::is_multilingual() || determine_locale() !== $locale ) {
			return;
		}

		$controller = \WP_Translation_Controller::get_instance();

		if ( $controller->get_locale() === $locale ) {
			return;
		}

		$controller->set_locale( $locale );

		if ( is_textdomain_loaded( 'logicoo-form' ) ) {
			unload_textdomain( 'logicoo-form', true );
		}
	}

	/**
	 * Lingua della richiesta: quella di un `Locale::run_in()` in corso (M4b: form ripreso nella lingua della bozza),
	 * poi quella adottata, altrimenti quella scelta da WordPress se attiva, altrimenti quella del sito.
	 *
	 * @return string
	 */
	public static function current(): string {
		$composing = Locale::composing();

		if ( '' !== $composing ) {
			return $composing;
		}

		if ( '' !== self::$adopted ) {
			return self::$adopted;
		}

		$locale = Locale::normalize( determine_locale() );

		return Locale::is_active( $locale ) ? $locale : Locale::site();
	}

	/**
	 * Lingua adottata da questa richiesta con `adopt()` (vuota se nessuna).
	 *
	 * @return string
	 */
	public static function adopted(): string {
		return self::$adopted;
	}

	/**
	 * Campo nascosto per il form; vuoto senza plugin multilingue (ML-010: pagina invariata).
	 *
	 * @return string
	 */
	public static function hidden_field(): string {
		if ( ! Backends::is_multilingual() ) {
			return '';
		}

		return sprintf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( self::FIELD ), esc_attr( self::current() ) );
	}

	/**
	 * Solo per i test.
	 *
	 * @internal
	 * @return void
	 */
	public static function reset(): void {
		self::$adopted = '';
	}
}
