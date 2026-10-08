<?php
/**
 * Sanitizzazione di un valore colore esadecimale.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Sanitization;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sanitizzazione di un colore esadecimale, con il fallback al default
 * centralizzato in un solo posto invece di essere ripetuto ad ogni
 * chiamata.
 */
final class ColorSanitizer {

	/**
	 * Restituisce `$value` se è un colore esadecimale valido (`#rgb` o
	 * `#rrggbb`), altrimenti `$default`.
	 *
	 * @param mixed  $value   Valore grezzo (tipicamente da `$_POST`).
	 * @param string $default Valore di ripiego.
	 * @return string
	 */
	public static function sanitize( $value, string $default ): string {
		$sanitized = sanitize_hex_color( is_string( $value ) ? $value : '' );

		return ( null !== $sanitized && '' !== $sanitized ) ? $sanitized : $default;
	}
}
