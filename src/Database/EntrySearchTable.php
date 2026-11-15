<?php
/**
 * Tabella dell'indice di ricerca delle risposte (traccia ES).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tabella `{prefix}logicoo_form_entry_search`: un testo normalizzato per risposta (docs/ARCHITECTURE.md §53.1).
 *
 * Tabella a parte e non colonna di `logicoo_form_entries`, così le letture `SELECT *` delle risposte (dettaglio, CSV,
 * privacy, autoclean) non portano con sé l'indice. `stale = 1` segna le righe da ricostruire dopo un cambio di firma
 * (§53.4); restano cercabili nel frattempo.
 */
final class EntrySearchTable {

	/**
	 * Suffisso del nome della tabella.
	 */
	private const TABLE_SUFFIX = 'logicoo_form_entry_search';

	/**
	 * Nome completo della tabella, con il prefisso del sito.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Crea (o aggiorna, `dbDelta()` è idempotente) la tabella.
	 *
	 * @return bool True se la tabella esiste dopo l'operazione.
	 */
	public static function install(): bool {
		global $wpdb;

		$table_name      = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			entry_id    bigint(20) unsigned NOT NULL,
			form_id     bigint(20) unsigned NOT NULL,
			search_text mediumtext NOT NULL,
			stale       tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (entry_id),
			KEY form_id (form_id),
			KEY stale (stale)
		) {$charset_collate};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta( $sql );

		return self::exists();
	}

	/**
	 * Indica se la tabella esiste.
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
