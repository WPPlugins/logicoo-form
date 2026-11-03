<?php
/**
 * Migrazione: aggiunge la tabella dei dati degli addon legati alle risposte.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryMetaTable;

/**
 * Versione di schema 1.6.0 (core 1.4.0, QC-014): aggiunge `EntryMetaTable` accanto alle tabelle esistenti, invariate
 * (docs/ARCHITECTURE.md §34.2).
 */
final class Migration_1_6_0 implements MigrationInterface {

	/**
	 * {@inheritDoc}
	 */
	public function run(): bool {
		return EntryMetaTable::install();
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_applied(): bool {
		return EntryMetaTable::exists();
	}
}
