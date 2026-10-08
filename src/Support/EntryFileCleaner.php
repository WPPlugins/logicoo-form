<?php
/**
 * Pulizia dei file collegati a un inserimento cancellato.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Logica condivisa tra i percorsi di cancellazione di una risposta —
 * `Autoclean\AutocleanRunner` (AC-003), `Admin\Pages\EntriesPage` (AC-010,
 * singola e bulk), `Privacy\PrivacyIntegration` ed eliminazione definitiva
 * del form (`Form\FormDeletionCleaner`, D-01) — così nessuno duplica la
 * pulizia dei file (docs/ARCHITECTURE.md §18.5, §26.4).
 *
 * I file si ricavano da ciò che la risposta registra (`Support\EntryFiles`,
 * A-02), non dalla struttura attuale del form.
 *
 * Un fallimento parziale nella pulizia file non deve mai impedire la
 * cancellazione della riga stessa (AC-008): nessun metodo qui lancia mai
 * un'eccezione verso il chiamante, coerente con l'obiettivo primario
 * dichiarato (GDPR: la risposta deve sparire).
 */
final class EntryFileCleaner {

	/**
	 * Elimina dal disco tutti i file registrati da un inserimento (allegati,
	 * firma, PDF generato) — non tocca la riga del database, che resta
	 * responsabilità del chiamante.
	 *
	 * @param object $row Riga con almeno `entry_data`/`pdf_path` — stessa forma restituita da `Database\EntryRepository::find()`/`find_older_than()`/`find_by_ids()`.
	 * @return void
	 */
	public static function delete_files_for_entry( object $row ): void {
		$entry_data = json_decode( (string) ( $row->entry_data ?? '' ), true );

		EntryFiles::delete( is_array( $entry_data ) ? $entry_data : array(), (string) ( $row->pdf_path ?? '' ) );
	}
}
