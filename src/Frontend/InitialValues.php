<?php
/**
 * Valori e righe iniziali decisi da un addon (WD-C1, WD-C4).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\FieldTypeRegistry;
use LogicooForm\Fields\RepopulatableInterface;
use LogicooForm\Submission\SubmissionController;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Precompilazione alla stampa del form (`docs/ARCHITECTURE.md` §52.1). Il valore passa dagli stessi controlli di un valore
 * ripresentato dopo un errore: stessi tipi ammessi, stessa forma, stessa sanitizzazione. Senza filtri non cambia nulla.
 */
final class InitialValues {

	/**
	 * Filtro del valore iniziale di un campo.
	 */
	public const FIELD_FILTER = 'logicoo_form_field_initial_value';

	/**
	 * Filtro delle righe iniziali di un gruppo.
	 */
	public const ROWS_FILTER = 'logicoo_form_group_initial_rows';

	/**
	 * Valore iniziale pulito di un campo, `null` se nessuno.
	 *
	 * @param array<string, mixed> $field   Campo (per un figlio di un gruppo, con l'id di riga).
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $context `field_id` (id senza riga), `group`, `row`.
	 * @return mixed
	 */
	public static function field( array $field, int $form_id, array $context ) {
		if ( ! has_filter( self::FIELD_FILTER ) ) {
			return null;
		}

		/**
		 * Valore iniziale di un campo alla stampa del form, anche per i figli dei gruppi ripetibili (non per la riga
		 * modello). Non chiamato dopo un invio con errori né aprendo una bozza salvata. `null` lascia il campo com'è.
		 *
		 * @since 1.7.0
		 *
		 * @param mixed                $value   `null`, una stringa o, per i campi a più valori, un array di stringhe.
		 * @param array<string, mixed> $field   Campo.
		 * @param int                  $form_id Id del form.
		 * @param array<string, mixed> $context `field_id` (id senza riga), `group`, `row` (chiave della riga).
		 */
		// Nome letterale (uguale a `self::FIELD_FILTER`): Plugin Check controlla il prefisso solo su una stringa.
		return self::clean( apply_filters( 'logicoo_form_field_initial_value', null, $field, $form_id, $context ), $field );
	}

	/**
	 * Righe iniziali pulite di un gruppo, `null` se il filtro non ne indica.
	 *
	 * @param array<string, mixed>             $group    Gruppo, con `_lf_min` e `_lf_max`.
	 * @param array<int, array<string, mixed>> $children Figli del gruppo.
	 * @param int                              $form_id  Id del form.
	 * @return array<int, array<string, mixed>>|null Righe da 0, ciascuna `id figlio => valore`.
	 */
	public static function rows( array $group, array $children, int $form_id ): ?array {
		if ( ! has_filter( self::ROWS_FILTER ) ) {
			return null;
		}

		/**
		 * Righe iniziali di un gruppo ripetibile alla stampa del form. Non chiamato dopo un invio con errori né aprendo
		 * una bozza salvata. Un array vuoto lascia il minimo del gruppo.
		 *
		 * @since 1.7.0
		 *
		 * @param array<int, array<string, mixed>> $rows    Righe, ciascuna `id figlio => valore`.
		 * @param array<string, mixed>             $group   Gruppo.
		 * @param int                              $form_id Id del form.
		 */
		// Nome letterale (uguale a `self::ROWS_FILTER`): Plugin Check controlla il prefisso solo su una stringa.
		$rows = apply_filters( 'logicoo_form_group_initial_rows', array(), $group, $form_id );

		return self::clean_rows( $group, $children, $rows );
	}

	/**
	 * Righe pulite di un gruppo (dal filtro o, in una modifica, dalla risposta salvata: UR-C7), `null` se nessuna.
	 *
	 * @param array<string, mixed>             $group    Gruppo, con `_lf_min` e `_lf_max`.
	 * @param array<int, array<string, mixed>> $children Figli del gruppo.
	 * @param mixed                            $rows     Righe, ciascuna `id figlio => valore`.
	 * @return array<int, array<string, mixed>>|null
	 */
	public static function clean_rows( array $group, array $children, $rows ): ?array {
		if ( ! is_array( $rows ) || array() === $rows ) {
			return null;
		}

		$min    = max( 0, (int) ( $group['_lf_min'] ?? 1 ) );
		$max    = max( $min, (int) ( $group['_lf_max'] ?? count( $rows ) ) );
		$rows   = array_slice( array_values( $rows ), 0, $max );
		$result = array();

		foreach ( $rows as $row ) {
			$clean = array();

			foreach ( $children as $child ) {
				$child_id = (string) ( $child['id'] ?? '' );
				$value    = is_array( $row ) && array_key_exists( $child_id, $row ) ? self::clean( $row[ $child_id ], $child ) : null;

				if ( null !== $value ) {
					$clean[ $child_id ] = $value;
				}
			}

			$result[] = $clean;
		}

		return array_pad( $result, $min, array() );
	}

	/**
	 * Valore salvato di un campo pulito per la stampa di una modifica (UR-C7), `null` se non si può usare.
	 *
	 * @param mixed                $value Valore salvato.
	 * @param array<string, mixed> $field Campo.
	 * @return mixed
	 */
	public static function from_stored( $value, array $field ) {
		return self::clean( $value, $field );
	}

	/**
	 * @param mixed                $value Valore del filtro.
	 * @param array<string, mixed> $field Campo.
	 * @return mixed `null` se il valore non si può usare per questo campo.
	 */
	private static function clean( $value, array $field ) {
		if ( null === $value ) {
			return null;
		}

		$type       = (string) ( $field['type'] ?? '' );
		$field_type = FieldTypeRegistry::get( $type );

		if ( null === $field_type || ( ! in_array( $type, SubmissionController::REPOPULATED_TYPES, true ) && ! $field_type instanceof RepopulatableInterface ) ) {
			return null;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			$value = (string) $value;
		}

		if ( null !== ServerValidationPipeline::shape_error( $field, $field_type, $value ) ) {
			return null;
		}

		return $field_type->sanitize_value(
			$value,
			$field,
			array(
				'submitted'    => array(),
				'fields_by_id' => array(),
			)
		);
	}
}
