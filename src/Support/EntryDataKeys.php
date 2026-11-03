<?php
/**
 * Chiavi riservate dei dati di una risposta.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `entry_data` contiene i valori per id di campo più alcune chiavi sintetiche, che nessun id di campo può avere
 * (`Form\StructureSanitizer`): il numero di riferimento e, dal 1.1.0, le informazioni accessorie dei tipi degli
 * addon (AP-002, `docs/ARCHITECTURE.md` §29.2) e, dal 1.4.0, i risultati calcolati dagli addon (QC-004, §34.2). Ogni
 * lettore che percorre tutte le chiavi passa da qui.
 */
final class EntryDataKeys {

	public const REFERENCE = '_reference';

	public const ACCESSORY = '_accessory';

	/**
	 * Risultati degli addon (QC-004): `{ slug: { chiave: { label, value } } }`.
	 *
	 * @var string
	 */
	public const RESULTS = '_results';

	/**
	 * Subtotale di una riga di un gruppo ripetibile (RP-014): chiave dentro la riga, mai al primo livello.
	 *
	 * @var string
	 */
	public const SUBTOTAL = '_subtotal';

	/**
	 * @param int|string $key Chiave di `entry_data`.
	 * @return bool
	 */
	public static function is_reserved( $key ): bool {
		return self::REFERENCE === $key || self::ACCESSORY === $key || self::RESULTS === $key || self::SUBTOTAL === $key;
	}

	/**
	 * Separa i valori dei campi dalle chiavi riservate.
	 *
	 * @param array<string, mixed> $entry_data Dati della risposta, già decodificati.
	 * @return array{values: array<string, mixed>, reference: string, accessory: array<string, array{label: string, value: string}>, results: array<string, array<string, array{label: string, value: string}>>}
	 */
	public static function split( array $entry_data ): array {
		$reference = isset( $entry_data[ self::REFERENCE ] ) && is_scalar( $entry_data[ self::REFERENCE ] ) ? (string) $entry_data[ self::REFERENCE ] : '';
		$accessory = array();

		foreach ( (array) ( $entry_data[ self::ACCESSORY ] ?? array() ) as $field_id => $item ) {
			if ( is_array( $item ) && isset( $item['label'], $item['value'] ) && is_string( $item['label'] ) && is_string( $item['value'] ) ) {
				$accessory[ (string) $field_id ] = array(
					'label' => $item['label'],
					'value' => $item['value'],
				);
			}
		}

		$results = array();

		foreach ( (array) ( $entry_data[ self::RESULTS ] ?? array() ) as $addon => $items ) {
			foreach ( is_array( $items ) ? $items : array() as $key => $item ) {
				if ( is_array( $item ) && isset( $item['label'], $item['value'] ) && is_string( $item['label'] ) && is_string( $item['value'] ) ) {
					$results[ (string) $addon ][ (string) $key ] = array(
						'label' => $item['label'],
						'value' => $item['value'],
					);
				}
			}
		}

		unset( $entry_data[ self::REFERENCE ], $entry_data[ self::ACCESSORY ], $entry_data[ self::RESULTS ] );

		return array(
			'values'    => $entry_data,
			'reference' => $reference,
			'accessory' => $accessory,
			'results'   => $results,
		);
	}
}
