<?php
/**
 * Routine di disinstallazione di Logicoo Form.
 *
 * Rimuove tabelle, option, transient, formulari e file privati del plugin,
 * in ogni sito di una rete, salvo che l'amministratore di un sito abbia
 * esplicitamente richiesto di conservare i dati (vedi
 * LogicooForm\Uninstall\UninstallCleaner, docs/SPECIFICATION.md REQ-T-03).
 *
 * @package LogicooForm
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Support/Autoloader.php';
\LogicooForm\Support\Autoloader::register();

\LogicooForm\Uninstall\UninstallCleaner::clean();
