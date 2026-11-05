<?php
/**
 * Definizione delle tabelle della coda dei lavori degli addon (QC-015).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tabelle `{prefix}logicoo_form_jobs` (un lavoro per riga) e `{prefix}logicoo_form_job_log` (una riga per
 * tentativo, senza dati personali), docs/ARCHITECTURE.md §48.1. Solo `Jobs\JobQueue` e `Jobs\JobRunner` le
 * interrogano.
 */
final class JobsTable {

	/**
	 * Suffisso della tabella dei lavori (senza il prefisso di `$wpdb`).
	 *
	 * @var string
	 */
	private const JOBS_SUFFIX = 'logicoo_form_jobs';

	/**
	 * Nome completo della tabella dei lavori.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::JOBS_SUFFIX;
	}

	/**
	 * Nome completo della tabella dei tentativi.
	 *
	 * @return string
	 */
	public static function log_table_name(): string {
		return JobLogTable::table_name();
	}

	/**
	 * Crea (o aggiorna, essendo `dbDelta()` idempotente) le due tabelle.
	 *
	 * @return bool True se entrambe esistono dopo l'operazione.
	 */
	public static function install(): bool {
		global $wpdb;

		$jobs            = self::table_name();
		$log             = self::log_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql_jobs = "CREATE TABLE {$jobs} (
			id           bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			owner        varchar(64) NOT NULL,
			handler      varchar(64) NOT NULL,
			channel      varchar(100) NOT NULL DEFAULT '',
			entry_id     bigint(20) unsigned NOT NULL DEFAULT 0,
			idem_key     char(64) NOT NULL,
			payload      text NOT NULL,
			status       varchar(16) NOT NULL,
			attempts     smallint(5) unsigned NOT NULL DEFAULT 0,
			max_attempts smallint(5) unsigned NOT NULL DEFAULT 6,
			run_after    datetime NOT NULL,
			locked_until datetime DEFAULT NULL,
			last_code    varchar(64) NOT NULL DEFAULT '',
			last_message varchar(255) NOT NULL DEFAULT '',
			created_at   datetime NOT NULL,
			updated_at   datetime NOT NULL,
			finished_at  datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY idem_key (idem_key),
			KEY status_run_after (status,run_after),
			KEY entry_id (entry_id),
			KEY owner_channel_status (owner,channel,status)
		) {$charset_collate};";

		$sql_log = "CREATE TABLE {$log} (
			id          bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id      bigint(20) unsigned NOT NULL,
			at          datetime NOT NULL,
			outcome     varchar(16) NOT NULL,
			http_status smallint(5) unsigned NOT NULL DEFAULT 0,
			code        varchar(64) NOT NULL DEFAULT '',
			duration_ms int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY job_id (job_id),
			KEY at (at)
		) {$charset_collate};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta( $sql_jobs );
		dbDelta( $sql_log );

		return self::exists();
	}

	/**
	 * Verifica se entrambe le tabelle esistono.
	 *
	 * @return bool
	 */
	public static function exists(): bool {
		global $wpdb;

		foreach ( array( self::table_name(), self::log_table_name() ) as $table_name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verifica di esistenza della tabella del plugin, il risultato deve essere sempre aggiornato.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
				return false;
			}
		}

		return true;
	}
}
