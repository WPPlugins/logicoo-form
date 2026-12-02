<?php
/**
 * Adattatore per TranslatePress.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n\Backend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TranslatePress traduce l'HTML della pagina (ML-007): qui servono solo le lingue attive, lette dalle sue
 * impostazioni (`trp_settings`), e la lingua corrente (globale `$TRP_LANGUAGE`).
 */
final class TranslatePressBackend implements LanguageBackend {

	/**
	 * Lingue messe da parte dai `switch_to()` annidati.
	 *
	 * @var array<int, mixed>
	 */
	private $stack = array();

	/**
	 * TranslatePress è attivo.
	 *
	 * @return bool
	 */
	public static function detected(): bool {
		return class_exists( 'TRP_Translate_Press' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'translatepress';
	}

	/**
	 * {@inheritDoc}
	 */
	public function site_locale(): string {
		$settings = $this->settings();
		$locale   = (string) ( $settings['default-language'] ?? '' );

		return '' !== $locale ? $locale : ( new NoBackend() )->site_locale();
	}

	/**
	 * {@inheritDoc}
	 */
	public function languages(): array {
		$settings = $this->settings();
		$result   = array();

		foreach ( (array) ( $settings['translation-languages'] ?? array() ) as $locale ) {
			if ( is_string( $locale ) && '' !== $locale ) {
				$result[ $locale ] = $locale;
			}
		}

		if ( array() === $result ) {
			return array( $this->site_locale() => $this->site_locale() );
		}

		if ( function_exists( 'wp_get_available_translations' ) ) {
			$available = wp_get_available_translations();

			foreach ( array_keys( $result ) as $locale ) {
				if ( isset( $available[ $locale ]['native_name'] ) ) {
					$result[ $locale ] = (string) $available[ $locale ]['native_name'];
				}
			}
		}

		return $result;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $locale Codice di WordPress, già tra le lingue attive.
	 */
	public function switch_to( string $locale ): void {
		global $TRP_LANGUAGE; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- globale di TranslatePress.

		$this->stack[] = array( $TRP_LANGUAGE ?? null ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- vedi sopra.
		$TRP_LANGUAGE  = $locale; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- variabile globale di TranslatePress; ripristinata in restore().
	}

	/**
	 * {@inheritDoc}
	 */
	public function restore(): void {
		global $TRP_LANGUAGE; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- globale di TranslatePress.

		$previous = array_pop( $this->stack );

		if ( is_array( $previous ) ) {
			$TRP_LANGUAGE = $previous[0]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- variabile globale di TranslatePress; valore precedente.
		}
	}

	/**
	 * Impostazioni di TranslatePress.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings = get_option( 'trp_settings', array() );

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int                                                             $form_id Id del form.
	 * @param string                                                          $title   Titolo del form.
	 * @param array<string, array{text: string, kind: string, label: string}> $strings Inventario.
	 */
	public function register_form( int $form_id, string $title, array $strings ): void {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $form_id Id del form.
	 */
	public function unregister_form( int $form_id ): void {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int    $form_id  Id del form.
	 * @param string $name     Nome stabile.
	 * @param string $original Testo originale.
	 * @param string $locale   Lingua.
	 */
	public function translate( int $form_id, string $name, string $original, string $locale ): ?string {
		unset( $form_id, $name );

		// Nella pagina traduce TranslatePress stesso (tutto l'HTML): qui solo per comporre email, PDF o un form ripreso in
		// un'altra lingua (dentro `Locale::run_in()`), e solo con la funzione pubblica di TranslatePress.
		if ( '' === \LogicooForm\I18n\Locale::composing() || ! function_exists( 'trp_translate' ) ) {
			return null;
		}

		// Un testo fatto solo di segnaposto e tag (`{all_fields}`) non è da tradurre: non entra nel dizionario.
		if ( 1 !== preg_match( '/\p{L}/u', (string) preg_replace( '/\{[^{}]*\}/', '', wp_strip_all_tags( $original ) ) ) ) {
			return null;
		}

		global $TRP_LANGUAGE_COPY; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- globale di TranslatePress.

		// In una richiesta AJAX TranslatePress riporta la lingua a quella della pagina di provenienza
		// (`trp_before_translate_content`); `trp_reset_language()` la rimette a quella chiesta, come fa `trp_switch_language()`.
		$copy              = $TRP_LANGUAGE_COPY ?? null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- vedi sopra.
		$TRP_LANGUAGE_COPY = $locale; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- variabile globale di TranslatePress; ripristinata subito dopo.
		$reset             = function_exists( 'trp_reset_language' );

		if ( $reset ) {
			add_filter( 'trp_before_translate_content', 'trp_reset_language', 99999999 );
		}

		// I segnaposto (`{name}`, `{all_fields}`) non si traducono e non entrano nel dizionario: TranslatePress salta gli
		// elementi con `data-no-translation`, tolti subito dopo.
		$prepared = (string) preg_replace( '/\{[^{}]*\}/', '<span data-no-translation>$0</span>', $original );

		try {
			$translated = trp_translate( $prepared, $locale, false );
		} finally {
			if ( $reset ) {
				remove_filter( 'trp_before_translate_content', 'trp_reset_language', 99999999 );
			}

			$TRP_LANGUAGE_COPY = $copy; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- variabile globale di TranslatePress; valore precedente.
		}

		$translated = is_string( $translated ) ? self::strip_markers( (string) preg_replace( '/<span data-no-translation(?:="[^"]*")?>(\{[^{}]*\})<\/span>/', '$1', $translated ) ) : '';

		return '' !== trim( $translated ) && $translated !== $original ? $translated : null;
	}

	/**
	 * Le email del core sono composte nella lingua giusta, con i testi dell'amministratore già tradotti
	 * (`I18n\OwnMail`). TranslatePress traduce ogni email inviata dal frontend e salva nel suo dizionario le righe che
	 * non conosce, dati del visitatore e link con token compresi (e con la traduzione automatica le invia a un servizio
	 * esterno). Durante un invio del core:
	 * - composta nella lingua del sito: TranslatePress non la traduce (`trp_stop_translating_page`);
	 * - in un'altra lingua: TranslatePress risolve i suoi marcatori delle stringhe `__()` (la traduzione delle stringhe
	 *   arriva solo lì, anche quella corretta nel suo editor) ma non salva nulla (`trp_allow_string_saving`) e non usa la
	 *   traduzione automatica (`trp_machine_translator_is_available`);
	 * - dopo TranslatePress, i marcatori rimasti si tolgono.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_filter( 'trp_stop_translating_page', array( self::class, 'stop_translating' ), 10, 2 );
		add_filter( 'trp_allow_string_saving', array( self::class, 'allow_saving' ), 10, 1 );
		add_filter( 'trp_machine_translator_is_available', array( self::class, 'allow_saving' ), 10, 1 );
		add_filter( 'wp_mail', array( self::class, 'clean_own_mail' ), 2 );
	}

	/**
	 * Filtro `trp_stop_translating_page`: un'email del core composta nella lingua del sito non si traduce.
	 *
	 * @param mixed $stop   Valore ricevuto.
	 * @param mixed $output Contenuto.
	 * @return mixed
	 */
	public static function stop_translating( $stop, $output = '' ) {
		unset( $output );

		if ( ! \LogicooForm\I18n\OwnMail::active() ) {
			return $stop;
		}

		$composing = \LogicooForm\I18n\Locale::composing();

		return '' === $composing || \LogicooForm\I18n\Locale::site() === $composing ? true : $stop;
	}

	/**
	 * Filtri `trp_allow_string_saving` e `trp_machine_translator_is_available`: falsi durante un invio del core.
	 *
	 * @param mixed $allowed Valore ricevuto.
	 * @return mixed
	 */
	public static function allow_saving( $allowed ) {
		return \LogicooForm\I18n\OwnMail::active() ? false : $allowed;
	}

	/**
	 * Filtro `wp_mail` (dopo TranslatePress): toglie dall'email del core i marcatori che TranslatePress aggiunge alle
	 * stringhe durante una richiesta del frontend, se sono rimasti (per esempio con la traduzione fermata).
	 *
	 * @param mixed $args Argomenti di `wp_mail()`.
	 * @return mixed
	 */
	public static function clean_own_mail( $args ) {
		if ( ! \LogicooForm\I18n\OwnMail::active() || ! is_array( $args ) ) {
			return $args;
		}

		foreach ( array( 'subject', 'message' ) as $key ) {
			if ( isset( $args[ $key ] ) && is_string( $args[ $key ] ) ) {
				$args[ $key ] = self::strip_markers( $args[ $key ] );
			}
		}

		return $args;
	}

	/**
	 * Marcatori di TranslatePress tolti (funzione pubblica del plugin, se c'è).
	 *
	 * @param string $text Testo.
	 * @return string
	 */
	private static function strip_markers( string $text ): string {
		if ( false === strpos( $text, '#!trp' ) || ! class_exists( 'TRP_Gettext_Manager' ) || ! is_callable( array( 'TRP_Gettext_Manager', 'strip_gettext_tags' ) ) ) {
			return $text;
		}

		return (string) \TRP_Gettext_Manager::strip_gettext_tags( $text );
	}
}
