<?php
/**
 * Ricostruzione dei contatori dei posti (BK-028; docs/ARCHITECTURE.md §56.5).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Places;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Database\PlacesTables;
use LogicooForm\Logging\Logger;

/**
 * I contatori (`logicoo_form_places`) servono solo alla presa atomica; la fonte di verità sono le righe di
 * `logicoo_form_bookings` non rilasciate. `form()` riscrive i contatori di un form da quelle righe, sotto il blocco per
 * form e in una transazione dove le tabelle la reggono, così nessuna presa si perde nel frattempo. Si usa dal pulsante
 * "Recount" del riepilogo in Risposte e da un lavoro giornaliero leggero (solo i form con posti).
 */
final class Recount {

	/**
	 * Evento giornaliero.
	 *
	 * @var string
	 */
	public const HOOK = 'logicoo_form_places_recount';

	/**
	 * Attesa massima del blocco per form, in secondi.
	 *
	 * @var int
	 */
	private const LOCK_TIMEOUT = 10;

	/**
	 * @return void
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run_daily' ) );
		add_action( 'admin_init', array( self::class, 'activate' ) );
	}

	/**
	 * Pianifica l'evento giornaliero se manca (idempotente, come `AutocleanScheduler`).
	 *
	 * @return void
	 */
	public static function activate(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Riallinea i contatori di ogni form che ha posti presi o contatori.
	 *
	 * @return void
	 */
	public static function run_daily(): void {
		global $wpdb;

		if ( ! PlacesTables::exists_cached() ) {
			return;
		}

		$places   = PlacesTables::table_name( PlacesTables::PLACES );
		$bookings = PlacesTables::table_name( PlacesTables::BOOKINGS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nomi interni delle tabelle, nessun valore esterno.
		$form_ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT form_id FROM `{$places}` UNION SELECT form_id FROM `{$bookings}`" ) );

		foreach ( $form_ids as $form_id ) {
			self::form( $form_id );
		}
	}

	/**
	 * Riscrive i contatori di un form dalle prenotazioni non rilasciate.
	 *
	 * @param int $form_id Id del form.
	 * @return bool Falso se il blocco per form non arriva in tempo o il database rifiuta la scrittura.
	 */
	public static function form( int $form_id ): bool {
		global $wpdb;

		if ( $form_id <= 0 ) {
			return false;
		}

		$entries = new EntryRepository();
		$locked  = $entries->acquire_form_lock( $form_id, self::LOCK_TIMEOUT );

		if ( false === $locked ) {
			Logger::warning( sprintf( 'The places of form #%d could not be recounted: the form was busy.', $form_id ) );

			return false;
		}

		$transactional = PlacesTables::transactional();
		$places        = PlacesTables::table_name( PlacesTables::PLACES );
		$bookings      = PlacesTables::table_name( PlacesTables::BOOKINGS );

		try {
			if ( $transactional ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione della ricostruzione.
				$wpdb->query( 'START TRANSACTION' );
			}

			// Prima a zero tutti i contatori del form (le righe restano: niente buchi per una presa in arrivo), poi i
			// totali dalle prenotazioni non rilasciate.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome interno della tabella.
			$reset = $wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = 0 WHERE form_id = %d", $form_id ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nomi interni delle tabelle.
			$fill = $wpdb->query( $wpdb->prepare( "INSERT INTO `{$places}` ( form_id, field_id, option_key, day, taken ) SELECT form_id, field_id, option_key, day, SUM( qty ) FROM `{$bookings}` WHERE form_id = %d AND released_at IS NULL GROUP BY form_id, field_id, option_key, day ON DUPLICATE KEY UPDATE taken = VALUES( taken )", $form_id ) );

			if ( false === $reset || false === $fill ) {
				if ( $transactional ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione della ricostruzione.
					$wpdb->query( 'ROLLBACK' );
				}

				Logger::error( sprintf( 'The places of form #%d could not be recounted because of a database error.', $form_id ) );

				return false;
			}

			if ( $transactional ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione della ricostruzione.
				$wpdb->query( 'COMMIT' );
			}

			return true;
		} finally {
			if ( true === $locked ) {
				$entries->release_form_lock( $form_id );
			}
		}
	}
}
