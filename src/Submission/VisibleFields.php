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
	 * Con la richiesta, il filtro `logicoo_form_hidden_fields` (QC-009 bis, `docs/ARCHITECTURE.md` §34.3) può nascondere
	 * campi per scelta di un addon (per esempio le domande di una banca non mostrate): valgono come nascosti da una
	 * condizione, quindi né obbligatori né salvati, e con un gruppo sparisce ogni sua riga. Il filtro può essere chiamato
	 * più volte nello stesso invio e deve dare sempre lo stesso esito.
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Tutti i campi noti, indicizzati per id.
	 * @param array<string, mixed>                $submitted    Valori inviati, indicizzati per id.
	 * @param SubmissionRequest|null              $request      Richiesta d'invio; senza, nessun filtro.
	 * @return array<string, array<string, mixed>> I soli campi visibili, nello stesso ordine.
	 */
	public static function resolve( array $fields_by_id, array $submitted, ?SubmissionRequest $request = null ): array {
		$evaluator = new ConditionEvaluator( null !== $request ? self::hidden_by_addons( $fields_by_id, $submitted, $request ) : array() );
		$visible   = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( $evaluator->is_field_visible( $field, $fields_by_id, $submitted ) ) {
				$visible[ $field_id ] = $field;
			}
		}

		return $visible;
	}

	/**
	 * @param array<string, array<string, mixed>> $fields_by_id Tutti i campi noti, indicizzati per id.
	 * @param array<string, mixed>                $submitted    Valori inviati, indicizzati per id.
	 * @param SubmissionRequest                   $request      Richiesta d'invio.
	 * @return string[] Id di campi esistenti; il resto di ciò che restituisce il filtro si ignora.
	 */
	private static function hidden_by_addons( array $fields_by_id, array $submitted, SubmissionRequest $request ): array {
		$form_id = $request->form_id();

		if ( $form_id <= 0 ) {
			return array();
		}

		/**
		 * Campi da trattare come nascosti in questo invio (QC-009 bis).
		 *
		 * @since 1.4.0
		 *
		 * @param string[]             $ids     Id dei campi nascosti (vuoto).
		 * @param int                  $form_id Id del form.
		 * @param array<string, mixed> $context `fields_by_id` (con le righe dei gruppi espanse), `submitted` (valori grezzi), `request`.
		 */
		$ids    = apply_filters(
			'logicoo_form_hidden_fields',
			array(),
			$form_id,
			array(
				'fields_by_id' => $fields_by_id,
				'submitted'    => $submitted,
				'request'      => $request,
			)
		);
		$hidden = array();

		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( is_string( $id ) && isset( $fields_by_id[ $id ] ) ) {
				$hidden[] = $id;
			}
		}

		return $hidden;
	}
}
