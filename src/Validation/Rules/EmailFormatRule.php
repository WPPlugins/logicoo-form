<?php
/**
 * Regola: formato email valido.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verifica email tramite `is_email( $val_trimmed )`, usata da `Fields\EmailField`.
 */
final class EmailFormatRule implements RuleInterface {

	/**
	 * @param string               $value Valore già stringa, trim-ato, non vuoto.
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string|null
	 */
	public function check( string $value, array $field ): ?string {
		if ( is_email( $value ) ) {
			return null;
		}

		return $this->messages( $field )['email'];
	}

	/**
	 * VE — testi della regola per questo campo, senza un valore da controllare (catalogo dei messaggi nella pagina,
	 * `Frontend\ErrorTexts`, docs/ARCHITECTURE.md §60): codice → messaggio, gli stessi che restituisce `check()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function messages( array $field ): array {
		return array(
			'email' => sprintf(
				/* translators: %s: field label. */
				__( 'The field "%s" must contain a valid email address.', 'logicoo-form' ),
				(string) ( $field['label'] ?? '' )
			),
		);
	}
}
