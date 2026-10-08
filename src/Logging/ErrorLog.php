<?php
/**
 * Registro consultabile degli errori tecnici, conservato in una option.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Logging;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ultime `MAX_ENTRIES` voci di livello errore/avviso, visibili in
 * "Supporto" anche senza `WP_DEBUG`. Stessa regola di `Logger`: mai dati
 * personali, solo messaggi tecnici decisi dal chiamante. La option non è in
 * autoload (letta solo dalla pagina che la mostra) e ogni messaggio è
 * troncato, così il registro resta di dimensione limitata.
 */
final class ErrorLog {

	/**
	 * Nome della option.
	 *
	 * @var string
	 */
	public const OPTION_NAME = 'logicoo_form_error_log';

	/**
	 * Numero massimo di voci conservate (le più vecchie vengono scartate).
	 *
	 * @var int
	 */
	private const MAX_ENTRIES = 50;

	/**
	 * Lunghezza massima di un messaggio.
	 *
	 * @var int
	 */
	private const MAX_MESSAGE_LENGTH = 500;

	/**
	 * Aggiunge una voce in coda al registro.
	 *
	 * @param string $level   Livello (ERROR, WARNING).
	 * @param string $message Messaggio tecnico, senza dati personali.
	 * @return void
	 */
	public static function add( string $level, string $message ): void {
		$entries   = self::all();
		$entries[] = array(
			'time'    => time(),
			'level'   => $level,
			'message' => mb_substr( $message, 0, self::MAX_MESSAGE_LENGTH ),
		);

		update_option( self::OPTION_NAME, array_slice( $entries, -self::MAX_ENTRIES ), false );
	}

	/**
	 * Restituisce le voci, dalla più vecchia alla più recente.
	 *
	 * @return array<int, array{time:int, level:string, message:string}>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION_NAME, array() );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$entries = array();

		foreach ( $stored as $entry ) {
			if ( is_array( $entry ) && isset( $entry['time'], $entry['level'], $entry['message'] ) ) {
				$entries[] = array(
					'time'    => (int) $entry['time'],
					'level'   => (string) $entry['level'],
					'message' => (string) $entry['message'],
				);
			}
		}

		return $entries;
	}

	/**
	 * Svuota il registro.
	 *
	 * @return void
	 */
	public static function clear(): void {
		delete_option( self::OPTION_NAME );
	}
}
