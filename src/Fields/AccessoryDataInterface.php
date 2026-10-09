<?php
/**
 * Contratto opzionale dei tipi di campo che salvano un'informazione accessoria accanto al valore.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AP-002 (`docs/ARCHITECTURE.md` §29.2). Dopo `sanitize_value()`, all'invio definitivo, il core chiede al tipo
 * un'informazione da salvare con la risposta e mostrare dopo il campo (Risposte, CSV, `{all_fields}`, `{summary}`,
 * PDF, esportazione dei dati personali), mai in `{id}`, condizioni, calcoli o destinatari. Testo già tradotto, senza
 * dati personali; il core lo ripulisce come testo semplice e taglia ogni parte a 200 caratteri.
 *
 * @since 1.1.0
 */
interface AccessoryDataInterface {

	/**
	 * Informazione accessoria per il valore appena sanitizzato.
	 *
	 * @param mixed                $sanitized_value Valore restituito da `sanitize_value()`.
	 * @param array<string, mixed> $field           Configurazione del campo.
	 * @param array<string, mixed> $context         Stesso contesto di `sanitize_value()` (compresi i dati in più).
	 * @return array{label: string, value: string}|null
	 */
	public function accessory_data( $sanitized_value, array $field, array $context ): ?array;
}
