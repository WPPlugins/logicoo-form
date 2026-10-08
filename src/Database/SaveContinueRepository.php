<?php
/**
 * Accesso ai dati delle bozze salvate (Salva e Continua).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unico punto di accesso alla tabella delle bozze salvate
 * (`SavedProgressTable`), stesso principio di incapsulamento di
 * `EntryRepository`/`ViewsRepository` (docs/ARCHITECTURE.md §19.1, SV-XXX).
 */
final class SaveContinueRepository {

	/**
	 * Numero massimo di righe elaborate per lotto da `find_expired()` —
	 * stessa tecnica di chunking senza `OFFSET` già in uso da
	 * `EntryRepository::find_older_than()`/`Autoclean\AutocleanRunner`.
	 *
	 * @var int
	 */
	private const BATCH_SIZE = 200;

	/**
	 * Inserisce una nuova bozza.
	 *
	 * @param int                  $form_id    Identificativo del formulario.
	 * @param string               $token      Token univoco di ripresa (già generato dal chiamante).
	 * @param int                  $page_index Indice della pagina raggiunta al momento del salvataggio.
	 * @param array<string, mixed> $entry_data Valori di campo raccolti (verranno serializzati in JSON), non validati (SV-010).
	 * @param string               $email      Indirizzo email fornito per l'invio del link di ripresa.
	 * @param string               $expires_at Scadenza calcolata dal chiamante (`Y-m-d H:i:s`), sempre presente (SV-007).
	 * @return int Identificativo della riga inserita, o 0 in caso di fallimento.
	 */
	public function insert( int $form_id, string $token, int $page_index, array $entry_data, string $email, string $expires_at ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella custom del plugin: nessuna API WordPress equivalente, e una scrittura non si mette in cache.
		$inserted = $wpdb->insert(
			SavedProgressTable::table_name(),
			array(
				'form_id'    => $form_id,
				'token'      => self::hash_token( $token ),
				'page_index' => $page_index,
				'entry_data' => wp_json_encode( $entry_data ),
				'email'      => $email,
				'expires_at' => $expires_at,
			),
			array( '%d', '%s', '%d', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * AU-B2 — il database conserva solo l'hash SHA-256 del token: chi legge la tabella non può ricostruire un link di ripresa valido.
	 *
	 * @param string $token Token di ripresa in chiaro.
	 * @return string
	 */
	private static function hash_token( string $token ): string {
		return hash( 'sha256', $token );
	}

	/**
	 * Recupera una bozza per token (lookup diretta O(1), indice `UNIQUE` su
	 * `token`) — usata dalla risoluzione del link di ripresa (SV-005). Non
	 * consuma/cancella la riga: lo stesso link può essere visitato più
	 * volte prima della submission finale o della scadenza naturale.
	 *
	 * @param string $token Token di ripresa.
	 * @return object|null
	 */
	public function find_by_token( string $token ): ?object {
		global $wpdb;

		$table = SavedProgressTable::table_name();

		// B-07/D-09: solo l'hash. Nessun ripiego sul valore grezzo (bozze in chiaro di prima di AU-B2): una
		// bozza di quel tipo non si riprende più e scade con la pulizia ordinaria.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE token = %s", self::hash_token( $token ) ) );

		return $row instanceof \stdClass ? $row : null;
	}

	/**
	 * Elimina una singola bozza.
	 *
	 * @param int $id Identificativo della bozza.
	 * @return bool
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella custom del plugin: nessuna API WordPress equivalente, e una scrittura non si mette in cache.
		return false !== $wpdb->delete(
			SavedProgressTable::table_name(),
			array( 'id' => $id ),
			array( '%d' )
		);
	}

	/**
	 * Bozze candidate per un indirizzo email, per gli strumenti privacy: quelle con lo stesso indirizzo di ripresa o il cui
	 * `entry_data` contiene l'indirizzo (in chiaro o come appare in JSON, cioè con i caratteri non ASCII scritti come `\uXXXX`).
	 * È solo un prefiltro in SQL: il confronto esatto resta in PHP (`PrivacyIntegration`), quindi non si caricano in memoria
	 * tutte le bozze ma nemmeno se ne perde qualcuna.
	 *
	 * @param string $email_address Indirizzo email cercato.
	 * @return object[]
	 */
	public function find_candidates_by_email( string $email_address ): array {
		global $wpdb;

		$table   = SavedProgressTable::table_name();
		$plain   = '%' . $wpdb->esc_like( $email_address ) . '%';
		$encoded = '%' . $wpdb->esc_like( substr( (string) wp_json_encode( $email_address ), 1, -1 ) ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE email = %s OR entry_data LIKE %s OR entry_data LIKE %s ORDER BY created_at DESC", $email_address, $plain, $encoded ) );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Recupera un lotto di bozze già scadute, per la pulizia pianificata
	 * (SV-008, `SaveContinue\SaveContinueCleaner`): `id` ed `entry_data`
	 * (le bozze salvate prima della 1.1.0 potevano contenere il PNG di una
	 * firma, eliminato insieme alla riga, A-02). `$limit` consente al chiamante di elaborare a lotti
	 * senza `OFFSET` (ogni lotto elaborato viene cancellato dal chiamante
	 * prima della chiamata successiva, che quindi non vede più quelle righe
	 * per costruzione).
	 *
	 * `$cutoff` è calcolato dal chiamante (non `NOW()` lato database), come
	 * già fa `EntryRepository::find_older_than()`: `NOW()` di MySQL segue il
	 * fuso della sessione del database (`@@session.time_zone`), non
	 * necessariamente UTC, mentre `expires_at` è scritto in UTC (`gmdate()`,
	 * stessa convenzione di `Autoclean\AutocleanRunner`). Confrontarlo con
	 * `NOW()` cancellerebbe bozze non ancora scadute con ore di anticipo.
	 *
	 * @param string $cutoff Data/ora limite UTC (`Y-m-d H:i:s`) — solo le bozze con `expires_at` precedente sono incluse.
	 * @param int    $limit  Numero massimo di righe da restituire.
	 * @return object[]
	 */
	public function find_expired( string $cutoff, int $limit = self::BATCH_SIZE ): array {
		global $wpdb;

		$table = SavedProgressTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		return $wpdb->get_results( $wpdb->prepare( "SELECT id, entry_data FROM `{$table}` WHERE expires_at < %s ORDER BY id ASC LIMIT %d", $cutoff, $limit ) );
	}

	/**
	 * Scorre `entry_data` di tutte le bozze a lotti con paginazione per chiave
	 * (ricerca dei file orfani, A-02: una bozza salvata prima della 1.1.0 può
	 * ancora referenziare il PNG di una firma).
	 *
	 * @param int $batch_size Righe lette per query.
	 * @return \Generator<int, string>
	 */
	public function iterate_entry_data( int $batch_size = 500 ): \Generator {
		global $wpdb;

		$table   = SavedProgressTable::table_name();
		$last_id = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT id, entry_data FROM `{$table}` WHERE id > %d ORDER BY id ASC LIMIT %d", $last_id, $batch_size ) );
			$rows    = is_array( $rows ) ? $rows : array();
			$fetched = count( $rows );

			foreach ( $rows as $row ) {
				$last_id = (int) $row->id;

				yield (string) $row->entry_data;
			}
		} while ( $fetched === $batch_size );
	}

	/**
	 * Primo lotto delle bozze di un formulario (D-01: eliminazione definitiva del form).
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @param int $limit   Righe per lotto.
	 * @return object[] Righe con `id` ed `entry_data`.
	 */
	public function find_batch_by_form( int $form_id, int $limit = self::BATCH_SIZE ): array {
		global $wpdb;

		$table = SavedProgressTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, entry_data FROM `{$table}` WHERE form_id = %d ORDER BY id ASC LIMIT %d", $form_id, $limit ) );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Elimina più bozze in un'unica operazione, stessa tecnica di
	 * costruzione dei placeholder già usata da `EntryRepository::bulk_delete()`.
	 *
	 * @param int[] $ids Identificativi delle bozze da eliminare.
	 * @return int Numero di righe effettivamente eliminate.
	 */
	public function bulk_delete( array $ids ): int {
		global $wpdb;

		$ids = array_values(
			array_filter(
				array_map( 'intval', $ids ),
				static function ( int $id ): bool {
					return $id > 0;
				}
			)
		);

		if ( empty( $ids ) ) {
			return 0;
		}

		$table        = SavedProgressTable::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- solo il nome tabella (costante interna) è interpolato; {$placeholders} espande a una sequenza reale di segnaposto %d (uno per elemento di $ids, già filtrato con array_map('intval', ...) sopra) prima che prepare() la veda: lo sniff non può valutare staticamente il contenuto di una stringa costruita a runtime.
		$sql = $wpdb->prepare( "DELETE FROM `{$table}` WHERE id IN ({$placeholders})", $ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql è già il risultato di $wpdb->prepare() sulla riga precedente, non una stringa grezza.
		$result = $wpdb->query( $sql );

		return false === $result ? 0 : (int) $result;
	}
}
