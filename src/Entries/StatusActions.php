<?php
/**
 * Conferma, annullamento e ripristino di una risposta da parte del gestore (BK-030…BK-033).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;
use LogicooForm\Database\EntryRepository;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Places\EntryPlaces;
use WP_Error;

/**
 * Punto unico (interno) dei cambi di stato del gestore e della scadenza delle attese (docs/ARCHITECTURE.md §56.5,
 * §56.6): tiene insieme la scelta salvata in `EntryStatus` e i posti della risposta.
 *
 * - **Annulla**: posti rilasciati, poi stato `cancelled`. Una risposta già annullata non cambia.
 * - **Ripristina** (BK-033): posti ripresi con la capienza di oggi; se mancano, nessun cambio e un messaggio. Poi la
 *   scelta del gestore si toglie: lo stato torna quello degli addon (in attesa o confermato).
 * - **Conferma**: da annullata passa prima dal ripristino; poi stato `confirmed`, che vince su un'attesa degli addon.
 *
 * Solo per i form con "Track the status of entries" (BK-031). I controlli di capability e nonce stanno nei chiamanti
 * (pagina Risposte). Le azioni sulla stessa risposta passano dal blocco per form, quando il database lo dà.
 */
final class StatusActions {

	/**
	 * Attesa massima del blocco per form, in secondi.
	 *
	 * @var int
	 */
	private const LOCK_TIMEOUT = 10;

	/**
	 * Il form tiene gli stati delle risposte?
	 *
	 * @param int $form_id Id del form.
	 * @return bool
	 */
	public static function tracking( int $form_id ): bool {
		return $form_id > 0 && '1' === (string) ( new FormSettingsRepository() )->get( $form_id, 'track_status' );
	}

	/**
	 * Conferma una risposta.
	 *
	 * @param int $entry_id Id della risposta.
	 * @param int $user_id  Utente che conferma.
	 * @return true|WP_Error
	 */
	public static function confirm( int $entry_id, int $user_id ) {
		return self::locked(
			$entry_id,
			static function () use ( $entry_id, $user_id ) {
				$was_cancelled = EntryStatus::CANCELLED === EntryStatus::get( $entry_id );

				if ( $was_cancelled ) {
					$message = EntryPlaces::retake( $entry_id );

					if ( '' !== $message ) {
						return new WP_Error( 'logicoo_form_places_full', $message );
					}
				}

				if ( EntryStatus::CONFIRMED === EntryStatus::manual( $entry_id ) || EntryStatus::set_manual( $entry_id, EntryStatus::CONFIRMED, 'manual', $user_id ) ) {
					return true;
				}

				if ( $was_cancelled ) {
					// Lo stato non si è scritto: la risposta resta annullata, senza posti.
					EntryPlaces::release( $entry_id );
				}

				return self::write_error();
			}
		);
	}

	/**
	 * Annulla una risposta e ne libera i posti.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param int    $user_id  Utente che annulla (0 = sistema).
	 * @param string $cause    `manual` o `expired`.
	 * @return true|WP_Error
	 */
	public static function cancel( int $entry_id, int $user_id, string $cause = 'manual' ) {
		return self::locked(
			$entry_id,
			static function () use ( $entry_id, $user_id, $cause ) {
				if ( EntryStatus::CANCELLED === EntryStatus::get( $entry_id ) ) {
					return true;
				}

				EntryPlaces::release( $entry_id );

				if ( EntryStatus::set_manual( $entry_id, EntryStatus::CANCELLED, 'expired' === $cause ? 'expired' : 'manual', $user_id ) ) {
					return true;
				}

				// Lo stato non si è scritto: i posti tornano alla risposta, che resta com'era.
				EntryPlaces::retake( $entry_id );

				return self::write_error();
			}
		);
	}

	/**
	 * Ripristina una risposta annullata, se i posti ci sono ancora.
	 *
	 * @param int $entry_id Id della risposta.
	 * @param int $user_id  Utente che ripristina.
	 * @return true|WP_Error
	 */
	public static function restore( int $entry_id, int $user_id ) {
		return self::locked(
			$entry_id,
			static function () use ( $entry_id, $user_id ) {
				if ( EntryStatus::CANCELLED !== EntryStatus::get( $entry_id ) ) {
					return true;
				}

				$message = EntryPlaces::retake( $entry_id );

				if ( '' !== $message ) {
					return new WP_Error( 'logicoo_form_places_full', $message );
				}

				if ( EntryStatus::set_manual( $entry_id, null, 'manual', $user_id ) ) {
					return true;
				}

				EntryPlaces::release( $entry_id );

				return self::write_error();
			}
		);
	}

	/**
	 * Esegue un cambio sotto il blocco del form della risposta.
	 *
	 * @param int                         $entry_id Id della risposta.
	 * @param callable(): (true|WP_Error) $change   Cambio.
	 * @return true|WP_Error
	 */
	private static function locked( int $entry_id, callable $change ) {
		$form_id = self::form_id( $entry_id );

		if ( 0 === $form_id ) {
			return new WP_Error( 'logicoo_form_entry_not_found', __( 'This entry no longer exists.', 'logicoo-form' ) );
		}

		if ( ! self::tracking( $form_id ) ) {
			return new WP_Error( 'logicoo_form_status_off', __( 'This form does not track the status of entries. Turn on "Track the status of entries" in the form settings first.', 'logicoo-form' ) );
		}

		$entries = new EntryRepository();
		$locked  = $entries->acquire_form_lock( $form_id, self::LOCK_TIMEOUT );

		if ( false === $locked ) {
			return new WP_Error( 'logicoo_form_busy', __( 'The form is busy saving other entries. Try again in a moment.', 'logicoo-form' ) );
		}

		try {
			return $change();
		} finally {
			if ( true === $locked ) {
				$entries->release_form_lock( $form_id );
			}
		}
	}

	/**
	 * @return WP_Error
	 */
	private static function write_error(): WP_Error {
		return new WP_Error( 'logicoo_form_status_not_saved', __( 'The status could not be saved. Try again; if it happens again, check the plugin log.', 'logicoo-form' ) );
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
