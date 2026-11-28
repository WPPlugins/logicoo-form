<?php
/**
 * Id stabili delle opzioni dei campi a scelta (QM-C1…QM-C6, `docs/SPECIFICATION.md` §59).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\ChoiceOptions;
use LogicooForm\Fields\RepeaterField;

/**
 * Assegna un `id` a ogni opzione di Radio, Select e Checkbox che non ne ha uno valido, al solo salvataggio della
 * struttura (`FormRepository::save_structure()`). Mai nelle letture: due richieste devono vedere gli stessi dati.
 */
final class OptionIds {

	/**
	 * Tipi con le opzioni identificate.
	 */
	private const TYPES = array( 'radio', 'select', 'checkbox' );

	/**
	 * Lunghezza di un id.
	 */
	private const LENGTH = 8;

	/**
	 * Struttura con gli id assegnati; tutto il resto invariato.
	 *
	 * @param FormStructure $structure Struttura già ripulita.
	 * @return FormStructure
	 */
	public static function assign( FormStructure $structure ): FormStructure {
		$data = $structure->to_array();

		foreach ( $data['pages'] as $page_index => $page ) {
			if ( ! is_array( $page ) || ! isset( $page['fields'] ) || ! is_array( $page['fields'] ) ) {
				continue;
			}

			$data['pages'][ $page_index ]['fields'] = array_map( array( self::class, 'field' ), $page['fields'] );
		}

		return FormStructure::from_array( $data );
	}

	/**
	 * @param mixed $field Campo (o figlio di un gruppo).
	 * @return mixed
	 */
	private static function field( $field ) {
		if ( ! is_array( $field ) ) {
			return $field;
		}

		$type = (string) ( $field['type'] ?? '' );

		if ( RepeaterField::TYPE === $type && isset( $field['fields'] ) && is_array( $field['fields'] ) ) {
			$field['fields'] = array_map( array( self::class, 'field' ), $field['fields'] );

			return $field;
		}

		if ( ! in_array( $type, self::TYPES, true ) || ! isset( $field['options'] ) || ! is_array( $field['options'] ) ) {
			return $field;
		}

		$seen    = array();
		$options = array();

		foreach ( $field['options'] as $option ) {
			if ( is_array( $option ) ) {
				$row = $option;
			} elseif ( is_scalar( $option ) ) {
				// QM-C3 — forma legacy: l'etichetta era anche il valore mostrato, `value` numerico assente.
				$row = array(
					'label' => (string) $option,
					'value' => null,
				);
			} else {
				$options[] = $option;
				continue;
			}

			$id = ChoiceOptions::option_id( $row );

			if ( '' === $id || isset( $seen[ $id ] ) ) {
				$id = self::generate( $seen );
			}

			$seen[ $id ] = true;
			$row['id']   = $id;
			$options[]   = $row;
		}

		$field['options'] = $options;

		return $field;
	}

	/**
	 * Id nuovo, diverso da quelli già usati nel campo.
	 *
	 * @param array<string, true> $seen Id già usati.
	 * @return string
	 */
	private static function generate( array $seen ): string {
		do {
			$id = strtolower( wp_generate_password( self::LENGTH, false, false ) );
		} while ( isset( $seen[ $id ] ) );

		return $id;
	}
}
