<?php
/**
 * Generazione del numero di riferimento di una submission.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Formato: `REF-{Ymd}-{8 esadecimali
 * maiuscoli da 4 byte casuali}`. Generato ad ogni submission riuscita,
 * indipendentemente dal salvataggio in tabella. Nessuna dipendenza
 * da funzioni WordPress: `random_bytes()`/`gmdate()` sono PHP nativo,
 * eseguibile con PHPUnit puro.
 *
 * M-02: la data è quella del fuso del sito, passata dal chiamante (`wp_date( 'Ymd' )`), così coincide con la
 * data mostrata in "Risposte"; senza data si usa quella UTC.
 */
final class ReferenceNumberGenerator {

	/**
	 * @param string $local_date Data del sito in formato `Ymd`; vuota = data UTC.
	 * @return string
	 */
	public static function generate( string $local_date = '' ): string {
		$date = 1 === preg_match( '/^\d{8}$/', $local_date ) ? $local_date : gmdate( 'Ymd' );

		return sprintf( 'REF-%s-%s', $date, strtoupper( bin2hex( random_bytes( 4 ) ) ) );
	}
}
