<?php
/**
 * Lettura e arrotondamento dei numeri scritti dal visitatore (M-06, D-12).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unico punto lato PHP in cui un valore inviato diventa un numero; la stessa regola vive in
 * `assets/frontend/js/conditions.js` (`LFF.Numbers`), verificata dagli stessi vettori di prova
 * (`tests/fixtures/parity/numbers.json`).
 *
 * Regola (D-12): gli spazi si tolgono; se compaiono sia `,` sia `.`, l'ultimo dei due è il separatore
 * decimale e l'altro delle migliaia; se ne compare uno solo, è il separatore decimale e può comparire
 * una volta sola. Unità (`10 kg`), notazione esponenziale (`1e1`) e qualsiasi altro carattere rendono
 * il valore non numerico.
 */
final class NumberNormalizer {

	/**
	 * @param mixed $raw Valore inviato.
	 * @return float|null Il numero, o `null` se il valore non è un numero secondo la regola.
	 */
	public static function parse( $raw ): ?float {
		if ( is_int( $raw ) || is_float( $raw ) ) {
			return is_finite( (float) $raw ) ? (float) $raw : null;
		}

		if ( ! is_string( $raw ) ) {
			return null;
		}

		$value = (string) preg_replace( '/[\s\x{00A0}\x{202F}]+/u', '', $raw );

		if ( 1 !== preg_match( '/^[+-]?[0-9.,]*[0-9][0-9.,]*$/', $value ) ) {
			return null;
		}

		$last_comma = strrpos( $value, ',' );
		$last_dot   = strrpos( $value, '.' );

		if ( false !== $last_comma && false !== $last_dot ) {
			$decimal   = $last_comma > $last_dot ? ',' : '.';
			$thousands = ',' === $decimal ? '.' : ',';
			$value     = str_replace( $thousands, '', $value );
		} else {
			$decimal = false !== $last_comma ? ',' : '.';
		}

		if ( substr_count( $value, $decimal ) > 1 ) {
			return null;
		}

		$value = str_replace( $decimal, '.', $value );

		if ( 1 !== preg_match( '/^[+-]?([0-9]+(\.[0-9]*)?|\.[0-9]+)$/', $value ) ) {
			return null;
		}

		return (float) $value;
	}

	/**
	 * Arrotondamento a mezzo lontano da zero, identico a quello del JS: il valore passa prima dalla sua
	 * forma decimale a 15 cifre significative (la precisione garantita di un double), così `1.005` (in binario
	 * 1.00499999…) arrotonda a `1.01` e la somma `1101.995` (1101.99499999…) a `1102` su entrambi i lati.
	 * Cifre significative, non decimali: con 14 decimali un valore oltre 1000 riporta l'errore binario.
	 *
	 * @param float $number   Numero.
	 * @param int   $decimals Cifre decimali (0–10).
	 * @return float
	 */
	public static function round_half_up( float $number, int $decimals ): float {
		$decimals = max( 0, min( 10, $decimals ) );
		$parts    = explode( 'E', sprintf( '%.14E', abs( $number ) ) );
		$scaled   = (float) ( $parts[0] . 'e' . ( (int) $parts[1] + $decimals ) );
		$rounded  = floor( $scaled + 0.5 ) / ( 10 ** $decimals );

		// Mai `-0`: un valore negativo che arrotonda a zero è zero.
		return $number < 0 && $rounded > 0 ? -$rounded : $rounded;
	}
}
