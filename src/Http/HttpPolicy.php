<?php
/**
 * Regole di una richiesta HTTP in uscita di un addon (QC-020).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Http;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Host ammessi, tempo massimo e dimensione massima della risposta (docs/ARCHITECTURE.md §48.3).
 *
 * Un host ammesso è un nome esatto (`api.brevo.com`) o `*.dominio` (`*.api-us1.com`: almeno un livello in più,
 * mai il dominio da solo). Niente indirizzi IP né porte.
 */
final class HttpPolicy {

	public const DEFAULT_TIMEOUT   = 10;
	public const MAX_TIMEOUT       = 20;
	public const DEFAULT_MAX_BYTES = 1048576;
	public const MAX_MAX_BYTES     = 5242880;

	/**
	 * Schemi di host, in minuscolo.
	 *
	 * @var string[]
	 */
	public array $hosts;

	/** @var int */
	public int $timeout;

	/** @var int */
	public int $max_bytes;

	/**
	 * @param string[] $hosts     Host ammessi.
	 * @param int      $timeout   Secondi (1–20).
	 * @param int      $max_bytes Byte della risposta (1 KB – 5 MB).
	 */
	public function __construct( array $hosts, int $timeout = self::DEFAULT_TIMEOUT, int $max_bytes = self::DEFAULT_MAX_BYTES ) {
		$this->hosts     = array_values(
			array_filter(
				array_map(
					static function ( $host ) {
						return strtolower( trim( (string) $host ) );
					},
					$hosts
				),
				static function ( $host ) {
					return 1 === preg_match( '/^(\*\.)?([a-z0-9-]+\.)+[a-z]{2,}$/', $host );
				}
			)
		);
		$this->timeout   = max( 1, min( $timeout, self::MAX_TIMEOUT ) );
		$this->max_bytes = max( 1024, min( $max_bytes, self::MAX_MAX_BYTES ) );
	}

	/**
	 * L'host è fra quelli ammessi?
	 *
	 * @param string $host Host in minuscolo.
	 * @return bool
	 */
	public function allows( string $host ): bool {
		foreach ( $this->hosts as $pattern ) {
			if ( 0 === strpos( $pattern, '*.' ) ) {
				$suffix = substr( $pattern, 1 );

				if ( strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix ) {
					return true;
				}

				continue;
			}

			if ( $host === $pattern ) {
				return true;
			}
		}

		return false;
	}
}
