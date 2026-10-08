<?php
/**
 * Ciclo di vita dell'evento WP-Cron di pulizia delle bozze scadute (Salva e Continua).
 *
 * @package LogicooForm
 */

namespace LogicooForm\SaveContinue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mirror esatto di `Autoclean\AutocleanScheduler` (SV-008, `docs/ARCHITECTURE.md`
 * §19.6) — meccanismo indipendente, hook dedicato mai condiviso con
 * Autoclean (tabella diversa, nessuna soglia configurabile: la scadenza è
 * già per-riga e sempre presente, a differenza della soglia globale di
 * Autoclean). L'evento è schedulato **sempre** all'attivazione,
 * indipendentemente dal fatto che esista già una bozza salvata — è
 * `SaveContinueCleaner::run()` a decidere se c'è qualcosa da fare quando
 * l'evento scatta.
 */
final class SaveContinueScheduler {

	/**
	 * Nome dell'azione schedulata.
	 *
	 * @var string
	 */
	public const HOOK = 'logicoo_form_savecontinue_cleanup_daily';

	/**
	 * Riverifica ad ogni richiesta admin che l'evento sia ancora schedulato —
	 * stesso principio e stessa motivazione di `Autoclean\AutocleanScheduler::
	 * register()`: un aggiornamento del plugin che sovrascrive i file non
	 * riesegue mai `register_activation_hook()` su un'installazione già
	 * attiva, quindi un hook introdotto in una versione successiva a quella
	 * già attiva su un sito resterebbe permanentemente non schedulato senza
	 * questo controllo. `activate()` è già idempotente.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'activate' ) );
	}

	/**
	 * Schedula l'evento quotidiano se non è già presente — chiamata da
	 * `Activation\Activator::activate()` e da `register()` sopra ad ogni
	 * richiesta admin. `wp_next_scheduled()` prima di schedulare evita una
	 * doppia registrazione a riattivazioni successive.
	 *
	 * @return void
	 */
	public static function activate(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::HOOK );
		}
	}

	/**
	 * Rimuove l'evento quotidiano — chiamata da
	 * `Activation\Deactivator::deactivate()`, stesso principio di
	 * `AutocleanScheduler::deactivate()`: un evento pianificato va comunque
	 * fermato quando il plugin non è attivo, altrimenti resterebbe un evento
	 * fantasma nella lista cron di WordPress.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
