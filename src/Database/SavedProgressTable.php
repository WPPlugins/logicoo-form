<?php
/**
 * Definizione e gestione della tabella custom delle bozze salvate (Salva e Continua).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tabella `{prefix}logicoo_form_saved_progress`: una riga per ogni bozza
 * salvata da un visitatore durante la compilazione di un formulario
 * (SV-004), mai promossa a riga di `EntriesTable` finché non arriva una
 * submission reale. Nessun'altra classe del plugin esegue query dirette su
 * questa tabella (vedi `Database\SaveContinueRepository`), stesso principio
 * di incapsulamento già in vigore per `EntriesTable`/`ViewsTable` (vedi
 * docs/ARCHITECTURE.md §19.1, SV-XXX).
 */
final class SavedProgressTable {

	/**
	 * Versione corrente dello schema di questa tabella. Incrementata ad
	 * ogni migrazione strutturale (vedi Activation\SchemaVersion e
	 * Database\Migrations\).
	 *
	 * @var string
	 */
	public const SCHEMA_VERSION = '1.4.0';

	/**
	 * Suffisso del nome tabella (senza il prefisso di `$wpdb`).
	 *
	 * @var string
	 */
	private const TABLE_SUFFIX = 'logicoo_form_saved_progress';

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
			id         bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			form_id    bigint(20) unsigned NOT NULL,
			token      varchar(64) NOT NULL,
			page_index smallint(5) unsigned NOT NULL DEFAULT 0,
			entry_data longtext NOT NULL,
			email      varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			expires_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY form_id (form_id),
			KEY expires_at (expires_at)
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
}
