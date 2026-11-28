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
		$min      = isset( $field['minlength'] ) ? (int) $field['minlength'] : 0;
		$max      = isset( $field['maxlength'] ) ? (int) $field['maxlength'] : 0;
		$length   = mb_strlen( $value );
		$messages = $this->messages( $field );

		if ( $min > 0 && $length < $min ) {
			return $messages['too_short'];
		}

		if ( $max > 0 && $length > $max ) {
			return $messages['too_long'];
		}

		return null;
	}

	/**
	 * VE — testi della regola per questo campo, senza un valore da controllare (catalogo dei messaggi nella pagina,
	 * `Frontend\ErrorTexts`, docs/ARCHITECTURE.md §60): codice → messaggio, gli stessi che restituisce `check()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function messages( array $field ): array {
		$min      = isset( $field['minlength'] ) ? (int) $field['minlength'] : 0;
		$max      = isset( $field['maxlength'] ) ? (int) $field['maxlength'] : 0;
		$messages = array();

		if ( $min > 0 ) {
			$messages['too_short'] = sprintf(
				/* translators: 1: field label, 2: minimum number of characters. */
				__( 'The field "%1$s" must contain at least %2$d characters.', 'logicoo-form' ),
				(string) ( $field['label'] ?? '' ),
				$min
			);
		}

		if ( $max > 0 ) {
			$messages['too_long'] = self::too_long( $field, $max );
		}

		return $messages;
	}

	/**
	 * Messaggio "troppo lungo", anche per il limite di forma del valore (`ServerValidationPipeline::shape_error()`).
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @param int                  $max   Numero massimo di caratteri.
	 * @return string
	 */
	public static function too_long( array $field, int $max ): string {
		return sprintf(
			/* translators: 1: field label, 2: maximum number of characters. */
			__( 'The field "%1$s" must not exceed %2$d characters.', 'logicoo-form' ),
			(string) ( $field['label'] ?? '' ),
			$max
		);
	}
}
