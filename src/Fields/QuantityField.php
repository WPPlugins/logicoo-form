<?php
/**
 * Tipo di campo: quantità (numerico).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Calculation\TieredPricingResolver;
use LogicooForm\Sanitization\NumericValueSanitizer;
use LogicooForm\Support\NumberNormalizer;
use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo quantità: `qty_min`, `qty_max`, `qty_default`, `qty_step`,
 * `qty_show_limits`, `qty_manual_input`.
 *
 * **Requisito di accessibilità obbligatorio (REQ-T-05)**: l'`<input
 * type="number">` qui è **sempre modificabile direttamente**, mai
 * `readonly` lato server, indipendentemente da `qty_manual_input` — per non
 * lasciare i pulsanti +/− JavaScript come unico modo di modificare il
 * valore. I pulsanti +/− (`assets/frontend/js/quantity-stepper.js`) sono
 * un enhancement JS opzionale sovrapposto, mai l'unico modo di interagire
 * col campo (docs/ARCHITECTURE.md §4.12).
 */
final class QuantityField extends AbstractField {

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'quantity';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Quantity', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'label'            => __( 'Quantity', 'logicoo-form' ),
			'qty_min'          => 0,
			'qty_max'          => 10,
			'qty_default'      => 0,
			'qty_step'         => 1,
			'qty_show_limits'  => true,
			'qty_manual_input' => false,
			'qty_pricing_mode' => 'none',
			'qty_unit_price'   => '',
			'tiers'            => array(),
			'tier_calc_mode'   => 'unit',
			'tier_overflow'    => 'block',
		);
	}

	/**
	 * Vero se il campo porta un prezzo proprio valido (QP-001): `fixed` con
	 * prezzo unitario numerico, oppure `tiered` con fasce coerenti (stessa
	 * regola di degrado di `ChoiceOptions`: fasce incoerenti = nessun
	 * prezzo, mai un calcolo indefinito). Assenza della chiave = `none`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return bool
	 */
	public static function has_own_pricing( array $field ): bool {
		$mode = (string) ( $field['qty_pricing_mode'] ?? 'none' );

		if ( 'fixed' === $mode ) {
			return null !== NumericValueSanitizer::sanitize_optional( $field['qty_unit_price'] ?? null );
		}

		return 'tiered' === $mode && null !== self::tiered_option( $field );
	}

	/**
	 * Contributo del campo alla quantità data (QP-001/QP-002), o `null` se
	 * il campo non ha un prezzo proprio o la quantità non è risolvibile
	 * (overflow bloccante, prezzo di fascia assente) — stessa distinzione
	 * "nessun valore" / "zero" di `TieredPricingResolver::resolve()`.
	 *
	 * @param array<string, mixed> $field    Configurazione del campo.
	 * @param int                  $quantity Quantità intera sottomessa.
	 * @return float|null
	 */
	public static function price_for_quantity( array $field, int $quantity ): ?float {
		if ( ! self::has_own_pricing( $field ) ) {
			return null;
		}

		if ( 'fixed' === $field['qty_pricing_mode'] ) {
			return (float) NumericValueSanitizer::sanitize_optional( $field['qty_unit_price'] ) * $quantity;
		}

		return TieredPricingResolver::resolve( (array) self::tiered_option( $field ), $quantity );
	}

	/**
	 * Configurazione di prezzo già normalizzata per il frontend
	 * (`FormRenderer::render_field_config()`, mirror JS in
	 * `calculations.js`), o `null` senza un prezzo proprio valido.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, mixed>|null
	 */
	public static function pricing_config( array $field ): ?array {
		if ( ! self::has_own_pricing( $field ) ) {
			return null;
		}

		if ( 'fixed' === $field['qty_pricing_mode'] ) {
			return array(
				'mode'       => 'fixed',
				'unit_price' => (string) NumericValueSanitizer::sanitize_optional( $field['qty_unit_price'] ),
			);
		}

		$option = (array) self::tiered_option( $field );

		return array(
			'mode'           => 'tiered',
			'tiers'          => $option['tiers'],
			'tier_calc_mode' => $option['tier_calc_mode'],
			'tier_overflow'  => $option['tier_overflow'],
		);
	}
	/**
	 * Opzione sintetica a scaglioni costruita dalle proprietà del campo e
	 * normalizzata da `ChoiceOptions` (unica fonte di verità per fasce,
	 * modalità di calcolo e overflow, §24.3).
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, mixed>|null `null` se le fasce non sono coerenti.
	 */
	private static function tiered_option( array $field ): ?array {
		$rows = ChoiceOptions::normalize(
			array(
				array(
					'label'          => (string) ( $field['label'] ?? '' ),
					'pricing_mode'   => 'tiered',
					'tiers'          => (array) ( $field['tiers'] ?? array() ),
					'tier_calc_mode' => $field['tier_calc_mode'] ?? '',
					'tier_overflow'  => $field['tier_overflow'] ?? '',
				),
			)
		);

		return 'tiered' === ( $rows[0]['pricing_mode'] ?? '' ) ? $rows[0] : null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $field, $context );

		// M-06 — stessa lettura del JS (`toQuantity()` in `calculations.js`): parte intera del numero,
		// 0 se il valore non è un numero (`1e1` non vale più 10).
		$number = NumberNormalizer::parse( $raw_value );

		return null === $number ? 0 : (int) $number;
	}

	/**
	 * VE — messaggi del campo per il catalogo nella pagina (docs/ARCHITECTURE.md §60), gli stessi di `validate()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		$label = (string) ( $field['label'] ?? '' );
		$min   = isset( $field['qty_min'] ) ? (int) $field['qty_min'] : 0;
		$max   = isset( $field['qty_max'] ) ? (int) $field['qty_max'] : 10;
		$step  = isset( $field['qty_step'] ) ? (int) $field['qty_step'] : 1;
		$texts = array(
			/* translators: %s: field label. */
			'number'        => sprintf( __( 'The field "%s" must contain a number.', 'logicoo-form' ), $label ),
			/* translators: 1: field label, 2: minimum, 3: maximum. */
			'range'         => sprintf( __( 'The field "%1$s" must be between %2$d and %3$d.', 'logicoo-form' ), $label, $min, $max ),
			// Posti rimasti e scaglioni: il numero e l'opzione cambiano nella pagina, la frase resta fissa.
			/* translators: %s: field label. */
			'places_qty'    => sprintf( __( 'Not enough places are left for "%s": choose fewer places.', 'logicoo-form' ), $label ),
			/* translators: %s: field label. */
			'tier_overflow' => sprintf( __( 'The quantity entered in "%s" does not fall within any price tier.', 'logicoo-form' ), $label ),
		);

		if ( $step > 1 ) {
			/* translators: 1: field label, 2: allowed step. */
			$texts['step'] = sprintf( __( 'The "%1$s" field must increase in steps of %2$d from the minimum.', 'logicoo-form' ), $label, $step );
		}

		return $texts;
	}

	/**
	 * Gli attributi HTML5 nativi da soli sono puramente client-side e quindi
	 * aggirabili — qui viene aggiunto un controllo di range reale lato
	 * server come difesa in profondità, coerente con l'approccio generale
	 * del progetto (fonti uniche di verità, validazione server sempre
	 * autorevole).
	 *
	 * @inheritDoc
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$number = NumberNormalizer::parse( $value );

		$texts = $this->client_error_texts( $field );

		if ( null === $number ) {
			return ValidationResult::failure( array( $texts['number'] ) );
		}

		$min  = isset( $field['qty_min'] ) ? (int) $field['qty_min'] : 0;
		$max  = isset( $field['qty_max'] ) ? (int) $field['qty_max'] : 10;
		$step = isset( $field['qty_step'] ) ? (int) $field['qty_step'] : 1;
		$qty  = (int) $number;

		if ( $qty < $min || $qty > $max ) {
			return ValidationResult::failure( array( $texts['range'] ) );
		}

		if ( $step > 1 && 0 !== ( $qty - $min ) % $step ) {
			return ValidationResult::failure( array( $texts['step'] ) );
		}

		return ValidationResult::success();
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		$value = $context['value'] ?? ( $field['qty_default'] ?? 0 );

		$input = sprintf(
			'<input class="logicoo-form-input logicoo-form-quantity-input" type="number" id="%1$s" name="%2$s" value="%3$s" min="%4$s" max="%5$s" step="%6$s"%7$s>',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( $this->field_name( $field ) ),
			esc_attr( (string) (int) $value ),
			esc_attr( (string) (int) ( $field['qty_min'] ?? 0 ) ),
			esc_attr( (string) (int) ( $field['qty_max'] ?? 10 ) ),
			esc_attr( (string) (int) ( $field['qty_step'] ?? 1 ) ),
			! empty( $field['required'] ) ? ' required' : ''
		);

		if ( ! empty( $field['qty_show_limits'] ) ) {
			$input .= sprintf(
				'<span class="logicoo-form-quantity-limits">%s</span>',
				esc_html(
					sprintf(
						/* translators: 1: minimum quantity, 2: maximum quantity. */
						__( 'min %1$d / max %2$d', 'logicoo-form' ),
						(int) ( $field['qty_min'] ?? 0 ),
						(int) ( $field['qty_max'] ?? 10 )
					)
				)
			);
		}

		return $this->render_wrapper( $field, $input );
	}
}
