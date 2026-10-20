<?php
/**
 * Risoluzione del valore numerico di un campo per il limite cumulativo.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Calculation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\ChoiceOptions;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\RepeaterExpander;

/**
 * Usata da `Limits\Rules\CumulativeValueLimitRule` (LI-006, docs/ARCHITECTURE.md
 * §14.5) sia per il valore di *questo* invio sia per ogni entry storica.
 *
 * **Non riparsa mai una stringa formattata**: un campo `total` salva in
 * `entry_data` una stringa già pronta per la visualizzazione (es.
 * `"EUR 132.00"`, `Fields\TotalField::sanitize_value()`, §11.2/§11.6) — un
 * parser inverso sarebbe fragile e dipendente dalla configurazione di
 * formattazione al momento di ogni singola entry storica. La soluzione è
 * ricalcolare sempre da capo con la stessa logica già usata alla submission
 * originale, riusando `entry_data` come se fosse un "valore sottomesso": per
 * un campo a scelta, `entry_data` contiene già l'etichetta selezionata,
 * esattamente l'input che `TotalCalculator::compute()`/`ChoiceOptions::normalize()`
 * si aspettano — nessuna nuova logica di calcolo, puro riuso.
 */
final class EntryValueResolver {

	/**
	 * @param array<string, mixed>                $field        Configurazione del campo sorgente configurato nella regola.
	 * @param array<string, array<string, mixed>> $fields_by_id Tutti i campi di primo livello del formulario, indicizzati per id.
	 * @param array<string, mixed>                $entry_data   Dati di un invio (di questo invio, o di un'entry storica già decodificata).
	 * @return float `0.0` se il campo non è di un tipo idoneo (§14.5: `quantity`, `total`, `total_quantity`, o a scelta con valore numerico LF-002).
	 */
	public static function resolve( array $field, array $fields_by_id, array $entry_data ): float {
		$field_id = (string) ( $field['id'] ?? '' );
		$type     = (string) ( $field['type'] ?? '' );

		// RP-023 — un gruppo vale il numero di righe; una Quantità dentro un gruppo (`_lf_parent`, messo dal chiamante)
		// la somma delle righe.
		if ( RepeaterField::TYPE === $type ) {
			return (float) RepeaterExpander::row_count( $entry_data[ $field_id ] ?? array() );
		}

		if ( 'quantity' === $type && isset( $field[ RepeaterExpander::PARENT ] ) ) {
			$sum = 0.0;

			foreach ( (array) ( $entry_data[ (string) $field[ RepeaterExpander::PARENT ] ] ?? array() ) as $row ) {
				$sum += is_array( $row ) && is_numeric( $row[ $field_id ] ?? null ) ? (float) $row[ $field_id ] : 0.0;
			}

			return $sum;
		}

		if ( 'quantity' === $type ) {
			return (float) ( $entry_data[ $field_id ] ?? 0 );
		}

		if ( 'total' === $type ) {
			return ( new TotalCalculator() )->compute( $field, $fields_by_id, $entry_data );
		}

		if ( 'total_quantity' === $type ) {
			return ( new TotalQuantityCalculator() )->compute( $field, $fields_by_id, $entry_data );
		}

		if ( in_array( $type, array( 'radio', 'checkbox', 'select' ), true ) ) {
			return self::sum_selected_option_values( $field, $entry_data[ $field_id ] ?? '' );
		}

		return 0.0;
	}

	/**
	 * Stessa logica di `TotalCalculator::sum_selected_option_values()` (privata
	 * lì, non riusabile direttamente da qui) — un campo a scelta usato
	 * **direttamente** come sorgente del limite cumulativo (non tramite un
	 * campo Totale intermedio), es. "ogni invio con l'opzione X vale 5 punti".
	 *
	 * @param array<string, mixed> $field           Configurazione del campo a scelta (con `options`).
	 * @param mixed                $submitted_value Valore selezionato (stringa singola, o array per checkbox).
	 * @return float
	 */
	private static function sum_selected_option_values( array $field, $submitted_value ): float {
		// Solo valori scalari: un array annidato (richiesta manomessa) non è un'opzione e darebbe un avviso PHP (P-17).
		$selected = is_array( $submitted_value )
			? array_map( 'strval', array_filter( $submitted_value, 'is_scalar' ) )
			: array( (string) $submitted_value );

		$sum = 0.0;

		foreach ( ChoiceOptions::normalize( (array) ( $field['options'] ?? array() ) ) as $option ) {
			if ( null === $option['value'] ) {
				continue;
			}

			if ( in_array( $option['label'], $selected, true ) ) {
				$sum += (float) $option['value'];
			}
		}

		return $sum;
	}
}
