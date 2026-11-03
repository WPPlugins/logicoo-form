<?php
/**
 * Risoluzione del destinatario/Reply-To di una notifica email.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Email;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Risolve i destinatari di una notifica (To, Cc, Bcc): un elenco separato da virgole in cui ogni voce è un
 * indirizzo fisso o un riferimento `{id_campo}` al valore di un campo al momento dell'invio, in qualunque
 * combinazione (PF-011, PF-012, docs/ARCHITECTURE.md §33.5); un campo di un gruppo ripetibile si cita con
 * `{gruppo:riga:campo}` (PF-018). Un valore salvato prima della 1.3.1 (solo
 * indirizzi, oppure un solo `{id_campo}`) è un caso particolare dello stesso formato.
 *
 * **Sintassi di riferimento dinamico**: la stessa dei segnaposto in oggetto/corpo (`PlaceholderReplacer`),
 * ma una voce è un riferimento solo se è **interamente** `{id_campo}`. Il campo "Reply-To" resta un
 * riferimento diretto all'id di un campo (bareword, popolato da un `<select>` nel builder).
 *
 * Ogni indirizzo, fisso o preso da un campo, è validato da solo con `is_email()` prima dell'uso: una voce non
 * valida non produce destinatari ma non blocca le altre, e un valore validato non può contenere caratteri che
 * aprano una nuova intestazione dell'email.
 *
 * B-04: gli indirizzi fissi non validi sono contati (`invalid_fixed_count()`) per segnalarli al salvataggio
 * e nel registro errori, mai scartati in silenzio.
 */
final class RecipientResolver {

	/**
	 * Pattern di una voce che è un riferimento a un campo: l'intera voce deve essere `{id_campo}`, nessun
	 * testo prima/dopo (a differenza dei segnaposto in oggetto/corpo). Per un campo di un gruppo ripetibile la
	 * voce è `{gruppo:riga:campo}`, la stessa chiave dei segnaposto di riga (PF-018): un indirizzo per voce.
	 *
	 * @var string
	 */
	private const FIELD_REFERENCE_PATTERN = '/^\{([a-zA-Z0-9_\-]{1,64}(?::[0-9]{1,3}:[a-zA-Z0-9_\-]{1,64})?)\}$/';

	/**
	 * Indirizzi al massimo in un Reply-To `gruppo:*:campo` (RA-003): il Reply-To non invia nulla, il tetto limita solo
	 * la lunghezza dell'intestazione.
	 *
	 * @var int
	 */
	public const REPLY_TO_MAX = 10;

	/**
	 * Risolve i destinatari di un elenco (`to`, `cc` o `bcc`).
	 *
	 * @param string                                             $raw     Valore grezzo salvato (voci separate da virgola).
	 * @param array<string, array{label: string, value: string}> $context Valori dei campi (`PlaceholderReplacer::build_context()`).
	 * @return array<int, string> Indirizzi validi, senza duplicati, nell'ordine dell'elenco; vuoto se nessuno è valido.
	 */
	public static function resolve_recipients( string $raw, array $context ): array {
		$valid = array();

		foreach ( self::entries( $raw ) as $entry ) {
			$field_id = self::entry_field_id( $entry );
			$address  = null === $field_id ? $entry : self::resolve_field_email( $field_id, $context );

			if ( null !== $address && is_email( $address ) && ! in_array( $address, $valid, true ) ) {
				$valid[] = $address;
			}
		}

		return $valid;
	}

	/**
	 * Numero di indirizzi fissi non validi in un elenco; le voci `{id_campo}` non contano (si risolvono all'invio).
	 *
	 * @param string $raw Valore grezzo salvato.
	 * @return int
	 */
	public static function invalid_fixed_count( string $raw ): int {
		$invalid = 0;

		foreach ( self::entries( $raw ) as $entry ) {
			if ( null === self::entry_field_id( $entry ) && ! is_email( $entry ) ) {
				++$invalid;
			}
		}

		return $invalid;
	}

	/**
	 * Id dei campi citati come `{id_campo}` in un elenco, senza duplicati.
	 *
	 * @param string $raw Valore grezzo salvato.
	 * @return array<int, string>
	 */
	public static function field_references( string $raw ): array {
		$ids = array();

		foreach ( self::entries( $raw ) as $entry ) {
			$field_id = self::entry_field_id( $entry );

			if ( null !== $field_id && ! in_array( $field_id, $ids, true ) ) {
				$ids[] = $field_id;
			}
		}

		return $ids;
	}

	/**
	 * Indirizzi fissi di un elenco (voci che non sono `{id_campo}`), validi o no, così come scritti.
	 *
	 * @param string $raw Valore grezzo salvato.
	 * @return array<int, string>
	 */
	public static function fixed_entries( string $raw ): array {
		return array_values(
			array_filter(
				self::entries( $raw ),
				static function ( string $entry ): bool {
					return null === self::entry_field_id( $entry );
				}
			)
		);
	}

	/**
	 * Parti di un riferimento di riga `gruppo:riga:campo` (come lo restituisce `field_references()`).
	 *
	 * @param string $field_id Id citato.
	 * @return array{group: string, row: int, field: string}|null `null` per un id di primo livello.
	 */
	public static function row_reference( string $field_id ): ?array {
		$parts = explode( ':', $field_id );

		if ( 3 !== count( $parts ) ) {
			return null;
		}

		return array(
			'group' => $parts[0],
			'row'   => (int) $parts[1],
			'field' => $parts[2],
		);
	}

	/**
	 * @param string $raw Voci separate da virgola.
	 * @return array<int, string> Voci senza spazi, voci vuote tolte.
	 */
	private static function entries( string $raw ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), 'strlen' ) );
	}

	/**
	 * @param string $entry Una voce dell'elenco, già senza spazi.
	 * @return string|null Id del campo se la voce è `{id_campo}`, altrimenti `null`.
	 */
	private static function entry_field_id( string $entry ): ?string {
		return 1 === preg_match( self::FIELD_REFERENCE_PATTERN, $entry, $matches ) ? $matches[1] : null;
	}

	/**
	 * Risolve il Reply-To (sempre un riferimento a un campo, mai un'email
	 * letterale — coerente con il `<select>` del builder): un id di primo livello, `gruppo:N:campo` (la riga N di un
	 * gruppo ripetibile) oppure `gruppo:*:campo`, tutte le righe inviate (RA-003): ogni valore validato da solo, senza
	 * doppi, al massimo `REPLY_TO_MAX` indirizzi.
	 *
	 * @param string                                             $field_id Id del campo scelto come Reply-To (stringa vuota = nessuno).
	 * @param array<string, array{label: string, value: string}> $context  Valori dei campi.
	 * @return string|null Indirizzi separati da `, ` (`wp_mail()` li divide sulle virgole), `null` se nessuno è valido.
	 */
	public static function resolve_reply_to( string $field_id, array $context ): ?string {
		if ( '' === $field_id ) {
			return null;
		}

		$parts = explode( ':', $field_id );

		if ( 3 !== count( $parts ) || '*' !== $parts[1] ) {
			return self::resolve_field_email( $field_id, $context );
		}

		$rows      = (int) ( $context[ $parts[0] . ':count' ]['value'] ?? 0 );
		$addresses = array();

		for ( $row = 1; $row <= $rows; $row++ ) {
			$address = self::resolve_field_email( $parts[0] . ':' . $row . ':' . $parts[2], $context );

			if ( null !== $address && ! in_array( $address, $addresses, true ) ) {
				$addresses[] = $address;
			}

			if ( self::REPLY_TO_MAX === count( $addresses ) ) {
				break;
			}
		}

		return array() === $addresses ? null : implode( ', ', $addresses );
	}

	/**
	 * @param string                                             $field_id Id del campo.
	 * @param array<string, array{label: string, value: string}> $context  Valori dei campi.
	 * @return string|null
	 */
	private static function resolve_field_email( string $field_id, array $context ): ?string {
		$value = (string) ( $context[ $field_id ]['value'] ?? '' );

		return is_email( $value ) ? $value : null;
	}
}
