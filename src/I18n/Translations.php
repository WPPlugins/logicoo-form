<?php
/**
 * API pubblica della traduzione per gli addon.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ML-009 (docs/ARCHITECTURE.md §62.9, `docs/ecosystem/CONTRATTO-ADDON.md` §1.1) — classe congelata dal core 1.11.0.
 *
 * Un addon dichiara i suoi testi con i filtri `logicoo_form_translatable_texts` (per form) e
 * `logicoo_form_translatable_global_texts` (generali); il core li registra presso il plugin di traduzione (WPML,
 * Polylang) insieme a quelli del form o in un gruppo "Global texts". Con i metodi di questa classe l'addon li legge
 * tradotti, conosce la lingua di una risposta e compone email e documenti in quella lingua.
 *
 * Senza un plugin multilingue ogni metodo restituisce il testo originale e la lingua del sito: un addon può chiamarli
 * sempre, senza controlli propri.
 */
final class Translations {

	/**
	 * Tipo dei testi registrati, per form, letto una volta per richiesta.
	 *
	 * @var array<int, array<string, string>>
	 */
	private static $kinds = array();

	/**
	 * Il sito usa un plugin multilingue riconosciuto (WPML, Polylang, TranslatePress).
	 *
	 * @return bool
	 */
	public static function is_multilingual(): bool {
		return Backends::is_multilingual();
	}

	/**
	 * Lingua principale del sito (codice di WordPress, es. `en_US`).
	 *
	 * @return string
	 */
	public static function site_locale(): string {
		return Locale::site();
	}

	/**
	 * Lingua in cui si sta lavorando: quella di un `run_in_locale()` in corso (anche la composizione di una notifica del
	 * core), altrimenti quella della pagina da cui parte la richiesta, altrimenti quella del sito.
	 *
	 * @return string
	 */
	public static function current_locale(): string {
		return RequestLocale::current();
	}

	/**
	 * Lingua di una risposta: quella del visitatore salvata con l'invio, altrimenti (risposte precedenti o sito senza
	 * plugin multilingue) quella del sito.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return string
	 */
	public static function entry_locale( int $entry_id ): string {
		return $entry_id > 0 ? EntryLocale::of( $entry_id ) : Locale::site();
	}

	/**
	 * Esegue `$callback` in una lingua (testi `__()` e plugin di traduzione), poi ripristina sempre quella di prima,
	 * anche dopo un'eccezione. Una lingua vuota o non attiva esegue senza cambiare.
	 *
	 * @param string   $locale   Codice di WordPress.
	 * @param callable $callback Codice da eseguire.
	 * @return mixed Risultato di `$callback`.
	 */
	public static function run_in_locale( string $locale, callable $callback ) {
		return Locale::run_in( Locale::normalize( $locale ), $callback );
	}

	/**
	 * Invia un'email propria dell'addon già composta (testi tradotti, dati del visitatore inseriti): `$send` chiama
	 * `wp_mail()`. Durante l'invio nessun plugin di traduzione la ritraduce né salva le sue righe (dati personali, link
	 * con token) nel proprio dizionario o le manda a un servizio di traduzione automatica, come per le email del core.
	 * Senza un plugin multilingue esegue solo `$send`. Si combina con `run_in_locale()` (in qualunque ordine).
	 *
	 * @param callable $send Invio (`wp_mail()` dentro).
	 * @return mixed Risultato di `$send`.
	 */
	public static function send_mail( callable $send ) {
		return OwnMail::send( $send );
	}

	/**
	 * Testo di un addon legato a un form, nella lingua data (vuota = `current_locale()`); l'originale se non c'è una
	 * traduzione. Una traduzione con HTML passa da `wp_kses_post()`.
	 *
	 * @param int    $form_id  Id del form.
	 * @param string $name     Nome dichiarato nel filtro `logicoo_form_translatable_texts` (`slug:nome`).
	 * @param string $original Testo salvato dall'addon, nella lingua del sito.
	 * @param string $locale   Lingua; vuota = quella in cui si sta lavorando.
	 * @return string
	 */
	public static function text( int $form_id, string $name, string $original, string $locale = '' ): string {
		if ( $form_id <= 0 ) {
			return $original;
		}

		return self::read( $form_id, $name, $original, $locale );
	}

	/**
	 * Testo generale di un addon, nella lingua data (vuota = `current_locale()`); l'originale se non c'è una traduzione.
	 *
	 * @param string $name     Nome dichiarato nel filtro `logicoo_form_translatable_global_texts` (`slug:nome`).
	 * @param string $original Testo salvato dall'addon, nella lingua del sito.
	 * @param string $locale   Lingua; vuota = quella in cui si sta lavorando.
	 * @return string
	 */
	public static function global_text( string $name, string $original, string $locale = '' ): string {
		return self::read( StringRegistry::GLOBAL_ID, $name, $original, $locale );
	}

	/**
	 * Registra di nuovo i testi di un form, se sono cambiati: da chiamare dopo che l'addon ha salvato testi suoi fuori dal
	 * salvataggio del form (i meta del form con il prefisso `_logicoo_form_` lo fanno già da soli).
	 *
	 * @param int $form_id Id del form.
	 * @return void
	 */
	public static function sync_form( int $form_id ): void {
		if ( $form_id > 0 ) {
			StringRegistry::sync( $form_id );
		}
	}

	/**
	 * Registra di nuovo i testi generali degli addon, se sono cambiati: da chiamare dopo che l'addon ha salvato le sue
	 * impostazioni.
	 *
	 * @return void
	 */
	public static function sync_global(): void {
		StringRegistry::sync_global();
	}

	/**
	 * Lettura comune.
	 *
	 * @param int    $form_id  Id del form, `StringRegistry::GLOBAL_ID` per i testi generali.
	 * @param string $name     Nome dato dall'addon.
	 * @param string $original Testo originale.
	 * @param string $locale   Lingua (vuota = quella corrente).
	 * @return string
	 */
	private static function read( int $form_id, string $name, string $original, string $locale ): string {
		if ( ! Backends::is_multilingual() || 1 !== preg_match( '/^[a-z0-9_-]+:[a-z0-9_:-]+$/', $name ) ) {
			return $original;
		}

		$key    = TextInventory::addon_key( $name );
		$locale = '' !== $locale ? Locale::normalize( $locale ) : RequestLocale::current();

		if ( ! isset( self::$kinds[ $form_id ] ) ) {
			self::$kinds[ $form_id ] = array_map(
				static function ( array $row ): string {
					return $row['kind'];
				},
				StringRegistry::stored_index( $form_id )
			);
		}

		return Texts::get( $form_id, $key, $original, $locale, self::$kinds[ $form_id ][ $key ] ?? TextInventory::LINE );
	}

	/**
	 * Solo per i test.
	 *
	 * @internal
	 * @return void
	 */
	public static function reset(): void {
		self::$kinds = array();
	}
}
