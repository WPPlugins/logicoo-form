<?php
/**
 * Accesso ai dati delle risposte ricevute.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Entries\SearchIndexer;
use LogicooForm\Entries\EntryMeta;
use LogicooForm\Limits\EntryLookup;
use LogicooForm\Logging\Logger;
use LogicooForm\Sanitization\IpSanitizer;

/**
 * Unico punto di accesso alla tabella delle risposte (`EntriesTable`).
 * Nessun'altra classe del plugin esegue query dirette su questa tabella:
 * pagina entries, export CSV, submission e controllo di integrità su
 * `plugins_loaded` passano tutti da questo unico punto — vedi
 * docs/ARCHITECTURE.md §4.3.
 *
 * Implementa `Limits\EntryLookup` (TC-009, `docs/ARCHITECTURE.md` §21.2):
 * sottoinsieme di sola lettura usato da `Limits\Rules\*`, che così si
 * possono testare con un doppio di test.
 */
final class EntryRepository implements EntryLookup {

	/**
	 * Inserisce una nuova risposta.
	 *
	 * `$user_id`/`$session_token` sono scritti **solo su richiesta esplicita
	 * del chiamante** (default: non scritti) — coerente con la decisione di
	 * minimizzazione dati di docs/ARCHITECTURE.md §14.2 (LI-003/LI-004): è
	 * `Submission\SubmissionController`, non questo repository, a decidere se
	 * il formulario ha almeno una regola di limite che li richiede
	 * effettivamente. `$user_id = 0` è scritto come `NULL` (mai `0`, che
	 * resterebbe indistinguibile da un ipotetico id utente `0` reale — mai
	 * un caso valido in WordPress, ma la colonna è dichiarata nullable
	 * apposta per non doverci fare affidamento).
	 *
	 * @param int                  $form_id       Identificativo del formulario.
	 * @param array<string, mixed> $entry_data    Dati della risposta (verranno serializzati in JSON).
	 * @param string               $user_ip       Indirizzo IP del mittente (già sanitizzato dal chiamante).
	 * @param int                  $user_id       Identificativo dell'utente WordPress mittente, `0` se non applicabile/non richiesto.
	 * @param string               $session_token Token di sessione anonima del mittente, stringa vuota se non applicabile/non richiesto.
	 * @param string               $user_agent    Intestazione `User-Agent` del mittente (già troncata/sanitizzata dal chiamante), stringa vuota se non disponibile/anonimizzazione attiva (SG-009, docs/ARCHITECTURE.md §17.4) — a differenza di `$user_id`/`$session_token`, raccolta per **ogni** inserimento, non solo su richiesta di una regola di limite specifica.
	 * @return int Identificativo della riga inserita, o 0 in caso di fallimento (M-09: registrato nel
	 *             registro errori del plugin; il chiamante non deve trattarlo come un salvataggio riuscito).
	 */
	public function insert( int $form_id, array $entry_data, string $user_ip, int $user_id = 0, string $session_token = '', string $user_agent = '' ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella custom del plugin: nessuna API WordPress equivalente, e una scrittura non si mette in cache.
		$inserted = $wpdb->insert(
			EntriesTable::table_name(),
			array(
				'form_id'       => $form_id,
				'entry_data'    => wp_json_encode( $entry_data ),
				'user_ip'       => $user_ip,
				'user_id'       => $user_id > 0 ? $user_id : null,
				'session_token' => $session_token,
				'user_agent'    => $user_agent,
				// M-02 — sempre UTC, scritto da PHP: il valore predefinito della colonna segue il fuso della
				// sessione MySQL, che non è né UTC né il fuso del sito.
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			Logger::error( sprintf( 'Could not save an entry for form #%d: %s', $form_id, self::redact_database_error( (string) $wpdb->last_error ) ) );

			return 0;
		}

		$entry_id = (int) $wpdb->insert_id;

		// ES — indice di ricerca della risposta nuova (docs/ARCHITECTURE.md §53.4); un errore non blocca il salvataggio.
		SearchIndexer::refresh( $entry_id );

		return $entry_id;
	}

	/**
	 * Messaggio del database senza i valori inviati (M-09): un errore come "Incorrect string value" cita
	 * un frammento dei dati tra apici; nomi di tabelle e colonne restano leggibili.
	 *
	 * @param string $message Messaggio di `$wpdb->last_error`.
	 * @return string
	 */
	public static function redact_database_error( string $message ): string {
		if ( '' === $message ) {
			return 'no error message from the database';
		}

		return (string) preg_replace_callback(
			"/'([^']*)'/",
			static function ( array $quoted ): string {
				return 1 === preg_match( '/^[A-Za-z0-9_.$]{1,64}$/', $quoted[1] ) && 1 !== preg_match( '/^[0-9.]+$/', $quoted[1] ) && false === strpos( $quoted[1], '@' )
					? $quoted[0]
					: "'...'";
			},
			$message
		);
	}

	/**
	 * Associa il path relativo di un PDF già generato e scritto in
	 * `Storage\ProtectedFileStorage` a una risposta esistente (PD-005,
	 * docs/ARCHITECTURE.md §17.3/§17.4): il PDF è generato **dopo**
	 * l'insert, quando l'id della risposta è già noto.
	 *
	 * @param int    $id            Identificativo della risposta.
	 * @param string $relative_path Nome file relativo restituito da `Storage\ProtectedFileStorage::write()`.
	 * @return void
	 */
	public function update_pdf_path( int $id, string $relative_path ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella custom del plugin: nessuna API WordPress equivalente, e una scrittura non si mette in cache.
		$wpdb->update(
			EntriesTable::table_name(),
			array( 'pdf_path' => $relative_path ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Sostituisce `entry_data` di una risposta esistente (M-15: anonimizzazione
	 * dei soli valori che corrispondono al richiedente, D-10).
	 *
	 * @param int                  $id         Identificativo della risposta.
	 * @param array<string, mixed> $entry_data Nuovi dati.
	 * @return bool
	 */
	public function update_entry_data( int $id, array $entry_data ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella custom del plugin: nessuna API WordPress equivalente, e una scrittura non si mette in cache.
		$updated = false !== $wpdb->update(
			EntriesTable::table_name(),
			array( 'entry_data' => wp_json_encode( $entry_data ) ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);

		if ( $updated ) {
			SearchIndexer::refresh( $id );
		}

		return $updated;
	}

	/**
	 * Candidate per gli strumenti privacy (M-15), a lotti in ordine di id:
	 * risposte il cui `entry_data` contiene l'indirizzo (in chiaro o come
	 * appare in JSON) o inviate dall'utente indicato. È solo un prefiltro in
	 * SQL: il confronto esatto resta in `Privacy\PrivacyIntegration`.
	 *
	 * @param string $email_address Indirizzo cercato.
	 * @param int    $user_id       Utente WordPress con quell'indirizzo, `0` se nessuno.
	 * @param int    $after_id      Solo righe con id maggiore (cursore).
	 * @param int    $limit         Righe per lotto.
	 * @param int    $offset        Righe da saltare (esportazione, che non modifica i dati).
	 * @return object[]
	 */
	public function find_privacy_candidates( string $email_address, int $user_id, int $after_id, int $limit, int $offset = 0 ): array {
		global $wpdb;

		$table   = EntriesTable::table_name();
		$plain   = '%' . $wpdb->esc_like( $email_address ) . '%';
		$encoded = '%' . $wpdb->esc_like( substr( (string) wp_json_encode( $email_address ), 1, -1 ) ) . '%';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id > %d AND ( entry_data LIKE %s OR entry_data LIKE %s OR ( %d > 0 AND user_id = %d ) ) ORDER BY id ASC LIMIT %d OFFSET %d", $after_id, $plain, $encoded, $user_id, $user_id, $limit, $offset ) );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Recupera una singola risposta per id — serve a
	 * `Admin\AttachmentDownloadController` (SG-006/PD-006,
	 * docs/ARCHITECTURE.md §17.7) per risolvere l'allegato richiesto senza
	 * dover caricare l'intero elenco delle risposte di un formulario.
	 *
	 * @param int $id Identificativo della risposta.
	 * @return object|null
	 */
	public function find( int $id ): ?object {
		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", $id ) );

		return $row instanceof \stdClass ? $row : null;
	}

	/**
	 * Elimina una singola risposta.
	 *
	 * @param int $entry_id Identificativo della risposta.
	 * @return bool
	 */
	public function delete( int $entry_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella custom del plugin: nessuna API WordPress equivalente, e una scrittura non si mette in cache.
		$affected = $wpdb->delete(
			EntriesTable::table_name(),
			array( 'id' => $entry_id ),
			array( '%d' )
		);

		if ( is_int( $affected ) && $affected > 0 ) {
			EntryMeta::delete_for_entries( array( $entry_id ) );
			SearchIndexer::delete_for_entries( array( $entry_id ) );

			/** Vedi `bulk_delete()`. */
			do_action( 'logicoo_form_entries_deleted', array( $entry_id ) );
		}

		return false !== $affected;
	}

	/**
	 * Elimina più risposte in un'unica operazione.
	 *
	 * @param int[] $entry_ids Identificativi delle risposte da eliminare.
	 * @return int Numero di righe effettivamente eliminate.
	 */
	public function bulk_delete( array $entry_ids ): int {
		global $wpdb;

		$entry_ids = array_values(
			array_filter(
				array_map( 'intval', $entry_ids ),
				static function ( int $id ): bool {
					return $id > 0;
				}
			)
		);

		if ( empty( $entry_ids ) ) {
			return 0;
		}

		$table        = EntriesTable::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $entry_ids ), '%d' ) );

		// Solo gli id che esistono davvero: l'azione `logicoo_form_entries_deleted` riguarda righe eliminate, non richieste.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; {$placeholders} espande a una sequenza reale di segnaposto %d (uno per elemento di $entry_ids, già filtrato con array_map('intval', ...) sopra) prima che prepare() la veda: lo sniff non può valutare staticamente il contenuto di una stringa costruita a runtime.
		$existing = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE id IN ({$placeholders})", $entry_ids ) ) );

		if ( empty( $existing ) ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $existing ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- vedi sopra: stessi segnaposto %d costruiti da un array di interi.
		$sql = $wpdb->prepare( "DELETE FROM `{$table}` WHERE id IN ({$placeholders})", $existing );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql è già il risultato di $wpdb->prepare() sulla riga precedente, non una stringa grezza.
		$result = $wpdb->query( $sql );

		if ( false === $result ) {
			return 0;
		}

		if ( (int) $result > 0 ) {
			// QC-014 — i dati degli addon spariscono con la risposta, prima che gli addon ricevano l'azione.
			EntryMeta::delete_for_entries( $existing );
			SearchIndexer::delete_for_entries( $existing );

			/**
			 * Dopo l'eliminazione di una o più risposte (manuale, in blocco, Autoclean o strumenti
			 * privacy): consente a un addon di ripulire i dati personali che ha collegato a quegli id.
			 *
			 * @param int[] $entry_ids Id delle risposte effettivamente eliminate.
			 */
			do_action( 'logicoo_form_entries_deleted', $existing );
		}

		return (int) $result;
	}

	/**
	 * Recupera un lotto di risposte più vecchie di una data (AC-002/AC-006,
	 * `Autoclean\AutocleanRunner`) — colonne minime (non `SELECT *` come
	 * `find()`/`find_by_form()`/`find_all()`): la pulizia non ha bisogno di
	 * `user_ip`/`user_agent`/`session_token`, ridurre le colonne lette
	 * limita il traffico per un'operazione potenzialmente ripetuta su molte
	 * righe. `$limit` consente al chiamante di elaborare a lotti senza
	 * `OFFSET` (ogni lotto elaborato viene cancellato dal chiamante prima
	 * della chiamata successiva, che quindi non vede più quelle righe per
	 * costruzione).
	 *
	 * @param string $cutoff Data/ora limite (`Y-m-d H:i:s`) — solo le risposte con `created_at` precedente sono incluse.
	 * @param int    $limit  Numero massimo di righe da restituire.
	 * @return object[]
	 */
	public function find_older_than( string $cutoff, int $limit ): array {
		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		return $wpdb->get_results( $wpdb->prepare( "SELECT id, form_id, entry_data, pdf_path FROM `{$table}` WHERE created_at < %s ORDER BY id ASC LIMIT %d", $cutoff, $limit ) );
	}

	/**
	 * Recupera un insieme di risposte per id (AC-010,
	 * `Admin\Pages\EntriesPage::process_bulk_delete()`) — stesse colonne
	 * minime di `find_older_than()` (bastano a `Support\EntryFileCleaner`
	 * per ripulire i file collegati prima della cancellazione), stessa
	 * tecnica di costruzione dei placeholder già usata da `bulk_delete()`
	 * per una lista di id.
	 *
	 * @param int[] $entry_ids Identificativi delle risposte.
	 * @return object[]
	 */
	public function find_by_ids( array $entry_ids ): array {
		global $wpdb;

		$entry_ids = array_values(
			array_filter(
				array_map( 'intval', $entry_ids ),
				static function ( int $id ): bool {
					return $id > 0;
				}
			)
		);

		if ( empty( $entry_ids ) ) {
			return array();
		}

		$table        = EntriesTable::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $entry_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- stesso motivo già documentato in bulk_delete() sopra: {$placeholders} espande a una sequenza reale di segnaposto %d prima che prepare() la veda.
		$sql = $wpdb->prepare( "SELECT id, form_id, entry_data, pdf_path FROM `{$table}` WHERE id IN ({$placeholders})", $entry_ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql è già il risultato di $wpdb->prepare() sulla riga precedente, non una stringa grezza.
		return $wpdb->get_results( $sql );
	}

	/**
	 * Righe complete di un insieme di risposte, dalla più recente: la pagina di "Risposte" con un filtro per valore di
	 * un addon (QC-010), i cui id arrivano già paginati da `Entries\EntryMeta::entry_ids_where()`.
	 *
	 * @param int[] $entry_ids Identificativi delle risposte (al più una pagina).
	 * @return object[]
	 */
	public function find_full_by_ids( array $entry_ids ): array {
		global $wpdb;

		$entry_ids = array_values( array_filter( array_map( 'intval', $entry_ids ) ) );

		if ( array() === $entry_ids ) {
			return array();
		}

		$table        = EntriesTable::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $entry_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- come in find_by_ids(): {$placeholders} espande a una sequenza reale di segnaposto %d prima che prepare() la veda.
		$sql = $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id IN ({$placeholders}) ORDER BY id DESC", $entry_ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql è il risultato di $wpdb->prepare() sulla riga precedente.
		return $wpdb->get_results( $sql );
	}

	/**
	 * Come `iterate()`, sulle risposte di più form (categoria dei form, FC-008). Lista vuota = nessuna risposta.
	 *
	 * @param int[] $form_ids   Id dei form.
	 * @param int   $batch_size Righe lette per query.
	 * @return \Generator<int, object>
	 */
	public function iterate_forms( array $form_ids, int $batch_size = 500 ): \Generator {
		global $wpdb;

		$form_ids = array_values( array_unique( array_filter( array_map( 'intval', $form_ids ) ) ) );

		if ( array() === $form_ids ) {
			return;
		}

		$table        = EntriesTable::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $form_ids ), '%d' ) );
		$last_id      = PHP_INT_MAX;

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; {$placeholders} è una sequenza di %d, uno per id intero.
			$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE form_id IN ({$placeholders}) AND id < %d ORDER BY id DESC LIMIT %d", array_merge( $form_ids, array( $last_id, $batch_size ) ) ) );
			$fetched = count( $rows );

			foreach ( $rows as $row ) {
				$last_id = (int) $row->id;
				yield $row;
			}
		} while ( $fetched === $batch_size );
	}

	/**
	 * Scorre le risposte (di un formulario, o tutte con `$form_id` = 0) dalla
	 * più recente, a lotti con paginazione per chiave (`id < ultimo id`): la
	 * memoria resta limitata a `$batch_size` righe qualunque sia il totale
	 * (AU-M5) — per export, controlli su tutte le risposte e strumenti privacy.
	 *
	 * @param int $form_id    Identificativo del formulario (`0` = tutti).
	 * @param int $batch_size Righe lette per query.
	 * @return \Generator<int, object>
	 */
	public function iterate( int $form_id = 0, int $batch_size = 500 ): \Generator {
		global $wpdb;

		$table   = EntriesTable::table_name();
		$last_id = PHP_INT_MAX;

		do {
			if ( $form_id > 0 ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE form_id = %d AND id < %d ORDER BY id DESC LIMIT %d", $form_id, $last_id, $batch_size ) );
			} else {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id < %d ORDER BY id DESC LIMIT %d", $last_id, $batch_size ) );
			}

			$fetched = count( $rows );

			foreach ( $rows as $row ) {
				$last_id = (int) $row->id;

				yield $row;
			}
		} while ( $fetched === $batch_size );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @return iterable<object>
	 */
	public function iterate_by_form( int $form_id ): iterable {
		return $form_id > 0 ? $this->iterate( $form_id ) : array();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @param int $max_id  Ultimo id da considerare (compreso).
	 * @return int
	 */
	public function count_by_form_up_to( int $form_id, int $max_id ): int {
		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE form_id = %d AND id <= %d", $form_id, $max_id ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $form_id    Identificativo del formulario.
	 * @param int $after_id   Id dopo il quale leggere (escluso).
	 * @param int $batch_size Righe lette per query.
	 * @return \Generator<int, object>
	 */
	public function iterate_by_form_after( int $form_id, int $after_id, int $batch_size = 500 ): iterable {
		global $wpdb;

		$table   = EntriesTable::table_name();
		$last_id = $after_id;

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE form_id = %d AND id > %d ORDER BY id ASC LIMIT %d", $form_id, $last_id, $batch_size ) );
			$fetched = count( $rows );

			foreach ( $rows as $row ) {
				$last_id = (int) $row->id;

				yield $row;
			}
		} while ( $fetched === $batch_size );
	}

	/**
	 * Primo lotto delle risposte di un formulario, con le sole colonne che
	 * servono a eliminarle insieme ai loro file (D-01: eliminazione definitiva
	 * del form). Il chiamante elimina il lotto e richiede il successivo.
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @param int $limit   Righe per lotto.
	 * @return object[] Righe con `id`, `entry_data`, `pdf_path`.
	 */
	public function find_batch_by_form( int $form_id, int $limit ): array {
		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, entry_data, pdf_path FROM `{$table}` WHERE form_id = %d ORDER BY id ASC LIMIT %d", $form_id, $limit ) );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Una pagina di risposte, dalla più recente (elenco in admin, AU-M5).
	 *
	 * @param int $form_id Identificativo del formulario (`0` = tutti).
	 * @param int $limit   Righe per pagina.
	 * @param int $offset  Righe da saltare.
	 * @return object[]
	 */
	public function find_page( int $form_id, int $limit, int $offset ): array {
		global $wpdb;

		$table = EntriesTable::table_name();

		if ( $form_id > 0 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE form_id = %d ORDER BY id DESC LIMIT %d OFFSET %d", $form_id, $limit, $offset ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ) );
	}

	/**
	 * Blocco di sessione MySQL per formulario: serializza "controlli dei limiti → salvataggio della risposta"
	 * tra invii concorrenti (A-04, M-04, M-08).
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @param int $timeout Secondi di attesa massima.
	 * @return bool|null `true` se ottenuto, `false` se il tempo è scaduto con il blocco ancora occupato, `null` se
	 *                   il database non lo concede affatto (`GET_LOCK()` restituisce `NULL` o dà errore, come su
	 *                   alcuni cluster): chi chiama distingue un server occupato da un server che non lo supporta.
	 */
	public function acquire_form_lock( int $form_id, int $timeout = 10 ): ?bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- blocco applicativo di MySQL, nessuna tabella coinvolta.
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::form_lock_name( $form_id ), $timeout ) );

		if ( null === $result ) {
			return null;
		}

		return '1' === (string) $result;
	}

	/**
	 * Rilascia il blocco ottenuto con `acquire_form_lock()`.
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @return void
	 */
	public function release_form_lock( int $form_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- blocco applicativo di MySQL, nessuna tabella coinvolta.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::form_lock_name( $form_id ) ) );
	}

	/**
	 * @param int $form_id Identificativo del formulario.
	 * @return string
	 */
	private static function form_lock_name( int $form_id ): string {
		global $wpdb;

		// Il nome del blocco è globale per il server MySQL: include il prefisso tabelle per non collidere tra siti.
		return 'lf_entries_' . md5( $wpdb->prefix ) . '_' . $form_id;
	}

	/**
	 * Recupera tutte le risposte di un formulario, dalla più recente.
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @return object[]
	 */
	public function find_by_form( int $form_id ): array {
		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lettura sulla tabella custom del plugin: nessuna API WordPress equivalente; volutamente non in cache, il dato deve essere sempre aggiornato.
		return $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; form_id passa da un placeholder %d.
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE form_id = %d ORDER BY created_at DESC", $form_id )
		);
	}

	/**
	 * Recupera tutte le risposte, dalla più recente.
	 *
	 * @return object[]
	 */
	public function find_all(): array {
		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nessun valore utente, solo il nome tabella (costante interna) interpolato.
		return $wpdb->get_results( "SELECT * FROM `{$table}` ORDER BY created_at DESC" );
	}

	/**
	 * Conta il numero totale di risposte salvate.
	 *
	 * @return int
	 */
	public function count_all(): int {
		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nessun valore utente, solo il nome tabella (costante interna) interpolato.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
	}

	/**
	 * Conta il numero totale di risposte salvate per un formulario — query
	 * dedicata, più economica di `find_by_form()` (che carica anche
	 * `entry_data` di ogni riga), usata da `Limits\Rules\TotalCountLimitRule`
	 * (LI-005, docs/ARCHITECTURE.md §14.4). Un formulario con `disable_storage`
	 * attivo non ha mai righe qui: restituisce correttamente `0`.
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @return int
	 */
	public function count_by_form( int $form_id ): int {
		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE form_id = %d", $form_id ) );
	}

	/**
	 * Conta le risposte già ricevute per un formulario dallo stesso mittente
	 * — usato da `Limits\Rules\IpLimitRule` (LI-002, docs/ARCHITECTURE.md
	 * §14.4). Un IP vuoto (anonimizzazione globale attiva, o IP non
	 * risolvibile) restituisce sempre `0`: nessuna riga ha mai `user_ip=''`
	 * come valore distintivo di un singolo mittente, coerente con la guardia
	 * già applicata dal chiamante (`IpLimitRule` non blocca mai in quel caso).
	 *
	 * P-32: "stesso mittente" vuol dire lo stesso IPv4 (anche salvato come
	 * IPv4 mappato in IPv6) o la stessa rete /64 per un IPv6, come il limite
	 * di frequenza (`IpSanitizer::rate_limit_subject()`), in qualunque forma
	 * l'indirizzo sia scritto. Per un IPv6 il database restringe le righe con
	 * il prefisso testuale della rete (`network_like()`), il confronto esatto
	 * avviene qui con `IpSanitizer::in_list()`.
	 *
	 * @param int    $form_id Identificativo del formulario.
	 * @param string $ip      Indirizzo IP del mittente.
	 * @return int
	 */
	public function count_by_ip( int $form_id, string $ip ): int {
		global $wpdb;

		$ip = IpSanitizer::normalize( $ip );

		if ( '' === $ip ) {
			return 0;
		}

		$table = EntriesTable::table_name();

		if ( false === strpos( $ip, ':' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE form_id = %d AND user_ip IN (%s, %s)", $form_id, $ip, '::ffff:' . $ip ) );
		}

		$network = IpSanitizer::rate_limit_subject( $ip );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT user_ip, COUNT(*) AS total FROM `{$table}` WHERE form_id = %d AND user_ip LIKE %s GROUP BY user_ip", $form_id, self::network_like( $ip ) ) );
		$count = 0;

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$stored = IpSanitizer::normalize( (string) $row->user_ip );

			if ( '' !== $stored && IpSanitizer::in_list( $stored, array( $network ) ) ) {
				$count += (int) $row->total;
			}
		}

		return $count;
	}

	/**
	 * Pattern `LIKE` che restringe le righe alla rete /64 di un IPv6 in forma
	 * canonica: con i primi quattro gruppi diversi da zero `inet_ntop()` li
	 * scrive sempre per esteso in testa (`2001:db8:1:2:`), altrimenti si
	 * restringe al solo primo gruppo, o a ogni IPv6. Non esclude mai una riga
	 * della stessa rete salvata in forma canonica: il confronto esatto resta
	 * a `count_by_ip()`.
	 *
	 * @param string $ip IPv6 già normalizzato.
	 * @return string
	 */
	private static function network_like( string $ip ): string {
		global $wpdb;

		$packed = inet_pton( $ip );

		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return '%:%';
		}

		$groups = array_values( (array) unpack( 'n4', substr( $packed, 0, 8 ) ) );

		if ( ! in_array( 0, $groups, true ) ) {
			return $wpdb->esc_like( vsprintf( '%x:%x:%x:%x:', $groups ) ) . '%';
		}

		return 0 !== $groups[0] ? $wpdb->esc_like( sprintf( '%x:', $groups[0] ) ) . '%' : '%:%';
	}

	/**
	 * Conta le risposte già ricevute per un formulario con lo stesso token di
	 * sessione anonima — usato da `Limits\Rules\SessionLimitRule` (LI-003,
	 * docs/ARCHITECTURE.md §14.4/§14.7). Un token vuoto (cookie assente/
	 * bloccato) restituisce sempre `0`, stessa guardia di `count_by_ip()`.
	 *
	 * @param int    $form_id Identificativo del formulario.
	 * @param string $token   Token di sessione anonima (`Support\AnonymousSessionToken`).
	 * @return int
	 */
	public function count_by_session( int $form_id, string $token ): int {
		global $wpdb;

		if ( '' === $token ) {
			return 0;
		}

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE form_id = %d AND session_token = %s", $form_id, $token ) );
	}

	/**
	 * Conta le risposte già ricevute per un formulario dallo stesso utente
	 * WordPress autenticato — usato da `Limits\Rules\AccountLimitRule`
	 * (LI-004, docs/ARCHITECTURE.md §14.4). Un `user_id` pari a `0`
	 * (visitatore anonimo) restituisce sempre `0`, stessa guardia di
	 * `count_by_ip()`/`count_by_session()` — nessuna riga anonima ha mai
	 * `user_id=0` come valore distintivo (la colonna resta `NULL` per una
	 * submission anonima, mai scritta a `0`, docs/ARCHITECTURE.md §14.2).
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @param int $user_id Identificativo dell'utente WordPress.
	 * @return int
	 */
	public function count_by_user( int $form_id, int $user_id ): int {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return 0;
		}

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE form_id = %d AND user_id = %d", $form_id, $user_id ) );
	}

	/**
	 * Invii per giorno in un intervallo, per un formulario o per tutti —
	 * stessa firma/convenzione di `ViewsRepository::daily_counts()` (ST-001,
	 * vedi docs/ARCHITECTURE.md §13.2). Un formulario con `disable_storage`
	 * attivo non ha mai righe in questa tabella per quel form: la query
	 * restituisce correttamente un array vuoto, nessun caso speciale.
	 *
	 * M-02: i giorni sono quelli del fuso del sito (come le viste), mentre `created_at` è UTC: l'intervallo si
	 * converte in limiti UTC e ogni riga si attribuisce al proprio giorno locale.
	 *
	 * @param int    $form_id Identificativo del formulario, `0` per tutti i formulari.
	 * @param string $from    Data di inizio intervallo (`Y-m-d`, fuso del sito), inclusa.
	 * @param string $to      Data di fine intervallo (`Y-m-d`, fuso del sito), inclusa.
	 * @return array<string, int> Mappa `data (Y-m-d) => totale invii` di quel giorno.
	 */
	public function daily_counts( int $form_id, string $from, string $to ): array {
		global $wpdb;

		$table = EntriesTable::table_name();

		list( $start, $end ) = self::utc_bounds( $from, $to );

		if ( $form_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			$dates = $wpdb->get_col( $wpdb->prepare( "SELECT created_at FROM `{$table}` WHERE form_id = %d AND created_at >= %s AND created_at < %s", $form_id, $start, $end ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			$dates = $wpdb->get_col( $wpdb->prepare( "SELECT created_at FROM `{$table}` WHERE created_at >= %s AND created_at < %s", $start, $end ) );
		}

		$counts = array();

		foreach ( $dates as $created_at ) {
			$day            = get_date_from_gmt( (string) $created_at, 'Y-m-d' );
			$counts[ $day ] = ( $counts[ $day ] ?? 0 ) + 1;
		}

		return $counts;
	}

	/**
	 * Totale invii in un intervallo, per un formulario o per tutti — stessa
	 * firma/convenzione di `ViewsRepository::total_in_range()` (ST-001).
	 *
	 * @param int    $form_id Identificativo del formulario, `0` per tutti i formulari.
	 * @param string $from    Data di inizio intervallo (`Y-m-d`, fuso del sito), inclusa.
	 * @param string $to      Data di fine intervallo (`Y-m-d`, fuso del sito), inclusa.
	 * @return int
	 */
	public function total_in_range( int $form_id, string $from, string $to ): int {
		global $wpdb;

		$table = EntriesTable::table_name();

		list( $start, $end ) = self::utc_bounds( $from, $to );

		if ( $form_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE form_id = %d AND created_at >= %s AND created_at < %s", $form_id, $start, $end ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE created_at >= %s AND created_at < %s", $start, $end ) );
		}

		return null === $total ? 0 : (int) $total;
	}

	/**
	 * Limiti UTC `[inizio, fine)` dei giorni locali da `$from` a `$to` inclusi (M-02): la mezzanotte locale di
	 * `$from` e quella del giorno dopo `$to`, convertite con il fuso del sito (anche nei giorni del cambio d'ora).
	 *
	 * @param string $from Primo giorno (`Y-m-d`).
	 * @param string $to   Ultimo giorno (`Y-m-d`).
	 * @return array{0: string, 1: string}
	 */
	private static function utc_bounds( string $from, string $to ): array {
		$day_after = gmdate( 'Y-m-d', (int) strtotime( $to . ' 00:00:00 UTC' ) + DAY_IN_SECONDS );

		return array(
			get_gmt_from_date( $from . ' 00:00:00' ),
			get_gmt_from_date( $day_after . ' 00:00:00' ),
		);
	}
}
