<?php
/**
 * API pubblica dello stato di una risposta (QC-027).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;

/**
 * Stato di una risposta, "in attesa" o "confermata", tenuto dagli addon (docs/ARCHITECTURE.md §48.6).
 * **API stabile dal core 1.6.0** (`ecosystem/CONTRATTO-ADDON.md` §1.1).
 *
 * - Ogni addon tiene il proprio stato per una risposta (`set()`), salvato in `EntryMeta` con l'addon del core e la
 *   chiave `_status:{slug}`: si cancella con la risposta, in ogni percorso.
 * - Lo stato effettivo (`get()`) è `pending` se almeno un addon tiene la risposta in attesa, altrimenti `confirmed`,
 *   anche senza nessuno stato salvato (le risposte salvate prima della 1.6.0 sono confermate).
 * - L'azione `logicoo_form_entry_status_changed( $entry_id, $form_id, $new, $old )` parte solo quando lo stato
 *   effettivo cambia.
 */
final class EntryStatus {

	/**
	 * In attesa (per esempio di un pagamento).
	 *
	 * @var string
	 */
	public const PENDING = 'pending';

	/**
	 * Confermata.
	 *
	 * @var string
	 */
	public const CONFIRMED = 'confirmed';

	/**
	 * "Addon" delle righe di `EntryMeta` scritte da questa classe.
	 *
	 * @var string
	 */
	private const OWNER = 'logicoo-form';

	/**
	 * Prefisso della chiave, seguito dallo slug dell'addon.
	 *
	 * @var string
	 */
	private const PREFIX = '_status:';

	/**
	 * Imposta lo stato tenuto da un addon.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $slug     Slug dell'addon (`/^[a-z0-9-]{1,56}$/`).
	 * @param string $state    `pending` o `confirmed`.
	 * @return bool `false` se la risposta non esiste, lo slug o lo stato non sono validi, o la scrittura fallisce.
	 */
	public static function set( int $entry_id, string $slug, string $state ): bool {
		if ( ! in_array( $state, array( self::PENDING, self::CONFIRMED ), true ) || ! self::valid_slug( $slug ) ) {
			return false;
		}

		$form_id = self::form_id( $entry_id );

		if ( 0 === $form_id ) {
			return false;
		}

		$old = self::get( $entry_id );

		if ( ! EntryMeta::update( $entry_id, self::OWNER, self::PREFIX . $slug, $state ) ) {
			return false;
		}

		self::announce( $entry_id, $form_id, $old );

		return true;
	}

	/**
	 * Toglie lo stato tenuto da un addon (per esempio alla sua disinstallazione): non conta più nello stato effettivo.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $slug     Slug dell'addon.
	 * @return bool `true` se c'era uno stato da togliere.
	 */
	public static function clear( int $entry_id, string $slug ): bool {
		if ( ! self::valid_slug( $slug ) ) {
			return false;
		}

		$form_id = self::form_id( $entry_id );

		if ( 0 === $form_id ) {
			return false;
		}

		$old = self::get( $entry_id );

		if ( 0 === EntryMeta::delete( $entry_id, self::OWNER, self::PREFIX . $slug ) ) {
			return false;
		}

		self::announce( $entry_id, $form_id, $old );

		return true;
	}

	/**
	 * Stato effettivo di una risposta.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return string `pending` o `confirmed`.
	 */
	public static function get( int $entry_id ): string {
		return in_array( self::PENDING, self::states( $entry_id ), true ) ? self::PENDING : self::CONFIRMED;
	}

	/**
	 * Stato tenuto da un addon.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $slug     Slug dell'addon.
	 * @return string|null `null` se l'addon non ha salvato uno stato.
	 */
	public static function get_for( int $entry_id, string $slug ): ?string {
		if ( ! self::valid_slug( $slug ) ) {
			return null;
		}

		return self::states( $entry_id )[ $slug ] ?? null;
	}

	/**
	 * Stati di una risposta per addon.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return array<string, string> Slug => stato, in ordine di slug.
	 */
	public static function states( int $entry_id ): array {
		$states = array();

		foreach ( EntryMeta::get_all( $entry_id, self::OWNER ) as $key => $values ) {
			$key = (string) $key;

			if ( 0 === strpos( $key, self::PREFIX ) && in_array( $values[0], array( self::PENDING, self::CONFIRMED ), true ) ) {
				$states[ substr( $key, strlen( self::PREFIX ) ) ] = $values[0];
			}
		}

		ksort( $states, SORT_STRING );

		return $states;
	}

	/**
	 * Lancia l'azione se lo stato effettivo è cambiato.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param int    $form_id  Id del form.
	 * @param string $old      Stato effettivo prima della scrittura.
	 * @return void
	 */
	private static function announce( int $entry_id, int $form_id, string $old ): void {
		$new = self::get( $entry_id );

		if ( $new !== $old ) {
			/**
			 * Lo stato effettivo di una risposta è cambiato.
			 *
			 * @since 1.6.0
			 *
			 * @param int    $entry_id Id della risposta.
			 * @param int    $form_id  Id del form.
			 * @param string $new      Nuovo stato (`pending` o `confirmed`).
			 * @param string $old      Stato precedente.
			 */
			do_action( 'logicoo_form_entry_status_changed', $entry_id, $form_id, $new, $old );
		}
	}

	/**
	 * @param string $slug Slug dell'addon.
	 * @return bool La chiave `_status:{slug}` resta entro i 64 caratteri di `EntryMeta`.
	 */
	private static function valid_slug( string $slug ): bool {
		return 1 === preg_match( '/^[a-z0-9-]{1,56}$/', $slug );
	}

	/**
	 * @param int $entry_id Id della risposta.
	 * @return int Id del form, 0 se la risposta non esiste.
	 */
	private static function form_id( int $entry_id ): int {
		if ( $entry_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella è interpolato; lettura puntuale della tabella del plugin.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT form_id FROM `{$table}` WHERE id = %d", $entry_id ) );
	}
}
