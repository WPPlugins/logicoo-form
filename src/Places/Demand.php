<?php
/**
 * Posti chiesti da una risposta (BK-020…BK-023, BK-029).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Places;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\PlacesTables;
use LogicooForm\Validation\Rules\DateCalendarRules;
use LogicooForm\Validation\Rules\DateFormatSupport;

/**
 * Calcola, dai dati già validati e raccolti di un invio, i posti che la risposta prende (docs/ARCHITECTURE.md §56.3
 * punto 2). Un posto è `{field_id, option_key, day, qty, capacity}`:
 *
 * - per ogni campo a scelta con "Limited places" e un valore: ogni opzione scelta × ogni giorno × la quantità. Anche
 *   le opzioni senza limite si registrano (capienza `null`): se il gestore aggiunge un limite dopo, i posti già presi
 *   contano (BK-028);
 * - giorni: quelli del campo Data collegato (una data, oppure ogni notte o giorno dell'intervallo, BK-021); senza
 *   campo collegato o senza data, un posto senza giorno (`PlacesTables::NO_DAY`);
 * - quantità: il valore del campo Quantità collegato (BK-023, intero ≥ 1 controllato da `quantity_error()` prima della
 *   presa), altrimenti 1;
 * - posti della data (BK-022): per ogni campo Data con `day_places` e un valore, un posto per giorno con
 *   `option_key` vuoto e la quantità più alta dei campi a scelta collegati a quella data (1 se nessuno ne ha una).
 *
 * Solo i campi di primo livello: un campo con posti dentro un gruppo ripetibile non prende posti (limite dichiarato).
 * I campi nascosti da una condizione non sono nei dati raccolti, quindi non prendono posti (BK-029).
 */
final class Demand {

	/**
	 * Giorni massimi di un intervallo considerati (oltre, la validazione del campo ha già rifiutato).
	 *
	 * @var int
	 */
	private const MAX_RANGE_DAYS = 366;

	/**
	 * @param array<string, array<string, mixed>> $fields_by_id Campi del form.
	 * @param array<string, mixed>                $entry_data   Dati raccolti dell'invio.
	 * @return array<int, array{field_id: string, option_key: string, day: string, qty: int, capacity: int|null, label: string, date: string}>
	 *         In ordine di chiave del posto (stesso ordine dei blocchi per ogni invio: nessun deadlock fra due prese).
	 */
	public static function from_entry( array $fields_by_id, array $entry_data ): array {
		$slots      = array();
		$day_demand = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			$field_id = (string) $field_id;
			$settings = PlaceSettings::read( $field );

			if ( ! $settings['enabled'] || ! isset( $entry_data[ $field_id ] ) ) {
				continue;
			}

			$chosen = array_values( array_filter( array_map( 'strval', (array) $entry_data[ $field_id ] ), 'strlen' ) );

			if ( array() === $chosen ) {
				continue;
			}

			$qty = self::quantity( $settings['quantity_field'], $entry_data );

			if ( $qty < 1 ) {
				continue;
			}

			$date_field = $fields_by_id[ $settings['date_field'] ] ?? null;
			$days       = is_array( $date_field ) ? self::days( $date_field, $entry_data[ $settings['date_field'] ] ?? '' ) : array();

			if ( array() !== $days ) {
				$day_demand[ $settings['date_field'] ] = max( $day_demand[ $settings['date_field'] ] ?? 1, $qty );
			}

			foreach ( self::options( $field ) as $index => $label ) {
				if ( ! in_array( $label, $chosen, true ) ) {
					continue;
				}

				$capacity = $settings['options'][ $index ] ?? '';

				foreach ( array() === $days ? array( PlacesTables::NO_DAY ) : $days as $day ) {
					$slots[] = array(
						'field_id'   => $field_id,
						'option_key' => PlaceSettings::option_key( $label ),
						'day'        => $day,
						'qty'        => $qty,
						'capacity'   => '' === $capacity ? null : (int) $capacity,
						'label'      => $label,
						'date'       => PlacesTables::NO_DAY === $day ? '' : self::display( $day, $date_field ),
					);
				}
			}
		}

		foreach ( $fields_by_id as $field_id => $field ) {
			$field_id = (string) $field_id;
			$capacity = PlaceSettings::day_places( $field );

			if ( '' === $capacity ) {
				continue;
			}

			foreach ( self::days( $field, $entry_data[ $field_id ] ?? '' ) as $day ) {
				$slots[] = array(
					'field_id'   => $field_id,
					'option_key' => '',
					'day'        => $day,
					'qty'        => $day_demand[ $field_id ] ?? 1,
					'capacity'   => (int) $capacity,
					'label'      => '',
					'date'       => self::display( $day, $field ),
				);
			}
		}

		usort(
			$slots,
			static function ( array $a, array $b ): int {
				return strcmp( $a['field_id'] . '|' . $a['option_key'] . '|' . $a['day'], $b['field_id'] . '|' . $b['option_key'] . '|' . $b['day'] );
			}
		);

		return $slots;
	}

	/**
	 * Controllo della quantità prima della presa: se un campo con posti ha una scelta e un campo Quantità collegato, il
	 * valore deve essere un intero ≥ 1. Un valore vuoto, 0, decimale o non numerico ferma l'invio (fallisce chiuso):
	 * altrimenti una risposta potrebbe scegliere un'opzione limitata senza prendere posti, o prenderne meno di quelli
	 * dichiarati.
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi del form.
	 * @param array<string, mixed>                $entry_data   Dati raccolti dell'invio.
	 * @return string Messaggio d'errore, vuoto se la quantità è valida.
	 */
	public static function quantity_error( array $fields_by_id, array $entry_data ): string {
		foreach ( $fields_by_id as $field_id => $field ) {
			$settings = PlaceSettings::read( $field );

			if ( ! $settings['enabled'] || '' === $settings['quantity_field'] || array() === array_filter( array_map( 'strval', (array) ( $entry_data[ (string) $field_id ] ?? array() ) ), 'strlen' ) ) {
				continue;
			}

			$value = $entry_data[ $settings['quantity_field'] ] ?? '';

			if ( ! is_scalar( $value ) || 1 !== preg_match( '/^\s*0*[1-9]\d{0,8}\s*$/', (string) $value ) ) {
				$label = (string) ( $fields_by_id[ $settings['quantity_field'] ]['label'] ?? '' );

				return '' === $label
					? __( 'Enter the number of places as a whole number of at least 1.', 'logicoo-form' )
					/* translators: %s: label of the quantity field. */
					: sprintf( __( 'Enter the number of places in "%s" as a whole number of at least 1.', 'logicoo-form' ), $label );
			}
		}

		return '';
	}

	/**
	 * Giorni ISO occupati dal valore di un campo Data: la data, oppure le notti (dall'arrivo al giorno prima della
	 * partenza) o i giorni (arrivo e partenza compresi) di un intervallo.
	 *
	 * @param array<string, mixed> $field Campo Data.
	 * @param mixed                $value Valore salvato.
	 * @return string[]
	 */
	public static function days( array $field, $value ): array {
		if ( 'datemanual' !== ( $field['type'] ?? '' ) || ! is_string( $value ) || '' === trim( $value ) ) {
			return array();
		}

		if ( DateCalendarRules::is_range( $field ) ) {
			$dates = DateCalendarRules::range_iso( $value, $field );

			if ( null === $dates ) {
				return array();
			}

			$last = 'days' === ( $field['date_range_unit'] ?? 'nights' ) ? $dates['end'] : DateCalendarRules::add_days( $dates['end'], -1 );
			$days = array();
			$day  = $dates['start'];

			for ( $n = 0; $day <= $last && $n < self::MAX_RANGE_DAYS; $n++ ) {
				$days[] = $day;
				$day    = DateCalendarRules::add_days( $day, 1 );
			}

			return $days;
		}

		$iso = DateCalendarRules::to_iso( trim( $value ), DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) ) );

		return null === $iso ? array() : array( $iso );
	}

	/**
	 * @param array<string, mixed> $field Campo a scelta.
	 * @return array<int, string> Etichette per indice di opzione.
	 */
	private static function options( array $field ): array {
		$labels = array();

		foreach ( array_values( is_array( $field['options'] ?? null ) ? $field['options'] : array() ) as $index => $option ) {
			$labels[ $index ] = is_array( $option ) ? (string) ( $option['label'] ?? '' ) : (string) $option;
		}

		return $labels;
	}

	/**
	 * @param string               $field_id   Campo Quantità collegato (vuoto = nessuno).
	 * @param array<string, mixed> $entry_data Dati raccolti.
	 * @return int
	 */
	private static function quantity( string $field_id, array $entry_data ): int {
		if ( '' === $field_id ) {
			return 1;
		}

		$value = $entry_data[ $field_id ] ?? '';

		// Valore già controllato da `quantity_error()` (intero ≥ 1); qui solo la conversione.
		return is_scalar( $value ) && 1 === preg_match( '/^\s*\d+\s*$/', (string) $value ) ? (int) $value : 0;
	}

	/**
	 * @param string                    $iso   Giorno ISO.
	 * @param array<string, mixed>|null $field Campo Data.
	 * @return string Giorno nel formato del campo.
	 */
	private static function display( string $iso, ?array $field ): string {
		return DateCalendarRules::display( $iso, DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) ) );
	}
}
