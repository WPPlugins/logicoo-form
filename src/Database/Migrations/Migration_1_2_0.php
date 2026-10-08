<?php
/**
 * Migrazione: aggiunge le colonne di identità del mittente alla tabella entries.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;

/**
 * Rappresenta la versione di schema 1.2.0: aggiunge le colonne `user_id`/
 * `session_token` a `EntriesTable`, una tabella già esistente. Sfrutta
 * l'idempotenza nativa di `dbDelta()`:
 * `EntriesTable::install()` esegue la stessa `CREATE TABLE` (ora con le 2
 * colonne in più) chiamata dalla versione 1.0.0, e `dbDelta()` aggiunge le
 * sole colonne/indici mancanti a una tabella già presente, senza toccare i
 * dati esistenti (docs/ARCHITECTURE.md §14.2, LI-004/LI-003).
 */
final class Migration_1_2_0 implements MigrationInterface {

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
		return EntriesTable::has_sender_identity_columns();
	}
}
