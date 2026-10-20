<?php
/**
 * Calcolo server-side autorevole del campo Totale (LF-003/LF-006/LF-007).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Calculation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Conditions\ConditionEvaluator;
use LogicooForm\Fields\ChoiceOptions;
use LogicooForm\Fields\QuantityField;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\RepeaterExpander;

/**
 * Stesso principio di `Conditions\ConditionEvaluator` ("due implementazioni
 * PHP/JS separate, un solo contratto dati": la controparte JS è
 * `assets/frontend/js/calculations.js`, LF-005, allineata dai vettori
 * condivisi di `tests/fixtures/parity/`): nessuna dipendenza da funzioni
 * WordPress, eseguibile con PHPUnit puro. Usata da
 * `Fields\TotalField::sanitize_value()`, l'unico
 * chiamante — il compilatore non fornisce mai questo valore (docs/ARCHITECTURE.md
 * §11.2), è sempre ricalcolato qui.
 *
 * Per ogni riga di `source_fields` (`{field_id, quantity_field_id}`):
 * - un campo sorgente reso nascosto dalla logica condizionale corrente non
 *   contribuisce (LF-006), secondo `ConditionEvaluator`, lo stesso motore
 *   di visibilità del resto della submission;
 * - il valore delle opzioni selezionate è risolto tramite
 *   `Fields\ChoiceOptions::normalize()` (LF-001) — un'opzione senza valore
 *   numerico non contribuisce, una con valore `0` contribuisce con un
 *   addendo nullo (distinzione esplicita di LF-002);
 * - se `quantity_field_id` è valorizzato e punta a un campo realmente di
 *   tipo `quantity`, il contributo è moltiplicato per il suo valore
 *   sottomesso, sanitizzato tramite `QuantityField::sanitize_value()` (riuso
 *   diretto, nessuna logica di parsing numero duplicata — LF-007); altrimenti
 *   il campo sorgente contribuisce per somma diretta, comportamento invariato.
 *
 * Un riferimento a un `field_id`/`quantity_field_id` inesistente, o a un
 * campo Totale usato (erroneamente) come proprio sorgente, è tollerato e
 * ignorato — stessa filosofia già applicata da `ConditionEvaluator` a un
 * `target` dangling nelle condizioni, non un caso che richieda una
 * validazione strutturale bloccante a salvataggio.
 *
 * `sum_all`:
 * modalità alternativa a `source_fields` — se attiva, ignora del tutto la
 * lista esplicita e somma direttamente ogni campo Radio/Checkbox/Select del
 * form che abbia almeno un'opzione con valore numerico (stessa visibilità
 * LF-006, stesso `sum_selected_option_values()`), mai un moltiplicatore
 * Quantità in questa modalità (nessun modo di specificarne uno per singolo
 * campo quando la selezione non è esplicita).
 *
 * **Prezzo a scaglioni di quantità per opzione (SC-001 – SC-007,
 * docs/ARCHITECTURE.md §15.3)**: un'opzione con `pricing_mode: 'tiered'`
 * (`Fields\ChoiceOptions::normalize()`) risolve il proprio contributo tramite
 * `Calculation\TieredPricingResolver::resolve()`, usando la quantità del
 * campo Quantità collegato alla riga — **mai moltiplicata di nuovo** dal
 * moltiplicatore generico di LF-007 (il valore già la incorpora secondo
 * `tier_calc_mode`): `sum_selected_option_values()` separa perciò i due
 * accumulatori (`fixed_sum` per le opzioni a prezzo fisso, invariato;
 * `tiered_sum` per le opzioni a scaglioni, già risolto) invece di un singolo
 * numero. Un'opzione a scaglioni senza alcun campo Quantità collegato alla
 * riga (`quantity_field_id` vuoto), o incontrata in modalità `sum_all` (mai
 * un moltiplicatore esplicito per costruzione), non ha alcuna quantità con
 * cui risolvere la fascia — **nessun contributo**, degrado sicuro coerente
 * con "un'opzione senza valore risolvibile non contribuisce" già vero per LF-002
 * (SC-005/§15.7: questa combinazione non dovrebbe mai presentarsi dal builder,
 * che la vieta, ma degrada in modo sicuro se bypassato). L'overflow bloccante
 * (`tier_overflow: 'block'`, `TieredPricingResolver::resolve()` ritorna `null`)
 * **non blocca nulla qui**: `TotalCalculator` calcola sempre un numero, non
 * decide mai se una submission va rifiutata — quella decisione è responsabilità
 * di `Fields\TotalField::validate()` (§15.4), che gira prima nella pipeline.
 */
final class TotalCalculator {

	/**
	 * @param array<string, mixed>                $field             Configurazione del campo Totale (con `source_fields`).
	 * @param array<string, array<string, mixed>> $fields_by_id      Tutti i campi di primo livello del formulario, indicizzati per id.
	 * @param array<string, mixed>                $submitted_values  Valori inviati, indicizzati per id di campo.
	 * @return float
	 */
	public function compute( array $field, array $fields_by_id, array $submitted_values ): float {
		// RP-013 — con i gruppi in forma a righe (addon, dati salvati) si calcola sulla forma espansa.
		list( $field, $fields_by_id, $submitted_values ) = RepeaterExpander::ensure_expanded( $field, $fields_by_id, $submitted_values );

		$evaluator = new ConditionEvaluator();
		$total     = 0.0;

		if ( ! empty( $field['sum_all'] ) ) {
			foreach ( $fields_by_id as $source_id => $source_field ) {
				if ( ! is_array( $source_field ) || ! in_array( $source_field['type'] ?? '', array( 'radio', 'checkbox', 'select' ), true ) ) {
					continue;
				}

				if ( ! $evaluator->is_field_visible( $source_field, $fields_by_id, $submitted_values ) ) {
					continue;
				}

				// `sum_all` non passa mai una quantità (nessun moltiplicatore
				// esplicito per singolo campo in questa modalità, SC-005/§15.7):
				// un'opzione a scaglioni incontrata qui non contribuisce mai
				// (`tiered_sum` resta sempre `0.0` per costruzione).
				$total += self::sum_selected_option_values( $source_field, $submitted_values[ $source_id ] ?? '', null )['fixed_sum'];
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

			// Mai un campo Totale come proprio sorgente (decisione esplicita,
			// docs/ARCHITECTURE.md §11.2) — il builder non lo offre mai come
			// opzione, questo è solo un ripiego difensivo per una struttura
			// costruita/importata a mano.
			if ( 'total' === ( $source_field['type'] ?? '' ) ) {
				continue;
			}

			if ( ! $evaluator->is_field_visible( $source_field, $fields_by_id, $submitted_values ) ) {
				continue;
			}

			// Quantità con prezzo proprio (QP-003): la riga è il campo Quantità
			// stesso, senza campo di scelta; un eventuale `quantity_field_id`
			// sulla riga è ignorato.
			if ( 'quantity' === ( $source_field['type'] ?? '' ) ) {
				if ( QuantityField::has_own_pricing( $source_field ) ) {
					$qty    = (int) ( new QuantityField() )->sanitize_value( $submitted_values[ $source_id ] ?? '', $source_field );
					$total += QuantityField::price_for_quantity( $source_field, $qty ) ?? 0.0;
				}

				continue;
			}

			$quantity_id    = (string) ( $source['quantity_field_id'] ?? '' );
			$quantity_field = '' !== $quantity_id ? ( $fields_by_id[ $quantity_id ] ?? null ) : null;

			// RP-013 — un gruppo come moltiplicatore vale il numero di righe (nessuna se è nascosto); per le opzioni a
			// scaglioni è la quantità con cui si sceglie la fascia, come un campo Quantità.
			if ( null !== $quantity_field && RepeaterField::TYPE === ( $quantity_field['type'] ?? '' ) ) {
				$rows   = $evaluator->is_field_visible( $quantity_field, $fields_by_id, $submitted_values ) ? RepeaterExpander::row_count( $submitted_values[ $quantity_id ] ?? '' ) : 0;
				$result = self::sum_selected_option_values( $source_field, $submitted_values[ $source_id ] ?? '', $rows );
				$total += $result['fixed_sum'] * $rows + $result['tiered_sum'];

				continue;
			}

			// Un Quantità con prezzo proprio è autonomo (QP-004): mai usato
			// come moltiplicatore di un campo di scelta (nessun doppio
			// conteggio), il collegamento è ignorato.
			if ( null !== $quantity_field && QuantityField::has_own_pricing( $quantity_field ) ) {
				$quantity_id    = '';
				$quantity_field = null;
			}

			$quantity_value = '' !== $quantity_id ? self::resolve_quantity_value( $quantity_field, $submitted_values[ $quantity_id ] ?? '' ) : null;

			$result = self::sum_selected_option_values( $source_field, $submitted_values[ $source_id ] ?? '', $quantity_value );
			$sum    = $result['fixed_sum'];

			if ( '' !== $quantity_id ) {
				$sum *= self::quantity_multiplier( $quantity_field, $submitted_values[ $quantity_id ] ?? '' );
			}

			$total += $sum + $result['tiered_sum'];
		}

		return $total;
	}

	/**
	 * Subtotale di una riga di un gruppo (RP-014), sulla forma espansa: somma i campi con prezzo **visibili** della
	 * riga come `sum_all` ristretto alla riga (campi a scelta con valore numerico, Quantità con prezzo proprio). Se il
	 * gruppo indica una Quantità della riga (`subtotal_quantity_field_id`), le opzioni a prezzo fisso sono moltiplicate
	 * per essa e quelle a scaglioni scelgono la fascia con essa (come una riga sorgente del Totale con moltiplicatore);
	 * senza, un'opzione a scaglioni non contribuisce. Una Quantità con prezzo proprio non è mai un moltiplicatore
	 * (QP-004) e conta col suo prezzo.
	 *
	 * Gemello JS: `calculations.js::computeRowSubtotal()`, vettori in `tests/fixtures/parity/repeater.json`.
	 *
	 * @param array<string, mixed>                $group        Gruppo (configurazione, anche espansa).
	 * @param array<string, array<string, mixed>> $fields_by_id Campi in forma espansa.
	 * @param array<string, mixed>                $values       Valori in forma espansa.
	 * @param int|string                          $row_key      Chiave della riga.
	 * @return float
	 */
	public function compute_row_subtotal( array $group, array $fields_by_id, array $values, $row_key ): float {
		$evaluator      = new ConditionEvaluator();
		$group_id       = (string) ( $group['id'] ?? '' );
		$multiplier_id  = (string) ( $group['subtotal_quantity_field_id'] ?? '' );
		$multiplier_id  = '' !== $multiplier_id ? RepeaterExpander::virtual_id( $multiplier_id, $row_key ) : '';
		$multiplier     = '' !== $multiplier_id ? ( $fields_by_id[ $multiplier_id ] ?? null ) : null;
		$quantity_value = null;
		$total          = 0.0;

		if ( null !== $multiplier && ( 'quantity' !== ( $multiplier['type'] ?? '' ) || QuantityField::has_own_pricing( $multiplier ) ) ) {
			$multiplier = null;
		}

		if ( null !== $multiplier ) {
			$quantity_value = self::resolve_quantity_value( $multiplier, $values[ $multiplier_id ] ?? '' );
		}

		foreach ( $fields_by_id as $field_id => $field ) {
			$parent = (string) ( $field[ RepeaterExpander::PARENT ] ?? '' );
			$row    = (string) ( $field[ RepeaterExpander::ROW ] ?? '' );

			if ( $parent !== $group_id || $row !== (string) $row_key ) {
				continue;
			}

			$type = (string) ( $field['type'] ?? '' );

			if ( ! in_array( $type, array( 'radio', 'checkbox', 'select', 'quantity' ), true ) || ! $evaluator->is_field_visible( $field, $fields_by_id, $values ) ) {
				continue;
			}

			if ( 'quantity' === $type ) {
				if ( QuantityField::has_own_pricing( $field ) ) {
					$qty    = (int) ( new QuantityField() )->sanitize_value( $values[ $field_id ] ?? '', $field );
					$total += QuantityField::price_for_quantity( $field, $qty ) ?? 0.0;
				}

				continue;
			}

			$result = self::sum_selected_option_values( $field, $values[ $field_id ] ?? '', $quantity_value );
			$total += ( null !== $quantity_value ? $result['fixed_sum'] * $quantity_value : $result['fixed_sum'] ) + $result['tiered_sum'];
		}

		return $total;
	}

	/**
	 * Somma i contributi delle sole opzioni effettivamente selezionate
	 * (stringa singola per select/radio a scelta singola, array per checkbox/
	 * select a scelta multipla — stessa forma già usata da
	 * `AbstractField::validate_choice_value()`), separati in due accumulatori
	 * (§15.3): `fixed_sum` per le opzioni a prezzo fisso, `tiered_sum` per le
	 * opzioni a scaglioni, il cui prezzo è già risolto per la quantità data
	 * — **mai** da moltiplicare di nuovo dal chiamante.
	 *
	 * @param array<string, mixed> $source_field    Configurazione del campo sorgente (con `options`).
	 * @param mixed                $submitted_value Valore sottomesso per quel campo.
	 * @param int|null             $quantity        Quantità già risolta del campo Quantità collegato alla riga, o `null` se nessuna collegata (o modalità `sum_all`) — un'opzione a scaglioni senza quantità non contribuisce (SC-005).
	 * @return array{fixed_sum: float, tiered_sum: float}
	 */
	private static function sum_selected_option_values( array $source_field, $submitted_value, ?int $quantity ): array {
		// Solo valori scalari: un array annidato (richiesta manomessa) non è un'opzione e darebbe un avviso PHP (P-17).
		$selected = is_array( $submitted_value )
			? array_map( 'strval', array_filter( $submitted_value, 'is_scalar' ) )
			: array( (string) $submitted_value );

		$fixed_sum  = 0.0;
		$tiered_sum = 0.0;

		foreach ( ChoiceOptions::normalize( (array) ( $source_field['options'] ?? array() ) ) as $option ) {
			if ( ! in_array( $option['label'], $selected, true ) ) {
				continue;
			}

			if ( 'tiered' === ( $option['pricing_mode'] ?? '' ) ) {
				if ( null !== $quantity ) {
					$tiered_sum += TieredPricingResolver::resolve( $option, $quantity ) ?? 0.0;
				}

				continue;
			}

			if ( null === $option['value'] ) {
				continue;
			}

			$fixed_sum += (float) $option['value'];
		}

		return array(
			'fixed_sum'  => $fixed_sum,
			'tiered_sum' => $tiered_sum,
		);
	}

	/**
	 * Moltiplicatore per LF-007 — `1.0` (nessun effetto, somma diretta
	 * invariata) se il campo Quantità associato non esiste più o non è
	 * realmente di tipo `quantity` (riferimento dangling, tollerato).
	 *
	 * @param array<string, mixed>|null $quantity_field Configurazione del campo Quantità associato, o `null` se non trovato.
	 * @param mixed                     $raw_value      Valore sottomesso per quel campo.
	 * @return float
	 */
	private static function quantity_multiplier( ?array $quantity_field, $raw_value ): float {
		if ( null === $quantity_field || 'quantity' !== ( $quantity_field['type'] ?? '' ) ) {
			return 1.0;
		}

		return (float) ( new QuantityField() )->sanitize_value( $raw_value, $quantity_field );
	}

	/**
	 * Valore intero effettivo del campo Quantità collegato, per
	 * `TieredPricingResolver` (§15.3) — a differenza di `quantity_multiplier()`
	 * (che ritorna `1.0` come "nessun effetto" quando il riferimento è
	 * assente/non valido), qui `null` significa "nessuna quantità con cui
	 * risolvere una fascia", un concetto distinto da "moltiplica per 1" —
	 * due metodi separati invece di uno solo con una semantica ambigua a
	 * seconda del chiamante.
	 *
	 * @param array<string, mixed>|null $quantity_field Configurazione del campo Quantità associato, o `null` se non trovato.
	 * @param mixed                     $raw_value      Valore sottomesso per quel campo.
	 * @return int|null
	 */
	private static function resolve_quantity_value( ?array $quantity_field, $raw_value ): ?int {
		if ( null === $quantity_field || 'quantity' !== ( $quantity_field['type'] ?? '' ) ) {
			return null;
		}

		return (int) ( new QuantityField() )->sanitize_value( $raw_value, $quantity_field );
	}
}
