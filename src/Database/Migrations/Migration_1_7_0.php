<?php
/**
 * Migrazione: aggiunge le tabelle della coda dei lavori degli addon.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\JobsTable;

/**
 * Versione di schema 1.7.0 (core 1.6.0, QC-015): aggiunge `JobsTable` (lavori e tentativi) accanto alle tabelle
 * esistenti, invariate (docs/ARCHITECTURE.md §48.1).
 */
final class Migration_1_7_0 implements MigrationInterface {

	/**
	 * {@inheritDoc}
	 */
	public function run(): bool {
		return JobsTable::install();
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_applied(): bool {
		return JobsTable::exists();
	}
}
