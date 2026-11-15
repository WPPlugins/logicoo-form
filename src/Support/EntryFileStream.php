<?php
/**
 * Ricerca e trasmissione di un file di una risposta (download da wp-admin e link firmati).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parte comune ad `Admin\AttachmentDownloadController` (download da wp-admin, con nonce e capability) e a
 * `Entries\EntryFileLink` (link firmato a scadenza, WD-C3): trova un file nei dati salvati della risposta e lo
 * trasmette con intestazioni di sicurezza (docs/ARCHITECTURE.md §17.7, §52.4). Nessun controllo di accesso: lo fa chi
 * chiama, prima.
 */
final class EntryFileStream {

	/**
	 * Allegato di un campo "File upload" dai soli dati della riga: nome del file nello storage privato, nome originale
	 * (già ripulito al caricamento) e tipo MIME rilevato al caricamento. Un valore senza `path` (solo `url` pubblico,
	 * risposte precedenti allo storage privato) non ha un file da trasmettere: `null`.
	 *
	 * @param object $entry      Riga grezza da `Database\EntryRepository::find()`.
	 * @param string $field_id   Id del campo `file`.
	 * @param int    $file_index Posizione del file nell'elenco del campo.
	 * @param string $group      Id del gruppo ripetibile che contiene il campo, vuoto per un campo di primo livello.
	 * @param int    $row        Posizione della riga nel gruppo.
	 * @return array{path: string, name: string, type: string}|null
	 */
	public static function resolve_file( object $entry, string $field_id, int $file_index, string $group = '', int $row = 0 ): ?array {
		$value = self::stored_value( $entry, $field_id, $group, $row );
		$files = is_array( $value ) ? array_values( $value ) : array();
		$file  = $files[ $file_index ] ?? null;

		if ( ! is_array( $file ) || '' === (string) ( $file['path'] ?? '' ) ) {
			return null;
		}

		return array(
			'path' => (string) $file['path'],
			'name' => sanitize_file_name( (string) ( $file['name'] ?? '' ) ),
			'type' => (string) ( $file['type'] ?? '' ),
		);
	}

	/**
	 * Valore salvato di un campo, di primo livello o nella riga `$row` (posizione) del gruppo `$group`.
	 *
	 * @param object $entry    Riga grezza da `Database\EntryRepository::find()`.
	 * @param string $field_id Id del campo.
	 * @param string $group    Id del gruppo, vuoto per un campo di primo livello.
	 * @param int    $row      Posizione della riga nel gruppo.
	 * @return mixed|null
	 */
	public static function stored_value( object $entry, string $field_id, string $group = '', int $row = 0 ) {
		if ( '' === $field_id ) {
			return null;
		}

		$data = json_decode( (string) ( $entry->entry_data ?? '' ), true );

		if ( ! is_array( $data ) ) {
			return null;
		}

		if ( '' === $group ) {
			return $data[ $field_id ] ?? null;
		}

		$rows = $data[ $group ] ?? null;

		if ( ! is_array( $rows ) || ! isset( $rows[ $row ] ) || ! is_array( $rows[ $row ] ) || array_keys( $rows ) !== range( 0, count( $rows ) - 1 ) ) {
			return null;
		}

		return $rows[ $row ][ $field_id ] ?? null;
	}

	/**
	 * Trasmette un file già verificato e termina la richiesta.
	 *
	 * @param string                $absolute_path Percorso già controllato da `Storage\ProtectedFileStorage::absolute_path()`.
	 * @param string                $content_type  Tipo MIME.
	 * @param string                $filename      Nome proposto al browser (già ripulito).
	 * @param string                $disposition   `attachment` o `inline`.
	 * @param array<string, string> $extra_headers Intestazioni in più (nome → valore).
	 * @return void
	 */
	public static function send( string $absolute_path, string $content_type, string $filename, string $disposition, array $extra_headers = array() ): void {
		nocache_headers();
		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: ' . $disposition . '; filename="' . str_replace( array( '"', "\r", "\n" ), '', $filename ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: default-src 'none'" );
		header( 'Referrer-Policy: no-referrer' );

		foreach ( $extra_headers as $name => $value ) {
			header( $name . ': ' . $value );
		}

		header( 'Content-Length: ' . filesize( $absolute_path ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming diretto di un file binario dalla cartella protetta del plugin verso l'output HTTP: WP_Filesystem non si applica.
		readfile( $absolute_path );
		exit;
	}
}
