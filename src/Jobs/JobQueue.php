<?php
/**
 * Coda comune dei lavori degli addon: API pubblica (QC-015).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\JobLogTable;
use LogicooForm\Database\JobsTable;

/**
 * Lavori dopo l'invio eseguiti in modo asincrono da `JobRunner`, con chiave di idempotenza, nuovi tentativi a
 * intervalli crescenti, ritmo per canale e reinvio manuale (docs/ARCHITECTURE.md §48.1).
 *
 * Nessun controllo di accesso: chi chiama `retry()`/`cancel()` da wp-admin controlla nonce e capability. Le date
 * sono UTC. Il carico (`payload`) contiene solo riferimenti, mai segreti né dati personali.
 */
final class JobQueue {

	public const STATUS_QUEUED    = 'queued';
	public const STATUS_RUNNING   = 'running';
	public const STATUS_DEFERRED  = 'deferred';
	public const STATUS_DONE      = 'done';
	public const STATUS_SKIPPED   = 'skipped';
	public const STATUS_FAILED    = 'failed';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_EXPIRED   = 'expired';

	/**
	 * Dimensione massima del carico JSON, in byte.
	 *
	 * @var int
	 */
	public const MAX_PAYLOAD_BYTES = 4096;

	/**
	 * Tentativi di default e massimo accettato.
	 *
	 * @var int
	 */
	public const DEFAULT_MAX_ATTEMPTS = 6;
	private const MAX_ATTEMPTS_LIMIT  = 20;

	/**
	 * Stati da cui un lavoro può tornare in coda con `retry()` (più `done` su richiesta esplicita).
	 *
	 * @var string[]
	 */
	private const RETRYABLE = array( self::STATUS_FAILED, self::STATUS_SKIPPED, self::STATUS_CANCELLED, self::STATUS_EXPIRED, self::STATUS_DEFERRED );

	/**
	 * Mette in coda un lavoro.
	 *
	 * Chiavi di `$request`: `owner` (slug dell'addon, `[a-z0-9-]{1,64}`), `handler` (`[a-z0-9_:-]{1,64}`, registrato
	 * con `logicoo_form_job_handlers`), `key` (stringa che identifica il lavoro per l'idempotenza, unica per addon),
	 * e facoltative `entry_id`, `payload` (array JSON ≤ 4 KB), `channel` (`[a-z0-9_:.-]{0,100}`), `delay` (secondi),
	 * `max_attempts` (1–20, 6 di default), `deferred` (true = aspetta `resume_deferred()`).
	 *
	 * Con una chiave già usata restituisce l'id del lavoro esistente, qualunque sia il suo stato, senza cambiarlo.
	 *
	 * @param array<string, mixed> $request Richiesta.
	 * @return int|\WP_Error Id del lavoro.
	 */
	public static function enqueue( array $request ) {
		$owner   = (string) ( $request['owner'] ?? '' );
		$handler = (string) ( $request['handler'] ?? '' );
		$key     = (string) ( $request['key'] ?? '' );
		$channel = (string) ( $request['channel'] ?? '' );
		$payload = $request['payload'] ?? array();

		if ( ! self::valid_owner( $owner ) || 1 !== preg_match( '/^[a-z0-9_:-]{1,64}$/', $handler ) || '' === $key || 1 !== preg_match( '/^[a-z0-9_:.-]{0,100}$/', $channel ) || ! is_array( $payload ) ) {
			return new \WP_Error( 'invalid_job', 'Invalid job request.' );
		}

		$json = wp_json_encode( $payload );

		if ( false === $json || strlen( $json ) > self::MAX_PAYLOAD_BYTES ) {
			return new \WP_Error( 'invalid_payload', 'Job payload is not valid JSON or is too large.' );
		}

		$idem_key = hash( 'sha256', $owner . '|' . $key );
		$existing = self::id_by_key( $idem_key );

		if ( $existing > 0 ) {
			return $existing;
		}

		$now          = time();
		$max_attempts = (int) ( $request['max_attempts'] ?? self::DEFAULT_MAX_ATTEMPTS );
		$deferred     = ! empty( $request['deferred'] );

		global $wpdb;

		// Una chiave doppia per una corsa fra due richieste è un caso previsto: niente errore stampato da `$wpdb`.
		$suppress = $wpdb->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- tabella propria del plugin.
		$inserted = $wpdb->insert(
			JobsTable::table_name(),
			array(
				'owner'        => $owner,
				'handler'      => $handler,
				'channel'      => $channel,
				'entry_id'     => max( 0, (int) ( $request['entry_id'] ?? 0 ) ),
				'idem_key'     => $idem_key,
				'payload'      => $json,
				'status'       => $deferred ? self::STATUS_DEFERRED : self::STATUS_QUEUED,
				'attempts'     => 0,
				'max_attempts' => max( 1, min( $max_attempts, self::MAX_ATTEMPTS_LIMIT ) ),
				'run_after'    => gmdate( 'Y-m-d H:i:s', $now + max( 0, (int) ( $request['delay'] ?? 0 ) ) ),
				'created_at'   => gmdate( 'Y-m-d H:i:s', $now ),
				'updated_at'   => gmdate( 'Y-m-d H:i:s', $now ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);

		$wpdb->suppress_errors( $suppress );

		if ( false === $inserted ) {
			// Due richieste con la stessa chiave nello stesso istante: l'indice UNIQUE ne lascia passare una.
			$existing = self::id_by_key( $idem_key );

			return $existing > 0 ? $existing : new \WP_Error( 'db_error', 'The job could not be saved.' );
		}

		// Letto subito: `request_run()` scrive un'option e cambierebbe `insert_id`.
		$id = (int) $wpdb->insert_id;

		if ( ! $deferred ) {
			JobRunner::request_run();
		}

		return $id;
	}

	/**
	 * Lavoro per id, nella forma pubblica (`to_public()`), `null` se non esiste.
	 *
	 * @param int $id Id del lavoro.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		$row = self::row( $id );

		return null === $row ? null : self::to_public( $row );
	}

	/**
	 * Lavori di una risposta per un addon, dal più vecchio.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $owner    Slug dell'addon.
	 * @return array<int, array<string, mixed>>
	 */
	public static function find_by_entry( int $entry_id, string $owner ): array {
		global $wpdb;

		$table = JobsTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno; stato sempre aggiornato.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE entry_id = %d AND owner = %s ORDER BY id ASC", $entry_id, $owner ), ARRAY_A );

		return array_map( array( self::class, 'to_public' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Rimette in coda un lavoro concluso senza successo (o in attesa), azzerando i tentativi. Un lavoro `done` torna
	 * in coda solo con `$include_done`.
	 *
	 * @param int  $id           Id del lavoro.
	 * @param bool $include_done Ripetere anche un lavoro riuscito.
	 * @return bool True se il lavoro è tornato in coda.
	 */
	public static function retry( int $id, bool $include_done = false ): bool {
		$from = self::RETRYABLE;

		if ( $include_done ) {
			$from[] = self::STATUS_DONE;
		}

		$changed = self::transition(
			$id,
			$from,
			array(
				'status'       => self::STATUS_QUEUED,
				'attempts'     => 0,
				'run_after'    => gmdate( 'Y-m-d H:i:s' ),
				'locked_until' => null,
				'last_code'    => '',
				'last_message' => '',
				'finished_at'  => null,
			)
		);

		if ( $changed ) {
			JobRunner::request_run();
		}

		return $changed;
	}

	/**
	 * Annulla un lavoro non ancora concluso con successo.
	 *
	 * @param int $id Id del lavoro.
	 * @return bool
	 */
	public static function cancel( int $id ): bool {
		return self::transition(
			$id,
			array( self::STATUS_QUEUED, self::STATUS_DEFERRED, self::STATUS_FAILED ),
			array(
				'status'      => self::STATUS_CANCELLED,
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * Mette in attesa un lavoro in coda.
	 *
	 * @param int $id Id del lavoro.
	 * @return bool
	 */
	public static function defer( int $id ): bool {
		return self::transition( $id, array( self::STATUS_QUEUED ), array( 'status' => self::STATUS_DEFERRED ) );
	}

	/**
	 * Rimette in coda tutti i lavori in attesa di una risposta per un addon (es. risposta confermata).
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $owner    Slug dell'addon.
	 * @return int Numero di lavori rimessi in coda.
	 */
	public static function resume_deferred( int $entry_id, string $owner ): int {
		global $wpdb;

		$table = JobsTable::table_name();
		$now   = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno.
		$count = (int) $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET status = %s, run_after = %s, updated_at = %s WHERE entry_id = %d AND owner = %s AND status = %s", self::STATUS_QUEUED, $now, $now, $entry_id, $owner, self::STATUS_DEFERRED ) );

		if ( $count > 0 ) {
			JobRunner::request_run();
		}

		return $count;
	}

	/**
	 * Numero di lavori per stato di un addon, eventualmente di un solo canale.
	 *
	 * @param string $owner   Slug dell'addon.
	 * @param string $channel Canale, `''` = tutti.
	 * @return array<string, int> Tutti gli stati, anche a zero.
	 */
	public static function counts( string $owner, string $channel = '' ): array {
		global $wpdb;

		$table = JobsTable::table_name();

		// Una sola query fissa: un canale vuoto vale "tutti i canali" (nessun frammento SQL composto, Plugin Check).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno; valori preparati.
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM `{$table}` WHERE owner = %s AND ( %s = '' OR channel = %s ) GROUP BY status", $owner, $channel, $channel ), ARRAY_A );
		$counts = array_fill_keys( self::statuses(), 0 );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['n'];
			}
		}

		return $counts;
	}

	/**
	 * Lavori falliti di un addon conclusi da una certa data, con l'ultimo errore. Sola lettura per la diagnostica.
	 *
	 * @param string $owner   Slug dell'addon.
	 * @param string $channel Canale, `''` = tutti.
	 * @param int    $since   Timestamp da cui contare.
	 * @return array{count: int, last_at: int, last_code: string, last_message: string}
	 */
	public static function failures_since( string $owner, string $channel, int $since ): array {
		global $wpdb;

		$table = JobsTable::table_name();
		$from  = gmdate( 'Y-m-d H:i:s', $since );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno; valori preparati.
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE owner = %s AND ( %s = '' OR channel = %s ) AND status = %s AND finished_at >= %s", $owner, $channel, $channel, self::STATUS_FAILED, $from ) );
		$last  = $wpdb->get_row( $wpdb->prepare( "SELECT finished_at, last_code, last_message FROM `{$table}` WHERE owner = %s AND ( %s = '' OR channel = %s ) AND status = %s AND finished_at >= %s ORDER BY finished_at DESC, id DESC LIMIT 1", $owner, $channel, $channel, self::STATUS_FAILED, $from ), ARRAY_A );
		// phpcs:enable

		return array(
			'count'        => $count,
			'last_at'      => is_array( $last ) ? (int) strtotime( $last['finished_at'] . ' UTC' ) : 0,
			'last_code'    => is_array( $last ) ? (string) $last['last_code'] : '',
			'last_message' => is_array( $last ) ? (string) $last['last_message'] : '',
		);
	}

	/**
	 * Tentativi registrati di un addon, i più recenti prima. Il registro non contiene dati personali.
	 *
	 * @param string               $owner Slug dell'addon.
	 * @param array<string, mixed> $args  `channel` (`''` = tutti), `limit` (1–200, default 50), `before` (id della riga: solo le precedenti).
	 * @return array<int, array{id: int, job_id: int, entry_id: int, channel: string, handler: string, at: int, outcome: string, http_status: int, code: string, duration_ms: int}>
	 */
	public static function attempts( string $owner, array $args = array() ): array {
		global $wpdb;

		$jobs    = JobsTable::table_name();
		$log     = JobLogTable::table_name();
		$channel = isset( $args['channel'] ) ? (string) $args['channel'] : '';
		$before  = isset( $args['before'] ) ? max( 0, (int) $args['before'] ) : 0;
		$limit   = isset( $args['limit'] ) ? min( 200, max( 1, (int) $args['limit'] ) ) : 50;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelle proprie, nomi interni; valori preparati.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.id, l.job_id, j.entry_id, j.channel, j.handler, l.at, l.outcome, l.http_status, l.code, l.duration_ms FROM `{$log}` l INNER JOIN `{$jobs}` j ON j.id = l.job_id WHERE j.owner = %s AND ( %s = '' OR j.channel = %s ) AND ( %d = 0 OR l.id < %d ) ORDER BY l.id DESC LIMIT %d", $owner, $channel, $channel, $before, $before, $limit ), ARRAY_A );
		$out  = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'          => (int) $row['id'],
				'job_id'      => (int) $row['job_id'],
				'entry_id'    => (int) $row['entry_id'],
				'channel'     => (string) $row['channel'],
				'handler'     => (string) $row['handler'],
				'at'          => (int) strtotime( $row['at'] . ' UTC' ),
				'outcome'     => (string) $row['outcome'],
				'http_status' => (int) $row['http_status'],
				'code'        => (string) $row['code'],
				'duration_ms' => (int) $row['duration_ms'],
			);
		}

		return $out;
	}

	/**
	 * Da quando aspetta il lavoro scaduto da più tempo. Solo `queued` e `running`: un lavoro rinviato aspetta un evento esterno
	 * e non è in ritardo, uno con un nuovo tentativo futuro non è ancora scaduto. Sola lettura per la diagnostica.
	 *
	 * @param string $owner   Slug dell'addon.
	 * @param string $channel Canale, `''` = tutti.
	 * @return int Timestamp, 0 se nessun lavoro è scaduto.
	 */
	public static function oldest_due( string $owner, string $channel = '' ): int {
		global $wpdb;

		$table = JobsTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno; valori preparati.
		$oldest = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(run_after) FROM `{$table}` WHERE owner = %s AND ( %s = '' OR channel = %s ) AND status IN ( %s, %s ) AND run_after <= %s", $owner, $channel, $channel, self::STATUS_QUEUED, self::STATUS_RUNNING, gmdate( 'Y-m-d H:i:s' ) ) );

		return is_string( $oldest ) && '' !== $oldest ? (int) strtotime( $oldest . ' UTC' ) : 0;
	}

	/**
	 * Id dei lavori falliti o scaduti di un addon, i più vecchi prima, da passare a `retry()`. Sola lettura.
	 *
	 * @param string $owner   Slug dell'addon.
	 * @param string $channel Canale, `''` = tutti.
	 * @param int    $limit   Quanti al massimo (1–1000).
	 * @return array<int, int>
	 */
	public static function failed_ids( string $owner, string $channel = '', int $limit = 500 ): array {
		global $wpdb;

		$table = JobsTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno; valori preparati.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE owner = %s AND ( %s = '' OR channel = %s ) AND status IN ( %s, %s ) ORDER BY id ASC LIMIT %d", $owner, $channel, $channel, self::STATUS_FAILED, self::STATUS_EXPIRED, max( 1, min( 1000, $limit ) ) ) );

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Cancella tutti i lavori di un addon e i loro tentativi (disinstallazione dell'addon).
	 *
	 * @param string $owner Slug dell'addon.
	 * @return void
	 */
	public static function purge_owner( string $owner ): void {
		global $wpdb;

		$jobs = JobsTable::table_name();
		$log  = JobLogTable::table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelle proprie, nomi interni.
		$wpdb->query( $wpdb->prepare( "DELETE l FROM `{$log}` l INNER JOIN `{$jobs}` j ON j.id = l.job_id WHERE j.owner = %s", $owner ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$jobs}` WHERE owner = %s", $owner ) );
		// phpcs:enable
	}

	/**
	 * Tutti gli stati possibili.
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		return array( self::STATUS_QUEUED, self::STATUS_RUNNING, self::STATUS_DEFERRED, self::STATUS_DONE, self::STATUS_SKIPPED, self::STATUS_FAILED, self::STATUS_CANCELLED, self::STATUS_EXPIRED );
	}

	/**
	 * Forma pubblica di una riga: niente chiave di idempotenza né blocco.
	 *
	 * @param array<string, mixed> $row Riga della tabella.
	 * @return array<string, mixed>
	 */
	public static function to_public( array $row ): array {
		$payload = json_decode( (string) $row['payload'], true );

		return array(
			'id'           => (int) $row['id'],
			'owner'        => (string) $row['owner'],
			'handler'      => (string) $row['handler'],
			'channel'      => (string) $row['channel'],
			'entry_id'     => (int) $row['entry_id'],
			'payload'      => is_array( $payload ) ? $payload : array(),
			'status'       => (string) $row['status'],
			'attempts'     => (int) $row['attempts'],
			'max_attempts' => (int) $row['max_attempts'],
			'run_after'    => (string) $row['run_after'],
			'last_code'    => (string) $row['last_code'],
			'last_message' => (string) $row['last_message'],
			'created_at'   => (string) $row['created_at'],
			'updated_at'   => (string) $row['updated_at'],
			'finished_at'  => null === $row['finished_at'] ? null : (string) $row['finished_at'],
		);
	}

	/**
	 * Riga grezza per id (uso interno di `JobQueue` e `JobRunner`).
	 *
	 * @param int $id Id del lavoro.
	 * @return array<string, mixed>|null
	 */
	public static function row( int $id ): ?array {
		global $wpdb;

		$table = JobsTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno; stato sempre aggiornato.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", $id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Cambia lo stato di un lavoro solo se quello attuale è fra `$from` (un solo `UPDATE`, atomico).
	 *
	 * @param int                  $id   Id del lavoro.
	 * @param string[]             $from Stati di partenza ammessi.
	 * @param array<string, mixed> $set  Colonne da scrivere.
	 * @return bool
	 */
	private static function transition( int $id, array $from, array $set ): bool {
		global $wpdb;

		$set['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$formats           = self::formats( $set );

		/*
		 * Un `UPDATE` condizionato a uno stato di partenza per volta: ognuno è atomico e la riga ha un solo stato, quindi
		 * al massimo uno cambia la riga. `$wpdb->update()` scrive `NULL` per un valore `null`.
		 */
		foreach ( $from as $status ) {
			$where = array(
				'id'     => $id,
				'status' => $status,
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella del plugin.
			if ( 1 === $wpdb->update( JobsTable::table_name(), $set, $where, $formats, array( '%d', '%s' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Formati di `$wpdb->update()` per le colonne da scrivere.
	 *
	 * @internal Usato anche da `JobRunner`.
	 * @param array<string, mixed> $set Colonne.
	 * @return string[]
	 */
	public static function formats( array $set ): array {
		return array_map(
			static function ( $value ): string {
				return is_int( $value ) ? '%d' : '%s';
			},
			array_values( $set )
		);
	}

	/**
	 * @param string $idem_key Chiave di idempotenza (sha-256).
	 * @return int Id, `0` se non esiste.
	 */
	private static function id_by_key( string $idem_key ): int {
		global $wpdb;

		$table = JobsTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno; stato sempre aggiornato.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE idem_key = %s", $idem_key ) );
	}

	/**
	 * @param string $owner Slug proposto.
	 * @return bool
	 */
	private static function valid_owner( string $owner ): bool {
		return 1 === preg_match( '/^[a-z0-9-]{1,64}$/', $owner );
	}
}
