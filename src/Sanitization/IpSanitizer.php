<?php
/**
 * Risoluzione e validazione dell'indirizzo IP del mittente.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Sanitization;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Settings\SettingsRepository;

/**
 * Servizio dedicato, equivalente concettuale degli altri sanitizzatori
 * (docs/ARCHITECTURE.md §4.10) — serve a `Submission\RateLimiter` e a
 * `Submission\SubmissionController` per il salvataggio dell'entry.
 *
 * **Fonte dell'IP** (M-04): `REMOTE_ADDR`. Un'intestazione di proxy
 * (`X-Forwarded-For` di default) si legge solo quando `REMOTE_ADDR` è uno dei
 * "proxy fidati" configurati dall'amministratore (vuoto di default): senza
 * quella configurazione l'intestazione è falsificabile da chiunque invii la
 * richiesta e resta ignorata.
 *
 * `resolve_remote_ip()` e `rate_limit_subject()` sono API pubblica per gli addon
 * (`docs/ecosystem/CONTRATTO-ADDON.md` §1.1, SD-003): firme e significato non
 * cambiano nella 1.x.
 */
final class IpSanitizer {

	/**
	 * Option: elenco dei proxy fidati (IP o CIDR, separati da virgola).
	 *
	 * @var string
	 */
	public const TRUSTED_PROXIES_KEY = 'logicoo_form_trusted_proxies';

	/**
	 * Option: intestazione HTTP con l'IP del visitatore, letta solo da un proxy fidato.
	 *
	 * @var string
	 */
	public const CLIENT_IP_HEADER_KEY = 'logicoo_form_client_ip_header';

	/**
	 * L'indirizzo IP del client corrente, solo se in un formato IPv4/IPv6
	 * valido — stringa vuota altrimenti (mai un valore non validato).
	 *
	 * @return string
	 */
	public static function resolve_remote_ip(): string {
		if ( ! isset( $_SERVER['REMOTE_ADDR'] ) ) {
			return '';
		}

		$ip = self::normalize( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) );

		if ( '' !== $ip ) {
			$settings = new SettingsRepository();
			$trusted  = self::parse_list( (string) $settings->get( self::TRUSTED_PROXIES_KEY ) );
			$server   = self::header_server_key( (string) $settings->get( self::CLIENT_IP_HEADER_KEY ) );

			if ( array() !== $trusted && '' !== $server && isset( $_SERVER[ $server ] ) ) {
				$ip = self::normalize( self::client_from_chain( $ip, sanitize_text_field( wp_unslash( (string) $_SERVER[ $server ] ) ), $trusted ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- isset() appena sopra; ogni voce passa da is_valid().
			}
		}

		/**
		 * Consente a un sito dietro un proxy o una CDN di fiducia di indicare l'IP reale del
		 * visitatore (es. dall'header impostato dal proprio proxy). Per impostazione predefinita
		 * resta `REMOTE_ADDR`: un header letto dal client sarebbe falsificabile, quindi il
		 * filtro va usato solo se il server è raggiungibile unicamente attraverso quel proxy.
		 * Un valore non valido viene scartato e si torna a `REMOTE_ADDR`.
		 *
		 * @param string $ip IP risolto da `REMOTE_ADDR` (vuoto se assente o non valido).
		 */
		$filtered = apply_filters( 'logicoo_form_client_ip', $ip );

		return is_string( $filtered ) && self::is_valid( $filtered ) ? self::normalize( $filtered ) : $ip;
	}

	/**
	 * Forma unica di un indirizzo valido, stringa vuota altrimenti (P-32, P-34): un IPv6 nella forma
	 * compressa e minuscola di `inet_ntop()` (`2001:0DB8:0:0::1` → `2001:db8::1`), un IPv4 mappato in IPv6
	 * (`::ffff:203.0.113.5`, tipico di un server in ascolto su un socket IPv6) come semplice IPv4. Così lo
	 * stesso visitatore ha sempre lo stesso IP salvato e la stessa chiave di limite, da qualunque fonte arrivi.
	 *
	 * @param string $ip Valore da normalizzare.
	 * @return string
	 */
	public static function normalize( string $ip ): string {
		if ( ! self::is_valid( $ip ) ) {
			return '';
		}

		$packed = inet_pton( $ip );

		if ( false === $packed ) {
			return '';
		}

		if ( 16 === strlen( $packed ) && str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
			$packed = substr( $packed, 12 );
		}

		$text = inet_ntop( $packed );

		return false !== $text ? $text : '';
	}

	/**
	 * Indica se una stringa è un indirizzo IPv4 o IPv6 sintatticamente valido.
	 *
	 * @param string $ip Valore da verificare.
	 * @return bool
	 */
	public static function is_valid( string $ip ): bool {
		return '' !== $ip && false !== filter_var( $ip, FILTER_VALIDATE_IP );
	}

	/**
	 * IP del visitatore da una catena `X-Forwarded-For` ricevuta da un proxy
	 * fidato: si scorre da destra (l'ultimo proxy) saltando i proxy fidati;
	 * la prima voce non fidata è il visitatore. Se `REMOTE_ADDR` non è fidato,
	 * o la catena contiene una voce non valida o solo proxy fidati, resta
	 * `REMOTE_ADDR`: mai un valore scelto dal client senza un proxy fidato.
	 *
	 * @param string   $remote_addr IP della logicooe (già validato).
	 * @param string   $chain       Valore dell'intestazione (voci separate da virgola).
	 * @param string[] $trusted     Proxy fidati (IP o CIDR).
	 * @return string
	 */
	public static function client_from_chain( string $remote_addr, string $chain, array $trusted ): string {
		if ( ! self::in_list( $remote_addr, $trusted ) ) {
			return $remote_addr;
		}

		$hops = array_reverse( array_map( 'trim', explode( ',', $chain ) ) );

		foreach ( $hops as $hop ) {
			if ( ! self::is_valid( $hop ) ) {
				return $remote_addr;
			}

			if ( ! self::in_list( $hop, $trusted ) ) {
				return $hop;
			}
		}

		return $remote_addr;
	}

	/**
	 * Chiave del limite di frequenza per un IP (M-04): un IPv4 resta com'è, un
	 * IPv6 si riduce alla sua rete /64, perché un singolo utente ne controlla
	 * di solito un'intera /64 e cambiando gli ultimi 64 bit aggirerebbe il limite.
	 * Un IPv4 mappato in IPv6 conta come IPv4 (`normalize()`), altrimenti tutti
	 * i visitatori IPv4 finirebbero nella stessa rete `::/64` (P-34).
	 *
	 * @param string $ip IP già validato.
	 * @return string
	 */
	public static function rate_limit_subject( string $ip ): string {
		$normalized = self::normalize( $ip );
		$ip         = '' !== $normalized ? $normalized : $ip;

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}

		$packed = inet_pton( $ip );

		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return $ip;
		}

		$network = inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) );

		return ( false !== $network ? $network : $ip ) . '/64';
	}

	/**
	 * Se un IP appartiene a uno degli elementi (IP singolo o rete CIDR).
	 *
	 * @param string   $ip   IP già validato.
	 * @param string[] $list IP o CIDR.
	 * @return bool
	 */
	public static function in_list( string $ip, array $list ): bool {
		$packed_ip = inet_pton( $ip );

		if ( false === $packed_ip ) {
			return false;
		}

		foreach ( $list as $entry ) {
			$parts  = explode( '/', trim( (string) $entry ), 2 );
			$packed = self::is_valid( $parts[0] ) ? inet_pton( $parts[0] ) : false;

			if ( false === $packed || strlen( $packed ) !== strlen( $packed_ip ) ) {
				continue;
			}

			$bits   = strlen( $packed ) * 8;
			$prefix = isset( $parts[1] ) && ctype_digit( $parts[1] ) ? (int) $parts[1] : $bits;

			if ( $prefix > $bits ) {
				continue;
			}

			$bytes = intdiv( $prefix, 8 );
			$rest  = $prefix % 8;

			if ( substr( $packed, 0, $bytes ) !== substr( $packed_ip, 0, $bytes ) ) {
				continue;
			}

			if ( 0 === $rest ) {
				return true;
			}

			$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;

			if ( ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $packed_ip[ $bytes ] ) & $mask ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Elenco di proxy fidati da una stringa separata da virgole, spazi o a capo;
	 * tiene solo IP o CIDR sintatticamente validi.
	 *
	 * @param string $raw Valore salvato.
	 * @return string[]
	 */
	public static function parse_list( string $raw ): array {
		$valid   = array();
		$entries = preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );

		foreach ( false !== $entries ? $entries : array() as $entry ) {
			$parts = explode( '/', $entry, 2 );

			if ( ! self::is_valid( $parts[0] ) ) {
				continue;
			}

			$max = false !== filter_var( $parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? 128 : 32;

			if ( isset( $parts[1] ) && ( ! ctype_digit( $parts[1] ) || (int) $parts[1] > $max ) ) {
				continue;
			}

			$valid[] = $entry;
		}

		return array_values( array_unique( $valid ) );
	}

	/**
	 * Nome di un'intestazione HTTP (`X-Forwarded-For`) ripulito, o stringa
	 * vuota se contiene caratteri non ammessi.
	 *
	 * @param string $raw Valore inserito dall'amministratore.
	 * @return string
	 */
	public static function sanitize_header_name( string $raw ): string {
		$raw = trim( $raw );

		return 1 === preg_match( '/^[A-Za-z0-9-]{1,64}$/', $raw ) ? $raw : '';
	}

	/**
	 * Chiave di `$_SERVER` per un'intestazione (`X-Forwarded-For` →
	 * `HTTP_X_FORWARDED_FOR`).
	 *
	 * @param string $header Nome dell'intestazione.
	 * @return string
	 */
	private static function header_server_key( string $header ): string {
		$header = self::sanitize_header_name( $header );

		return '' !== $header ? 'HTTP_' . strtoupper( str_replace( '-', '_', $header ) ) : '';
	}
}
