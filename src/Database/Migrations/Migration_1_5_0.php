<?php
/**
 * Migrazione: date delle risposte in UTC e indice per formulario e data.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;
use LogicooForm\Database\EntryRepository;
use LogicooForm\Logging\Logger;

/**
 * Versione di schema 1.5.0 (M-02, D-03 opzione c, docs/ARCHITECTURE.md §26.5).
 *
 * Fino alla 1.0.0 `created_at` riceveva il valore predefinito della colonna, cioè l'ora della sessione MySQL,
 * che non è per forza né UTC né il fuso del sito. Da questa versione `EntryRepository::insert()` scrive UTC;
 * questa migrazione porta in UTC le righe già salvate:
 *
 * 1. copia `id, created_at` in una tabella di sicurezza (`backup_table_name()`), una volta sola: alla prima
 *    conversione, quando tutte le righe hanno ancora l'ora della sessione MySQL;
 * 2. se MySQL risolve il fuso della sessione (fuso con nome e tabelle dei fusi caricate, oppure uno scarto
 *    fisso), converte con `CONVERT_TZ`; altrimenti sottrae lo scarto attuale tra `NOW()` e `UTC_TIMESTAMP()`.
 *    Limite del ripiego: con un MySQL su un fuso con ora legale, le righe salvate nell'altro periodo dell'anno
 *    restano sfasate di un'ora;
 * 3. registra metodo, fuso o scarto e numero di righe nell'option `OPTION_NAME`.
 *
 * Il nuovo valore si calcola sempre dalla copia di sicurezza, mai dal valore corrente: una seconda esecuzione
 * (per esempio due richieste contemporanee) dà lo stesso risultato. `rollback()` rimette i valori originali.
 */
final class Migration_1_5_0 implements MigrationInterface {

	/**
	 * Option con l'esito della conversione; la sua presenza significa "migrazione applicata".
	 *
	 * @var string
	 */
	public const OPTION_NAME = 'logicoo_form_tz_migration';

	/**
	 * Suffisso della tabella di sicurezza (senza il prefisso di `$wpdb`).
	 *
	 * @var string
	 */
	private const BACKUP_SUFFIX = 'logicoo_form_entries_tz_backup';

	/**
	 * Nome completo della tabella di sicurezza.
	 *
	 * @return string
	 */
	public static function backup_table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::BACKUP_SUFFIX;
	}

	/**
	 * {@inheritDoc}
	 */
	public function run(): bool {
		if ( $this->is_applied() ) {
			return true;
		}

		// `dbDelta()` aggiunge l'indice `form_created` a una tabella esistente.
		if ( ! EntriesTable::install() ) {
			return false;
		}

		global $wpdb;

		$lock = $wpdb->prefix . self::OPTION_NAME;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- blocco di MySQL, nessuna API WordPress equivalente.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			// Un'altra richiesta sta convertendo: completerà lei (e il risultato non dipenderebbe dall'ordine).
			return true;
		}

		try {
			return $this->is_applied() || self::convert();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- blocco di MySQL.
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Letta direttamente dalla tabella delle option, non dalla cache: un'altra richiesta può averla appena scritta.
	 *
	 * {@inheritDoc}
	 */
	public function is_applied(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lettura volutamente senza cache (vedi sopra).
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM `{$wpdb->options}` WHERE option_name = %s", self::OPTION_NAME ) );
	}

	/**
	 * Rimette `created_at` com'era prima della conversione, dalla tabella di sicurezza, e registra il ripristino
	 * nell'option (così la conversione non si ripete da sola). Nessuna interfaccia la chiama: si esegue a mano,
	 * per esempio `wp eval 'var_dump( \LogicooForm\Database\Migrations\Migration_1_5_0::rollback() );'`.
	 *
	 * @return bool
	 */
	public static function rollback(): bool {
		global $wpdb;

		$table  = EntriesTable::table_name();
		$backup = esc_sql( self::backup_table_name() );

		// Senza tabella di sicurezza l'UPDATE fallisce e il ripristino non avviene.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo nomi di tabella (costanti interne).
		if ( false === $wpdb->query( "UPDATE `{$table}` e INNER JOIN `{$backup}` b ON b.id = e.id SET e.created_at = b.created_at" ) ) {
			return false;
		}

		update_option(
			self::OPTION_NAME,
			array(
				'method' => 'rolled_back',
				'date'   => gmdate( 'Y-m-d H:i:s' ),
			),
			false
		);

		return true;
	}

	/**
	 * @return bool
	 */
	private static function convert(): bool {
		global $wpdb;

		$table  = EntriesTable::table_name();
		$backup = esc_sql( self::backup_table_name() );
		$record = array(
			'method' => 'none',
			'zone'   => '',
			'offset' => 0,
			'rows'   => 0,
			'date'   => gmdate( 'Y-m-d H:i:s' ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna).
		$record['rows'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );

		if ( $record['rows'] > 0 ) {
			$charset_collate = $wpdb->get_charset_collate();

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella di sicurezza del plugin, solo nomi di tabella interpolati.
			$copied = false !== $wpdb->query( "CREATE TABLE IF NOT EXISTS `{$backup}` (id bigint(20) unsigned NOT NULL, created_at datetime NOT NULL, PRIMARY KEY  (id)) {$charset_collate}" );

			// La copia si scrive una volta sola, alla prima conversione: dopo, la tabella contiene anche righe
			// scritte in UTC dalla nuova versione, che una nuova applicazione (dopo `rollback()` o con l'option
			// cancellata) non deve spostare. Si convertono solo le righe della copia.
			if ( $copied && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$backup}`" ) ) {
				$copied = false !== $wpdb->query( "INSERT INTO `{$backup}` (id, created_at) SELECT id, created_at FROM `{$table}`" );
			}

			$record['rows'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$backup}`" );
			// phpcs:enable

			if ( ! $copied ) {
				Logger::error( 'Date migration: could not copy the entry dates to the backup table: ' . EntryRepository::redact_database_error( (string) $wpdb->last_error ) );

				return false;
			}

			$zone = self::resolvable_session_zone();

			if ( null !== $zone ) {
				$record['method'] = 'convert_tz';
				$record['zone']   = $zone;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo nomi di tabella (costanti interne) interpolati.
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` e INNER JOIN `{$backup}` b ON b.id = e.id SET e.created_at = CONVERT_TZ( b.created_at, %s, '+00:00' ) WHERE CONVERT_TZ( b.created_at, %s, '+00:00' ) IS NOT NULL", $zone, $zone ) );
			} else {
				$record['method'] = 'offset';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lettura dell'orologio della sessione MySQL, nessuna tabella coinvolta.
				$record['offset'] = (int) $wpdb->get_var( 'SELECT TIMESTAMPDIFF( SECOND, UTC_TIMESTAMP(), NOW() )' );
				$updated          = 0;

				if ( 0 !== $record['offset'] ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo nomi di tabella (costanti interne) interpolati.
					$updated = $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` e INNER JOIN `{$backup}` b ON b.id = e.id SET e.created_at = DATE_SUB( b.created_at, INTERVAL %d SECOND )", $record['offset'] ) );
				}
			}

			if ( false === $updated ) {
				Logger::error( 'Date migration: could not convert the entry dates to UTC: ' . EntryRepository::redact_database_error( (string) $wpdb->last_error ) );

				return false;
			}
		}

		update_option( self::OPTION_NAME, $record, false );

		if ( 'offset' === $record['method'] && 0 !== $record['offset'] ) {
			Logger::warning( sprintf( 'Date migration: %d entry dates moved to UTC with the current offset of the database (%d s). Entries saved in the other daylight saving period may be one hour off.', $record['rows'], $record['offset'] ) );
		}

		return true;
	}

	/**
	 * Fuso della sessione MySQL, se `CONVERT_TZ` lo sa risolvere in inverno e in estate: un fuso con nome con le
	 * tabelle dei fusi caricate, oppure uno scarto fisso (`+02:00`). `SYSTEM` si legge da `@@system_time_zone`,
	 * che di solito è un'abbreviazione (`CEST`) non risolvibile: in quel caso `null`, e si usa lo scarto attuale.
	 *
	 * @return string|null
	 */
	private static function resolvable_session_zone(): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lettura delle variabili di fuso della sessione MySQL, nessuna tabella coinvolta.
		$zones = $wpdb->get_row( 'SELECT @@session.time_zone AS session_zone, @@system_time_zone AS system_zone' );

		if ( null === $zones ) {
			return null;
		}

		$zone = 'SYSTEM' === strtoupper( (string) $zones->session_zone ) ? (string) $zones->system_zone : (string) $zones->session_zone;

		if ( '' === $zone ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prova di conversione del fuso in MySQL, nessuna tabella coinvolta.
		$resolvable = $wpdb->get_var( $wpdb->prepare( "SELECT CONVERT_TZ( '2026-01-15 12:00:00', %s, '+00:00' ) IS NOT NULL AND CONVERT_TZ( '2026-07-15 12:00:00', %s, '+00:00' ) IS NOT NULL", $zone, $zone ) );

		return '1' === (string) $resolvable ? $zone : null;
	}
}
