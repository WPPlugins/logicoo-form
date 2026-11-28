<?php
/**
 * Regola: limite di data opzionale (prima/dopo una data di riferimento).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Limite di data opzionale: se `date_limit_enabled` è attivo e `date_limit_value`
 * (sempre formato `aaaa-mm-gg`, dallo stesso formato di `<input type="date">`
 * usato nel builder — indipendente dal `date_format` scelto per il campo,
 * che riguarda solo il valore digitato dal visitatore) è una data valida, la
 * data inserita deve essere rispettivamente antecedente o successiva a
 * quella di riferimento, a seconda di `date_limit_type` (`before`/`after`,
 * default `after`). Usata da `Fields\DateManualField`, dopo `RealDateRule`
 * nella stessa composizione di regole — se il formato del valore inserito
 * non è già valido (`date_format` del campo, CD-001), questa regola non fa
 * nulla: l'errore di formato è già stato segnalato.
 */
final class DateLimitRule implements RuleInterface {

	/**
	 * @param string               $value Valore già stringa, trim-ato, non vuoto.
	 * @param array<string, mixed> $field Configurazione del campo (`date_limit_enabled`/`date_limit_type`/`date_limit_value`).
	 * @return string|null
	 */
	public function check( string $value, array $field ): ?string {
		if ( ! self::is_limit_enabled( $field ) ) {
			return null;
		}

		$format = DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) );

		if ( 1 !== preg_match( DateFormatSupport::regex( $format ), $value ) ) {
			return null;
		}

		$limit_value = (string) ( $field['date_limit_value'] ?? '' );
		$limit_parts = explode( '-', $limit_value );

		if ( 3 !== count( $limit_parts ) || ! checkdate( (int) $limit_parts[1], (int) $limit_parts[2], (int) $limit_parts[0] ) ) {
			return null;
		}

		$entered = DateFormatSupport::extract( $value, $format );

		$entered_ts = mktime( 0, 0, 0, $entered['month'], $entered['day'], $entered['year'] );
		$limit_ts   = mktime( 0, 0, 0, (int) $limit_parts[1], (int) $limit_parts[2], (int) $limit_parts[0] );
		$limit_type = 'before' === ( $field['date_limit_type'] ?? 'after' ) ? 'before' : 'after';

		if ( ( 'before' === $limit_type && $entered_ts > $limit_ts ) || ( 'after' === $limit_type && $entered_ts < $limit_ts ) ) {
			return $this->messages( $field )['date_limit'] ?? null;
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
		if ( ! self::is_limit_enabled( $field ) ) {
			return array();
		}

		$limit_parts = explode( '-', (string) ( $field['date_limit_value'] ?? '' ) );

		if ( 3 !== count( $limit_parts ) || ! checkdate( (int) $limit_parts[1], (int) $limit_parts[2], (int) $limit_parts[0] ) ) {
			return array();
		}

		$limit_ts = mktime( 0, 0, 0, (int) $limit_parts[1], (int) $limit_parts[2], (int) $limit_parts[0] );

		return array(
			'date_limit' => 'before' === ( $field['date_limit_type'] ?? 'after' )
				? sprintf(
					/* translators: 1: field label, 2: limit date. */
					__( 'The field "%1$s" must contain a date earlier than %2$s.', 'logicoo-form' ),
					(string) ( $field['label'] ?? '' ),
					date_i18n( 'd/m/Y', $limit_ts )
				)
				: sprintf(
					/* translators: 1: field label, 2: limit date. */
					__( 'The field "%1$s" must contain a date later than %2$s.', 'logicoo-form' ),
					(string) ( $field['label'] ?? '' ),
					date_i18n( 'd/m/Y', $limit_ts )
				),
		);
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return bool
	 */
	private static function is_limit_enabled( array $field ): bool {
		if ( empty( $field['date_limit_enabled'] ) || 'false' === $field['date_limit_enabled'] ) {
			return false;
		}

		return '' !== (string) ( $field['date_limit_value'] ?? '' );
	}
}
