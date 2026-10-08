<?php
/**
 * Contratto comune a tutte le migrazioni dello schema del database.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ogni migrazione porta lo schema da una versione alla successiva e
 * riporta se l'operazione è andata a buon fine, cosicché
 * `Activation\SchemaVersion` possa fermarsi ed emettere un log in caso di
 * errore invece di procedere su uno schema in stato incoerente.
 */
interface MigrationInterface {

	/**
	 * Esegue la migrazione.
	 *
	 * @return bool True se la migrazione è stata applicata con successo.
	 */
	public function run(): bool;

	/**
	 * Verifica se questa migrazione risulta già applicata (l'artefatto che
	 * crea esiste già), a prescindere dalla versione registrata in
	 * `Activation\SchemaVersion` — permette a `maybe_upgrade()` di
	 * applicare il controllo di "sicurezza" a ogni migrazione/tabella (vedi
	 * docs/ARCHITECTURE.md §13.1).
	 *
	 * @return bool
	 */
	public function is_applied(): bool;
}
