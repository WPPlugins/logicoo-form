<?php
/**
 * Raccolta dei dati in più dei tipi degli addon.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

use LogicooForm\Fields\ExtraInputsInterface;
use LogicooForm\Fields\FieldTypeRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AP-001 (`docs/ARCHITECTURE.md` §29.1): per ogni campo visibile il cui tipo implementa
 * `Fields\ExtraInputsInterface`, i dati in più arrivati con l'invio. Non entrano mai in `submitted` né in
 * `entry_data`: `SubmissionController` li passa solo al contesto di `validate()` e `sanitize_value()`.
 */
final class ExtraInputs {

	private const KEY_PATTERN = '/^[a-z0-9_]{1,32}$/';

	private const MAX_KEYS = 8;

	/**
	 * @param array<string, array<string, mixed>> $visible_fields Campi visibili, indicizzati per id.
	 * @param SubmissionRequest                   $request        Richiesta d'invio (nonce già verificato).
	 * @return array<string, array<string, string>> `id => [ chiave => valore ]`, solo per i campi con almeno un dato.
	 */
	public static function collect( array $visible_fields, SubmissionRequest $request ): array {
		$extra = array();

		foreach ( $visible_fields as $field_id => $field ) {
			$field_type = FieldTypeRegistry::get( (string) ( $field['type'] ?? '' ) );

			if ( ! $field_type instanceof ExtraInputsInterface ) {
				continue;
			}

			$values = $request->extra_inputs_for_field( $field, self::valid_keys( $field_type->extra_input_keys( $field ) ) );

			if ( array() !== $values ) {
				$extra[ (string) $field_id ] = $values;
			}
		}

		return $extra;
	}

	/**
	 * Chiavi dichiarate valide, senza doppioni, al massimo `MAX_KEYS`.
	 *
	 * @param mixed $keys Valore restituito da `extra_input_keys()`.
	 * @return string[]
	 */
	public static function valid_keys( $keys ): array {
		$valid = array();

		foreach ( is_array( $keys ) ? $keys : array() as $key ) {
			if ( is_string( $key ) && 1 === preg_match( self::KEY_PATTERN, $key ) && ! in_array( $key, $valid, true ) ) {
				$valid[] = $key;
			}
		}

		if ( count( $valid ) !== count( is_array( $keys ) ? $keys : array() ) || count( $valid ) > self::MAX_KEYS ) {
			_doing_it_wrong( __METHOD__, esc_html( 'extra_input_keys() returned invalid, duplicate or too many keys; the extra ones are ignored.' ), '1.1.0' );
		}

		return array_slice( $valid, 0, self::MAX_KEYS );
	}
}
