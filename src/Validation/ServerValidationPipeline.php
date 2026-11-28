<?php
/**
 * Orchestratore della validazione server-side dell'intero formulario.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\AbstractField;
use LogicooForm\Fields\AcceptsArrayValue;
use LogicooForm\Fields\FieldTypeInterface;
use LogicooForm\Fields\FieldTypeRegistry;
use LogicooForm\Form\FormStructure;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Submission\SubmissionRequest;
use LogicooForm\Submission\VisibleFields;
use LogicooForm\Validation\Rules\LengthRule;

/**
 * Dato un `Form\FormStructure` e una `Submission\SubmissionRequest`, itera
 * tutti i campi di primo livello del formulario (pagine attive soltanto —
 * `FormStructure::active_pages()`, stesso filtro usato ovunque),
 * decide la visibilità condizionale (`Submission\VisibleFields`) e, solo
 * per i campi visibili, applica `Fields\FieldTypeInterface::validate()`.
 * Un campo reso invisibile dalla logica condizionale **non è mai
 * richiesto né validato**, anche se un valore per il suo id è comunque
 * presente nella richiesta (protezione ricorsiva di
 * `Conditions\ConditionEvaluator`).
 *
 * **Raccoglie tutti gli errori in un'unica passata** (docs/ARCHITECTURE.md
 * §4.9, non fail-fast): sia il percorso AJAX sia
 * il fallback POST classico mostrano così tutti gli errori insieme, senza
 * round-trip aggiuntivi.
 *
 * Usata identicamente da entrambi gli adattatori di trasporto tramite
 * `Submission\SubmissionController` — nessuna duplicazione di regole di
 * validazione tra i due percorsi (precondizione strutturale per REQ-T-04).
 *
 * Il campo `file` è sempre valido secondo questo metodo (`Fields\FileField::validate()`
 * ritorna sempre successo): la sua validazione reale lavora su `$_FILES`,
 * fuori da questo contratto, ed è responsabilità di
 * `Submission\FileUploadHandler`, invocato separatamente da
 * `SubmissionController` (unico punto della pipeline con accesso a `$_FILES`).
 *
 * `validate()` riceve lo stesso `$context` (`submitted`/`fields_by_id`) che
 * `EntryDataCollector::collect()` passa a `sanitize_value()`
 * (§11.3): lo usano i tipi che dipendono da altri campi, come
 * `Fields\TotalField` (§15.4); gli altri lo ignorano.
 */
final class ServerValidationPipeline {

	/**
	 * Valida l'intero formulario.
	 *
	 * @param FormStructure     $structure Struttura del formulario.
	 * @param SubmissionRequest $request   Richiesta di submission.
	 * @return ValidationResult
	 */
	public function validate( FormStructure $structure, SubmissionRequest $request ): ValidationResult {
		$fields_by_id = self::flatten_fields( $structure );
		$submitted    = self::collect_submitted_values( $fields_by_id, $request );

		return $this->validate_fields( VisibleFields::resolve( $fields_by_id, $submitted, $request ), $fields_by_id, $submitted );
	}

	/**
	 * Valida i soli campi visibili, già calcolati da `Submission\VisibleFields`
	 * (una volta per invio, in `SubmissionController`). Per ogni campo prima la
	 * forma del valore (`shape_error()`), poi, se la forma è corretta,
	 * `FieldTypeInterface::validate()`: un campo produce al più l'errore di forma.
	 *
	 * @param array<string, array<string, mixed>>  $visible_fields Campi visibili, indicizzati per id.
	 * @param array<string, array<string, mixed>>  $fields_by_id   Tutti i campi noti (contesto dei tipi che dipendono da altri campi).
	 * @param array<string, mixed>                 $submitted      Valori inviati, indicizzati per id.
	 * @param array<string, array<string, string>> $extra_inputs  Dati in più per id (AP-001, `Submission\ExtraInputs`): nel
	 *                                                              contesto come `extra_inputs`, solo per i campi che ne hanno.
	 * @return ValidationResult
	 */
	public function validate_fields( array $visible_fields, array $fields_by_id, array $submitted, array $extra_inputs = array() ): ValidationResult {
		$errors       = array();
		$field_errors = array();

		foreach ( $visible_fields as $field_id => $field ) {
			$field_type = FieldTypeRegistry::get( (string) ( $field['type'] ?? '' ) );

			if ( null === $field_type ) {
				continue;
			}

			$value       = $submitted[ $field_id ] ?? '';
			$in_row      = isset( $field[ RepeaterExpander::CHILD_LABEL ] );
			$shape_error = self::shape_error( $in_row ? self::row_message_field( $field ) : $field, $field_type, $value );

			if ( null !== $shape_error ) {
				$errors[]                           = $in_row ? self::row_list_item( $field, $shape_error ) : $shape_error;
				$field_errors[ (string) $field_id ] = array( $shape_error );
				continue;
			}

			$context = array(
				'submitted'    => $submitted,
				'fields_by_id' => $fields_by_id,
			);

			if ( isset( $extra_inputs[ $field_id ] ) ) {
				$context['extra_inputs'] = $extra_inputs[ $field_id ];
			}

			$result = $field_type->validate( $value, $in_row ? self::row_message_field( $field ) : $field, $context );

			if ( ! $result->is_valid() ) {
				$messages = $result->errors();

				foreach ( $messages as $message ) {
					$errors[] = $in_row ? self::row_list_item( $field, (string) $message ) : $message;
				}

				$field_errors[ (string) $field_id ] = $messages;
			}
		}

		return array() === $errors ? ValidationResult::success() : ValidationResult::failure( $errors, $field_errors );
	}

	/**
	 * Forma, codifica e lunghezza del valore inviato per un campo (M-05, D-04): un array
	 * solo per un tipo che lo accetta (`Fields\AcceptsArrayValue`) e solo di
	 * valori scalari; ogni testo in UTF-8 valido (P-13); ogni valore entro `AbstractField::max_value_length()`.
	 * Il valore di un campo `file` arriva da `$_FILES` e non si controlla qui.
	 *
	 * @param array<string, mixed> $field      Configurazione del campo.
	 * @param FieldTypeInterface   $field_type Tipo del campo.
	 * @param mixed                $value      Valore inviato (già senza slash).
	 * @return string|null Messaggio di errore, `null` se la forma è corretta.
	 */
	public static function shape_error( array $field, FieldTypeInterface $field_type, $value ): ?string {
		if ( 'file' === (string) ( $field['type'] ?? '' ) ) {
			return null;
		}

		if ( is_array( $value ) ) {
			if ( ! ( $field_type instanceof AcceptsArrayValue ) || ! $field_type->accepts_array( $field ) ) {
				return self::invalid_value_error( $field );
			}

			$items = $value;
		} else {
			$items = array( $value );
		}

		$max_length = $field_type instanceof AbstractField ? $field_type->max_value_length( $field ) : 0;

		foreach ( $items as $item ) {
			if ( ! is_scalar( $item ) && null !== $item ) {
				return self::invalid_value_error( $field );
			}

			// Testo non UTF-8: la sanitizzazione di WordPress lo ridurrebbe a una stringa vuota, quindi un campo
			// obbligatorio passerebbe la validazione e verrebbe salvato vuoto. Si rifiuta invece di perderlo.
			if ( is_string( $item ) && 1 !== preg_match( '//u', $item ) ) {
				return self::invalid_value_error( $field );
			}

			if ( $max_length > 0 && mb_strlen( (string) $item ) > $max_length ) {
				return LengthRule::too_long( $field, $max_length );
			}
		}

		return null;
	}

	/**
	 * VE — un figlio di una riga si valida con l'etichetta del solo sotto-campo: il messaggio sotto il campo è lo
	 * stesso del catalogo nella pagina (`Frontend\ErrorTexts`), uguale in ogni riga (docs/ARCHITECTURE.md §60.2).
	 *
	 * @param array<string, mixed> $field Figlio virtuale (`RepeaterExpander::expand()`).
	 * @return array<string, mixed>
	 */
	private static function row_message_field( array $field ): array {
		$field['label'] = (string) $field[ RepeaterExpander::CHILD_LABEL ];

		return $field;
	}

	/**
	 * VE — voce dell'elenco degli errori per un figlio di una riga: titolo della riga e messaggio, due testi interi.
	 *
	 * @param array<string, mixed> $field   Figlio virtuale.
	 * @param string               $message Messaggio del campo.
	 * @return string
	 */
	public static function row_list_item( array $field, string $message ): string {
		$title = trim( (string) ( $field[ RepeaterExpander::ROW_TITLE ] ?? '' ) );

		/* translators: 1: title of a repeated item (e.g. "Participant 2"), 2: error message of one of its fields. */
		return '' !== $title ? sprintf( __( '%1$s: %2$s', 'logicoo-form' ), $title, $message ) : $message;
	}

	/**
	 * Messaggio "valore non valido", anche ripiego del catalogo nella pagina (`Frontend\ErrorTexts`).
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	public static function invalid_value_message( array $field ): string {
		return self::invalid_value_error( $field );
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	private static function invalid_value_error( array $field ): string {
		return sprintf(
			/* translators: %s: field label. */
			__( 'The field "%s" contains an invalid value.', 'logicoo-form' ),
			(string) ( $field['label'] ?? '' )
		);
	}

	/**
	 * Tutti i campi di primo livello delle pagine attive di un formulario,
	 * indicizzati per id — la stessa whitelist dei "campi noti"
	 * riusata da `Submission\SubmissionController` per la raccolta/il
	 * salvataggio dei dati e da `Conditions\ConditionEvaluator` per risolvere
	 * i target delle condizioni: un solo punto che decide quali id sono
	 * legittimi, non una lista separata.
	 *
	 * PC-002: ogni campo di una pagina con condizioni porta la chiave interna
	 * `_lf_page` (`FormStructure::page_gate()`), che `ConditionEvaluator`
	 * valuta come un cancello in più; tolta sempre prima, così un valore
	 * salvato o importato dentro un campo non conta.
	 *
	 * @param FormStructure $structure Struttura del formulario.
	 * @return array<string, array<string, mixed>>
	 */
	public static function flatten_fields( FormStructure $structure ): array {
		$flat = array();

		foreach ( $structure->active_pages() as $index => $page ) {
			$gate = FormStructure::page_gate( $page, $index );

			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				$field_id = (string) ( $field['id'] ?? '' );

				if ( '' !== $field_id ) {
					unset( $field['_lf_page'] );

					if ( null !== $gate ) {
						$field['_lf_page'] = $gate;
					}

					$flat[ $field_id ] = $field;
				}
			}
		}

		return $flat;
	}

	/**
	 * Valori grezzi inviati per ciascun campo noto, indicizzati per id
	 * (`SubmissionRequest::value_for_field()`).
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi noti, indicizzati per id.
	 * @param SubmissionRequest                   $request      Richiesta di submission.
	 * @return array<string, mixed>
	 */
	public static function collect_submitted_values( array $fields_by_id, SubmissionRequest $request ): array {
		$values = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			$values[ $field_id ] = $request->value_for_field( $field );
		}

		return $values;
	}
}
