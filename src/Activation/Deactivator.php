<?php
/**
 * Logica eseguita alla disattivazione del plugin.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Activation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Entries\SearchIndexer;
use LogicooForm\Autoclean\AutocleanScheduler;
use LogicooForm\Jobs\JobRunner;
use LogicooForm\SaveContinue\SaveContinueScheduler;

/**
 * Chiamata da `register_deactivation_hook()` in `logicoo-form.php`.
 *
 * Disattivare un plugin non è disinstallarlo: questa classe non tocca (e
 * non deve mai toccare) alcun dato persistente — tabella, option, meta.
 * La pulizia dei dati è responsabilità esclusiva di `uninstall.php` /
 * `Uninstall\UninstallCleaner`, eseguita solo su richiesta esplicita di
 * disinstallazione (vedi docs/SPECIFICATION.md REQ-T-03).
 *
 * Gli eventi WP-Cron di Autoclean (AC-004) e di Salva e Continua (SV-008)
 * fanno eccezione: non sono dati dell'utente, e con il plugin disattivato
 * il loro callback non è più agganciato, quindi resterebbero eventi
 * fantasma nella lista cron.
 */
final class Deactivator {

	/**
	 * Rimuove gli eventi WP-Cron di Autoclean e Salva e Continua. Nessun'altra
	 * pulizia: i transient del plugin scadono da soli o si rimuovono alla
	 * disinstallazione.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		AutocleanScheduler::deactivate();
		\LogicooForm\Places\Recount::deactivate();
		SaveContinueScheduler::deactivate();
		wp_clear_scheduled_hook( JobRunner::HOOK );
		wp_clear_scheduled_hook( SearchIndexer::HOOK );
		wp_clear_scheduled_hook( \LogicooForm\I18n\StringRegistry::CRON_HOOK );
	}
}
