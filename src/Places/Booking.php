<?php
/**
 * Salvataggio di una risposta con i suoi posti (BK-025, BK-026).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Places;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Punto unico usato da `Submission\SubmissionController` (invio di un visitatore, dentro la sezione serializzata) e da
 * `Entries\EntryWriter::create()` (risposta creata da un addon): se la risposta chiede posti, l'inserimento passa da
 * `Ledger::take()`; altrimenti resta l'inserimento semplice, senza query in più (docs/ARCHITECTURE.md §56.3).
 *
 * Con `disable_storage` nessun posto si prende: i posti vivono nelle righe legate a una risposta salvata (limite
 * dichiarato, segnalato nel builder).
 */
final class Booking {

	/**
	 * Aggancia il rilascio dei posti all'eliminazione delle risposte (singola, in blocco, Autoclean, privacy, form
	 * eliminato: tutte passano da `EntryRepository`).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'logicoo_form_entries_deleted', array( Ledger::class, 'release_entries' ) );
	}

	/**
	 * Inserisce la risposta prendendo i suoi posti.
	 *
	 * @param int                                 $form_id      Id del form.
	 * @param array<string, array<string, mixed>> $fields_by_id Campi del form.
	 * @param array<string, mixed>                $entry_data   Dati raccolti.
	 * @param callable(): int                     $insert       Inserimento della risposta (id, 0 = fallito).
	 * @return array{entry_id: int, message: string} `message` non vuoto = posti finiti o quantità non valida, nessuna
	 *                                              risposta salvata.
	 */
	public static function insert( int $form_id, array $fields_by_id, array $entry_data, callable $insert ): array {
		// Quantità non valida con una scelta che prende posti: nessuna risposta (fallisce chiuso).
		$quantity_error = Demand::quantity_error( $fields_by_id, $entry_data );

		if ( '' !== $quantity_error ) {
			return array(
				'entry_id' => 0,
				'message'  => $quantity_error,
			);
		}

		$slots = Demand::from_entry( $fields_by_id, $entry_data );

		if ( array() === $slots ) {
			return array(
				'entry_id' => (int) $insert(),
				'message'  => '',
			);
		}

		$taken = Ledger::take( $form_id, $slots, $insert );

		return array(
			'entry_id' => $taken['entry_id'],
			'message'  => null === $taken['full'] ? '' : self::full_message( $taken['full'], $taken['remaining'] ),
		);
	}

	/**
	 * Messaggio per chi arriva tardi (BK-025), come istruzione: dice cosa è finito e cosa fare.
	 *
	 * @param array<string, mixed> $slot      Posto che non c'è più.
	 * @param int                  $remaining Posti ancora liberi (meno di quelli chiesti).
	 * @return string
	 */
	public static function full_message( array $slot, int $remaining ): string {
		$label = (string) $slot['label'];
		$date  = (string) $slot['date'];

		if ( $remaining > 0 ) {
			if ( '' === $label ) {
				/* translators: 1: number of places still free, 2: date. */
				return sprintf( _n( 'Only %1$d place is left on %2$s: choose fewer places or another date.', 'Only %1$d places are left on %2$s: choose fewer places or another date.', $remaining, 'logicoo-form' ), $remaining, $date );
			}

			if ( '' === $date ) {
				/* translators: 1: number of places still free, 2: option label. */
				return sprintf( _n( 'Only %1$d place is left for %2$s: choose fewer places or another option.', 'Only %1$d places are left for %2$s: choose fewer places or another option.', $remaining, 'logicoo-form' ), $remaining, $label );
			}

			/* translators: 1: number of places still free, 2: option label, 3: date. */
			return sprintf( _n( 'Only %1$d place is left for %2$s on %3$s: choose fewer places, another option or another date.', 'Only %1$d places are left for %2$s on %3$s: choose fewer places, another option or another date.', $remaining, 'logicoo-form' ), $remaining, $label, $date );
		}

		if ( '' === $label ) {
			/* translators: %s: date. */
			return sprintf( __( 'Sorry, the last places on %s were just taken: choose another date.', 'logicoo-form' ), $date );
		}

		if ( '' === $date ) {
			/* translators: %s: option label. */
			return sprintf( __( 'Sorry, the last places for %s were just taken: choose another option.', 'logicoo-form' ), $label );
		}

		/* translators: 1: option label, 2: date. */
		return sprintf( __( 'Sorry, the last places for %1$s on %2$s were just taken: choose another option or date.', 'logicoo-form' ), $label, $date );
	}
}
