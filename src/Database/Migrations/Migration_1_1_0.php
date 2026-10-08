<?php
/**
 * Migrazione: aggiunge la tabella delle viste aggregate.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\ViewsTable;

/**
 * Rappresenta la versione di schema 1.1.0: aggiunge `ViewsTable` accanto a
 * `EntriesTable` (versione 1.0.0, invariata) — migrazione puramente
 * incrementale (docs/ARCHITECTURE.md §13.1, ST-002).
 */
final class Migration_1_1_0 implements MigrationInterface {

	/**
	 * {@inheritDoc}
	 */
	public function run(): bool {
		return ViewsTable::install();
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_applied(): bool {
		return ViewsTable::exists();
	}
}
