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
			return self::format_message( $field );
		}

		if ( ! self::should_check_real_date( $field ) ) {
			return null;
		}

		$parts = DateFormatSupport::extract( $value, $format );

		if ( checkdate( $parts['month'], $parts['day'], $parts['year'] ) ) {
			return null;
		}

		return self::real_message( $field );
	}

	/**
	 * VE — testi della regola per questo campo, senza un valore da controllare (catalogo dei messaggi nella pagina,
	 * `Frontend\ErrorTexts`, docs/ARCHITECTURE.md §60): codice → messaggio, gli stessi che restituisce `check()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function messages( array $field ): array {
		$messages = array( 'date_format' => self::format_message( $field ) );

		if ( self::should_check_real_date( $field ) ) {
			$messages['real_date'] = self::real_message( $field );
		}

		return $messages;
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	public static function format_message( array $field ): string {
		return sprintf(
			/* translators: 1: field label, 2: expected format (e.g. dd/mm/yyyy). */
			__( 'The field "%1$s" must be in the %2$s format.', 'logicoo-form' ),
			(string) ( $field['label'] ?? '' ),
			DateFormatSupport::example( DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) ) )
		);
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	public static function real_message( array $field ): string {
		return sprintf(
			/* translators: %s: field label. */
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
