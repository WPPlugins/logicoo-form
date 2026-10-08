<?php
/**
 * Sanitizzazione di un valore di allineamento testuale.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Sanitization;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sanitizzazione dell'allineamento testuale: whitelist stretta a 3 valori.
 */
final class AlignSanitizer {

	/**
	 * Valori di allineamento ammessi.
	 *
	 * @var string[]
	 */
	private const ALLOWED = array( 'left', 'center', 'right' );

	/**
	 * Restituisce `$value` se è un allineamento valido, altrimenti `$default`.
	 *
	 * @param mixed  $value   Valore grezzo (tipicamente da `$_POST`).
	 * @param string $default Valore di ripiego.
	 * @return string
	 */
	public static function sanitize( $value, string $default = 'left' ): string {
		$key = sanitize_key( is_string( $value ) ? $value : '' );

		return in_array( $key, self::ALLOWED, true ) ? $key : $default;
	}
}
