<?php
/**
 * Migrazione: aggiunge la tabella delle bozze salvate (Salva e Continua).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\SavedProgressTable;

/**
 * Rappresenta la versione di schema 1.4.0: aggiunge `SavedProgressTable`
 * accanto alle tabelle esistenti (`EntriesTable`/`ViewsTable`, invariate) —
 * stesso principio incrementale di `Migration_1_1_0` (docs/ARCHITECTURE.md
 * §19.1, SV-XXX).
 */
final class Migration_1_4_0 implements MigrationInterface {

	/**
	 * {@inheritDoc}
	 */
	public function run(): bool {
		return SavedProgressTable::install();
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_applied(): bool {
		return SavedProgressTable::exists();
	}
}
