<?php
/**
 * Esito di un lavoro della coda, restituito dal gestore dell'addon (QC-015).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Valore immutabile: si crea solo con i costruttori statici (docs/ARCHITECTURE.md §48.1).
 *
 * - `done()`: lavoro concluso;
 * - `skipped()`: niente da fare, per un motivo previsto (definitivo, non è un errore);
 * - `failed()`: errore definitivo, nessun nuovo tentativo;
 * - `retry()`: errore temporaneo, nuovo tentativo a intervalli crescenti; con `$after` > 0 anche tutto il canale
 *   del lavoro aspetta quei secondi (limite delle richieste del servizio);
 * - `deferred()`: il lavoro aspetta un evento (es. una risposta confermata) e non conta come tentativo.
 */
final class JobResult {

	public const DONE     = 'done';
	public const SKIPPED  = 'skipped';
	public const FAILED   = 'failed';
	public const RETRY    = 'retry';
	public const DEFERRED = 'deferred';

	/**
	 * Uno di `DONE`, `SKIPPED`, `FAILED`, `RETRY`, `DEFERRED`.
	 *
	 * @var string
	 */
	public string $outcome;

	/**
	 * Codice tecnico (`[a-z0-9_.:-]`, al massimo 64 caratteri; altrimenti `invalid_code`).
	 *
	 * @var string
	 */
	public string $code;

	/**
	 * Messaggio per il gestore, testo semplice, al massimo 200 caratteri, senza dati personali.
	 *
	 * @var string
	 */
	public string $message;

	/**
	 * Secondi di attesa chiesti dal servizio (solo `RETRY`).
	 *
	 * @var int
	 */
	public int $after;

	/**
	 * Codice HTTP dell'ultima chiamata, `0` se non c'è stata (solo per il registro dei tentativi).
	 *
	 * @var int
	 */
	public int $http_status;

	/**
	 * @param string $outcome     Esito.
	 * @param string $code        Codice tecnico.
	 * @param string $message     Messaggio.
	 * @param int    $after       Secondi di attesa.
	 * @param int    $http_status Codice HTTP.
	 */
	private function __construct( string $outcome, string $code, string $message, int $after, int $http_status ) {
		$this->outcome     = $outcome;
		$this->code        = self::clean_code( $code );
		$this->message     = self::clean_message( $message );
		$this->after       = max( 0, min( $after, DAY_IN_SECONDS ) );
		$this->http_status = ( $http_status >= 100 && $http_status <= 599 ) ? $http_status : 0;
	}

	/**
	 * @param int $http_status Codice HTTP dell'ultima chiamata.
	 * @return self
	 */
	public static function done( int $http_status = 0 ): self {
		return new self( self::DONE, '', '', 0, $http_status );
	}

	/**
	 * @param string $code        Motivo.
	 * @param string $message     Messaggio per il gestore.
	 * @param int    $http_status Codice HTTP.
	 * @return self
	 */
	public static function skipped( string $code, string $message = '', int $http_status = 0 ): self {
		return new self( self::SKIPPED, $code, $message, 0, $http_status );
	}

	/**
	 * @param string $code        Motivo.
	 * @param string $message     Messaggio per il gestore.
	 * @param int    $http_status Codice HTTP.
	 * @return self
	 */
	public static function failed( string $code, string $message = '', int $http_status = 0 ): self {
		return new self( self::FAILED, $code, $message, 0, $http_status );
	}

	/**
	 * @param string $code        Motivo.
	 * @param string $message     Messaggio per il gestore.
	 * @param int    $after       Secondi di attesa chiesti dal servizio (`Retry-After`), `0` se nessuno.
	 * @param int    $http_status Codice HTTP.
	 * @return self
	 */
	public static function retry( string $code, string $message = '', int $after = 0, int $http_status = 0 ): self {
		return new self( self::RETRY, $code, $message, $after, $http_status );
	}

	/**
	 * @param string $code Motivo dell'attesa.
	 * @return self
	 */
	public static function deferred( string $code ): self {
		return new self( self::DEFERRED, $code, '', 0, 0 );
	}

	/**
	 * @param string $code Codice proposto.
	 * @return string
	 */
	private static function clean_code( string $code ): string {
		if ( '' === $code || 1 === preg_match( '/^[a-z0-9_.:-]{1,64}$/', $code ) ) {
			return $code;
		}

		return 'invalid_code';
	}

	/**
	 * Testo semplice su una riga, UTF-8 valido, al massimo 200 caratteri.
	 *
	 * @param string $message Messaggio proposto.
	 * @return string
	 */
	public static function clean_message( string $message ): string {
		$message = wp_check_invalid_utf8( $message );
		$message = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $message ) ) );

		return mb_substr( $message, 0, 200 );
	}
}
