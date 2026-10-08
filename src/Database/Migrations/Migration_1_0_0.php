<?php
/**
 * Migrazione iniziale: crea lo schema di base del database.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;

/**
 * Rappresenta la versione di schema 1.0.0: la tabella delle risposte così
 * come definita da `EntriesTable`. Le migrazioni successive applicano
 * modifiche incrementali rispetto a questa base, invece di ricreare tutto
 * da zero.
 */
final class Migration_1_0_0 implements MigrationInterface {

	/**
	 * {@inheritDoc}
	 */
	public function run(): bool {
		return EntriesTable::install();
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_applied(): bool {
		return EntriesTable::exists();
	}
}
