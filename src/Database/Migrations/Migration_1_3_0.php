<?php
/**
 * Migrazione: aggiunge le colonne `user_agent`/`pdf_path` alla tabella entries.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;

/**
 * Rappresenta la versione di schema 1.3.0: aggiunge le colonne `user_agent`
 * (raccolta per **ogni** inserimento, non solo quelli con un campo firma —
 * SG-009) e `pdf_path` (nullable, valorizzata solo quando la Generazione PDF
 * è attiva per il form e riesce — PD-005) a `EntriesTable`, tabella già
 * esistente — stesso principio di `Migration_1_2_0`: sfrutta l'idempotenza
 * nativa di `dbDelta()`, nessun dato esistente toccato.
 *
 * @see docs/ARCHITECTURE.md §17.4
 */
final class Migration_1_3_0 implements MigrationInterface {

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
		return EntriesTable::has_pdf_and_agent_columns();
	}
}
