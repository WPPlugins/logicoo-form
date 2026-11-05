<?php
/**
 * Richieste HTTP in uscita sicure per gli addon (QC-020).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Http;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Una richiesta verso un'API pubblica dichiarata dall'addon (docs/ARCHITECTURE.md §48.3).
 *
 * - Solo `https`, porta 443, host fra quelli di `HttpPolicy`, nessun indirizzo IP scritto nell'URL, nessuna
 *   credenziale nell'URL.
 * - Il nome si risolve prima della richiesta: basta un indirizzo privato, riservato, di loopback o CGNAT per
 *   rifiutarla (`blocked_host`). Con il trasporto cURL di WordPress l'indirizzo controllato viene imposto alla
 *   connessione (`CURLOPT_RESOLVE`): un DNS che cambia risposta fra controllo e connessione non porta altrove.
 * - Nessun redirect, tempo e dimensione della risposta limitati. Intestazioni e corpo non finiscono mai nei log.
 *
 * Nessun controllo di accesso: è una funzione di supporto per il codice degli addon.
 */
final class SafeHttp {

	/**
	 * Metodi ammessi.
	 *
	 * @var string[]
	 */
	private const METHODS = array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' );

	/**
	 * Risolutore dei nomi, sostituibile solo nei test (riflessione).
	 *
	 * @var callable|null
	 */
	private static $resolver = null;

	/**
	 * Esegue la richiesta.
	 *
	 * Chiavi di `$args`: `headers` (array nome → valore), e al massimo una fra `json` (valore codificato in JSON, con
	 * `Content-Type: application/json`), `form` (array codificato come modulo) e `body` (stringa).
	 *
	 * @param string               $method Metodo HTTP.
	 * @param string               $url    URL `https://`.
	 * @param array<string, mixed> $args   Intestazioni e corpo.
	 * @param HttpPolicy           $policy Regole.
	 * @return SafeHttpResponse|\WP_Error Codici: `invalid_request`, `blocked_host`, `dns`, `timeout`, `too_large`,
	 *                                    `network`.
	 */
	public static function request( string $method, string $url, array $args, HttpPolicy $policy ) {
		$method = strtoupper( $method );
		$parts  = wp_parse_url( $url );

		if ( ! in_array( $method, self::METHODS, true ) || ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) ) {
			return new \WP_Error( 'invalid_request', 'Only HTTPS requests on port 443 are allowed.' );
		}

		$host = strtolower( (string) ( $parts['host'] ?? '' ) );

		if ( '' === $host || false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) || ! $policy->allows( $host ) ) {
			return new \WP_Error( 'blocked_host', 'The host is not allowed.' );
		}

		$addresses = self::resolve( $host );

		if ( array() === $addresses ) {
			return new \WP_Error( 'dns', 'The host could not be resolved.' );
		}

		foreach ( $addresses as $address ) {
			if ( ! self::is_public_ip( $address ) ) {
				return new \WP_Error( 'blocked_host', 'The host resolves to a non-public address.' );
			}
		}

		$request = array(
			'method'              => $method,
			'timeout'             => $policy->timeout,
			'redirection'         => 0,
			'reject_unsafe_urls'  => true,
			'limit_response_size' => $policy->max_bytes,
			'user-agent'          => 'LogicooForm/' . ( defined( 'LOGICOO_FORM_VERSION' ) ? LOGICOO_FORM_VERSION : '0' ) . '; WordPress/' . get_bloginfo( 'version' ),
			'headers'             => array(),
		);

		foreach ( (array) ( $args['headers'] ?? array() ) as $name => $value ) {
			$name = (string) $name;

			// Nomi e valori su una sola riga: niente intestazioni aggiunte con un a capo.
			if ( 1 === preg_match( '/^[A-Za-z0-9-]{1,64}$/', $name ) && is_scalar( $value ) && 1 !== preg_match( '/[\r\n]/', (string) $value ) ) {
				$request['headers'][ $name ] = (string) $value;
			}
		}

		if ( array_key_exists( 'json', $args ) ) {
			$json = wp_json_encode( $args['json'] );

			if ( false === $json ) {
				return new \WP_Error( 'invalid_request', 'The request body is not valid JSON.' );
			}

			$request['body']                    = $json;
			$request['headers']['Content-Type'] = 'application/json';
		} elseif ( isset( $args['form'] ) && is_array( $args['form'] ) ) {
			$request['body'] = $args['form'];
		} elseif ( isset( $args['body'] ) && is_string( $args['body'] ) ) {
			$request['body'] = $args['body'];
		}

		$pin = self::pin_callback( $url, $host, $addresses );
		add_action( 'http_api_curl', $pin, 10, 3 );

		try {
			$response = wp_remote_request( $url, $request );
		} finally {
			remove_action( 'http_api_curl', $pin, 10 );
		}

		if ( is_wp_error( $response ) ) {
			$message = strtolower( $response->get_error_message() );

			return false !== strpos( $message, 'timed out' ) || false !== strpos( $message, 'timeout' )
				? new \WP_Error( 'timeout', 'The service did not answer in time.' )
				: new \WP_Error( 'network', 'The service could not be reached.' );
		}

		$body = (string) wp_remote_retrieve_body( $response );

		// `limit_response_size` tronca senza errore: una risposta lunga quanto il limite è stata tagliata.
		if ( strlen( $body ) >= $policy->max_bytes ) {
			return new \WP_Error( 'too_large', 'The response is too large.' );
		}

		$headers = wp_remote_retrieve_headers( $response );

		return new SafeHttpResponse(
			(int) wp_remote_retrieve_response_code( $response ),
			$body,
			is_object( $headers ) && method_exists( $headers, 'getAll' ) ? $headers->getAll() : (array) $headers
		);
	}

	/**
	 * L'indirizzo è pubblico (né privato, né riservato, né loopback, né CGNAT, né IPv4 mappato non pubblico)?
	 *
	 * @param string $ip Indirizzo.
	 * @return bool
	 */
	public static function is_public_ip( string $ip ): bool {
		$ip = strtolower( trim( $ip, '[]' ) );

		if ( 0 === strpos( $ip, '::ffff:' ) && false !== filter_var( substr( $ip, 7 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$ip = substr( $ip, 7 );
		}

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$long = ip2long( $ip );

			// 100.64.0.0/10 (CGNAT) e 0.0.0.0/8 non sono sempre coperti dai flag di PHP.
			return false !== $long && ( $long & 0xFFC00000 ) !== ( ip2long( '100.64.0.0' ) & 0xFFC00000 ) && ( $long >> 24 ) !== 0;
		}

		// IPv6: link-local fe80::/10 e ::/128.
		return 0 !== strpos( $ip, 'fe8' ) && 0 !== strpos( $ip, 'fe9' ) && 0 !== strpos( $ip, 'fea' ) && 0 !== strpos( $ip, 'feb' ) && '::' !== $ip;
	}

	/**
	 * Indirizzi IPv4 e IPv6 del nome.
	 *
	 * @param string $host Nome.
	 * @return string[]
	 */
	private static function resolve( string $host ): array {
		if ( null !== self::$resolver ) {
			return array_values( (array) call_user_func( self::$resolver, $host ) );
		}

		$addresses = gethostbynamel( $host . '.' );
		$addresses = is_array( $addresses ) ? $addresses : array();

		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host . '.', DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- un nome senza AAAA dà un avviso innocuo.

			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( isset( $record['ipv6'] ) ) {
					$addresses[] = (string) $record['ipv6'];
				}
			}
		}

		return array_values( array_unique( $addresses ) );
	}

	/**
	 * Callback di `http_api_curl` che impone alla connessione gli indirizzi già controllati.
	 *
	 * @param string   $url       URL della richiesta.
	 * @param string   $host      Nome.
	 * @param string[] $addresses Indirizzi pubblici.
	 * @return callable
	 */
	private static function pin_callback( string $url, string $host, array $addresses ): callable {
		$ipv4    = array_values(
			array_filter(
				$addresses,
				static function ( $ip ) {
					return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
				}
			)
		);
		$address = array() !== $ipv4 ? $ipv4[0] : '[' . $addresses[0] . ']';

		return static function ( $handle, $parsed_args, $request_url ) use ( $url, $host, $address ) {
			if ( $request_url === $url && defined( 'CURLOPT_RESOLVE' ) ) {
				curl_setopt( $handle, CURLOPT_RESOLVE, array( $host . ':443:' . $address ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- opzione del trasporto di WordPress, senza alternativa.
			}
		};
	}
}
