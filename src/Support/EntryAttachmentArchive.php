<?php
/**
 * ZIP di tutti gli allegati di una risposta (traccia AZ).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Storage\ProtectedFileStorage;

/**
 * Costruisce lo ZIP scaricato dal pulsante "Download attachments" della
 * finestra di una risposta (docs/ARCHITECTURE.md §32.3): file dei campi File,
 * firme e PDF, anche nelle righe dei gruppi ripetibili. I file si ricavano
 * dalla risposta (`EntryFiles::items()`, A-02), non dalla struttura attuale
 * del form; un file mancante su disco si salta (AZ-003).
 *
 * Lo ZIP è un file temporaneo nella cartella privata, che il chiamante
 * (`Admin\AttachmentDownloadController`) cancella dopo l'invio (AZ-005).
 */
final class EntryAttachmentArchive {

	/**
	 * Se il server può creare uno ZIP (estensione PHP zip, AZ-002/AZ-006).
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return class_exists( 'ZipArchive' );
	}

	/**
	 * Se la risposta ha almeno un allegato esistente su disco e lo ZIP si può creare: il pulsante si mostra solo allora.
	 *
	 * @param object $entry Riga con almeno `entry_data`/`pdf_path`.
	 * @return bool
	 */
	public static function has_attachments( object $entry ): bool {
		return self::is_available() && array() !== EntryFiles::paths( self::entry_data( $entry ), (string) ( $entry->pdf_path ?? '' ) );
	}

	/**
	 * Nome dello ZIP scaricato, senza dati personali (AZ-004).
	 *
	 * @param int $entry_id Identificativo della risposta.
	 * @return string
	 */
	public static function download_name( int $entry_id ): string {
		return 'entry-' . $entry_id . '-attachments.zip';
	}

	/**
	 * File da mettere nello ZIP: nome dentro lo ZIP → percorso assoluto già verificato nella cartella privata.
	 *
	 * @param object $entry Riga con almeno `id`, `entry_data`, `pdf_path`.
	 * @return array<string, string>
	 */
	public static function files( object $entry ): array {
		$files = array();

		foreach ( EntryFiles::items( self::entry_data( $entry ), (string) ( $entry->pdf_path ?? '' ) ) as $item ) {
			$path = ProtectedFileStorage::absolute_path( $item['path'] );

			if ( null === $path || in_array( $path, $files, true ) ) {
				continue;
			}

			$files[ EntryAttachmentResolver::unique_name( self::name_for( $item, $path, (int) ( $entry->id ?? 0 ) ), $files ) ] = $path;
		}

		return $files;
	}

	/**
	 * Crea lo ZIP temporaneo con gli allegati della risposta.
	 *
	 * @param object $entry Riga con almeno `id`, `entry_data`, `pdf_path`.
	 * @return string|null Path assoluto dello ZIP, `null` senza allegati, senza estensione zip o in caso di errore (nessun file lasciato).
	 */
	public static function build( object $entry ): ?string {
		$files = self::files( $entry );

		if ( ! self::is_available() || array() === $files ) {
			return null;
		}

		$zip_path = ProtectedFileStorage::temporary_path( 'zip' );

		if ( null === $zip_path ) {
			return null;
		}

		$zip = new \ZipArchive();

		if ( true !== $zip->open( $zip_path, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			return null;
		}

		$ok = true;

		foreach ( $files as $name => $path ) {
			// I file si leggono dal disco alla chiusura, non in memoria.
			$ok = $ok && $zip->addFile( $path, (string) $name );

			// PDF, immagini e documenti sono già compressi: nessuna compressione, meno lavoro per il server.
			if ( $ok && method_exists( $zip, 'setCompressionName' ) ) {
				$zip->setCompressionName( (string) $name, \ZipArchive::CM_STORE );
			}
		}

		$ok = $zip->close() && $ok;

		if ( ! $ok || ! is_file( $zip_path ) ) {
			wp_delete_file( $zip_path );

			return null;
		}

		return $zip_path;
	}

	/**
	 * Nome di un file dentro lo ZIP, sempre senza percorso (AZ-004).
	 *
	 * @param array{path: string, kind: string, field: string, row: int|null, name: string} $item     Voce di `EntryFiles::items()`.
	 * @param string                                                                        $path     Percorso assoluto del file salvato.
	 * @param int                                                                           $entry_id Identificativo della risposta.
	 * @return string
	 */
	private static function name_for( array $item, string $path, int $entry_id ): string {
		$suffix = null !== $item['row'] ? '-' . ( $item['row'] + 1 ) : '';

		if ( 'pdf' === $item['kind'] ) {
			return 'entry-' . $entry_id . '.pdf';
		}

		if ( 'signature' === $item['kind'] ) {
			return sanitize_file_name( 'signature-' . $item['field'] . $suffix . '.png' );
		}

		$name = sanitize_file_name( $item['name'] );

		if ( '' !== $name ) {
			return $name;
		}

		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );

		return 'attachment' . ( '' !== $extension ? '.' . $extension : '' );
	}

	/**
	 * @param object $entry Riga della risposta.
	 * @return array<string, mixed>
	 */
	private static function entry_data( object $entry ): array {
		$data = json_decode( (string) ( $entry->entry_data ?? '' ), true );

		return is_array( $data ) ? $data : array();
	}
}
