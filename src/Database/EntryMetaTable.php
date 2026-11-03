<?php
/**
 * Definizione della tabella dei dati degli addon legati alle risposte (QC-014).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tabella `{prefix}logicoo_form_entry_meta`: righe `addon` / `meta_key` / `meta_value` per risposta, cercabili per
 * valore (docs/ARCHITECTURE.md §34.2). Solo `Entries\EntryMeta` la interroga; le righe di una risposta si cancellano
 * con la risposta (`EntryRepository::delete()`/`bulk_delete()`).
 */
final class EntryMetaTable {

	/**
	 * Suffisso del nome tabella (senza il prefisso di `$wpdb`).
	 *
	 * @var string
	 */
	private const TABLE_SUFFIX = 'logicoo_form_entry_meta';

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

		// L'indice sul valore è un prefisso: basta per i confronti di uguaglianza e i conteggi per valore.
		$sql = "CREATE TABLE {$table_name} (
			meta_id    bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			entry_id   bigint(20) unsigned NOT NULL,
			form_id    bigint(20) unsigned NOT NULL,
			addon      varchar(64) NOT NULL,
			meta_key   varchar(64) NOT NULL,
			meta_value longtext NOT NULL,
			PRIMARY KEY  (meta_id),
			KEY entry_id (entry_id),
			KEY form_addon_key_value (form_id,addon,meta_key,meta_value(100))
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
