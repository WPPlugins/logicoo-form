<?php
/**
 * Definizione e gestione della tabella custom delle risposte ricevute.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tabella `{prefix}logicoo_form_entries`: raccoglie id, formulario di
 * riferimento, dati della risposta, IP mittente, data. Due decisioni
 * tecniche deliberate:
 * - `id`/`form_id` come `bigint(20) unsigned`, senza un limite pratico
 *   al numero di righe;
 * - indici espliciti su `form_id` e su `(form_id, created_at)` per le query
 *   filtrate per formulario (lista risposte, export CSV, statistiche).
 *
 * `created_at` è sempre in UTC e scritto da PHP (`EntryRepository::insert()`, M-02); il valore predefinito
 * della colonna resta solo per compatibilità dello schema e non si usa. Ogni visualizzazione converte nel fuso
 * del sito. Le righe salvate prima della 1.1.0 sono convertite da `Migrations\Migration_1_5_0`.
 */
final class EntriesTable {

	/**
	 * Versione corrente dello schema di questa tabella. Incrementata ad
	 * ogni migrazione strutturale (vedi Activation\SchemaVersion e
	 * Database\Migrations\). Valore puramente descrittivo: la versione che
	 * guida realmente `SchemaVersion::maybe_upgrade()` è la chiave
	 * dell'array `MIGRATIONS` (docs/ARCHITECTURE.md §13.1), non questa
	 * costante.
	 *
	 * @var string
	 */
	public const SCHEMA_VERSION = '1.5.0';

	/**
	 * Suffisso del nome tabella (senza il prefisso di `$wpdb`).
	 *
	 * @var string
	 */
	private const TABLE_SUFFIX = 'logicoo_form_entries';

	/**
	 * Nome completo della tabella, con il prefisso dell'installazione WordPress corrente.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Crea (o aggiorna, essendo `dbDelta()` idempotente) la tabella.
	 *
	 * @return bool True se la tabella esiste dopo l'operazione.
	 */
	public static function install(): bool {
		global $wpdb;

		$table_name      = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id            bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			form_id       bigint(20) unsigned NOT NULL,
			entry_data    longtext NOT NULL,
			user_ip       varchar(45) NOT NULL DEFAULT '',
			created_at    datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			user_id       bigint(20) unsigned NULL DEFAULT NULL,
			session_token varchar(64) NOT NULL DEFAULT '',
			user_agent    varchar(255) NOT NULL DEFAULT '',
			pdf_path      varchar(255) NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY form_id (form_id),
			KEY user_lookup (form_id, user_id),
			KEY session_lookup (form_id, session_token),
			KEY form_created (form_id, created_at)
		) {$charset_collate};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta( $sql );

		return self::exists();
	}

	/**
	 * Verifica se la tabella esiste attualmente nel database.
	 *
	 * @return bool
	 */
	public static function exists(): bool {
		global $wpdb;

		$table_name = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verifica di esistenza della tabella del plugin, il risultato deve essere sempre aggiornato.
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name;
	}

	/**
	 * Verifica se le colonne di identità del mittente (`user_id`/`session_token`,
	 * introdotte dalla versione di schema 1.2.0, docs/ARCHITECTURE.md §14.2)
	 * sono già presenti — usato da `Migrations\Migration_1_2_0::is_applied()`,
	 * stesso principio di `exists()` ma a livello di singola colonna invece che
	 * di tabella (`exists()` da solo non basta: la tabella esiste già dalla
	 * versione 1.0.0, prima che queste 2 colonne fossero introdotte).
	 *
	 * @return bool
	 */
	public static function has_sender_identity_columns(): bool {
		global $wpdb;

		$table_name = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		$has_user_id = null !== $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table_name}` LIKE %s", 'user_id' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		$has_session = null !== $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table_name}` LIKE %s", 'session_token' ) );

		return $has_user_id && $has_session;
	}

	/**
	 * Verifica se le colonne introdotte dalla versione di schema 1.3.0
	 * (`user_agent`, `pdf_path` — docs/ARCHITECTURE.md §17.4, SG-009/PD-005)
	 * sono già presenti — usato da `Migrations\Migration_1_3_0::is_applied()`,
	 * stesso principio di `has_sender_identity_columns()`.
	 *
	 * @return bool
	 */
	public static function has_pdf_and_agent_columns(): bool {
		global $wpdb;

		$table_name = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		$has_user_agent = null !== $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table_name}` LIKE %s", 'user_agent' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
		$has_pdf_path = null !== $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table_name}` LIKE %s", 'pdf_path' ) );

		return $has_user_agent && $has_pdf_path;
	}
}
