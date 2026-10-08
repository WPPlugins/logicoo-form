<?php
/**
 * Regola: campo obbligatorio.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controllo di obbligatorietà (`! empty( $field['required'] ) && $val_trimmed === ''`).
 * A differenza delle altre regole, questa viene interpellata anche quando
 * il valore è vuoto (è l'unica che decide se il vuoto è un errore).
 */
final class RequiredRule implements RuleInterface {

	/**
	 * @param string               $value Valore già stringa e trim-ato (può essere vuoto).
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string|null
	 */
	public function check( string $value, array $field ): ?string {
		if ( empty( $field['required'] ) ) {
			return null;
		}

		if ( '' !== $value ) {
			return null;
		}

		return sprintf(
			/* translators: %s: etichetta del campo. */
			__( 'The field "%s" is required.', 'logicoo-form' ),
			(string) ( $field['label'] ?? '' )
		);
	}
}
