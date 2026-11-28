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
		$patterns = array(
			'numbers'      => '/^[0-9]+$/',
			'letters'      => '/^[\p{L} ]+$/u',
			'alphanumeric' => '/^[\p{L}0-9 ]+$/u',
		);
		$pattern  = $patterns[ (string) ( $field['input_type'] ?? 'any' ) ] ?? null;

		if ( null === $pattern || 1 === preg_match( $pattern, $value ) ) {
			return null;
		}

		return $this->messages( $field )['pattern'];
	}

	/**
	 * VE — testi della regola per questo campo, senza un valore da controllare (catalogo dei messaggi nella pagina,
	 * `Frontend\ErrorTexts`, docs/ARCHITECTURE.md §60): codice → messaggio, gli stessi che restituisce `check()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function messages( array $field ): array {
		switch ( (string) ( $field['input_type'] ?? 'any' ) ) {
			case 'numbers':
				/* translators: %s: field label. */
				$message = __( 'The field "%s" only accepts digits (0-9).', 'logicoo-form' );
				break;

			case 'letters':
				/* translators: %s: field label. */
				$message = __( 'The field "%s" only accepts letters.', 'logicoo-form' );
				break;

			case 'alphanumeric':
				/* translators: %s: field label. */
				$message = __( 'The field "%s" only accepts letters and numbers.', 'logicoo-form' );
				break;

			default:
				return array();
		}

		return array( 'pattern' => sprintf( $message, (string) ( $field['label'] ?? '' ) ) );
	}
}
