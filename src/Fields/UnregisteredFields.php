<?php
/**
 * Campi il cui tipo non è registrato da nessun plugin attivo.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Form\RepeaterExpander;

/**
 * Unico punto che riconosce i campi di un tipo non registrato (UT-001…UT-009, `docs/ARCHITECTURE.md` §30.1): di
 * solito il campo di un addon disattivato. Invio, pagina e wp-admin passano tutti da qui, così decidono allo stesso
 * modo.
 */
final class UnregisteredFields {

	/**
	 * Campi il cui tipo (anche vuoto) non è in `FieldTypeRegistry`, più i campi delle righe di un gruppo (forma
	 * espansa, con `_lf_parent`) di un tipo che non si può usare in un gruppo (RP-019: un tipo di un addon che non
	 * implementa `RepeatableInterface`, arrivato con un'importazione).
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi indicizzati per id.
	 * @return array<string, array<string, mixed>> Gli stessi campi filtrati, nello stesso ordine.
	 */
	public static function in( array $fields_by_id ): array {
		$unregistered = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			$in_group = isset( $field[ RepeaterExpander::PARENT ] );

			if ( ! self::usable( $field, $in_group ) ) {
				$unregistered[ $field_id ] = $field;
			}
		}

		return $unregistered;
	}

	/**
	 * Se un campo si può usare: tipo registrato e, dentro un gruppo, ammesso nelle righe.
	 *
	 * @param array<string, mixed> $field    Configurazione del campo.
	 * @param bool                 $in_group Se il campo è figlio di un gruppo.
	 * @return bool
	 */
	public static function usable( array $field, bool $in_group = false ): bool {
		$field_type = FieldTypeRegistry::get( (string) ( $field['type'] ?? '' ) );

		if ( null === $field_type ) {
			return false;
		}

		return ! $in_group || RepeaterField::supports_child( $field_type );
	}

	/**
	 * Come `in()`, sui campi di primo livello delle pagine attive (stessa forma di
	 * `ServerValidationPipeline::flatten_fields()`).
	 *
	 * @param array<int, array<string, mixed>> $pages Pagine attive.
	 * @return array<string, array<string, mixed>>
	 */
	public static function from_pages( array $pages ): array {
		$fields_by_id = array();

		foreach ( $pages as $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				$field_id = is_array( $field ) ? (string) ( $field['id'] ?? '' ) : '';

				if ( '' !== $field_id ) {
					$fields_by_id[ $field_id ] = $field;
				}
			}
		}

		return self::in( $fields_by_id );
	}

	/**
	 * Campi senza condizioni proprie: sono visibili per qualunque risposta. Le pagine non hanno condizioni di
	 * visibilità (le guardie di pagina limitano solo la navigazione).
	 *
	 * @param array<string, array<string, mixed>> $fields Campi indicizzati per id.
	 * @return array<string, array<string, mixed>>
	 */
	public static function always_visible( array $fields ): array {
		return array_filter(
			$fields,
			static function ( array $field ): bool {
				return array() === (array) ( $field['conditions'] ?? array() );
			}
		);
	}
}
