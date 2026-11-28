<?php
/**
 * Campi con un valore sensibile (UR-C1, docs/ARCHITECTURE.md §57.4). Interno al core.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Form\FormStructure;

/**
 * Riconosce i tipi che implementano `SensitiveValueInterface` e impone `exclude_from_data` ai loro campi, così ogni
 * percorso che già rispetta l'esclusione (dati salvati, notifiche, PDF, riepiloghi, elenchi del builder) li salta.
 */
final class SensitiveFields {

	/**
	 * Se il tipo registrato ha un valore sensibile.
	 *
	 * @param string $type Tipo del campo.
	 * @return bool
	 */
	public static function is_type( string $type ): bool {
		return '' !== $type && FieldTypeRegistry::get( $type ) instanceof SensitiveValueInterface;
	}

	/**
	 * Campo con `exclude_from_data` imposto se il suo tipo è sensibile, altrimenti invariato.
	 *
	 * @param array<string, mixed> $field Campo.
	 * @return array<string, mixed>
	 */
	public static function mark_field( array $field ): array {
		if ( self::is_type( (string) ( $field['type'] ?? '' ) ) ) {
			$field['exclude_from_data'] = true;
		}

		return $field;
	}

	/**
	 * Struttura con i campi sensibili di primo livello marcati (un tipo sensibile non può stare in un gruppo). La
	 * stessa istanza se non ce ne sono.
	 *
	 * @param FormStructure $structure Struttura.
	 * @return FormStructure
	 */
	public static function mark( FormStructure $structure ): FormStructure {
		$pages   = $structure->pages();
		$changed = false;

		foreach ( $pages as $page_index => $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field_index => $field ) {
				if ( is_array( $field ) && empty( $field['exclude_from_data'] ) && self::is_type( (string) ( $field['type'] ?? '' ) ) ) {
					$pages[ $page_index ]['fields'][ $field_index ]['exclude_from_data'] = true;
					$changed = true;
				}
			}
		}

		return $changed ? FormStructure::from_array( array( 'pages' => $pages ) ) : $structure;
	}
}
