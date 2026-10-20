<?php
/**
 * Tipo di campo: Totale (LF-003/LF-004/LF-007).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Calculation\TieredPricingResolver;
use LogicooForm\Calculation\TotalCalculator;
use LogicooForm\Conditions\ConditionEvaluator;
use LogicooForm\Sanitization\RangeSanitizer;
use LogicooForm\Support\NumberNormalizer;
use LogicooForm\Validation\ValidationResult;

/**
 * Campo calcolato (`docs/SPECIFICATION.md` §14, LF-003 – LF-007). Sempre
 * di sola lettura per il compilatore: nessun
 * `<input name="...">` emesso da `render()` — rende strutturalmente
 * impossibile (non solo scoraggiato) un valore falsificato dal client, non
 * solo per convenzione. `sanitize_value()` **ignora sempre** `$raw_value` e
 * ricalcola server-side tramite `Calculation\TotalCalculator`, stesso
 * principio "mai fidarsi del client" già applicato a nonce/capability/
 * validazione in tutto il plugin (docs/ARCHITECTURE.md §11.2).
 *
 * `source_fields`: array di righe `{field_id, quantity_field_id}` —
 * `quantity_field_id` vuoto significa "somma diretta del valore opzione",
 * valorizzato significa "valore opzione × valore del campo Quantità
 * associato" (LF-007). Nel builder le righe si modificano con l'editor di
 * `assets/admin/js/builder/source-fields.js` (`docs/UX-SPECIFICATION.md` §3.7).
 *
 * `sum_all`:
 * se `true`, ignora `source_fields` e somma direttamente il valore delle
 * opzioni selezionate di **ogni** campo Radio/Checkbox/Select del form (mai
 * un moltiplicatore Quantità in questa modalità — quello resta disponibile
 * solo per riga esplicita in `source_fields`). Vedi
 * `Calculation\TotalCalculator::compute()` per il ramo di calcolo.
 */
final class TotalField extends AbstractField {

	/**
	 * {@inheritDoc}
	 *
	 * Il valore inviato è ignorato: il totale è ricalcolato dal server.
	 */
	protected function default_max_value_length(): int {
		return 0;
	}


	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'total';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Total value(s)', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'label'             => __( 'Total value(s)', 'logicoo-form' ),
			'sum_all'           => false,
			'source_fields'     => array(),
			'display_mode'      => 'number',
			'decimals'          => 0,
			'currency_symbol'   => '€',
			'currency_position' => 'before',
		);
	}

	/**
	 * Ignora sempre `$raw_value` (mai un valore proveniente da `$_POST`,
	 * §11.2) — ricalcola tramite `TotalCalculator::compute()` leggendo
	 * `$context['submitted']`/`$context['fields_by_id']`, popolati da
	 * `Submission\SubmissionController::collect_entry_data()`. Fuori da un
	 * contesto di submission reale (`$context` vuoto) il totale è
	 * semplicemente `0`, nessun campo sorgente da sommare.
	 *
	 * {@inheritDoc}
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $raw_value );

		$fields_by_id = (array) ( $context['fields_by_id'] ?? array() );
		$submitted    = (array) ( $context['submitted'] ?? array() );
		$total        = ( new TotalCalculator() )->compute( $field, $fields_by_id, $submitted );

		return self::format_total( $total, $field );
	}

	/**
	 * Mai un campo obbligatorio bloccante nel senso consueto (il compilatore
	 * non fornisce mai un valore per questo campo): ma (SC-004,
	 * `docs/ARCHITECTURE.md` §15.4) una quantità fuori da ogni fascia di
	 * un'opzione a scaglioni con `tier_overflow: 'block'` deve comunque
	 * impedire l'invio — non per il *valore* del Totale, ma per la
	 * *combinazione* opzione scelta + quantità collegata. La validazione
	 * legge gli altri valori dal `$context` (`submitted`/`fields_by_id`)
	 * passato da `ServerValidationPipeline`.
	 *
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $value );

		$fields_by_id = (array) ( $context['fields_by_id'] ?? array() );
		$submitted    = (array) ( $context['submitted'] ?? array() );
		$errors       = array();

		foreach ( (array) ( $field['source_fields'] ?? array() ) as $source ) {
			if ( ! is_array( $source ) ) {
				continue;
			}

			$own_source_id = (string) ( $source['field_id'] ?? '' );
			$own_source    = '' !== $own_source_id ? ( $fields_by_id[ $own_source_id ] ?? null ) : null;

			// QP-002: un Quantità con prezzo proprio a scaglioni con overflow
			// bloccante, sorgente diretto del Totale (righe visibili soltanto,
			// come nel calcolo): quantità fuori dalle fasce = invio bloccato.
			if ( is_array( $own_source ) && 'quantity' === ( $own_source['type'] ?? '' ) ) {
				$pricing = QuantityField::pricing_config( $own_source );
				$qty     = (int) ( new QuantityField() )->sanitize_value( $submitted[ $own_source_id ] ?? '', $own_source );

				// Quantità 0 = "non lo voglio": vale solo se il campo non è obbligatorio
				// (contributo 0, mai un blocco); un campo obbligatorio resta bloccato.
				if (
					null !== $pricing
					&& 'tiered' === $pricing['mode']
					&& 'block' === $pricing['tier_overflow']
					&& ( 0 !== $qty || ! empty( $own_source['required'] ) )
					&& ( new ConditionEvaluator() )->is_field_visible( $own_source, $fields_by_id, $submitted )
					&& null === QuantityField::price_for_quantity( $own_source, $qty )
				) {
					$errors[] = sprintf(
						/* translators: 1: label of the chosen option, 2: label of the linked Quantity field. */
						__( 'The quantity entered does not fall within any price tier configured for "%1$s" (field "%2$s").', 'logicoo-form' ),
						(string) ( $own_source['label'] ?? '' ),
						(string) ( $own_source['label'] ?? '' )
					);
				}

				continue;
			}

			$quantity_id = (string) ( $source['quantity_field_id'] ?? '' );

			if ( '' === $quantity_id || ! isset( $fields_by_id[ $quantity_id ] ) ) {
				continue;
			}

			$quantity_field = $fields_by_id[ $quantity_id ];

			if ( 'quantity' !== ( $quantity_field['type'] ?? '' ) ) {
				continue;
			}

			$source_id = (string) ( $source['field_id'] ?? '' );

			if ( '' === $source_id || ! isset( $fields_by_id[ $source_id ] ) ) {
				continue;
			}

			$quantity        = (int) ( new QuantityField() )->sanitize_value( $submitted[ $quantity_id ] ?? '', $quantity_field );
			$submitted_value = $submitted[ $source_id ] ?? '';
			// Solo valori scalari: un array annidato (richiesta manomessa) non è un'opzione e darebbe un avviso PHP (P-17).
			$selected = is_array( $submitted_value )
				? array_map( 'strval', array_filter( $submitted_value, 'is_scalar' ) )
				: array( (string) $submitted_value );

			foreach ( ChoiceOptions::normalize( (array) ( $fields_by_id[ $source_id ]['options'] ?? array() ) ) as $option ) {
				if ( 'tiered' !== ( $option['pricing_mode'] ?? '' ) || 'block' !== ( $option['tier_overflow'] ?? '' ) ) {
					continue;
				}

				if ( ! in_array( $option['label'], $selected, true ) ) {
					continue;
				}

				if ( null === TieredPricingResolver::resolve( $option, $quantity ) ) {
					$errors[] = sprintf(
						/* translators: 1: label of the chosen option, 2: label of the linked Quantity field. */
						__( 'The quantity entered does not fall within any price tier configured for "%1$s" (field "%2$s").', 'logicoo-form' ),
						(string) $option['label'],
						(string) ( $quantity_field['label'] ?? '' )
					);
				}
			}
		}

		return array() === $errors ? ValidationResult::success() : ValidationResult::failure( $errors );
	}

	/**
	 * Markup di sola visualizzazione — mai un `<input>` sottomesso. Il
	 * valore iniziale è sempre `0` formattato (nessun campo sorgente ancora
	 * selezionato all'apertura della pagina); l'aggiornamento dal vivo è
	 * responsabilità di `calculations.js` (LF-005),
	 * agganciato tramite `data-logicoo-form-total`.
	 *
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		unset( $context );

		$output = sprintf(
			'<output class="logicoo-form-total-value" id="%1$s" data-logicoo-form-total="%2$s" aria-live="polite">%3$s</output>',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( (string) ( $field['id'] ?? '' ) ),
			esc_html( self::format_total( 0.0, $field ) )
		);

		return $this->render_wrapper( $field, $output );
	}

	/**
	 * Proprietà di formato di un Totale (`format_total()`, `calculations.js::format()`), con i default se `$field` è
	 * `null`: le usa anche il subtotale per riga dei gruppi (RP-014).
	 *
	 * @param array<string, mixed>|null $field Campo Totale, o `null`.
	 * @return array{display_mode: string, decimals: int, currency_symbol: string, currency_position: string}
	 */
	public static function format_config( ?array $field ): array {
		$field = $field ?? array();

		return array(
			'display_mode'      => 'currency' === ( $field['display_mode'] ?? 'number' ) ? 'currency' : 'number',
			'decimals'          => RangeSanitizer::clamp_int( $field['decimals'] ?? 0, 0, 10, 0 ),
			'currency_symbol'   => (string) ( $field['currency_symbol'] ?? '' ),
			'currency_position' => 'after' === ( $field['currency_position'] ?? 'before' ) ? 'after' : 'before',
		);
	}

	/**
	 * Formattazione di visualizzazione (LF-004) — numero semplice o valuta,
	 * decimali configurabili (0-10, bloccati con `RangeSanitizer::clamp_int()`
	 * già esistente, nessun nuovo sanitizzatore per questo). Nessuna
	 * integrazione con un gateway di pagamento reale, solo testo.
	 *
	 * @param float                $total Totale calcolato.
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	public static function format_total( float $total, array $field ): string {
		$decimals = RangeSanitizer::clamp_int( $field['decimals'] ?? 0, 0, 10, 0 );
		// M-06 — stesso arrotondamento del JS (`LFF.Numbers.roundHalfUp()`), prima della formattazione.
		$number = number_format_i18n( NumberNormalizer::round_half_up( $total, $decimals ), $decimals );

		if ( 'currency' !== ( $field['display_mode'] ?? 'number' ) ) {
			return $number;
		}

		$symbol = (string) ( $field['currency_symbol'] ?? '' );

		return 'after' === ( $field['currency_position'] ?? 'before' )
			? $number . $symbol
			: $symbol . $number;
	}
}
