<?php
/**
 * Tipo di campo: pulsante radio.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo pulsante radio: `options[]`, sempre scelta singola (nessuna
 * `selection_mode`).
 */
final class RadioField extends AbstractField {

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'radio';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Radio button', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'options' => array( __( 'Option 1', 'logicoo-form' ) ),
		);
	}

	/**
	 * VE — messaggi del campo per il catalogo nella pagina (docs/ARCHITECTURE.md §60), gli stessi di `validate()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		return self::places_texts( $field );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		return $this->validate_choice_value( $value, $field, false );
	}

	/**
	 * P-19 — il valore salvato è l'etichetta dell'opzione scelta (`AbstractField::sanitize_choice_value()`).
	 *
	 * {@inheritDoc}
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $context );

		return $this->sanitize_choice_value( $raw_value, $field );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		$name         = $this->field_name( $field );
		$selected     = (string) ( $context['value'] ?? '' );
		$options_html = '';
		$is_first     = true;

		// L'id va sulla prima opzione soltanto (univoco nella pagina, non c'è un
		// target "corretto" tra più radio con lo stesso name): il titolo del
		// gruppo non è un label for ma un role="group" (render_wrapper con
		// $as_group), così nessun radio ha due etichette (REQ-T-05).
		// `ChoiceOptions::normalize()` legge sia la forma semplice (stringa) sia
		// quella con valore (`{label, value}`, LF-001) — il valore numerico non
		// entra mai nell'HTML sottomesso, che resta `value="{label}"`.
		foreach ( ChoiceOptions::normalize( (array) ( $field['options'] ?? array() ) ) as $row ) {
			$option = $row['label'];

			$options_html .= sprintf(
				'<label class="logicoo-form-choice-option"><input type="radio" class="logicoo-form-choice-input"%1$s name="%2$s" value="%3$s"%4$s%5$s> %6$s</label>',
				$is_first ? ' id="' . esc_attr( $this->field_input_id( $field ) ) . '"' : '',
				esc_attr( $name ),
				esc_attr( $option ),
				$option === $selected ? ' checked' : '',
				! empty( $field['required'] ) ? ' required' : '',
				esc_html( $row['display_label'] ?? $option )
			);

			$is_first = false;
		}

		return $this->render_wrapper( $field, '<div class="logicoo-form-choice-group">' . $options_html . '</div>', true );
	}
}
