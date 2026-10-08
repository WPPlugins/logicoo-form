<?php
/**
 * Definizione e gestione della tabella custom delle viste aggregate.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tabella `{prefix}logicoo_form_views`: una riga per `(form_id, view_date)`,
 * mai una per singola visita — il conteggio è già aggregato per giorno al
 * momento della scrittura (`ViewsRepository::record_view()`). Nessun dato
 * personale, nessun identificativo di visitatore (vedi docs/ARCHITECTURE.md
 * §13.1, ST-002).
 */
final class ViewsTable {

	/**
	 * Versione corrente dello schema di questa tabella. Incrementata ad
	 * ogni migrazione strutturale (vedi Activation\SchemaVersion e
	 * Database\Migrations\).
	 *
	 * @var string
	 */
	public const SCHEMA_VERSION = '1.1.0';

	/**
	 * Suffisso del nome tabella (senza il prefisso di `$wpdb`).
	 *
	 * @var string
	 */
	private const TABLE_SUFFIX = 'logicoo_form_views';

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
			view_date  date NOT NULL,
			view_count bigint(20) unsigned NOT NULL DEFAULT 1,
			PRIMARY KEY  (id),
			KEY form_id (form_id),
			UNIQUE KEY form_date (form_id, view_date)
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
