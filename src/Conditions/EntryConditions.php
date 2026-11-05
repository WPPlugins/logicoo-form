<?php
/**
 * Condizioni valutate sul server sui dati salvati di una risposta (QC-025).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Conditions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Email\PlaceholderReplacer;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\FormRepository;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Stesso modello, stessi operatori e stessa valutazione delle condizioni delle notifiche (docs/ARCHITECTURE.md
 * §48.4): bersagli = campi di primo livello e risultati degli addon (`addon:{slug}:{chiave}`, QC-004); un gruppo
 * ripetibile vale il numero delle sue righe; una condizione su un campo a sua volta nascosto dalle proprie condizioni
 * non è mai vera (`ConditionEvaluator`). Senza condizioni il risultato è vero.
 *
 * `matches()` è l'API pubblica per gli addon. `prepare()`/`evaluate()` sono usate anche da
 * `Email\NotificationMailer`, che ha già struttura e contesto dell'invio: un solo percorso per notifiche e addon.
 */
final class EntryConditions {

	/**
	 * Operatori ammessi, come nel builder.
	 *
	 * @var string[]
	 */
	public const OPERATORS = array( 'any', 'specific', 'not', 'greater', 'gte', 'less' );

	/**
	 * Numero massimo di condizioni valutate da `matches()`.
	 *
	 * @var int
	 */
	public const MAX_CONDITIONS = 50;

	/**
	 * Lunghezza massima del valore di una condizione (come nelle notifiche).
	 *
	 * @var int
	 */
	private const MAX_VALUE_LENGTH = 255;

	/**
	 * Le condizioni sono vere per questa risposta?
	 *
	 * @param int                  $form_id    Id del form.
	 * @param array<string, mixed> $entry_data Dati salvati della risposta (con `_results` se ci sono).
	 * @param string               $logic      `and` (tutte) oppure `or` (almeno una).
	 * @param array<int, mixed>    $conditions `[ { target, type, val } ]`, normalizzate qui.
	 * @return bool
	 */
	public static function matches( int $form_id, array $entry_data, string $logic, array $conditions ): bool {
		$conditions = self::normalize_conditions( array_slice( $conditions, 0, self::MAX_CONDITIONS ) );

		if ( array() === $conditions ) {
			return true;
		}

		$structure    = ( new FormRepository() )->get_resolved_structure( $form_id );
		$fields_by_id = ServerValidationPipeline::flatten_fields( $structure );
		$context      = PlaceholderReplacer::build_context( $fields_by_id, $entry_data, PlaceholderReplacer::resolve_page_titles( $structure ) );

		list( $targets, $values ) = self::prepare( $fields_by_id, $context, $entry_data );

		return self::evaluate( $targets, $values, $logic, $conditions );
	}

	/**
	 * Bersagli e valori per la valutazione, dal contesto dei segnaposto dell'invio.
	 *
	 * @param array<string, array<string, mixed>>                $fields_by_id Campi di primo livello.
	 * @param array<string, array{label: string, value: string}> $context      `PlaceholderReplacer::build_context()`.
	 * @param array<string, mixed>                               $entry_data   Dati salvati.
	 * @return array{0: array<string, array<string, mixed>>, 1: array<string, mixed>}
	 */
	public static function prepare( array $fields_by_id, array $context, array $entry_data ): array {
		$values = self::values_from_context( $context );

		// RP-012 (d) — un gruppo come bersaglio vale il numero di righe: la condizione legge le righe salvate.
		foreach ( $fields_by_id as $field_id => $field ) {
			if ( RepeaterField::TYPE === ( $field['type'] ?? '' ) ) {
				$values[ $field_id ] = $entry_data[ $field_id ] ?? array();
			}
		}

		// QC-004 — un risultato di un addon è un bersaglio delle condizioni come un campo sempre visibile.
		$targets = $fields_by_id;

		foreach ( $context as $id => $entry ) {
			if ( ! empty( $entry['result'] ) ) {
				$targets[ $id ] = array(
					'id'   => $id,
					'type' => 'result',
				);
			}
		}

		return array( $targets, $values );
	}

	/**
	 * Valuta un insieme di condizioni già normalizzate con il motore dei campi: un "campo" fittizio senza id, così la
	 * stessa ricorsione anti-manipolazione della visibilità vale anche qui.
	 *
	 * @param array<string, array<string, mixed>> $targets    Bersagli (`prepare()`).
	 * @param array<string, mixed>                $values     Valori (`prepare()`).
	 * @param string                              $logic      `and` / `or`.
	 * @param array<int, array<string, string>>   $conditions Condizioni normalizzate.
	 * @param ConditionEvaluator|null             $evaluator  Istanza da riusare, facoltativa.
	 * @return bool
	 */
	public static function evaluate( array $targets, array $values, string $logic, array $conditions, ?ConditionEvaluator $evaluator = null ): bool {
		$pseudo_field = array(
			'id'         => '',
			'cond_logic' => 'or' === $logic ? 'or' : 'and',
			'conditions' => $conditions,
		);

		return ( $evaluator ?? new ConditionEvaluator() )->is_field_visible( $pseudo_field, $targets, $values );
	}

	/**
	 * Normalizza le condizioni come quelle salvate di una notifica: bersaglio valido (id di campo o risultato di un
	 * addon), operatore noto (`any` di riserva), valore in testo di al massimo 255 caratteri. Le voci non valide si
	 * scartano.
	 *
	 * @param array<int, mixed> $raw Condizioni grezze.
	 * @return array<int, array<string, string>>
	 */
	public static function normalize_conditions( array $raw ): array {
		$conditions = array();

		foreach ( $raw as $condition ) {
			if ( ! is_array( $condition ) ) {
				continue;
			}

			$target = self::normalize_target( $condition['target'] ?? '' );

			if ( '' === $target ) {
				continue;
			}

			$type = (string) ( $condition['type'] ?? 'any' );

			$conditions[] = array(
				'target' => $target,
				'type'   => in_array( $type, self::OPERATORS, true ) ? $type : 'any',
				'val'    => mb_substr( sanitize_text_field( (string) ( $condition['val'] ?? '' ) ), 0, self::MAX_VALUE_LENGTH ),
			);
		}

		return $conditions;
	}

	/**
	 * Bersaglio di una condizione: l'id di un campo (maiuscole conservate, stesso alfabeto di
	 * `Form\FormStructure::is_valid_field_id()`) oppure un risultato `addon:{slug}:{chiave}`.
	 *
	 * @param mixed $raw Valore grezzo.
	 * @return string Stringa vuota se non valido.
	 */
	public static function normalize_target( $raw ): string {
		$value = sanitize_text_field( (string) $raw );

		if ( 1 === preg_match( '/^addon:[a-z0-9-]{1,64}:[a-z0-9_]{1,32}$/', $value ) ) {
			return $value;
		}

		return 1 === preg_match( '/^[a-zA-Z0-9_\-]{1,64}$/', $value ) ? $value : '';
	}

	/**
	 * @param array<string, array{label: string, value: string}> $context Valori (`PlaceholderReplacer::build_context()`).
	 * @return array<string, string>
	 */
	public static function values_from_context( array $context ): array {
		$values = array();

		foreach ( $context as $field_id => $entry ) {
			$values[ $field_id ] = $entry['value'];
		}

		return $values;
	}
}
