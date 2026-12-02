<?php
/**
 * Lingua salvata con la risposta.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Entries\EntryMeta;

/**
 * ML-004 — ogni risposta registra la lingua del visitatore in `EntryMeta` (proprietario del core, come lo stato), solo
 * quando il sito usa un plugin multilingue. Si scrive prima delle notifiche (priorità 1 di
 * `logicoo_form_after_submission`), così le email la trovano già. Una risposta senza lingua è nella lingua del sito.
 */
final class EntryLocale {

	/**
	 * Proprietario del meta (lo stesso di `Entries\EntryStatus`).
	 */
	public const OWNER = 'logicoo-form';

	/**
	 * Chiave del meta.
	 */
	public const KEY = '_locale';

	/**
	 * Aggancio.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'logicoo_form_after_submission', array( self::class, 'record' ), 1, 1 );
	}

	/**
	 * Salva la lingua della richiesta con una risposta nuova.
	 *
	 * @param int $entry_id Id della risposta (0 con il salvataggio disattivato).
	 * @return void
	 */
	public static function record( $entry_id ): void {
		$entry_id = (int) $entry_id;

		if ( $entry_id <= 0 || ! Backends::is_multilingual() || null !== EntryMeta::get( $entry_id, self::OWNER, self::KEY ) ) {
			return;
		}

		EntryMeta::add( $entry_id, self::OWNER, self::KEY, RequestLocale::current() );
	}

	/**
	 * Risposte mostra la lingua (colonna, filtro, dettaglio): solo con un plugin multilingue e più di una lingua.
	 *
	 * @return bool
	 */
	public static function shown_in_admin(): bool {
		return Backends::is_multilingual() && count( Backends::active()->languages() ) > 1;
	}

	/**
	 * Nome della lingua di una risposta, per Risposte.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return string
	 */
	public static function label_of( int $entry_id ): string {
		return Locale::label( self::of( $entry_id ) );
	}

	/**
	 * Lingua salvata con la risposta, o stringa vuota.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return string
	 */
	public static function stored( int $entry_id ): string {
		return Locale::normalize( (string) EntryMeta::get( $entry_id, self::OWNER, self::KEY ) );
	}

	/**
	 * Lingua della risposta: quella salvata, altrimenti quella del sito.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return string
	 */
	public static function of( int $entry_id ): string {
		$stored = self::stored( $entry_id );

		return '' !== $stored ? $stored : Locale::site();
	}
}
