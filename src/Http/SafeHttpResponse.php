<?php
/**
 * Risposta di una richiesta HTTP sicura (QC-020).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Http;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Codice, corpo e poche intestazioni utili ai limiti dei servizi (docs/ARCHITECTURE.md §48.3).
 */
final class SafeHttpResponse {

	/**
	 * Intestazioni leggibili con `header()`.
	 *
	 * @var string[]
	 */
	private const READABLE_HEADERS = array( 'content-type', 'retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining', 'x-ratelimit-reset' );

	/** @var int */
	private int $status;

	/** @var string */
	private string $body;

	/**
	 * Intestazioni ammesse, in minuscolo.
	 *
	 * @var array<string, string>
	 */
	private array $headers;

	/**
	 * @param int                  $status  Codice HTTP.
	 * @param string               $body    Corpo.
	 * @param array<string, mixed> $headers Intestazioni della risposta.
	 */
	public function __construct( int $status, string $body, array $headers ) {
		$this->status  = $status;
		$this->body    = $body;
		$this->headers = array();

		foreach ( $headers as $name => $value ) {
			$name = strtolower( (string) $name );

			if ( in_array( $name, self::READABLE_HEADERS, true ) ) {
				$this->headers[ $name ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
			}
		}
	}

	/**
	 * @return int
	 */
	public function status(): int {
		return $this->status;
	}

	/**
	 * @return string
	 */
	public function body(): string {
		return $this->body;
	}

	/**
	 * Corpo JSON decodificato, `null` se non è un oggetto o un array JSON.
	 *
	 * @return array<mixed>|null
	 */
	public function json(): ?array {
		$data = json_decode( $this->body, true );

		return is_array( $data ) ? $data : null;
	}

	/**
	 * Una delle intestazioni ammesse, `''` se assente o non ammessa.
	 *
	 * @param string $name Nome.
	 * @return string
	 */
	public function header( string $name ): string {
		return $this->headers[ strtolower( $name ) ] ?? '';
	}

	/**
	 * Secondi di attesa chiesti dal servizio (`Retry-After` in secondi o data HTTP, altrimenti `X-RateLimit-Reset`
	 * come secondi o timestamp), `0` se nessuno. Al massimo un giorno.
	 *
	 * @return int
	 */
	public function retry_after(): int {
		$retry = trim( $this->header( 'retry-after' ) );

		if ( '' !== $retry ) {
			if ( ctype_digit( $retry ) ) {
				return min( (int) $retry, DAY_IN_SECONDS );
			}

			$at = strtotime( $retry );

			return false === $at ? 0 : max( 0, min( $at - time(), DAY_IN_SECONDS ) );
		}

		$reset = trim( $this->header( 'x-ratelimit-reset' ) );

		if ( '' === $reset || ! ctype_digit( $reset ) ) {
			return 0;
		}

		$reset = (int) $reset;

		// Un valore grande è un timestamp, uno piccolo sono secondi.
		return max( 0, min( $reset > 1000000000 ? $reset - time() : $reset, DAY_IN_SECONDS ) );
	}
}
