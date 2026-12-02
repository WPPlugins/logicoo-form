<?php
/**
 * Tipo di campo: selezione (select).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo selezione: `options[]`, `selection_mode` (`single`/`multiple`,
 * con `<select multiple>` e nome `[]` in modalità multipla). `searchable`
 * attiva/disattiva l'enhancement JS `select-search.js`, che aggiunge un
 * campo di ricerca per filtrare le opzioni — un'aggiunta puramente
 * progressive-enhancement (`data-searchable="1"` sul markup, mai una
 * differenza nel `<select>` nativo stesso), funziona identicamente per
 * `single`/`multiple`.
 */
final class SelectField extends AbstractField implements AcceptsArrayValue {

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
		return 'select';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Select', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'options'        => array( __( 'Option 1', 'logicoo-form' ) ),
			'selection_mode' => 'single',
			'placeholder'    => '',
			'searchable'     => false,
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
		$multiple = self::is_multiple( $field );
		$name     = $multiple ? $this->field_name( $field ) . '[]' : $this->field_name( $field );
		$selected = (array) ( $context['value'] ?? array() );

		$options_html = '';

		if ( ! $multiple ) {
			$placeholder = '' !== (string) ( $field['placeholder'] ?? '' )
				? (string) $field['placeholder']
				: __( 'Select an option…', 'logicoo-form' );

			/*
			 * `disabled` + `hidden`: senza questi attributi il segnaposto
			 * sarebbe un'opzione scelta a tutti gli effetti, selezionabile di nuovo
			 * dal menu a tendina insieme alle opzioni reali — un valore
			 * vuoto indistinguibile da "l'utente ha scelto deliberatamente
			 * questa voce". `disabled` impedisce di riselezionarlo (resta
			 * comunque il valore iniziale mostrato quando nessuna opzione è
			 * già selezionata — l'algoritmo nativo del browser per la
			 * "prima opzione" ignora lo stato disabled); `hidden` lo
			 * nasconde anche dall'elenco visibile quando il menu si apre
			 * (supportato dai browser moderni). `selected` esplicito solo
			 * quando non c'è ancora un valore, per non farlo ricomparire
			 * come selezionato sopra un'opzione reale già scelta (es.
			 * ri-rendering di un'entry salvata).
			 */
			$options_html .= sprintf(
				'<option value="" disabled hidden%s>%s</option>',
				array() === $selected ? ' selected' : '',
				esc_html( $placeholder )
			);
		}

		// `ChoiceOptions::normalize()` legge sia la forma semplice (stringa) sia
		// quella con valore (`{label, value}`, LF-001) — il valore numerico non
		// entra mai nell'HTML sottomesso, che resta `value="{label}"`.
		foreach ( ChoiceOptions::normalize( (array) ( $field['options'] ?? array() ) ) as $row ) {
			$option        = $row['label'];
			$options_html .= sprintf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $option ),
				in_array( $option, $selected, true ) ? ' selected' : '',
				esc_html( $row['display_label'] ?? $option )
			);
		}

		$select = sprintf(
			'<select class="logicoo-form-select" id="%1$s" name="%2$s"%3$s%4$s%5$s>%6$s</select>',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( $name ),
			! empty( $field['required'] ) ? ' required' : '',
			$multiple ? ' multiple' : '',
			! empty( $field['searchable'] ) ? ' data-searchable="1"' : '',
			$options_html
		);

		return $this->render_wrapper( $field, $select );
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return bool
	 */
	private static function is_multiple( array $field ): bool {
		return 'multiple' === (string) ( $field['selection_mode'] ?? 'single' );
	}
}
