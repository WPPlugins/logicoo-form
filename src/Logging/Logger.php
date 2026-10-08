<?php
/**
 * Logger minimale, attivo solo in modalità debug.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Logging;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registra eventi tecnici (fallimenti di migrazione, errori di
 * comunicazione con servizi esterni, ecc.). Errori e avvisi finiscono sempre
 * nel registro consultabile in "Supporto" (`ErrorLog`); tutti i livelli
 * vanno anche nel log di PHP quando `WP_DEBUG` è attivo. Non deve mai ricevere né registrare dati personali inviati
 * dagli utenti (valori dei campi, indirizzi email, contenuto dei
 * formulari) — solo messaggi tecnici fissi decisi dal chiamante
 * (vedi docs/ARCHITECTURE.md §4.20).
 */
final class Logger {

	/**
	 * Registra un messaggio di livello errore.
	 *
	 * @param string $message Messaggio tecnico, senza dati personali.
	 * @return void
	 */
	public static function error( string $message ): void {
		self::log( 'ERROR', $message );
	}

	/**
	 * Registra un messaggio di livello avviso.
	 *
	 * @param string $message Messaggio tecnico, senza dati personali.
	 * @return void
	 */
	public static function warning( string $message ): void {
		self::log( 'WARNING', $message );
	}

	/**
	 * Registra un messaggio informativo (AC-009: trasparenza minima su
	 * un'operazione riuscita, non un errore/avviso — es. il conteggio
	 * aggregato di righe eliminate da un'esecuzione di Autoclean).
	 *
	 * @param string $message Messaggio tecnico, senza dati personali.
	 * @return void
	 */
	public static function info( string $message ): void {
		self::log( 'INFO', $message );
	}

	/**
	 * Registra il messaggio: errori e avvisi nel registro in admin, tutto nel
	 * log di debug di WordPress se `WP_DEBUG` è attivo.
	 *
	 * @param string $level   Livello del messaggio (ERROR, WARNING, ...).
	 * @param string $message Messaggio da registrare.
	 * @return void
	 */
	private static function log( string $level, string $message ): void {
		if ( 'INFO' !== $level ) {
			ErrorLog::add( $level, $message );
		}

		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- solo con WP_DEBUG attivo (controllato sopra), messaggi tecnici senza dati personali.
		error_log( sprintf( '[Logicoo Form] [%s] %s', $level, $message ) );
	}
}
