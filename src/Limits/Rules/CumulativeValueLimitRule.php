<?php
/**
 * Regola di limite: valore cumulativo raggiunto sui dati già ricevuti.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Limits\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Calculation\EntryValueResolver;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Limits\CumulativeTotalStore;
use LogicooForm\Limits\EntryLookup;
use LogicooForm\Limits\LimitRuleInterface;
use LogicooForm\Submission\SubmissionRequest;

/**
 * LI-006 (docs/SPECIFICATION.md §17, docs/ARCHITECTURE.md §14.5/§14.6) —
 * unica regola di fase `late`: richiede il valore calcolato di *questo*
 * invio (`$context['entry_data']`/`$context['fields_by_id']`, forniti solo
 * da `Limits\LimitEvaluator::check_late()`, mai dalla fase `early`).
 * Blocca se il valore già ricevuto **sommato a questo invio** supererebbe la
 * soglia configurata (semantica "supererebbe con questo invio",
 * docs/SPECIFICATION.md §17 decisione 1) — non se la soglia è già stata
 * raggiunta da sola.
 *
 * **Somma** (decisione 3 di docs/SPECIFICATION.md §17): itera a lotti
 * (`EntryRepository::iterate_by_form_after()`, mai tutte in memoria — AU-M5) le entry
 * di questo formulario non ancora sommate — con un `CumulativeTotalStore` solo quelle
 * nuove dall'ultimo controllo, altrimenti tutte — e applica `EntryValueResolver::resolve()` ad ognuna — nessuna
 * query SQL aggregata possibile in generale (un campo `total`/a scelta
 * richiede comunque la logica di `Calculation\TotalCalculator`/`ChoiceOptions`,
 * non riducibile a un singolo `SUM()`). Costo crescente con il numero di
 * invii ricevuti, accettato esplicitamente (docs/ARCHITECTURE.md §14.5).
 *
 * **Concorrenza**: la regola è valutata dentro la sezione serializzata per
 * formulario di `Submission\SubmissionController` (A-04), insieme
 * all'insert: due invii concorrenti non possono superare insieme la soglia.
 */
final class CumulativeValueLimitRule implements LimitRuleInterface {

	/**
	 * @var EntryLookup
	 */
	private EntryLookup $entries;

	/**
	 * @var CumulativeTotalStore|null
	 */
	private ?CumulativeTotalStore $store;

	/**
	 * @param EntryLookup               $entries Accesso alla tabella delle risposte.
	 * @param CumulativeTotalStore|null $store   Totale già calcolato (senza: si ripercorrono sempre tutte le risposte).
	 */
	public function __construct( EntryLookup $entries, ?CumulativeTotalStore $store = null ) {
		$this->entries = $entries;
		$this->store   = $store;
	}

	/**
	 * {@inheritDoc}
	 */
	public function check( array $rule, int $form_id, SubmissionRequest $request, array $context = array() ): ?string {
		unset( $request );

		$field_id  = (string) ( $rule['source_field_id'] ?? '' );
		$threshold = $rule['threshold'] ?? null;

		if ( '' === $field_id || null === $threshold || ! is_numeric( $threshold ) ) {
			return null;
		}

		$fields_by_id = (array) ( $context['fields_by_id'] ?? array() );
		$field        = $fields_by_id[ $field_id ] ?? RepeaterField::child_with_parent( $fields_by_id, $field_id );

		if ( null === $field ) {
			return null;
		}

		$this_value       = EntryValueResolver::resolve( $field, $fields_by_id, (array) ( $context['entry_data'] ?? array() ) );
		$historical_total = $this->historical_total( $form_id, $field, $fields_by_id );

		if ( $historical_total + $this_value <= (float) $threshold ) {
			return null;
		}

		$message = trim( (string) ( $rule['message'] ?? '' ) );

		return '' !== $message ? $message : __( 'This form has reached the maximum limit allowed.', 'logicoo-form' );
	}

	/**
	 * Totale delle risposte già salvate. Con un `CumulativeTotalStore` si parte dall'ultimo totale calcolato e si
	 * leggono solo le risposte con id maggiore: il totale è riconvalidato a ogni lettura (stessa definizione del
	 * campo e stesso numero di risposte fino all'ultimo id visto) e, se qualcosa non coincide (risposta eliminata,
	 * campo o opzioni cambiati), si ricalcola da zero.
	 *
	 * @param int                                 $form_id      ID del formulario.
	 * @param array<string, mixed>                $field        Configurazione del campo sorgente.
	 * @param array<string, array<string, mixed>> $fields_by_id Tutti i campi di primo livello del formulario.
	 * @return float
	 */
	private function historical_total( int $form_id, array $field, array $fields_by_id ): float {
		$key     = $form_id . '_' . md5( (string) ( $field['id'] ?? '' ) );
		$sig     = md5( serialize( array( $field, $fields_by_id ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- solo un'impronta della definizione, mai deserializzata.
		$total   = 0.0;
		$last_id = 0;
		$count   = 0;

		if ( null !== $this->store ) {
			$cached = $this->store->get( $key );

			if ( is_array( $cached )
				&& ( $cached['sig'] ?? '' ) === $sig
				&& isset( $cached['total'], $cached['last_id'], $cached['count'] )
				&& $this->entries->count_by_form_up_to( $form_id, (int) $cached['last_id'] ) === (int) $cached['count']
			) {
				$total   = (float) $cached['total'];
				$last_id = (int) $cached['last_id'];
				$count   = (int) $cached['count'];
			}
		}

		foreach ( $this->entries->iterate_by_form_after( $form_id, $last_id ) as $entry ) {
			$last_id = max( $last_id, (int) ( $entry->id ?? 0 ) );
			++$count;

			$decoded = json_decode( (string) $entry->entry_data, true );

			if ( ! is_array( $decoded ) ) {
				continue;
			}

			$total += EntryValueResolver::resolve( $field, $fields_by_id, $decoded );
		}

		if ( null !== $this->store ) {
			$this->store->put(
				$key,
				array(
					'sig'     => $sig,
					'total'   => $total,
					'last_id' => $last_id,
					'count'   => $count,
				)
			);
		}

		return $total;
	}
}
