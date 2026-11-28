<?php
/**
 * Tipo di campo: area di testo.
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
 * Tipo di campo area di testo: stesse proprietà di `TextField` (`placeholder`,
 * `maxlength`/`minlength`, `input_type`) più `single_line` — quando attivo,
 * il campo è renderizzato come `<input type="text">` invece di `<textarea>`.
 */
final class TextareaField extends AbstractField {

	/**
	 * {@inheritDoc}
	 */
	protected function default_max_value_length(): int {
		return self::MAX_LENGTH_MULTI_LINE;
	}


	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'textarea';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Text area', 'logicoo-form' );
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
			'single_line' => false,
		);
	}

	/**
	 * VE — messaggi del campo per il catalogo nella pagina (docs/ARCHITECTURE.md §60), gli stessi di `validate()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		return self::rule_texts( $field, array( new PatternRule(), new LengthRule() ) );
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

		if ( ! empty( $field['single_line'] ) ) {
			return $this->render_wrapper( $field, $this->render_single_line_input( $field, $value ) );
		}

		$textarea = sprintf(
			'<textarea class="logicoo-form-textarea" id="%1$s" name="%2$s"%3$s%4$s%5$s%6$s>%7$s</textarea>',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( $this->field_name( $field ) ),
			! empty( $field['required'] ) ? ' required' : '',
			'' !== (string) ( $field['placeholder'] ?? '' ) ? ' placeholder="' . esc_attr( (string) $field['placeholder'] ) . '"' : '',
			(int) ( $field['maxlength'] ?? 0 ) > 0 ? ' maxlength="' . (int) $field['maxlength'] . '"' : '',
			(int) ( $field['minlength'] ?? 0 ) > 0 ? ' minlength="' . (int) $field['minlength'] . '"' : '',
			esc_textarea( $value )
		);

		return $this->render_wrapper( $field, $textarea );
	}

	/**
	 * Variante "riga singola": stesso set di attributi di `TextField`, ma
	 * definita qui (non delegata a `TextField`) perché resta un'opzione
	 * dello stesso tipo `textarea`, non un tipo distinto.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @param string               $value Valore corrente.
	 * @return string
	 */
	private function render_single_line_input( array $field, string $value ): string {
		return sprintf(
			'<input class="logicoo-form-input" type="text" id="%1$s" name="%2$s" value="%3$s"%4$s%5$s%6$s%7$s>',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( $this->field_name( $field ) ),
			esc_attr( $value ),
			! empty( $field['required'] ) ? ' required' : '',
			'' !== (string) ( $field['placeholder'] ?? '' ) ? ' placeholder="' . esc_attr( (string) $field['placeholder'] ) . '"' : '',
			(int) ( $field['maxlength'] ?? 0 ) > 0 ? ' maxlength="' . (int) $field['maxlength'] . '"' : '',
			(int) ( $field['minlength'] ?? 0 ) > 0 ? ' minlength="' . (int) $field['minlength'] . '"' : ''
		);
	}
}
