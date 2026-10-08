<?php
/**
 * Sanitizzazione di un valore numerico entro un intervallo.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Sanitization;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Blocca un valore numerico entro un intervallo. Il parametro `$default`
 * viene usato esplicitamente per gli input non numerici, invece di
 * lasciarli ricadere implicitamente a `0` tramite `intval()` prima del
 * clamping. Un input numerico fuori range è bloccato al limite più vicino.
 */
final class RangeSanitizer {

	/**
	 * Blocca un valore intero entro `[$min, $max]`.
	 *
	 * @param mixed $value   Valore grezzo (tipicamente da `$_POST`).
	 * @param int   $min     Limite minimo incluso.
	 * @param int   $max     Limite massimo incluso.
	 * @param int   $default Usato solo se `$value` non è numerico.
	 * @return int
	 */
	public static function clamp_int( $value, int $min, int $max, int $default ): int {
		if ( ! is_numeric( $value ) ) {
			return $default;
		}

		return (int) max( $min, min( $max, (int) $value ) );
	}

	/**
	 * Blocca un valore in virgola mobile entro `[$min, $max]` — usato per la
	 * soglia reCAPTCHA v3.
	 *
	 * @param mixed $value   Valore grezzo (tipicamente da `$_POST`).
	 * @param float $min     Limite minimo incluso.
	 * @param float $max     Limite massimo incluso.
	 * @param float $default Usato solo se `$value` non è numerico.
	 * @return float
	 */
	public static function clamp_float( $value, float $min, float $max, float $default ): float {
		if ( ! is_numeric( $value ) ) {
			return $default;
		}

		return max( $min, min( $max, (float) $value ) );
	}
}
