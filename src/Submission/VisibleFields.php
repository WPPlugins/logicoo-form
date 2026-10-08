<?php
/**
 * Insieme dei campi visibili di un invio.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Conditions\ConditionEvaluator;

/**
 * Unico punto in cui il server decide quali campi sono visibili per i valori
 * inviati (logica condizionale, ricorsiva su target a loro volta nascosti).
 * Validazione, allegati, firma, dati salvati e bozze di "Salva e continua"
 * lavorano solo su questo insieme: un campo nascosto è assente da tutti,
 * anche se la richiesta porta un valore per il suo id.
 */
final class VisibleFields {

	/**
	 * @param array<string, array<string, mixed>> $fields_by_id Tutti i campi noti, indicizzati per id.
	 * @param array<string, mixed>                $submitted    Valori inviati, indicizzati per id.
	 * @return array<string, array<string, mixed>> I soli campi visibili, nello stesso ordine.
	 */
	public static function resolve( array $fields_by_id, array $submitted ): array {
		$evaluator = new ConditionEvaluator();
		$visible   = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( $evaluator->is_field_visible( $field, $fields_by_id, $submitted ) ) {
				$visible[ $field_id ] = $field;
			}
		}

		return $visible;
	}
}
