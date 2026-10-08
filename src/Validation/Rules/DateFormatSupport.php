<?php
/**
 * Formati data supportati dal campo `Fields\DateManualField` (CD-001).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Un solo punto per il set di formati validi, la loro regex di formato e
 * l'estrazione giorno/mese/anno — condiviso da `RealDateRule` e
 * `DateLimitRule` (entrambe operano sullo stesso valore testuale immesso
 * dall'utente, nel formato configurato sul campo) invece di duplicare la
 * stessa logica in 2 punti.
 */
final class DateFormatSupport {

	/**
	 * @param string $format Valore grezzo di `date_format` (possibilmente non valido/assente).
	 * @return string Uno dei 3 formati supportati — `'d/m/Y'` se non riconosciuto.
	 */
	public static function normalize( string $format ): string {
		return in_array( $format, array( 'd/m/Y', 'm/d/Y', 'Y-m-d' ), true ) ? $format : 'd/m/Y';
	}

	/**
	 * @param string $format Uno dei 3 formati supportati (già normalizzato).
	 * @return string
	 */
	public static function regex( string $format ): string {
		return 'Y-m-d' === $format ? '/^\d{4}-\d{2}-\d{2}$/' : '/^\d{2}\/\d{2}\/\d{4}$/';
	}

	/**
	 * Stessa forma di `regex()`, senza delimitatori/ancoraggi `^…$` — pronta
	 * per l'attributo HTML `pattern` (che ancora già implicitamente l'intero
	 * valore, `Fields\DateManualField::render()`): senza `pattern`, il
	 * controllo nativo al click su "Avanti" (`validateScope()`,
	 * `checkValidity()`) sarebbe solo `required`, e un valore come `"1"`
	 * passerebbe la pagina per essere rifiutato solo all'invio dalla
	 * validazione server-side (`RealDateRule`, che resta autorevole).
	 *
	 * @param string $format Uno dei 3 formati supportati (già normalizzato).
	 * @return string
	 */
	public static function html_pattern( string $format ): string {
		return 'Y-m-d' === $format ? '\d{4}-\d{2}-\d{2}' : '\d{2}/\d{2}/\d{4}';
	}

	/**
	 * Estrae giorno/mese/anno da un valore già verificato conforme a
	 * `regex( $format )` — nessun controllo di formato qui, solo estrazione
	 * posizionale.
	 *
	 * @param string $value  Valore testuale, già conforme a `regex( $format )`.
	 * @param string $format Uno dei 3 formati supportati (già normalizzato).
	 * @return array{day:int,month:int,year:int}
	 */
	public static function extract( string $value, string $format ): array {
		$separator = 'Y-m-d' === $format ? '-' : '/';
		$parts     = array_map( 'intval', explode( $separator, $value ) );

		if ( 'm/d/Y' === $format ) {
			return array(
				'day'   => $parts[1],
				'month' => $parts[0],
				'year'  => $parts[2],
			);
		}

		if ( 'Y-m-d' === $format ) {
			return array(
				'day'   => $parts[2],
				'month' => $parts[1],
				'year'  => $parts[0],
			);
		}

		return array(
			'day'   => $parts[0],
			'month' => $parts[1],
			'year'  => $parts[2],
		);
	}

	/**
	 * Placeholder d'esempio nel formato indicato, usato come default quando
	 * il campo non ha un placeholder personalizzato.
	 *
	 * @param string $format Uno dei 3 formati supportati (già normalizzato).
	 * @return string
	 */
	public static function example( string $format ): string {
		if ( 'm/d/Y' === $format ) {
			return __( 'mm/dd/yyyy', 'logicoo-form' );
		}

		if ( 'Y-m-d' === $format ) {
			return __( 'yyyy-mm-dd', 'logicoo-form' );
		}

		return __( 'dd/mm/yyyy', 'logicoo-form' );
	}
}
