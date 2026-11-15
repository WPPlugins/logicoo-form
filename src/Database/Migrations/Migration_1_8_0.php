<?php
/**
 * Migrazione: aggiunge la tabella dell'indice di ricerca delle risposte.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntrySearchTable;
use LogicooForm\Entries\SearchIndexer;

/**
 * Versione di schema 1.8.0 (core 1.7.0, traccia ES): crea `EntrySearchTable` e programma il recupero dell'indice per
 * le risposte già salvate (docs/ARCHITECTURE.md §53.1, §53.4). Le altre tabelle non cambiano.
 */
final class Migration_1_8_0 implements MigrationInterface {

	/**
	 * {@inheritDoc}
	 */
	public function run(): bool {
		if ( ! EntrySearchTable::install() ) {
			return false;
		}

		SearchIndexer::reset_cache();
		SearchIndexer::schedule_backfill();

		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_applied(): bool {
		return EntrySearchTable::exists();
	}
}
