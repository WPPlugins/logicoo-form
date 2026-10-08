<?php
/**
 * Ciclo di vita dell'evento WP-Cron di Autoclean.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Autoclean;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Evento WP-Cron di Autoclean (AC-004, docs/ARCHITECTURE.md §18.2).
 * L'evento è schedulato **sempre** all'attivazione, indipendentemente dal
 * valore corrente della soglia di conservazione — è
 * `AutocleanRunner::run()` a decidere se fare qualcosa quando l'evento
 * scatta. Questo evita di dover
 * ri-schedulare/derschedulare ad ogni salvataggio della soglia da `0` a un
 * valore positivo e viceversa: un solo evento cron stabile per tutta la vita
 * del plugin.
 */
final class AutocleanScheduler {

	/**
	 * Nome dell'azione schedulata.
	 *
	 * @var string
	 */
	public const HOOK = 'logicoo_form_autoclean_daily';

	/**
	 * Riverifica ad ogni richiesta admin che l'evento sia ancora schedulato —
	 * non solo all'attivazione. Un aggiornamento del plugin che sovrascrive i
	 * file non riesegue mai `register_activation_hook()` su un'installazione
	 * già attiva (comportamento nativo di WordPress, non un bug di questo
	 * plugin): senza questo controllo, un evento introdotto in una versione
	 * successiva a quella già attiva su un sito resterebbe permanentemente
	 * non schedulato finché qualcuno non disattiva/riattiva manualmente.
	 * `activate()` è già idempotente (`wp_next_scheduled()` prima di
	 * schedulare), quindi richiamarla ad ogni `admin_init` è sicuro e a costo
	 * trascurabile — stesso pattern già usato da WordPress core per i propri
	 * cron (es. `wp_schedule_update_checks()`).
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
	 * `Activation\Deactivator::deactivate()`. Disattivare un plugin non è
	 * disinstallarlo (stesso principio già dichiarato nel docblock di
	 * `Deactivator`), ma un evento pianificato — a differenza di
	 * tabelle/option — va comunque fermato quando il plugin non è attivo,
	 * altrimenti resterebbe un evento fantasma nella lista cron di WordPress
	 * il cui callback non è più agganciato a nessun
	 * `add_action()` in quella richiesta.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
