<?php
/**
 * Tipo di campo: Totale quantità.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Calculation\TotalQuantityCalculator;
use LogicooForm\Sanitization\RangeSanitizer;
use LogicooForm\Support\NumberNormalizer;
use LogicooForm\Validation\ValidationResult;

/**
 * Campo calcolato che somma il valore di uno o più
 * campi Quantità del form, non il valore di opzioni a scelta (quello resta
 * compito del campo "Totale valore/i", `TotalField`). Stesso principio "mai
 * fidarsi del client" del campo gemello: sempre di sola lettura per il
 * compilatore, `sanitize_value()` ignora sempre `$raw_value` e ricalcola
 * server-side tramite `Calculation\TotalQuantityCalculator`.
 *
 * `source_fields`: array di righe `{field_id}` — ogni riga referenzia
 * direttamente un campo Quantità (nessun moltiplicatore, a differenza di
 * `TotalField::source_fields`: qui il campo sorgente stesso È già il valore
 * numerico da sommare). `sum_all`: se `true`, ignora `source_fields` e somma
 * ogni campo Quantità del form — stesso pattern di `TotalField::sum_all`.
 */
final class TotalQuantityField extends AbstractField {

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
		return 'total_quantity';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Total quantity', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'label'             => __( 'Total quantity', 'logicoo-form' ),
			'sum_all'           => false,
			'source_fields'     => array(),
			'display_mode'      => 'number',
			'decimals'          => 0,
			'currency_symbol'   => '',
			'currency_position' => 'before',
		);
	}

	/**
	 * Ignora sempre `$raw_value` — ricalcola tramite
	 * `TotalQuantityCalculator::compute()` leggendo
	 * `$context['submitted']`/`$context['fields_by_id']`.
	 *
	 * {@inheritDoc}
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $raw_value );

		$fields_by_id = (array) ( $context['fields_by_id'] ?? array() );
		$submitted    = (array) ( $context['submitted'] ?? array() );
		$total        = ( new TotalQuantityCalculator() )->compute( $field, $fields_by_id, $submitted );

		return self::format_total( $total, $field );
	}

	/**
	 * Mai un campo obbligatorio bloccante: il compilatore non fornisce mai
	 * un valore per questo campo, non ha senso richiederne uno.
	 *
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $value, $field, $context );

		return ValidationResult::success();
	}

	/**
	 * Markup di sola visualizzazione — mai un `<input>` sottomesso. Stessa
	 * classe `logicoo-form-total-value` di `TotalField::render()` (eredita
	 * automaticamente le stesse impostazioni di formattazione globale,
	 * "Impostazioni / Stile globale dei form" § Campo Totale), ma
	 * `data-logicoo-form-total-quantity` (non
	 * `data-logicoo-form-total`) per restare distinguibile lato JS
	 * (`assets/frontend/js/form-core.js::applyCalculations()`,
	 * `assets/frontend/js/summary.js::readRows()`).
	 *
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		unset( $context );

		$output = sprintf(
			'<output class="logicoo-form-total-value" id="%1$s" data-logicoo-form-total-quantity="%2$s" aria-live="polite">%3$s</output>',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( (string) ( $field['id'] ?? '' ) ),
			esc_html( self::format_total( 0.0, $field ) )
		);

		return $this->render_wrapper( $field, $output );
	}

	/**
	 * Stessa formattazione di `TotalField::format_total()` (numero semplice o
	 * con simbolo/unità, decimali configurabili) — duplicata deliberatamente
	 * (nessuna classe base condivisa introdotta per 2 righe di codice, stesso
	 * principio già applicato ad ogni `FieldTypeInterface`, ognuna un file
	 * autosufficiente).
	 *
	 * @param float                $total Totale calcolato.
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	private static function format_total( float $total, array $field ): string {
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
