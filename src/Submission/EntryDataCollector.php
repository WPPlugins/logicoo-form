<?php
/**
 * Raccolta dei dati da salvare per una risposta.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\AccessoryDataInterface;
use LogicooForm\Fields\FieldTypeRegistry;
use LogicooForm\Fields\SensitiveFields;
use LogicooForm\Support\EntryDataKeys;

/**
 * Dati da salvare per una risposta, condivisi dall'invio del visitatore (`SubmissionController`) e dalla scrittura da
 * un addon (`Entries\EntryWriter`, WD-C6, `docs/ARCHITECTURE.md` §52.5). Solo i campi ricevuti (whitelist della
 * struttura) **e visibili** (M-05: un campo nascosto dalla logica condizionale è assente dai dati, quindi anche da
 * email, PDF, CSV e riepiloghi; la sua firma non viene scritta su disco), esclusi i tipi puramente visivi
 * (`section`/`html`) e i campi marcati `exclude_from_data` dall'admin.
 */
final class EntryDataCollector {

	/**
	 * Lunghezza massima di etichetta e valore di un'informazione accessoria (AP-002).
	 *
	 * @var int
	 */
	private const MAX_ACCESSORY_CHARS = 200;

	/**
	 * @param array<string, array<string, mixed>>              $visible_fields Campi da raccogliere (visibili), indicizzati per id.
	 * @param array<string, array<string, mixed>>              $fields_by_id   Tutti i campi noti (contesto di `TotalField`).
	 * @param array<string, mixed>                             $submitted      Valori inviati, indicizzati per id.
	 * @param array<string, array<int, array<string, string>>> $uploaded_files File caricati con successo per i campi `file`, indicizzati per id.
	 * @param array<string, array<string, string>>             $extra_inputs   Dati in più per id (AP-001).
	 * @return array<string, mixed> Valori per id, più `EntryDataKeys::ACCESSORY` se un tipo restituisce un'informazione accessoria (AP-002).
	 */
	public static function collect( array $visible_fields, array $fields_by_id, array $submitted, array $uploaded_files = array(), array $extra_inputs = array() ): array {
		$data      = array();
		$accessory = array();

		foreach ( $visible_fields as $field_id => $field ) {
			$type = (string) ( $field['type'] ?? '' );

			if ( in_array( $type, array( 'section', 'html' ), true ) ) {
				continue;
			}

			// UR-C1 — un valore sensibile non entra mai nei dati, anche senza il marchio sulla struttura (difesa).
			if ( ! empty( $field['exclude_from_data'] ) || SensitiveFields::is_type( $type ) ) {
				continue;
			}

			if ( 'file' === $type ) {
				$data[ $field_id ] = $uploaded_files[ $field_id ] ?? array();
				continue;
			}

			$field_type = FieldTypeRegistry::get( $type );

			if ( null === $field_type ) {
				continue;
			}

			// `$context` serve ai tipi calcolati come `TotalField` (LF-003), che ricalcolano il totale lato server
			// ignorando `$raw_value`; gli altri tipi lo ignorano (`FieldTypeInterface::sanitize_value()`).
			$context = array(
				'submitted'    => $submitted,
				'fields_by_id' => $fields_by_id,
			);

			if ( isset( $extra_inputs[ $field_id ] ) ) {
				$context['extra_inputs'] = $extra_inputs[ $field_id ];
			}

			$data[ $field_id ] = $field_type->sanitize_value( $submitted[ $field_id ] ?? '', $field, $context );

			if ( $field_type instanceof AccessoryDataInterface ) {
				// ML-005 (1.11.0) — l'informazione accessoria si salva con la risposta: nella lingua del sito.
				$item = self::normalize_accessory(
					\LogicooForm\I18n\Locale::run_in(
						\LogicooForm\I18n\Locale::site(),
						static function () use ( $field_type, $data, $field_id, $field, $context ) {
							return $field_type->accessory_data( $data[ $field_id ], $field, $context );
						}
					)
				);

				if ( null !== $item ) {
					$accessory[ (string) $field_id ] = $item;
				}
			}
		}

		if ( array() !== $accessory ) {
			$data[ EntryDataKeys::ACCESSORY ] = $accessory;
		}

		return $data;
	}

	/**
	 * Informazione accessoria ripulita (AP-002): due stringhe di testo semplice, non vuote, al massimo 200 caratteri.
	 *
	 * @param mixed $item Valore restituito da `AccessoryDataInterface::accessory_data()`.
	 * @return array{label: string, value: string}|null
	 */
	private static function normalize_accessory( $item ): ?array {
		if ( ! is_array( $item ) || ! isset( $item['label'], $item['value'] ) || ! is_string( $item['label'] ) || ! is_string( $item['value'] ) ) {
			return null;
		}

		$label = mb_substr( sanitize_text_field( $item['label'] ), 0, self::MAX_ACCESSORY_CHARS );
		$value = mb_substr( sanitize_text_field( $item['value'] ), 0, self::MAX_ACCESSORY_CHARS );

		return '' === $label || '' === $value ? null : array(
			'label' => $label,
			'value' => $value,
		);
	}
}
