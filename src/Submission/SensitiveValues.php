<?php
/**
 * Valori sensibili dell'invio in corso (UR-C1, docs/ARCHITECTURE.md §57.4).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\SensitiveFields;

/**
 * Valori dei campi sensibili (`Fields\SensitiveValueInterface`) dell'invio in corso, solo in memoria: mai salvati.
 * Disponibili dentro `logicoo_form_submission_check` e `logicoo_form_after_submission` dello stesso invio, poi svuotati.
 * **API stabile dal core 1.9.0** (`docs/ecosystem/CONTRATTO-ADDON.md` §1.1): `get()`. Gli altri metodi sono interni.
 */
final class SensitiveValues {

	/**
	 * Valori per id di campo.
	 *
	 * @var array<string, string>
	 */
	private static $values = array();

	/**
	 * Valore inviato per un campo sensibile visibile e validato dell'invio in corso, così come è arrivato (senza
	 * sanitizzazione, che cambierebbe una password). `null` fuori dall'invio o per un altro campo.
	 *
	 * @param string $field_id Id del campo.
	 * @return string|null
	 */
	public static function get( string $field_id ): ?string {
		return self::$values[ $field_id ] ?? null;
	}

	/**
	 * Cattura i valori dei campi sensibili visibili, dopo una validazione riuscita. Interno al core.
	 *
	 * @param array<string, array<string, mixed>> $visible_fields Campi visibili, indicizzati per id.
	 * @param array<string, mixed>                $submitted      Valori inviati, indicizzati per id.
	 * @return void
	 */
	public static function capture( array $visible_fields, array $submitted ): void {
		self::$values = array();

		foreach ( $visible_fields as $field_id => $field ) {
			if ( ! SensitiveFields::is_type( (string) ( $field['type'] ?? '' ) ) ) {
				continue;
			}

			$value = $submitted[ $field_id ] ?? null;

			if ( is_string( $value ) ) {
				self::$values[ (string) $field_id ] = $value;
			}
		}
	}

	/**
	 * Svuota i valori. Interno al core.
	 *
	 * @return void
	 */
	public static function clear(): void {
		self::$values = array();
	}
}
