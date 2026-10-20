<?php
/**
 * Calcolo server-side autorevole del campo Totale quantità.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Calculation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Conditions\ConditionEvaluator;
use LogicooForm\Fields\QuantityField;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\RepeaterExpander;

/**
 * Mirror semplificato di `TotalCalculator` (stessa costruzione: nessuna
 * dipendenza da funzioni WordPress, eseguibile con PHPUnit puro) — usato da
 * `Fields\TotalQuantityField::sanitize_value()`. A differenza di
 * `TotalCalculator`, qui i campi sorgente sono direttamente campi Quantità
 * (nessun concetto di "valore opzione"/moltiplicatore): il valore da sommare
 * è il campo Quantità stesso, sanitizzato tramite `QuantityField::sanitize_value()`
 * (riuso diretto, nessuna logica di parsing numero duplicata).
 *
 * Per ogni riga di `source_fields` (`{field_id}`):
 * - un campo sorgente reso nascosto dalla logica condizionale corrente non
 *   contribuisce (LF-006, stessa istanza di `ConditionEvaluator` già usata
 *   da `TotalCalculator`);
 * - un riferimento a un `field_id` inesistente, o non realmente di tipo
 *   `quantity` (es. un campo Totale usato per errore come proprio sorgente),
 *   è tollerato e ignorato — stessa filosofia di `TotalCalculator`.
 *
 * `sum_all`: se attivo, ignora `source_fields` e somma ogni campo Quantità
 * del form con la stessa visibilità LF-006.
 */
final class TotalQuantityCalculator {

	/**
	 * @param array<string, mixed>                $field             Configurazione del campo Totale quantità (con `source_fields`/`sum_all`).
	 * @param array<string, array<string, mixed>> $fields_by_id      Tutti i campi di primo livello del formulario, indicizzati per id.
	 * @param array<string, mixed>                $submitted_values  Valori inviati, indicizzati per id di campo.
	 * @return float
	 */
	public function compute( array $field, array $fields_by_id, array $submitted_values ): float {
		// RP-013 — con i gruppi in forma a righe si calcola sulla forma espansa.
		list( $field, $fields_by_id, $submitted_values ) = RepeaterExpander::ensure_expanded( $field, $fields_by_id, $submitted_values );

		$evaluator = new ConditionEvaluator();
		$total     = 0.0;

		if ( ! empty( $field['sum_all'] ) ) {
			foreach ( $fields_by_id as $source_id => $source_field ) {
				if ( ! is_array( $source_field ) || 'quantity' !== ( $source_field['type'] ?? '' ) ) {
					continue;
				}

				if ( ! $evaluator->is_field_visible( $source_field, $fields_by_id, $submitted_values ) ) {
					continue;
				}

				$total += self::quantity_value( $source_field, $submitted_values[ $source_id ] ?? '' );
			}

			return $total;
		}

		foreach ( (array) ( $field['source_fields'] ?? array() ) as $source ) {
			if ( ! is_array( $source ) ) {
				continue;
			}

			$source_id = (string) ( $source['field_id'] ?? '' );

			if ( '' === $source_id || ! isset( $fields_by_id[ $source_id ] ) ) {
				continue;
			}

			$source_field = $fields_by_id[ $source_id ];

			// RP-013 — un gruppo come sorgente conta le sue righe (nessuna se è nascosto).
			if ( RepeaterField::TYPE === ( $source_field['type'] ?? '' ) ) {
				if ( $evaluator->is_field_visible( $source_field, $fields_by_id, $submitted_values ) ) {
					$total += RepeaterExpander::row_count( $submitted_values[ $source_id ] ?? '' );
				}

				continue;
			}

			if ( 'quantity' !== ( $source_field['type'] ?? '' ) ) {
				continue;
			}

			if ( ! $evaluator->is_field_visible( $source_field, $fields_by_id, $submitted_values ) ) {
				continue;
			}

			$total += self::quantity_value( $source_field, $submitted_values[ $source_id ] ?? '' );
		}

		return $total;
	}

	/**
	 * @param array<string, mixed> $quantity_field Configurazione del campo Quantità sorgente.
	 * @param mixed                $raw_value      Valore sottomesso per quel campo.
	 * @return float
	 */
	private static function quantity_value( array $quantity_field, $raw_value ): float {
		return (float) ( new QuantityField() )->sanitize_value( $raw_value, $quantity_field );
	}
}
