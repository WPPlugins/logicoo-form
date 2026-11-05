<?php
/**
 * Nome della tabella dei tentativi della coda dei lavori (QC-015).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Nome di `{prefix}logicoo_form_job_log`, creata con la tabella dei lavori da `JobsTable::create()`
 * (docs/ARCHITECTURE.md §48.1). Un metodo `table_name()` proprio, come le altre tabelle del plugin.
 */
final class JobLogTable {

	/**
	 * Suffisso della tabella (senza il prefisso di `$wpdb`).
	 *
	 * @var string
	 */
	private const SUFFIX = 'logicoo_form_job_log';

	/**
	 * Nome completo della tabella.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::SUFFIX;
	}
}
