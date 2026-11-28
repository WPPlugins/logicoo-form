<?php
/**
 * Tipo di campo: sito web (URL).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\Rules\LengthRule;
use LogicooForm\Validation\Rules\UrlFormatRule;
use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo sito web (docs/SPECIFICATION.md §24, UR-001 – UR-006,
 * docs/ARCHITECTURE.md §22). `strict_format_enabled`
 * (default `true`, §22.1) determina sia la regola server-side interpellata
 * (`UrlFormatRule`, §22.2) sia il `type` HTML del controllo (§22.4) — con
 * `strict_format_enabled` disattivato il campo accetta qualunque testo non
 * vuoto, esattamente come digitato (UR-004), restando comunque soggetto a
 * obbligatorietà (UR-006) e ai limiti di lunghezza generali `minlength`/
 * `maxlength` (riuso diretto del meccanismo già esistente di `TextField`).
 */
final class UrlField extends AbstractField {

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'url';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Website', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'placeholder'           => '',
			'default_value'         => '',
			'strict_format_enabled' => true,
			'minlength'             => 0,
			'maxlength'             => 0,
		);
	}

	/**
	 * VE — messaggi del campo per il catalogo nella pagina (docs/ARCHITECTURE.md §60), gli stessi di `validate()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		return self::rule_texts( $field, ! empty( $field['strict_format_enabled'] ) ? array( new UrlFormatRule(), new LengthRule() ) : array( new LengthRule() ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$value = is_string( $value ) ? trim( $value ) : '';
		$rules = array();

		if ( ! empty( $field['strict_format_enabled'] ) ) {
			$rules[] = new UrlFormatRule();
		}

		$rules[] = new LengthRule();

		return $this->validate_text_value( $value, $field, $rules );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		$value = (string) ( $context['value'] ?? '' );

		// Valore predefinito (UR-001, §22.5): usato solo quando non c'è
		// ancora un valore reale da mostrare (`$context['value']` assente/
		// vuoto) — mai sovrascrive una rivisualizzazione dopo submission
		// classica fallita o una ripresa, stesso principio di
		// `rating_slider_default`.
		if ( '' === $value ) {
			$value = (string) ( $field['default_value'] ?? '' );
		}

		// `type`/`pattern` seguono la modalità (§22.4): la constraint validation nativa del
		// browser per `type="url"` richiede comunque uno schema, quindi
		// resterebbe bloccante anche a `strict_format_enabled` disattivato
		// se il tipo restasse fisso. `inputmode="url"` resta sempre presente
		// (ottimizzazione tastiera mobile, non una constraint di validità).
		$strict = ! empty( $field['strict_format_enabled'] );

		$input = sprintf(
			'<input class="logicoo-form-input" type="%1$s" inputmode="url" id="%2$s" name="%3$s" value="%4$s"%5$s%6$s%7$s%8$s%9$s>',
			$strict ? 'url' : 'text',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( $this->field_name( $field ) ),
			esc_attr( $value ),
			$strict ? ' pattern="' . esc_attr( 'https?://.+' ) . '"' : '',
			! empty( $field['required'] ) ? ' required' : '',
			'' !== (string) ( $field['placeholder'] ?? '' ) ? ' placeholder="' . esc_attr( (string) $field['placeholder'] ) . '"' : '',
			(int) ( $field['maxlength'] ?? 0 ) > 0 ? ' maxlength="' . (int) $field['maxlength'] . '"' : '',
			(int) ( $field['minlength'] ?? 0 ) > 0 ? ' minlength="' . (int) $field['minlength'] . '"' : ''
		);

		return $this->render_wrapper( $field, $input );
	}
}
