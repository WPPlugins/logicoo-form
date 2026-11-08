<?php
/**
 * Esecuzione della coda comune dei lavori degli addon (QC-015).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Autoclean\AutocleanScheduler;
use LogicooForm\Database\JobLogTable;
use LogicooForm\Database\JobsTable;

/**
 * Esegue i lavori in coda da WP-Cron (`HOOK`), dal comando WP-CLI o da un test (docs/ARCHITECTURE.md §48.1).
 *
 * - Un `enqueue()` chiede un giro (`request_run()`): a `shutdown` la richiesta programma l'evento e lancia
 *   `spawn_cron()`, la stessa chiamata loopback non bloccante di WordPress. Il visitatore non aspetta nulla.
 * - Un lavoro si prenota con un solo `UPDATE` condizionato allo stato `queued`: due giri contemporanei non
 *   eseguono mai lo stesso lavoro. Un lavoro rimasto `running` oltre il blocco (processo interrotto) torna in coda.
 * - Il gestore dell'addon arriva dal filtro `logicoo_form_job_handlers`. Senza gestore (addon disattivato) il lavoro
 *   aspetta un'ora alla volta, e dopo 7 giorni scade.
 * - Un giro di WP-Cron già in corso può riscrivere l'option `cron` con la copia letta all'avvio e cancellare l'evento
 *   appena programmato. Il segno `PENDING_OPTION` e il controllo su `wp_loaded` (`ensure_scheduled()`) lo ricreano alla
 *   richiesta successiva (docs/ARCHITECTURE.md §50).
 */
final class JobRunner {

	/**
	 * Evento WP-Cron di un giro.
	 *
	 * @var string
	 */
	public const HOOK = 'logicoo_form_jobs_run';

	/**
	 * Option con le pause dei canali (`{ canale: timestamp di fine }`), autoload no.
	 *
	 * @var string
	 */
	public const CHANNELS_OPTION = 'logicoo_form_job_channels';

	/**
	 * Option "ci sono lavori da eseguire" (`'1'`/`'0'`), autoload sì: il controllo di ogni richiesta la legge senza query.
	 *
	 * @var string
	 */
	public const PENDING_OPTION = 'logicoo_form_jobs_pending';

	/**
	 * Attesa prima del tentativo successivo, per numero di tentativi già fatti (1 min … 12 h).
	 *
	 * @var int[]
	 */
	public const BACKOFF = array( 60, 300, 1800, 7200, 21600, 43200 );

	/**
	 * Durata del blocco di un lavoro in esecuzione, in secondi.
	 *
	 * @var int
	 */
	private const LOCK_SECONDS = 300;

	/**
	 * Attesa di un lavoro senza gestore e sua scadenza, in secondi.
	 *
	 * @var int
	 */
	private const MISSING_HANDLER_DELAY  = HOUR_IN_SECONDS;
	private const MISSING_HANDLER_EXPIRY = 7 * DAY_IN_SECONDS;

	/**
	 * Lavori conclusi conservati, in giorni: con successo o annullati / falliti.
	 *
	 * @var int
	 */
	public const KEEP_FINISHED_DAYS = 30;
	public const KEEP_FAILED_DAYS   = 90;

	/**
	 * Limiti di un giro.
	 *
	 * @var int
	 */
	public const DEFAULT_LIMIT  = 25;
	public const DEFAULT_BUDGET = 20;

	/**
	 * Un giro è già stato chiesto in questa richiesta.
	 *
	 * @var bool
	 */
	private static bool $requested = false;

	/**
	 * Aggancia evento, pulizia e cancellazione delle risposte.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run_from_cron' ) );
		add_action( 'logicoo_form_entries_deleted', array( self::class, 'delete_for_entries' ) );
		add_action( AutocleanScheduler::HOOK, array( self::class, 'cleanup' ) );
		add_action( 'wp_loaded', array( self::class, 'ensure_scheduled' ) );
	}

	/**
	 * Ricrea l'evento della coda se manca mentre ci sono lavori da eseguire (JW-002, JW-003).
	 *
	 * Con il segno spento o l'evento presente non fa query: option e array cron sono in autoload.
	 *
	 * @return void
	 */
	public static function ensure_scheduled(): void {
		$flag = get_option( self::PENDING_OPTION, null );

		if ( '0' === $flag || false !== wp_next_scheduled( self::HOOK ) ) {
			return;
		}

		// Segno assente: sito aggiornato da una versione senza segno, tabelle forse non ancora create.
		if ( null === $flag && ! JobsTable::exists() ) {
			return;
		}

		self::schedule_next();
	}

	/**
	 * Chiede un giro alla fine della richiesta corrente (una volta sola).
	 *
	 * @return void
	 */
	public static function request_run(): void {
		// Subito, non a `shutdown`: se la richiesta si interrompe, il segno c'è già (JW-001).
		self::mark_pending( true );

		if ( self::$requested ) {
			return;
		}

		self::$requested = true;
		add_action( 'shutdown', array( self::class, 'on_shutdown' ) );
	}

	/**
	 * Fine della richiesta: programma l'evento e, se WP-Cron è attivo, lo avvia subito.
	 *
	 * @return void
	 */
	public static function on_shutdown(): void {
		self::$requested = false;
		self::schedule_next();

		if ( ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || wp_doing_cron() ) {
			return;
		}

		spawn_cron();
	}

	/**
	 * Callback di WP-Cron.
	 *
	 * @return void
	 */
	public static function run_from_cron(): void {
		self::run();
	}

	/**
	 * Esegue fino a `$limit` lavori pronti entro `$budget` secondi, poi programma il giro successivo.
	 *
	 * @param int $limit  Numero massimo di lavori.
	 * @param int $budget Secondi a disposizione.
	 * @return array<string, int> Lavori eseguiti per esito.
	 */
	public static function run( int $limit = self::DEFAULT_LIMIT, int $budget = self::DEFAULT_BUDGET ): array {
		$stats    = array();
		$handlers = self::handlers();
		$deadline = microtime( true ) + max( 1, $budget );
		$done     = 0;

		self::release_stale_locks();

		while ( $done < $limit && microtime( true ) < $deadline ) {
			$rows = self::ready_rows();

			if ( array() === $rows ) {
				break;
			}

			foreach ( $rows as $row ) {
				if ( $done >= $limit || microtime( true ) >= $deadline ) {
					break 2;
				}

				// Un lavoro appena eseguito può aver messo in pausa il proprio canale.
				if ( self::is_paused( (string) $row['channel'] ) ) {
					continue;
				}

				$claimed = self::claim( (int) $row['id'] );

				if ( null === $claimed ) {
					continue;
				}

				$outcome           = self::process( $claimed, $handlers );
				$stats[ $outcome ] = ( $stats[ $outcome ] ?? 0 ) + 1;
				++$done;
			}
		}

		self::schedule_next();

		return $stats;
	}

	/**
	 * Programma l'evento WP-Cron al primo lavoro pronto (tenendo conto delle pause), se serve anticipandolo.
	 *
	 * @return void
	 */
	public static function schedule_next(): void {
		$next = self::next_due();

		self::mark_pending( null !== $next );

		if ( null === $next ) {
			return;
		}

		$target   = max( time(), $next );
		$existing = wp_next_scheduled( self::HOOK );

		if ( false !== $existing && $existing <= $target ) {
			return;
		}

		if ( false !== $existing ) {
			// WordPress rifiuta un secondo evento uguale a meno di 10 minuti da quello esistente.
			wp_unschedule_event( $existing, self::HOOK );
		}

		wp_schedule_single_event( $target, self::HOOK );
	}

	/**
	 * Accende o spegne il segno dei lavori da eseguire. WordPress non scrive se il valore non cambia.
	 *
	 * @param bool $pending Ci sono lavori da eseguire.
	 * @return void
	 */
	private static function mark_pending( bool $pending ): void {
		update_option( self::PENDING_OPTION, $pending ? '1' : '0', true );
	}

	/**
	 * Cancella lavori e tentativi delle risposte cancellate (`logicoo_form_entries_deleted`).
	 *
	 * @param mixed $entry_ids Id delle risposte.
	 * @return void
	 */
	public static function delete_for_entries( $entry_ids ): void {
		$ids = array_values( array_filter( array_map( 'absint', (array) $entry_ids ) ) );

		if ( array() === $ids ) {
			return;
		}

		global $wpdb;

		$jobs         = JobsTable::table_name();
		$log          = JobLogTable::table_name();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- tabelle proprie, nomi interni; id preparati.
		$wpdb->query( $wpdb->prepare( "DELETE l FROM `{$log}` l INNER JOIN `{$jobs}` j ON j.id = l.job_id WHERE j.entry_id IN ({$placeholders})", $ids ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$jobs}` WHERE entry_id IN ({$placeholders})", $ids ) );
		// phpcs:enable
	}

	/**
	 * Pulizia giornaliera (Autoclean): tentativi e lavori conclusi più vecchi dei tempi di conservazione.
	 *
	 * @return void
	 */
	public static function cleanup(): void {
		if ( ! JobsTable::exists() ) {
			return;
		}

		global $wpdb;

		$jobs     = JobsTable::table_name();
		$log      = JobLogTable::table_name();
		$finished = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_FINISHED_DAYS * DAY_IN_SECONDS );
		$failed   = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_FAILED_DAYS * DAY_IN_SECONDS );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelle proprie, nomi interni; valori preparati.
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$log}` WHERE at < %s", $finished ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$jobs}` WHERE status IN (%s, %s, %s, %s) AND finished_at < %s", JobQueue::STATUS_DONE, JobQueue::STATUS_SKIPPED, JobQueue::STATUS_CANCELLED, JobQueue::STATUS_EXPIRED, $finished ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$jobs}` WHERE status = %s AND finished_at < %s", JobQueue::STATUS_FAILED, $failed ) );
		// phpcs:enable
	}

	/**
	 * Pause dei canali ancora in corso.
	 *
	 * @return array<string, int>
	 */
	public static function paused_channels(): array {
		$stored = get_option( self::CHANNELS_OPTION, array() );
		$now    = time();
		$active = array();

		foreach ( is_array( $stored ) ? $stored : array() as $channel => $until ) {
			if ( is_string( $channel ) && (int) $until > $now ) {
				$active[ $channel ] = (int) $until;
			}
		}

		return $active;
	}

	/**
	 * Gestori registrati dagli addon, solo quelli richiamabili e con un nome valido.
	 *
	 * @return array<string, callable>
	 */
	private static function handlers(): array {
		$handlers = apply_filters( 'logicoo_form_job_handlers', array() );
		$valid    = array();

		foreach ( is_array( $handlers ) ? $handlers : array() as $name => $callback ) {
			if ( is_string( $name ) && 1 === preg_match( '/^[a-z0-9_:-]{1,64}$/', $name ) && is_callable( $callback ) ) {
				$valid[ $name ] = $callback;
			}
		}

		return $valid;
	}

	/**
	 * Lavori pronti, fuori dai canali in pausa.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function ready_rows(): array {
		global $wpdb;

		$table = JobsTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno; stato sempre aggiornato.
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT id, channel FROM `{$table}` WHERE status = %s AND run_after <= %s ORDER BY run_after ASC, id ASC LIMIT 50", JobQueue::STATUS_QUEUED, gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A );
		$paused = self::paused_channels();

		return array_values(
			array_filter(
				is_array( $rows ) ? $rows : array(),
				static function ( $row ) use ( $paused ) {
					return ! isset( $paused[ (string) $row['channel'] ] );
				}
			)
		);
	}

	/**
	 * @param string $channel Canale.
	 * @return bool
	 */
	private static function is_paused( string $channel ): bool {
		return '' !== $channel && isset( self::paused_channels()[ $channel ] );
	}

	/**
	 * Prenota un lavoro: `queued` → `running`, un tentativo in più.
	 *
	 * @param int $id Id del lavoro.
	 * @return array<string, mixed>|null Riga aggiornata, `null` se un altro giro l'ha già preso.
	 */
	private static function claim( int $id ): ?array {
		global $wpdb;

		$table = JobsTable::table_name();
		$now   = time();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno.
		$claimed = (int) $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET status = %s, attempts = attempts + 1, locked_until = %s, updated_at = %s WHERE id = %d AND status = %s", JobQueue::STATUS_RUNNING, gmdate( 'Y-m-d H:i:s', $now + self::LOCK_SECONDS ), gmdate( 'Y-m-d H:i:s', $now ), $id, JobQueue::STATUS_QUEUED ) );

		return 1 === $claimed ? JobQueue::row( $id ) : null;
	}

	/**
	 * Esegue il gestore e salva l'esito.
	 *
	 * @param array<string, mixed>    $row      Riga prenotata.
	 * @param array<string, callable> $handlers Gestori.
	 * @return string Esito per le statistiche.
	 */
	private static function process( array $row, array $handlers ): string {
		$id      = (int) $row['id'];
		$handler = (string) $row['handler'];
		$now     = time();

		if ( ! isset( $handlers[ $handler ] ) ) {
			return self::postpone_missing_handler( $row, $now );
		}

		$started = microtime( true );

		try {
			$result = call_user_func( $handlers[ $handler ], new Job( $row ) );

			if ( ! $result instanceof JobResult ) {
				$result = JobResult::retry( 'invalid_result' );
			}
		} catch ( \Throwable $e ) {
			// Solo la classe: il messaggio di un'eccezione può contenere dati della richiesta.
			$result = JobResult::retry( 'exception', get_class( $e ) );
		}

		$duration = (int) round( ( microtime( true ) - $started ) * 1000 );
		$attempts = (int) $row['attempts'];
		$set      = array(
			'locked_until' => null,
			'last_code'    => $result->code,
			'last_message' => $result->message,
			'updated_at'   => gmdate( 'Y-m-d H:i:s', $now ),
		);

		switch ( $result->outcome ) {
			case JobResult::DONE:
			case JobResult::SKIPPED:
			case JobResult::FAILED:
				$set['status']      = $result->outcome;
				$set['finished_at'] = gmdate( 'Y-m-d H:i:s', $now );
				$outcome            = $result->outcome;
				break;

			case JobResult::DEFERRED:
				// L'attesa non è un tentativo.
				$set['status']   = JobQueue::STATUS_DEFERRED;
				$set['attempts'] = max( 0, $attempts - 1 );
				$outcome         = JobResult::DEFERRED;
				break;

			default:
				if ( $result->after > 0 && '' !== (string) $row['channel'] ) {
					self::pause_channel( (string) $row['channel'], $now + $result->after );
				}

				if ( $attempts >= (int) $row['max_attempts'] ) {
					$set['status']      = JobQueue::STATUS_FAILED;
					$set['finished_at'] = gmdate( 'Y-m-d H:i:s', $now );
					$outcome            = JobQueue::STATUS_FAILED;
					break;
				}

				$wait             = self::BACKOFF[ min( max( 0, $attempts - 1 ), count( self::BACKOFF ) - 1 ) ];
				$set['status']    = JobQueue::STATUS_QUEUED;
				$set['run_after'] = gmdate( 'Y-m-d H:i:s', $now + max( $wait, $result->after ) );
				$outcome          = JobResult::RETRY;
		}

		self::update_running( $id, $set );
		self::log( $id, $now, $outcome, $result->http_status, $result->code, $duration );

		return $outcome;
	}

	/**
	 * Lavoro senza gestore (addon disattivato): un'ora di attesa senza contare il tentativo; dopo 7 giorni scade.
	 *
	 * @param array<string, mixed> $row Riga prenotata.
	 * @param int                  $now Ora attuale.
	 * @return string
	 */
	private static function postpone_missing_handler( array $row, int $now ): string {
		$id      = (int) $row['id'];
		$created = strtotime( (string) $row['created_at'] . ' UTC' );

		if ( false !== $created && $created < $now - self::MISSING_HANDLER_EXPIRY ) {
			self::update_running(
				$id,
				array(
					'status'       => JobQueue::STATUS_EXPIRED,
					'locked_until' => null,
					'last_code'    => 'handler_missing',
					'last_message' => '',
					'finished_at'  => gmdate( 'Y-m-d H:i:s', $now ),
					'updated_at'   => gmdate( 'Y-m-d H:i:s', $now ),
				)
			);
			self::log( $id, $now, JobQueue::STATUS_EXPIRED, 0, 'handler_missing', 0 );

			return JobQueue::STATUS_EXPIRED;
		}

		self::update_running(
			$id,
			array(
				'status'       => JobQueue::STATUS_QUEUED,
				'attempts'     => max( 0, (int) $row['attempts'] - 1 ),
				'run_after'    => gmdate( 'Y-m-d H:i:s', $now + self::MISSING_HANDLER_DELAY ),
				'locked_until' => null,
				'last_code'    => 'handler_missing',
				'updated_at'   => gmdate( 'Y-m-d H:i:s', $now ),
			)
		);

		return 'postponed';
	}

	/**
	 * Scrive le colonne di un lavoro ancora `running` (nessun altro lo tocca in quello stato).
	 *
	 * @param int                  $id  Id del lavoro.
	 * @param array<string, mixed> $set Colonne.
	 * @return void
	 */
	private static function update_running( int $id, array $set ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella del plugin; `null` diventa `NULL`.
		$wpdb->update(
			JobsTable::table_name(),
			$set,
			array(
				'id'     => $id,
				'status' => JobQueue::STATUS_RUNNING,
			),
			JobQueue::formats( $set ),
			array( '%d', '%s' )
		);
	}

	/**
	 * Un tentativo nel registro: nessun dato personale, nessun messaggio.
	 *
	 * @param int    $job_id      Id del lavoro.
	 * @param int    $at          Ora.
	 * @param string $outcome     Esito.
	 * @param int    $http_status Codice HTTP.
	 * @param string $code        Codice tecnico.
	 * @param int    $duration_ms Durata.
	 * @return void
	 */
	private static function log( int $job_id, int $at, string $outcome, int $http_status, string $code, int $duration_ms ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- tabella propria del plugin.
		$wpdb->insert(
			JobLogTable::table_name(),
			array(
				'job_id'      => $job_id,
				'at'          => gmdate( 'Y-m-d H:i:s', $at ),
				'outcome'     => $outcome,
				'http_status' => $http_status,
				'code'        => $code,
				'duration_ms' => max( 0, $duration_ms ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%d' )
		);
	}

	/**
	 * Lavori rimasti `running` oltre il blocco (processo interrotto): tornano in coda, il tentativo resta contato.
	 *
	 * @return void
	 */
	private static function release_stale_locks(): void {
		global $wpdb;

		$table = JobsTable::table_name();
		$now   = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno.
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET status = %s, locked_until = NULL, last_code = %s, updated_at = %s WHERE status = %s AND locked_until < %s", JobQueue::STATUS_QUEUED, 'interrupted', $now, JobQueue::STATUS_RUNNING, $now ) );
	}

	/**
	 * Mette in pausa un canale fino a `$until` (la pausa più lunga vince).
	 *
	 * @param string $channel Canale.
	 * @param int    $until   Timestamp di fine.
	 * @return void
	 */
	private static function pause_channel( string $channel, int $until ): void {
		$paused = self::paused_channels();

		$paused[ $channel ] = max( $until, $paused[ $channel ] ?? 0 );

		update_option( self::CHANNELS_OPTION, $paused, false );
	}

	/**
	 * Timestamp del primo lavoro da eseguire (in coda o con un blocco scaduto), `null` se nessuno.
	 *
	 * @return int|null
	 */
	private static function next_due(): ?int {
		global $wpdb;

		$table = JobsTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno; stato sempre aggiornato.
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT channel, MIN(run_after) AS due FROM `{$table}` WHERE status = %s GROUP BY channel", JobQueue::STATUS_QUEUED ), ARRAY_A );
		$paused = self::paused_channels();
		$next   = null;

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$due = strtotime( (string) $row['due'] . ' UTC' );

			if ( false === $due ) {
				continue;
			}

			$due  = max( $due, $paused[ (string) $row['channel'] ] ?? 0 );
			$next = null === $next ? $due : min( $next, $due );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria, nome interno.
		$locked = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(locked_until) FROM `{$table}` WHERE status = %s", JobQueue::STATUS_RUNNING ) );

		if ( is_string( $locked ) && false !== strtotime( $locked . ' UTC' ) ) {
			$unlock = (int) strtotime( $locked . ' UTC' );
			$next   = null === $next ? $unlock : min( $next, $unlock );
		}

		return $next;
	}
}
