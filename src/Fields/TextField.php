<?php
/**
 * Tipo di campo: testo su singola riga.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\Rules\LengthRule;
use LogicooForm\Validation\Rules\PatternRule;
use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo testo base: supporta `placeholder`, `maxlength`/`minlength`,
 * `input_type` (`any`/`letters`/`numbers`/`alphanumeric`).
 */
final class TextField extends AbstractField {

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'text';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Text', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'placeholder' => '',
			'maxlength'   => 0,
			'minlength'   => 0,
			'input_type'  => 'any',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$value = is_string( $value ) ? trim( $value ) : '';

		return $this->validate_text_value( $value, $field, array( new PatternRule(), new LengthRule() ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		$value = (string) ( $context['value'] ?? '' );

		$input = sprintf(
			'<input class="logicoo-form-input" type="text" id="%1$s" name="%2$s" value="%3$s"%4$s%5$s%6$s%7$s>',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( $this->field_name( $field ) ),
			esc_attr( $value ),
			! empty( $field['required'] ) ? ' required' : '',
			'' !== (string) ( $field['placeholder'] ?? '' ) ? ' placeholder="' . esc_attr( (string) $field['placeholder'] ) . '"' : '',
			(int) ( $field['maxlength'] ?? 0 ) > 0 ? ' maxlength="' . (int) $field['maxlength'] . '"' : '',
			(int) ( $field['minlength'] ?? 0 ) > 0 ? ' minlength="' . (int) $field['minlength'] . '"' : ''
		);

		return $this->render_wrapper( $field, $input );
	}
}
