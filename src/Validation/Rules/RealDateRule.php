<?php
/**
 * Regola: formato (configurabile per campo, CD-001) e realtà di una data.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controlli sulla data: formato configurato sul campo obbligatorio
 * (`date_format` — CD-001, `gg/mm/aaaa` di default), poi — solo se
 * `date_check_valid` non è disattivato esplicitamente (default: attivo) —
 * verifica che sia una data di calendario realmente esistente con
 * `checkdate()` (rifiuta es. 31/02/2026). Usata da `Fields\DateManualField`.
 */
final class RealDateRule implements RuleInterface {

	/**
	 * @param string               $value Valore già stringa, trim-ato, non vuoto.
	 * @param array<string, mixed> $field Configurazione del campo (`date_format`/`date_check_valid`, entrambi opzionali).
	 * @return string|null
	 */
	public function check( string $value, array $field ): ?string {
		$format = DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) );

		if ( 1 !== preg_match( DateFormatSupport::regex( $format ), $value ) ) {
			return sprintf(
				/* translators: 1: etichetta del campo, 2: formato atteso (es. gg/mm/aaaa). */
				__( 'The field "%1$s" must be in the %2$s format.', 'logicoo-form' ),
				(string) ( $field['label'] ?? '' ),
				DateFormatSupport::example( $format )
			);
		}

		if ( ! self::should_check_real_date( $field ) ) {
			return null;
		}

		$parts = DateFormatSupport::extract( $value, $format );

		if ( checkdate( $parts['month'], $parts['day'], $parts['year'] ) ) {
			return null;
		}

		return sprintf(
			/* translators: %s: etichetta del campo. */
			__( 'The field "%s" must contain a real, valid date.', 'logicoo-form' ),
			(string) ( $field['label'] ?? '' )
		);
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return bool
	 */
	private static function should_check_real_date( array $field ): bool {
		if ( ! array_key_exists( 'date_check_valid', $field ) ) {
			return true;
		}

		$value = $field['date_check_valid'];

		return true === $value || 'true' === $value;
	}
}
