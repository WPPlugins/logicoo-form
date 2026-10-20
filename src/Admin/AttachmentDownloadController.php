<?php
/**
 * Download protetto di un allegato di una risposta (firma digitale o PDF generato).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Admin\Pages\EntriesPage;
use LogicooForm\Database\EntryRepository;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Storage\ProtectedFileStorage;
use LogicooForm\Support\Capabilities;
use LogicooForm\Support\EntryAttachmentArchive;
use LogicooForm\Support\Nonces;

/**
 * Unico punto da cui un file di `Storage\ProtectedFileStorage` (firma
 * digitale — SG-006; PDF generato — PD-006; allegato di un campo file)
 * viene reso raggiungibile da un amministratore autenticato — mai
 * un URL pubblico diretto (docs/ARCHITECTURE.md §17.7).
 *
 * **Non agganciato a un proprio hook `admin_post_*`**: `maybe_handle()` è
 * chiamato direttamente da `Admin\Pages\EntriesPage::handle_actions()`,
 * stesso schema già in uso per `ImportExport\CsvEntriesExporter` (azione che
 * vive sulla stessa schermata "Risposte ricevute", nessun meccanismo
 * separato necessario).
 */
final class AttachmentDownloadController {

	/**
	 * Nome del parametro GET che innesca il download.
	 *
	 * @var string
	 */
	private const QUERY_ARG = 'logicoo_form_download';

	/**
	 * Costruisce l'URL (già nonceato) per scaricare un allegato di una
	 * risposta.
	 *
	 * Restituisce l'URL in forma grezza: `wp_nonce_url()` applica sempre
	 * `esc_html()` (`&` diventa `&amp;`), ma i chiamanti
	 * (`Admin\Pages\EntriesPage`) lo inseriscono in un payload JSON che
	 * `entries.js` assegna a `.src`/`.href` come proprietà DOM, senza
	 * ridecodificarlo: con `&amp;` la richiesta perderebbe i parametri e
	 * `maybe_handle()` non farebbe nulla. `html_entity_decode()` riporta
	 * l'URL alla forma grezza; `wp_json_encode()` (con `JSON_HEX_AMP`) in
	 * `EntriesPage` lo rende sicuro per l'attributo HTML che lo ospita.
	 *
	 * @param int    $entry_id Identificativo della risposta.
	 * @param string $kind       `signature`, `pdf`, `file` o `zip` (tutti gli allegati, AZ-004).
	 * @param string $field_id   Id del campo (solo per `kind: 'signature'`/`'file'` — un form può avere più campi dello stesso tipo).
	 * @param int    $file_index Posizione del file nell'elenco del campo (solo per `kind: 'file'`, un campo può accettare più file).
	 * @param string $group      Id del gruppo ripetibile che contiene il campo (RP-011), vuoto per un campo di primo livello.
	 * @param int    $row        Posizione della riga nel gruppo (solo con `$group`).
	 * @return string
	 */
	public static function url( int $entry_id, string $kind, string $field_id = '', int $file_index = 0, string $group = '', int $row = 0 ): string {
		$args = array(
			self::QUERY_ARG => '1',
			'entry_id'      => $entry_id,
			'kind'          => $kind,
		);

		if ( '' !== $field_id ) {
			$args['field_id'] = $field_id;
		}

		if ( 'file' === $kind ) {
			$args['file_index'] = max( 0, $file_index );
		}

		if ( '' !== $group ) {
			$args['group'] = $group;
			$args['row']   = max( 0, $row );
		}

		$base = admin_url( 'edit.php?post_type=' . FormPostType::POST_TYPE . '&page=' . EntriesPage::MENU_SLUG );

		return html_entity_decode( wp_nonce_url( add_query_arg( $args, $base ), Nonces::download_attachment( $entry_id ) ), ENT_QUOTES );
	}

	/**
	 * Se il parametro del download è presente, verifica capability + nonce,
	 * risolve e trasmette il file, terminando l'esecuzione (`exit`) —
	 * altrimenti non fa nulla, lasciando che `EntriesPage::handle_actions()`
	 * prosegua con le altre azioni possibili sulla stessa schermata.
	 *
	 * @return void
	 */
	public static function maybe_handle(): void {
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo marcatore di presenza, il nonce è verificato subito sotto prima di qualunque output.
			return;
		}

		Capabilities::require_or_die();

		$entry_id = absint( $_GET['entry_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- il nonce (parametrizzato su questo stesso entry_id) è verificato subito sotto, prima di qualunque output.

		if ( $entry_id <= 0 ) {
			self::not_found();
		}

		check_admin_referer( Nonces::download_attachment( $entry_id ) );

		$kind     = sanitize_key( wp_unslash( (string) ( $_GET['kind'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato dalla riga precedente.
		$field_id = sanitize_key( wp_unslash( (string) ( $_GET['field_id'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato dalla riga precedente.

		$entry = self::repository()->find( $entry_id );

		if ( null === $entry ) {
			self::not_found();
		}

		if ( 'zip' === $kind ) {
			self::stream_archive( $entry );
		}

		$file_index = absint( $_GET['file_index'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato dalla riga precedente.
		$group      = sanitize_key( wp_unslash( (string) ( $_GET['group'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato dalla riga precedente.
		$row        = absint( $_GET['row'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato dalla riga precedente.

		$file_meta = null;

		if ( 'file' === $kind ) {
			$file_meta     = self::resolve_file( $entry, $field_id, $file_index, $group, $row );
			$relative_path = null !== $file_meta ? $file_meta['path'] : null;
		} else {
			$relative_path = self::resolve_relative_path( $entry, $kind, $field_id, $group, $row );
		}

		if ( null === $relative_path ) {
			self::not_found();
		}

		$absolute_path = ProtectedFileStorage::absolute_path( $relative_path );

		if ( null === $absolute_path ) {
			self::not_found();
		}

		self::stream( $absolute_path, $kind, $file_meta );
	}

	/**
	 * Risolve un allegato del campo "File upload" dai soli dati della riga:
	 * nome file relativo nello storage privato, nome originale (già ripulito
	 * al momento dell'upload) e tipo MIME rilevato al momento dell'upload.
	 * Un valore senza `path` (solo `url` pubblico) non ha un file scaricabile
	 * da qui: `null`.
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
	 * Risolve il nome file relativo richiesto, dai soli dati già presenti
	 * sulla riga dell'entry — mai una query aggiuntiva.
	 *
	 * @param object $entry    Riga grezza da `Database\EntryRepository::find()`.
	 * @param string $kind     `signature` o `pdf`.
	 * @param string $field_id Id del campo firma (solo per `kind: 'signature'`).
	 * @param string $group    Id del gruppo ripetibile che contiene il campo, vuoto per un campo di primo livello.
	 * @param int    $row      Posizione della riga nel gruppo.
	 * @return string|null
	 */
	private static function resolve_relative_path( object $entry, string $kind, string $field_id, string $group = '', int $row = 0 ): ?string {
		if ( 'pdf' === $kind ) {
			$path = (string) ( $entry->pdf_path ?? '' );

			return '' !== $path ? $path : null;
		}

		if ( 'signature' === $kind ) {
			$value = self::stored_value( $entry, $field_id, $group, $row );
			$path  = is_array( $value ) ? (string) ( $value['path'] ?? '' ) : '';

			return '' !== $path ? $path : null;
		}

		return null;
	}

	/**
	 * Valore salvato di un campo, di primo livello o nella riga `$row` (posizione) del gruppo `$group`.
	 *
	 * @param object $entry    Riga grezza da `DatabaseEntryRepository::find()`.
	 * @param string $field_id Id del campo.
	 * @param string $group    Id del gruppo, vuoto per un campo di primo livello.
	 * @param int    $row      Posizione della riga nel gruppo.
	 * @return mixed|null
	 */
	private static function stored_value( object $entry, string $field_id, string $group, int $row ) {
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
	 * Trasmette il file richiesto con gli stessi header di sicurezza già in
	 * uso per l'export CSV (`ImportExport\CsvEntriesExporter::stream()`).
	 *
	 * @param string                                               $absolute_path Path assoluto già verificato da `Storage\ProtectedFileStorage::absolute_path()`.
	 * @param string                                               $kind          `signature`, `pdf` o `file`.
	 * @param array{path: string, name: string, type: string}|null $file_meta Metadati del file (solo per `kind: 'file'`).
	 * @return void
	 */
	private static function stream( string $absolute_path, string $kind, ?array $file_meta = null ): void {
		$is_pdf       = 'pdf' === $kind;
		$content_type = $is_pdf ? 'application/pdf' : 'image/png';
		$filename     = $is_pdf ? 'document.pdf' : 'signature.png';
		$disposition  = 'inline';

		if ( null !== $file_meta ) {
			// Un allegato di un visitatore è sempre scaricato, mai mostrato nel browser
			// (nessun rendering di contenuto proveniente da un utente non attendibile).
			$content_type = '' !== $file_meta['type'] ? $file_meta['type'] : 'application/octet-stream';
			$filename     = '' !== $file_meta['name'] ? $file_meta['name'] : 'attachment';
			$disposition  = 'attachment';
		}

		nocache_headers();
		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: ' . $disposition . '; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: default-src 'none'" );
		header( 'Referrer-Policy: no-referrer' );
		header( 'Content-Length: ' . filesize( $absolute_path ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming diretto di un file binario dalla cartella protetta del plugin verso l'output HTTP, stesso principio già accettato per fopen/fwrite in CsvEntriesExporter: WP_Filesystem non si applica.
		readfile( $absolute_path );
		exit;
	}

	/**
	 * Crea lo ZIP di tutti gli allegati della risposta, lo trasmette e lo cancella (AZ-004, AZ-005). Senza allegati
	 * o senza estensione zip: lo stesso 404 generico di un singolo allegato.
	 *
	 * @param object $entry Riga grezza da `Database\EntryRepository::find()`.
	 * @return void
	 */
	private static function stream_archive( object $entry ): void {
		$zip_path = EntryAttachmentArchive::build( $entry );

		if ( null === $zip_path ) {
			self::not_found();
		}

		// Lo ZIP si cancella anche se chi scarica chiude la connessione a metà.
		ignore_user_abort( true );

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . EntryAttachmentArchive::download_name( (int) $entry->id ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: default-src 'none'" );
		header( 'Referrer-Policy: no-referrer' );
		header( 'Content-Length: ' . filesize( $zip_path ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- stesso streaming di stream(): file temporaneo creato da questo plugin nella sua cartella privata.
		readfile( $zip_path );
		wp_delete_file( $zip_path );
		exit;
	}

	/**
	 * Termina l'esecuzione con un 404 generico — mai un dettaglio che
	 * riveli la struttura della cartella protetta o l'esistenza/assenza di
	 * una specifica risorsa interna (docs/ARCHITECTURE.md §17.7 punto 5).
	 *
	 * @return void
	 */
	private static function not_found(): void {
		wp_die( esc_html__( 'Attachment not found.', 'logicoo-form' ), '', array( 'response' => 404 ) );
	}

	/**
	 * @return EntryRepository
	 */
	private static function repository(): EntryRepository {
		/** @var EntryRepository $repository */
		$repository = Plugin::instance()->container()->get( 'entries.repository' );

		return $repository;
	}
}
