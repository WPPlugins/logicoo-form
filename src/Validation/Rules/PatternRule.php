<?php
/**
 * Regola: pattern in base al tipo di carattere consentito (`input_type`).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controlli `input_type` per i campi `text`/`textarea`: `numbers` solo
 * cifre, `letters` solo lettere unicode-aware (`\p{L}`), `alphanumeric`
 * lettere+cifre, `any` nessun controllo. Usata da
 * `Fields\TextField` e `Fields\TextareaField`.
 */
final class PatternRule implements RuleInterface {

	/**
	 * @param string               $value Valore già stringa, trim-ato, non vuoto.
	 * @param array<string, mixed> $field Configurazione del campo (letta `input_type`).
	 * @return string|null
	 */
	public function check( string $value, array $field ): ?string {
		$input_type = (string) ( $field['input_type'] ?? 'any' );

		switch ( $input_type ) {
			case 'numbers':
				$pattern = '/^[0-9]+$/';
				/* translators: %s: etichetta del campo. */
				$message = __( 'The field "%s" only accepts digits (0-9).', 'logicoo-form' );
				break;

			case 'letters':
				$pattern = '/^[\p{L} ]+$/u';
				/* translators: %s: etichetta del campo. */
				$message = __( 'The field "%s" only accepts letters.', 'logicoo-form' );
				break;

			case 'alphanumeric':
				$pattern = '/^[\p{L}0-9 ]+$/u';
				/* translators: %s: etichetta del campo. */
				$message = __( 'The field "%s" only accepts letters and numbers.', 'logicoo-form' );
				break;

			default:
				return null;
		}

		if ( 1 === preg_match( $pattern, $value ) ) {
			return null;
		}

		return sprintf( $message, (string) ( $field['label'] ?? '' ) );
	}
}
