<?php
/**
 * Regola: lunghezza minima/massima.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controlli `minlength`/`maxlength`, con `mb_strlen()` per un conteggio
 * unicode-aware (coerente col resto della validazione — vedi `PatternRule`). Usata da
 * `Fields\TextField` e `Fields\TextareaField`.
 */
final class LengthRule implements RuleInterface {

	/**
	 * @param string               $value Valore già stringa, trim-ato, non vuoto.
	 * @param array<string, mixed> $field Configurazione del campo (`minlength`/`maxlength`, entrambi opzionali, `0` = nessun limite).
	 * @return string|null
	 */
	public function check( string $value, array $field ): ?string {
		$min    = isset( $field['minlength'] ) ? (int) $field['minlength'] : 0;
		$max    = isset( $field['maxlength'] ) ? (int) $field['maxlength'] : 0;
		$length = mb_strlen( $value );

		if ( $min > 0 && $length < $min ) {
			return sprintf(
				/* translators: 1: etichetta del campo, 2: numero minimo di caratteri. */
				__( 'The field "%1$s" must contain at least %2$d characters.', 'logicoo-form' ),
				(string) ( $field['label'] ?? '' ),
				$min
			);
		}

		if ( $max > 0 && $length > $max ) {
			return sprintf(
				/* translators: 1: etichetta del campo, 2: numero massimo di caratteri. */
				__( 'The field "%1$s" must not exceed %2$d characters.', 'logicoo-form' ),
				(string) ( $field['label'] ?? '' ),
				$max
			);
		}

		return null;
	}
}
