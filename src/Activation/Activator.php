<?php
/**
 * Logica eseguita all'attivazione del plugin.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Activation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Autoclean\AutocleanScheduler;
use LogicooForm\SaveContinue\SaveContinueScheduler;

/**
 * Chiamata da `register_activation_hook()` in `logicoo-form.php`.
 *
 * Delega interamente a `SchemaVersion::maybe_upgrade()` invece di installare
 * direttamente una tabella specifica: l'hook di attivazione gira in una
 * richiesta che precede la prossima esecuzione di `plugins_loaded` per
 * questo plugin (che al momento dell'attivazione non era ancora tra i
 * plugin attivi caricati), quindi deve da solo portare lo schema
 * dall'installazione esistente (anche `'0'`, prima attivazione) fino
 * all'ultima migrazione registrata — mai solo alla prima, come accadrebbe
 * eseguendo qui una singola tabella "a mano" e lasciando alle successive
 * il compito di recuperare.
 *
 * Schedula anche gli eventi WP-Cron quotidiani di Autoclean (AC-004,
 * `Autoclean\AutocleanScheduler`) e della pulizia delle bozze scadute di
 * Salva e Continua (SV-008, `SaveContinue\SaveContinueScheduler`): un solo
 * punto di ingresso per tutto ciò che deve esistere all'attivazione.
 */
final class Activator {

	/**
	 * Porta lo schema del database alla versione corrente e schedula gli
	 * eventi WP-Cron di Autoclean e Salva e Continua.
	 *
	 * @return void
	 */
	public static function activate(): void {
		SchemaVersion::maybe_upgrade();
		AutocleanScheduler::activate();
		SaveContinueScheduler::activate();
	}
}
