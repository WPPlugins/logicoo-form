<?php
/**
 * Sanitizzazione di un valore di peso font.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Sanitization;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whitelist dei pesi standard (100–900, passo 100), condivisa da tutte le
 * impostazioni di stile "peso del testo" (docs/ARCHITECTURE.md §4.10).
 */
final class FontWeightSanitizer {

	/**
	 * Pesi font ammessi.
	 *
	 * @var int[]
	 */
	private const ALLOWED = array( 100, 200, 300, 400, 500, 600, 700, 800, 900 );

	/**
	 * Restituisce `$value` se è un peso font ammesso, altrimenti `$default`.
	 *
	 * @param mixed $value   Valore grezzo (tipicamente da `$_POST`).
	 * @param int   $default Valore di ripiego.
	 * @return int
	 */
	public static function sanitize( $value, int $default ): int {
		if ( ! is_numeric( $value ) ) {
			return $default;
		}

		$weight = (int) $value;

		return in_array( $weight, self::ALLOWED, true ) ? $weight : $default;
	}
}
