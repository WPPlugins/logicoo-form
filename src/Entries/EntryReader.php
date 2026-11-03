<?php
/**
 * API pubblica di lettura di una risposta salvata (traccia ER).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;

/**
 * Una risposta salvata, letta per id (docs/SPECIFICATION.md §44, docs/ARCHITECTURE.md §44). **API stabile dal core
 * 1.5.0** (`ecosystem/CONTRATTO-ADDON.md` §1.1).
 *
 * - Restituisce solo ciò che serve a mostrare di nuovo una risposta: id, form, data di invio (UTC) e i dati salvati,
 *   risultati degli addon compresi (`_results`, `_reference`…). Mai IP, user agent, utente o file del PDF.
 * - **Nessun controllo di accesso**: chi la chiama decide chi può vedere la risposta (capability in admin, un token
 *   proprio in una pagina pubblica). Non stampa nulla: i valori vanno ancora sottoposti a escaping.
 */
final class EntryReader {

	/**
	 * @param int $entry_id Id della risposta.
	 * @return array{id: int, form_id: int, created_at: string, entry_data: array<string, mixed>}|null `null` se la risposta
	 *         non esiste (anche dopo una cancellazione); `entry_data` vuoto se il dato salvato non è leggibile.
	 */
	public static function get( int $entry_id ): ?array {
		if ( $entry_id <= 0 ) {
			return null;
		}

		$row = ( new EntryRepository() )->find( $entry_id );

		if ( null === $row ) {
			return null;
		}

		$data = json_decode( (string) $row->entry_data, true );

		return array(
			'id'         => (int) $row->id,
			'form_id'    => (int) $row->form_id,
			'created_at' => (string) $row->created_at,
			'entry_data' => is_array( $data ) ? $data : array(),
		);
	}
}
