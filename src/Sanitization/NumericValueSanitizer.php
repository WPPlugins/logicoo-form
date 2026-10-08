<?php
/**
 * Sanitizzazione del valore numerico opzionale per opzione (LF-002).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Sanitization;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Servizio di sanitizzazione (§4.10/§11.1 di docs/ARCHITECTURE.md) senza
 * dipendenze da funzioni WordPress, testabile in isolamento come gli altri.
 * Un input non numerico (o vuoto) è
 * silenziosamente ricondotto a `null` (nessun valore assegnato), mai a `0`:
 * i due significati sono distinti per LF-002 ("nessun valore" vs "valore
 * zero", entrambi legittimi per il calcolo del totale in LF-003).
 */
final class NumericValueSanitizer {

	/**
	 * @param mixed $raw Valore grezzo (tipicamente da `$_POST`/JSON decodificato).
	 * @return string|null Stringa numerica normalizzata (segno/decimali ammessi), o `null` se vuoto/non numerico.
	 */
	public static function sanitize_optional( $raw ): ?string {
		if ( is_array( $raw ) ) {
			return null;
		}

		$value = trim( (string) $raw );

		if ( '' === $value ) {
			return null;
		}

		if ( 1 !== preg_match( '/^[+-]?(\d+(\.\d+)?|\.\d+)$/', $value ) ) {
			return null;
		}

		return $value;
	}
}
