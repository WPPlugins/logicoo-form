<?php
/**
 * Regola: formato del campo "Numero di telefono" (LF-014).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Support\PhonePrefixes;

/**
 * Il campo telefono ha una logica propria, troppo specifica per
 * `PatternRule`: `Fields\TelField::render()`
 * combina prefisso+numero in un unico valore testuale `"{prefisso}
 * {numero}"` quando `prefix_enabled` è attivo (spazio come separatore,
 * combinazione fatta da `Submission\SubmissionRequest::value_for_field()`,
 * stesso principio già in uso per `text2col`) — questa regola opera su
 * quel valore combinato, o sul solo numero se il prefisso è disattivato.
 */
final class PhoneNumberRule implements RuleInterface {

	/**
	 * @param string               $value Valore già stringa, trim-ato, non vuoto — combinato "{prefisso} {numero}" se `prefix_enabled`.
	 * @param array<string, mixed> $field Configurazione del campo (`prefix_enabled`/`prefix_restrict_enabled`/`prefix_restrict_value`/`digits_exact_enabled`/`digits_exact_count`).
	 * @return string|null
	 */
	public function check( string $value, array $field ): ?string {
		$messages       = $this->messages( $field );
		$prefix_enabled = ! empty( $field['prefix_enabled'] );
		$number         = $value;

		if ( $prefix_enabled ) {
			$parts  = explode( ' ', $value, 2 );
			$prefix = $parts[0] ?? '';
			$number = $parts[1] ?? '';

			if ( ! $this->prefix_ok( $prefix, $field ) ) {
				return $messages['tel_prefix'];
			}
		}

		if ( 1 !== preg_match( '/^[0-9]+$/', $number ) ) {
			return $messages['tel_digits'];
		}

		if ( ! empty( $field['digits_exact_enabled'] ) && strlen( $number ) !== max( 1, (int) ( $field['digits_exact_count'] ?? 0 ) ) ) {
			return $messages['tel_digits_exact'];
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
		$label    = (string) ( $field['label'] ?? '' );
		$messages = array(
			/* translators: %s: field label. */
			'tel_digits' => sprintf( __( 'The "%s" field only accepts digits (0-9) after the optional prefix.', 'logicoo-form' ), $label ),
		);

		if ( ! empty( $field['prefix_enabled'] ) ) {
			$messages['tel_prefix'] = ! empty( $field['prefix_restrict_enabled'] )
				/* translators: 1: field label, 2: required country code (e.g. +39). */
				? sprintf( __( 'The "%1$s" field requires the %2$s prefix.', 'logicoo-form' ), $label, (string) ( $field['prefix_restrict_value'] ?? '' ) )
				/* translators: %s: field label. */
				: sprintf( __( 'The "%s" field requires a valid international prefix.', 'logicoo-form' ), $label );
		}

		if ( ! empty( $field['digits_exact_enabled'] ) ) {
			$messages['tel_digits_exact'] = sprintf(
				/* translators: 1: field label, 2: required number of digits. */
				__( 'The "%1$s" field must contain exactly %2$d digits.', 'logicoo-form' ),
				$label,
				max( 1, (int) ( $field['digits_exact_count'] ?? 0 ) )
			);
		}

		return $messages;
	}

	/**
	 * @param string               $prefix Prefisso inviato.
	 * @param array<string, mixed> $field  Configurazione del campo.
	 * @return bool
	 */
	private function prefix_ok( string $prefix, array $field ): bool {
		if ( ! empty( $field['prefix_restrict_enabled'] ) ) {
			return (string) ( $field['prefix_restrict_value'] ?? '' ) === $prefix;
		}

		return PhonePrefixes::is_valid( $prefix );
	}
}
