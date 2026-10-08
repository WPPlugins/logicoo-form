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
		$label          = (string) ( $field['label'] ?? '' );
		$prefix_enabled = ! empty( $field['prefix_enabled'] );
		$number         = $value;

		if ( $prefix_enabled ) {
			$parts  = explode( ' ', $value, 2 );
			$prefix = $parts[0] ?? '';
			$number = $parts[1] ?? '';

			$prefix_error = $this->check_prefix( $prefix, $field, $label );

			if ( null !== $prefix_error ) {
				return $prefix_error;
			}
		}

		if ( 1 !== preg_match( '/^[0-9]+$/', $number ) ) {
			/* translators: %s: etichetta del campo. */
			return sprintf( __( 'The "%s" field only accepts digits (0-9) after the optional prefix.', 'logicoo-form' ), $label );
		}

		if ( ! empty( $field['digits_exact_enabled'] ) ) {
			$expected_digits = max( 1, (int) ( $field['digits_exact_count'] ?? 0 ) );

			if ( strlen( $number ) !== $expected_digits ) {
				return sprintf(
					/* translators: 1: etichetta del campo, 2: numero di cifre richieste. */
					__( 'The "%1$s" field must contain exactly %2$d digits.', 'logicoo-form' ),
					$label,
					$expected_digits
				);
			}
		}

		return null;
	}

	/**
	 * @param string               $prefix Prefisso estratto dal valore inviato.
	 * @param array<string, mixed> $field  Configurazione del campo.
	 * @param string               $label  Etichetta del campo (per il messaggio d'errore).
	 * @return string|null
	 */
	private function check_prefix( string $prefix, array $field, string $label ): ?string {
		if ( ! empty( $field['prefix_restrict_enabled'] ) ) {
			$expected = (string) ( $field['prefix_restrict_value'] ?? '' );

			if ( $prefix === $expected ) {
				return null;
			}

			/* translators: 1: etichetta del campo, 2: prefisso richiesto (es. +39). */
			return sprintf( __( 'The "%1$s" field requires the %2$s prefix.', 'logicoo-form' ), $label, $expected );
		}

		if ( PhonePrefixes::is_valid( $prefix ) ) {
			return null;
		}

		/* translators: %s: etichetta del campo. */
		return sprintf( __( 'The "%s" field requires a valid international prefix.', 'logicoo-form' ), $label );
	}
}
