<?php
/**
 * Valori delle scelte riportati alla lingua del sito.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ML-005, ML-007 (docs/ARCHITECTURE.md §62.6) — rete di sicurezza: il form invia sempre l'etichetta originale
 * (`value`), ma un traduttore della pagina può riscrivere anche `value`. Un valore inviato che non è un'etichetta
 * originale e coincide con il testo mostrato di un'opzione (`display_label` di `FormTexts`) torna all'etichetta
 * originale; tutto il resto resta com'è e la validazione lo giudica come oggi.
 */
final class ChoiceValues {

	/**
	 * Tipi con opzioni.
	 */
	private const TYPES = array( 'radio', 'select', 'checkbox' );

	/**
	 * Valori inviati con le scelte tradotte riportate all'originale.
	 *
	 * @param array<string, array<string, mixed>> $fields    Campi per id, già passati da `FormTexts::fields()`.
	 * @param array<string, mixed>                $submitted Valori inviati per id.
	 * @return array<string, mixed>
	 */
	public static function to_original( array $fields, array $submitted ): array {
		return self::convert( $fields, $submitted, false );
	}

	/**
	 * ML-006 (M4) — valori salvati (etichette originali) come li legge il destinatario: l'etichetta tradotta
	 * (`display_label` di `FormTexts`) dell'opzione con quell'etichetta; un valore senza opzione resta com'è.
	 *
	 * @param array<string, array<string, mixed>> $fields Campi per id, già passati da `FormTexts::fields()`.
	 * @param array<string, mixed>                $data   Dati salvati.
	 * @return array<string, mixed>
	 */
	public static function to_display( array $fields, array $data ): array {
		return self::convert( $fields, $data, true );
	}

	/**
	 * @param array<string, array<string, mixed>> $fields     Campi per id.
	 * @param array<string, mixed>                $submitted  Valori.
	 * @param bool                                $to_display Verso le etichette tradotte (altrimenti verso le originali).
	 * @return array<string, mixed>
	 */
	private static function convert( array $fields, array $submitted, bool $to_display ): array {
		foreach ( $fields as $field_id => $field ) {
			if ( ! is_array( $field ) || ! array_key_exists( $field_id, $submitted ) ) {
				continue;
			}

			if ( 'repeater' === ( $field['type'] ?? '' ) && is_array( $submitted[ $field_id ] ) ) {
				$children = array();

				foreach ( (array) ( $field['fields'] ?? array() ) as $child ) {
					if ( is_array( $child ) && is_string( $child['id'] ?? null ) ) {
						$children[ $child['id'] ] = $child;
					}
				}

				foreach ( $submitted[ $field_id ] as $key => $row ) {
					if ( is_array( $row ) ) {
						foreach ( $children as $child_id => $child ) {
							if ( array_key_exists( $child_id, $row ) ) {
								$submitted[ $field_id ][ $key ][ $child_id ] = $to_display ? self::shown( $child, $row[ $child_id ] ) : self::map( $child, $row[ $child_id ] );
							}
						}
					}
				}

				continue;
			}

			$submitted[ $field_id ] = $to_display ? self::shown( $field, $submitted[ $field_id ] ) : self::map( $field, $submitted[ $field_id ] );
		}

		return $submitted;
	}

	/**
	 * Etichetta originale → etichetta tradotta.
	 *
	 * @param array<string, mixed> $field Campo.
	 * @param mixed                $value Valore salvato.
	 * @return mixed
	 */
	private static function shown( array $field, $value ) {
		if ( ! in_array( $field['type'] ?? '', self::TYPES, true ) || ! is_array( $field['options'] ?? null ) ) {
			return $value;
		}

		$shown = array();

		foreach ( $field['options'] as $option ) {
			if ( is_array( $option ) && is_string( $option['label'] ?? null ) && is_string( $option['display_label'] ?? null ) && '' !== $option['display_label'] && ! isset( $shown[ $option['label'] ] ) ) {
				$shown[ $option['label'] ] = $option['display_label'];
			}
		}

		if ( array() === $shown ) {
			return $value;
		}

		$one = static function ( $item ) use ( $shown ) {
			return is_string( $item ) && isset( $shown[ $item ] ) ? $shown[ $item ] : $item;
		};

		return is_array( $value ) ? array_map( $one, $value ) : $one( $value );
	}

	/**
	 * Un valore (o una lista di valori) di un campo.
	 *
	 * @param array<string, mixed> $field Campo.
	 * @param mixed                $value Valore inviato.
	 * @return mixed
	 */
	private static function map( array $field, $value ) {
		if ( ! in_array( $field['type'] ?? '', self::TYPES, true ) || ! is_array( $field['options'] ?? null ) ) {
			return $value;
		}

		$originals = array();
		$shown     = array();

		foreach ( $field['options'] as $option ) {
			if ( ! is_array( $option ) || ! is_string( $option['label'] ?? null ) ) {
				continue;
			}

			$originals[ $option['label'] ] = true;

			if ( is_string( $option['display_label'] ?? null ) && '' !== $option['display_label'] && ! isset( $shown[ $option['display_label'] ] ) ) {
				$shown[ $option['display_label'] ] = $option['label'];
			}
		}

		if ( array() === $shown ) {
			return $value;
		}

		$one = static function ( $item ) use ( $originals, $shown ) {
			if ( ! is_string( $item ) || isset( $originals[ $item ] ) ) {
				return $item;
			}

			$trimmed = trim( $item );

			return $shown[ $trimmed ] ?? $item;
		};

		return is_array( $value ) ? array_map( $one, $value ) : $one( $value );
	}
}
