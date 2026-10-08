<?php
/**
 * Tipo di campo: casella di controllo (checkbox).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo checkbox: `options[]`, `selection_mode` (`multiple` default —
 * checkbox reali con nome `[]` — o `single` — renderizzate come
 * `<input type="radio">` con lo stesso `name`).
 *
 * **Nota di comportamento**: l'attributo HTML `required` è messo solo sulla
 * prima opzione, mai su tutte, in entrambe le modalità — il gruppo di
 * checkbox con `required` su un solo elemento non impedisce comunque
 * nativamente l'invio senza selezione: la vera validazione "almeno
 * un'opzione" è quella server-side in `validate()`, indipendente da questo
 * attributo. Vedi `RadioField`, dove invece
 * `required` è su ogni opzione perché per i radio nativi funziona davvero.
 */
final class CheckboxField extends AbstractField implements AcceptsArrayValue {

	/**
	 * {@inheritDoc}
	 *
	 * Solo in modalità multipla (nome `field_{id}[]`).
	 */
	public function accepts_array( array $field ): bool {
		return self::is_multiple( $field );
	}


	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'checkbox';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Checkbox', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'options'        => array( __( 'Option 1', 'logicoo-form' ) ),
			'selection_mode' => 'multiple',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		return $this->validate_choice_value( $value, $field, self::is_multiple( $field ) );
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
		$multiple   = self::is_multiple( $field );
		$input_type = $multiple ? 'checkbox' : 'radio';
		$name       = $multiple ? $this->field_name( $field ) . '[]' : $this->field_name( $field );
		$selected   = (array) ( $context['value'] ?? array() );

		$options_html = '';
		$is_first     = true;

		// L'id va sulla prima opzione soltanto (ancora per l'invio/errori di
		// validazione, univoco nella pagina): il titolo del gruppo non è un
		// label for ma un role="group" (render_wrapper con $as_group), così
		// nessun controllo ha due etichette (REQ-T-05).
		// ChoiceOptions normalizza sia la forma semplice (stringa) sia quella
		// con valore (label/value, LF-001): il valore numerico non entra mai
		// nell'HTML sottomesso, che resta il testo dell'etichetta.
		foreach ( ChoiceOptions::normalize( (array) ( $field['options'] ?? array() ) ) as $row ) {
			$option = $row['label'];

			$options_html .= sprintf(
				'<label class="logicoo-form-choice-option"><input type="%1$s" class="logicoo-form-choice-input"%2$s name="%3$s" value="%4$s"%5$s%6$s> %7$s</label>',
				esc_attr( $input_type ),
				$is_first ? ' id="' . esc_attr( $this->field_input_id( $field ) ) . '"' : '',
				esc_attr( $name ),
				esc_attr( $option ),
				in_array( $option, $selected, true ) ? ' checked' : '',
				( $is_first && ! empty( $field['required'] ) ) ? ' required' : '',
				esc_html( $option )
			);

			$is_first = false;
		}

		return $this->render_wrapper( $field, '<div class="logicoo-form-choice-group">' . $options_html . '</div>', true );
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return bool
	 */
	private static function is_multiple( array $field ): bool {
		return 'single' !== (string) ( $field['selection_mode'] ?? 'multiple' );
	}
}
