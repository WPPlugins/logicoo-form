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

/**
 * Unico punto che riconosce i campi di un tipo non registrato (UT-001…UT-009, `docs/ARCHITECTURE.md` §30.1): di
 * solito il campo di un addon disattivato. Invio, pagina e wp-admin passano tutti da qui, così decidono allo stesso
 * modo.
 */
final class UnregisteredFields {

	/**
	 * Campi il cui tipo (anche vuoto) non è in `FieldTypeRegistry`.
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi indicizzati per id.
	 * @return array<string, array<string, mixed>> Gli stessi campi filtrati, nello stesso ordine.
	 */
	public static function in( array $fields_by_id ): array {
		$unregistered = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( null === FieldTypeRegistry::get( (string) ( $field['type'] ?? '' ) ) ) {
				$unregistered[ $field_id ] = $field;
			}
		}

		return $unregistered;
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
