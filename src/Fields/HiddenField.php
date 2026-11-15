<?php
/**
 * Tipo di campo: Nascosto.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Sanitization\SubmittedTextSanitizer;
use LogicooForm\Validation\ValidationResult;

/**
 * Campo Nascosto (WD-C2, docs/ARCHITECTURE.md §52.3): un solo `<input type="hidden">`, senza etichetta né contenitore
 * visibile. Il valore viene dal valore predefinito, da un addon (valore iniziale, WD-C1) o da uno script della pagina;
 * si salva come testo e compare in Risposte, CSV, privacy e segnaposto.
 *
 * Non è mai obbligatorio e non dà mai un errore: il visitatore non lo vede e non potrebbe correggerlo. Un valore più
 * lungo di 2.000 caratteri viene troncato in `sanitize_value()`, prima dei controlli di lunghezza.
 */
final class HiddenField extends AbstractField {

	/**
	 * Tipo.
	 */
	public const TYPE = 'hidden';

	/**
	 * Lunghezza massima del valore salvato.
	 */
	public const MAX_LENGTH = 2000;

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Hidden', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'default_value' => '',
		);
	}

	/**
	 * Nessun controllo di lunghezza nella pipeline: il valore è già troncato da `sanitize_value()`.
	 *
	 * @return int
	 */
	protected function default_max_value_length(): int {
		return 0;
	}

	/**
	 * Testo su una riga, al massimo 2.000 caratteri; un array (valore manomesso) diventa vuoto.
	 *
	 * @param mixed                $raw_value Valore grezzo, già senza slash.
	 * @param array<string, mixed> $field     Configurazione del campo.
	 * @param array<string, mixed> $context   Contesto (non usato).
	 * @return string
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $field, $context );

		if ( ! is_scalar( $raw_value ) ) {
			return '';
		}

		$value = SubmittedTextSanitizer::text( (string) $raw_value );

		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::MAX_LENGTH ) : substr( $value, 0, self::MAX_LENGTH );
	}

	/**
	 * Sempre valido: `required` è ignorato (WD-C2).
	 *
	 * @param mixed                $value   Valore.
	 * @param array<string, mixed> $field   Configurazione del campo.
	 * @param array<string, mixed> $context Contesto.
	 * @return ValidationResult
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $value, $field, $context );

		return ValidationResult::success();
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		$value = array_key_exists( 'value', $context ) && null !== $context['value'] ? $context['value'] : ( $field['default_value'] ?? '' );

		return sprintf(
			'<input type="hidden" id="%1$s" name="%2$s" value="%3$s">',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( $this->field_name( $field ) ),
			esc_attr( is_scalar( $value ) ? (string) $value : '' )
		);
	}
}
