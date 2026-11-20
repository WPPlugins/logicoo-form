<?php
/**
 * Posti di una risposta annullata o ripristinata (BK-026, BK-033).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Places;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\PlacesTables;
use LogicooForm\Form\FormRepository;
use LogicooForm\Validation\Rules\DateCalendarRules;
use LogicooForm\Validation\Rules\DateFormatSupport;

/**
 * Rilascio e ripresa dei posti di una risposta che resta salvata (docs/ARCHITECTURE.md §56.5).
 *
 * - `release()`: ogni riga di `bookings` non rilasciata riceve `released_at` e il suo contatore scende. Ogni riga si
 *   "reclama" con un `UPDATE … WHERE released_at IS NULL`: due annullamenti contemporanei non abbassano il contatore
 *   due volte, anche senza transazioni.
 * - `retake()`: per ogni riga rilasciata, nell'ordine fisso dei posti, la riga si reclama (`released_at` a `NULL`) e
 *   il contatore sale con lo stesso `UPDATE` condizionato della presa, con la capienza **di oggi** del form. Se un posto
 *   manca, tutto torna com'era (transazione o compensazione) e il messaggio dice quale.
 *
 * Le righe delle prenotazioni restano la fonte di verità: `Recount` conta solo quelle non rilasciate.
 */
final class EntryPlaces {

	/**
	 * Rilascia i posti di una risposta.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return int Righe rilasciate.
	 */
	public static function release( int $entry_id ): int {
		global $wpdb;

		if ( $entry_id <= 0 || ! PlacesTables::exists_cached() ) {
			return 0;
		}

		$bookings = PlacesTables::table_name( PlacesTables::BOOKINGS );
		$places   = PlacesTables::table_name( PlacesTables::PLACES );
		$released = 0;

		foreach ( self::rows( $entry_id, false ) as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- riga della prenotazione, nome interno della tabella.
			$claimed = $wpdb->query( $wpdb->prepare( "UPDATE `{$bookings}` SET released_at = %s WHERE id = %d AND released_at IS NULL", gmdate( 'Y-m-d H:i:s' ), (int) $row->id ) );

			if ( 1 !== $claimed ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- contatore dei posti, nome interno della tabella.
			$wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = GREATEST( CAST( taken AS SIGNED ) - %d, 0 ) WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s", (int) $row->qty, (int) $row->form_id, (string) $row->field_id, (string) $row->option_key, (string) $row->day ) );
			++$released;
		}

		return $released;
	}

	/**
	 * Riprende i posti rilasciati di una risposta.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return string Vuoto se i posti sono stati ripresi (o non ce n'erano), altrimenti il messaggio per il gestore.
	 */
	public static function retake( int $entry_id ): string {
		global $wpdb;

		if ( $entry_id <= 0 || ! PlacesTables::exists_cached() ) {
			return '';
		}

		$rows = self::rows( $entry_id, true );

		if ( array() === $rows ) {
			return '';
		}

		$form_id = (int) $rows[0]->form_id;
		$fields  = ( new FormRepository() )->fields_by_id( $form_id );
		$slots   = array();

		foreach ( $rows as $row ) {
			$slots[] = self::slot( $row, $fields );
		}

		usort(
			$slots,
			static function ( array $a, array $b ): int {
				return strcmp( $a['field_id'] . '|' . $a['option_key'] . '|' . $a['day'], $b['field_id'] . '|' . $b['option_key'] . '|' . $b['day'] );
			}
		);

		$transactional = PlacesTables::transactional();
		$bookings      = PlacesTables::table_name( PlacesTables::BOOKINGS );
		$places        = PlacesTables::table_name( PlacesTables::PLACES );
		$done          = array();

		foreach ( $slots as $slot ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- contatore dei posti, nome interno della tabella.
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$places}` ( form_id, field_id, option_key, day, taken ) VALUES ( %d, %s, %s, %s, 0 )", $form_id, $slot['field_id'], $slot['option_key'], $slot['day'] ) );
		}

		if ( $transactional ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione della ripresa dei posti.
			$wpdb->query( 'START TRANSACTION' );
		}

		foreach ( $slots as $slot ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- riga della prenotazione, nome interno della tabella.
			$claimed = $wpdb->query( $wpdb->prepare( "UPDATE `{$bookings}` SET released_at = NULL WHERE id = %d AND released_at IS NOT NULL", $slot['id'] ) );

			if ( 1 !== $claimed ) {
				// Già ripresa da un'altra richiesta: niente da contare.
				continue;
			}

			if ( null === $slot['capacity'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- contatore dei posti, nome interno della tabella.
				$changed = $wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = taken + %d WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s", $slot['qty'], $form_id, $slot['field_id'], $slot['option_key'], $slot['day'] ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- presa condizionata, nome interno della tabella.
				$changed = $wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = taken + %d WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s AND taken + %d <= %d", $slot['qty'], $form_id, $slot['field_id'], $slot['option_key'], $slot['day'], $slot['qty'], $slot['capacity'] ) );
			}

			if ( 1 !== $changed ) {
				$remaining = false === $changed ? 0 : Ledger::remaining( $form_id, $slot );
				self::undo( $transactional, $form_id, $done, $slot );

				return self::full_message( $slot, $remaining );
			}

			$done[] = $slot;
		}

		if ( $transactional ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione della ripresa dei posti.
			$wpdb->query( 'COMMIT' );
		}

		return '';
	}

	/**
	 * Righe delle prenotazioni di una risposta.
	 *
	 * @param int  $entry_id Id della risposta.
	 * @param bool $released Righe rilasciate (`true`) o in uso (`false`).
	 * @return array<int, object>
	 */
	private static function rows( int $entry_id, bool $released ): array {
		global $wpdb;

		$bookings = PlacesTables::table_name( PlacesTables::BOOKINGS );
		$where    = $released ? 'released_at IS NOT NULL' : 'released_at IS NULL';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome interno della tabella e condizione fissa.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, form_id, field_id, option_key, day, qty FROM `{$bookings}` WHERE entry_id = %d AND {$where} ORDER BY id", $entry_id ) );
	}

	/**
	 * Posto di una riga, con la capienza di oggi del form.
	 *
	 * @param object                              $row    Riga di `bookings`.
	 * @param array<string, array<string, mixed>> $fields Campi del form.
	 * @return array{id: int, field_id: string, option_key: string, day: string, qty: int, capacity: int|null, label: string, date: string}
	 */
	private static function slot( $row, array $fields ): array {
		$field_id   = (string) $row->field_id;
		$option_key = (string) $row->option_key;
		$field      = is_array( $fields[ $field_id ] ?? null ) ? $fields[ $field_id ] : array();
		$capacity   = null;
		$label      = '';
		$date_field = $field;

		if ( '' === $option_key ) {
			$day_places = array() === $field ? '' : PlaceSettings::day_places( $field );
			$capacity   = '' === $day_places ? null : (int) $day_places;
		} else {
			// Etichetta di un'opzione rinominata o tolta: posto senza limite (nessuna capienza da rispettare).
			$label    = __( 'Removed option', 'logicoo-form' );
			$settings = array() === $field ? null : PlaceSettings::read( $field );

			foreach ( array_values( is_array( $field['options'] ?? null ) ? $field['options'] : array() ) as $index => $option ) {
				$text = is_array( $option ) ? (string) ( $option['label'] ?? '' ) : (string) $option;

				if ( PlaceSettings::option_key( $text ) === $option_key ) {
					$label    = $text;
					$value    = null !== $settings && $settings['enabled'] ? ( $settings['options'][ $index ] ?? '' ) : '';
					$capacity = '' === $value ? null : (int) $value;
					break;
				}
			}

			$date_field = null !== $settings && is_array( $fields[ $settings['date_field'] ] ?? null ) ? $fields[ $settings['date_field'] ] : array();
		}

		$day = (string) $row->day;

		return array(
			'id'         => (int) $row->id,
			'field_id'   => $field_id,
			'option_key' => $option_key,
			'day'        => $day,
			'qty'        => (int) $row->qty,
			'capacity'   => $capacity,
			'label'      => $label,
			'date'       => PlacesTables::NO_DAY === $day ? '' : DateCalendarRules::display( $day, DateFormatSupport::normalize( (string) ( $date_field['date_format'] ?? '' ) ) ),
		);
	}

	/**
	 * Annulla una ripresa: `ROLLBACK`, oppure (senza transazioni) contatori giù e righe di nuovo rilasciate.
	 *
	 * @param bool                             $transactional Transazione aperta.
	 * @param int                              $form_id       Id del form.
	 * @param array<int, array<string, mixed>> $done          Posti già ripresi.
	 * @param array<string, mixed>             $failed        Posto mancante (la sua riga è già stata reclamata).
	 * @return void
	 */
	private static function undo( bool $transactional, int $form_id, array $done, array $failed ): void {
		global $wpdb;

		if ( $transactional ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione della ripresa dei posti.
			$wpdb->query( 'ROLLBACK' );

			return;
		}

		$bookings = PlacesTables::table_name( PlacesTables::BOOKINGS );
		$places   = PlacesTables::table_name( PlacesTables::PLACES );
		$now      = gmdate( 'Y-m-d H:i:s' );

		foreach ( $done as $slot ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- compensazione, nome interno della tabella.
			$wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = GREATEST( CAST( taken AS SIGNED ) - %d, 0 ) WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s", $slot['qty'], $form_id, $slot['field_id'], $slot['option_key'], $slot['day'] ) );
		}

		foreach ( array_merge( $done, array( $failed ) ) as $slot ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- compensazione, nome interno della tabella.
			$wpdb->query( $wpdb->prepare( "UPDATE `{$bookings}` SET released_at = %s WHERE id = %d", $now, $slot['id'] ) );
		}
	}

	/**
	 * Messaggio per il gestore quando un posto non c'è più (BK-033).
	 *
	 * @param array<string, mixed> $slot      Posto mancante.
	 * @param int                  $remaining Posti ancora liberi.
	 * @return string
	 */
	private static function full_message( array $slot, int $remaining ): string {
		$what = '' === $slot['label'] ? (string) $slot['date'] : ( '' === $slot['date'] ? (string) $slot['label'] : sprintf(
			/* translators: 1: option label, 2: date. */
			__( '%1$s on %2$s', 'logicoo-form' ),
			$slot['label'],
			$slot['date']
		) );

		return sprintf(
			/* translators: 1: option and/or date, 2: places needed, 3: places still free. */
			__( 'This entry cannot be restored: not enough free places for %1$s (needed: %2$d, free: %3$d). Free some places or raise the limit, then try again.', 'logicoo-form' ),
			$what,
			(int) $slot['qty'],
			$remaining
		);
	}
}
