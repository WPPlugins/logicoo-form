<?php
/**
 * Migrazione: aggiunge le tabelle dei posti limitati.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\PlacesTables;

/**
 * Versione di schema 1.9.0 (core 1.8.0, traccia BK): crea `PlacesTables` (prenotazioni e contatori,
 * docs/ARCHITECTURE.md §56.2). Le altre tabelle non cambiano; nessun dato da convertire.
 */
final class Migration_1_9_0 implements MigrationInterface {

	/**
	 * {@inheritDoc}
	 */
	public function run(): bool {
		return PlacesTables::install();
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_applied(): bool {
		return PlacesTables::exists();
	}
}
