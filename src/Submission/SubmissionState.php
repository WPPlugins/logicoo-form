<?php
/**
 * Campi e valori di un invio in forma espansa.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\EffectiveChoices;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Settings\SettingsRepository;

/**
 * Forma espansa dei campi e dei valori di un invio (`Form\RepeaterExpander`, `ARCHITECTURE.md` §31.3), condivisa
 * dall'invio del visitatore e da `Entries\EntryWriter` (WD-C6): righe vuote oltre il minimo scartate (RP-010), gruppi
 * tolti con la funzione spenta (RP-001), più righe del massimo segnalate (RP-005), opzioni effettive (WD-C5).
 */
final class SubmissionState {

	/**
	 * @param int                                 $form_id     ID del formulario.
	 * @param array<string, array<string, mixed>> $form_fields Campi di primo livello (`ServerValidationPipeline::flatten_fields()`).
	 * @param array<string, mixed>                $submitted   Valori per id; per un gruppo, le righe (forma a righe).
	 * @param SettingsRepository                  $settings    Impostazioni del plugin (tetto delle righe).
	 * @param bool                                $drop_empty  Se scartare le righe vuote oltre il minimo (no per Aggiungi/Rimuovi, RP-009).
	 * @param callable|null                       $has_files   Se un campo `file` di una riga ha un file (`drop_empty_rows()`).
	 * @return array{form_fields: array<string, array<string, mixed>>, fields_by_id: array<string, array<string, mixed>>, submitted: array<string, mixed>, tampered: bool}
	 */
	public static function build( int $form_id, array $form_fields, array $submitted, SettingsRepository $settings, bool $drop_empty = true, ?callable $has_files = null ): array {
		$enabled  = FormFeatures::is_enabled( $form_id, RepeaterField::TYPE );
		$ceiling  = RepeaterField::ceiling( $settings->get( 'logicoo_form_repeater_ceiling' ) );
		$tampered = false;

		foreach ( $form_fields as $field_id => $field ) {
			if ( ! $enabled || RepeaterField::TYPE !== ( $field['type'] ?? '' ) ) {
				continue;
			}

			list( $min, $max ) = RepeaterField::bounds( $field, $ceiling );
			$rows              = is_array( $submitted[ $field_id ] ?? null ) ? $submitted[ $field_id ] : array();

			if ( count( $rows ) > $max ) {
				$tampered = true;
			}

			$submitted[ $field_id ] = $drop_empty ? RepeaterExpander::drop_empty_rows( $field, $rows, $min, $has_files ) : $rows;
		}

		$expanded = RepeaterExpander::expand(
			$form_fields,
			$submitted,
			array(
				'enabled' => $enabled,
				'ceiling' => $ceiling,
			)
		);

		return array(
			'form_fields'  => $form_fields,
			// WD-C5 — le stesse opzioni mostrate alla stampa, riga per riga.
			'fields_by_id' => EffectiveChoices::for_submission( $expanded['fields_by_id'], $expanded['submitted'], $form_id ),
			'submitted'    => $expanded['submitted'],
			'tampered'     => $tampered,
		);
	}
}
