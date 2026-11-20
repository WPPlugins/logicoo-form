<?php
/**
 * Testo di un file di calendario `.ics` (BK-040…BK-046).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Calendar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scrive un evento in un file iCalendar conforme a RFC 5545 (docs/ARCHITECTURE.md §56.7). Non legge risposte né
 * impostazioni: riceve l'evento già risolto da `IcsEvent` (e dal filtro `logicoo_form_ics_event`) e lo ricontrolla.
 *
 * - Righe terminate da CRLF e piegate a 75 ottetti (una riga di continuazione comincia con uno spazio), senza spezzare
 *   un carattere UTF-8.
 * - Testo con escaping di `\`, `;`, `,` e degli a capo; gli altri caratteri di controllo si tolgono.
 * - Evento con ora in UTC (`…Z`), evento di giornata intera con valori `DATE` e fine esclusiva (il giorno dopo l'ultimo).
 * - Con un organizzatore (BK-042, deciso dall'utente il 2026-11-16) il file è un invito: `METHOD:REQUEST` con
 *   `ORGANIZER` (il mittente dell'email) e un `ATTENDEE` per destinatario, già accettato e senza risposta richiesta;
 *   `METHOD:CANCEL` con `STATUS:CANCELLED`, stesso `UID` e `SEQUENCE` più alta, per toglierlo. Google applica un
 *   annullamento solo a un invito (prova su DEV del 2026-11-16). Senza organizzatore: `METHOD:PUBLISH`.
 */
final class IcsBuilder {

	/**
	 * Lunghezza massima di una riga, CRLF escluso (RFC 5545 §3.1).
	 *
	 * @var int
	 */
	private const LINE_OCTETS = 75;

	/**
	 * Partecipanti massimi di un invito.
	 *
	 * @var int
	 */
	private const MAX_ATTENDEES = 20;

	/**
	 * Lunghezze massime dei testi dell'evento, in caratteri.
	 *
	 * @var array<string, int>
	 */
	private const MAX_TEXT = array(
		'summary'     => 255,
		'location'    => 255,
		'description' => 5000,
	);

	/**
	 * Testo del file, oppure stringa vuota se l'evento non è valido.
	 *
	 * @param array<string, mixed> $event Evento: `uid`, `sequence`, `cancelled` (bool), `all_day` (bool), `start` e `end`
	 *                                    (`Y-m-d` per la giornata intera, fine compresa; altrimenti `Y-m-d H:i:s` in
	 *                                    UTC), `summary`, `location`, `description`, `organizer` (`email`, `name`;
	 *                                    facoltativo, rende il file un invito) e `attendees` (indirizzi).
	 * @param int|null             $now   Momento di `DTSTAMP` (timestamp), `null` = adesso.
	 * @return string
	 */
	public static function build( array $event, ?int $now = null ): string {
		$event = self::normalize( $event );

		if ( null === $event ) {
			return '';
		}

		$cancelled = $event['cancelled'];
		$invite    = null !== $event['organizer'];
		$lines     = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Logicoo//Logicoo Form//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:' . ( $cancelled ? 'CANCEL' : ( $invite ? 'REQUEST' : 'PUBLISH' ) ),
			'BEGIN:VEVENT',
			'UID:' . $event['uid'],
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z', null === $now ? time() : $now ),
			'SEQUENCE:' . $event['sequence'],
		);

		if ( $event['all_day'] ) {
			$lines[] = 'DTSTART;VALUE=DATE:' . str_replace( '-', '', $event['start'] );
			$lines[] = 'DTEND;VALUE=DATE:' . str_replace( '-', '', gmdate( 'Y-m-d', (int) strtotime( $event['end'] . ' 00:00:00 UTC +1 day' ) ) );
		} else {
			$lines[] = 'DTSTART:' . self::utc( $event['start'] );
			$lines[] = 'DTEND:' . self::utc( $event['end'] );
		}

		if ( $invite ) {
			$lines[] = 'ORGANIZER' . self::cn( $event['organizer']['name'] ) . ':mailto:' . $event['organizer']['email'];

			foreach ( $event['attendees'] as $email ) {
				$lines[] = 'ATTENDEE;ROLE=REQ-PARTICIPANT;PARTSTAT=ACCEPTED;RSVP=FALSE:mailto:' . $email;
			}
		}

		$lines[] = 'SUMMARY:' . self::text( $event['summary'] );

		foreach ( array( 'location', 'description' ) as $key ) {
			if ( '' !== $event[ $key ] ) {
				$lines[] = strtoupper( $key ) . ':' . self::text( $event[ $key ] );
			}
		}

		$lines[] = 'STATUS:' . ( $cancelled ? 'CANCELLED' : 'CONFIRMED' );
		$lines[] = 'TRANSP:' . ( $cancelled ? 'TRANSPARENT' : 'OPAQUE' );
		$lines[] = 'END:VEVENT';
		$lines[] = 'END:VCALENDAR';

		return implode( "\r\n", array_map( array( self::class, 'fold' ), $lines ) ) . "\r\n";
	}

	/**
	 * Evento ricontrollato (anche dopo il filtro degli addon), `null` se non valido.
	 *
	 * @param array<string, mixed> $event Evento grezzo.
	 * @return array{uid: string, sequence: int, cancelled: bool, all_day: bool, start: string, end: string, summary: string, location: string, description: string, organizer: array{email: string, name: string}|null, attendees: string[]}|null
	 */
	private static function normalize( array $event ): ?array {
		$uid     = preg_replace( '/[^A-Za-z0-9@._-]/', '', (string) ( $event['uid'] ?? '' ) );
		$all_day = ! empty( $event['all_day'] );
		$start   = (string) ( $event['start'] ?? '' );
		$end     = (string) ( $event['end'] ?? '' );
		$pattern = $all_day ? '/^\d{4}-\d{2}-\d{2}$/' : '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

		if ( '' === $uid || 1 !== preg_match( $pattern, $start ) || 1 !== preg_match( $pattern, $end ) ) {
			return null;
		}

		if ( false === strtotime( $start . ' UTC' ) || false === strtotime( $end . ' UTC' ) || ( $all_day ? $end < $start : $end <= $start ) ) {
			return null;
		}

		$texts = array();

		foreach ( self::MAX_TEXT as $key => $max ) {
			$value = is_scalar( $event[ $key ] ?? null ) ? (string) $event[ $key ] : '';
			$value = mb_check_encoding( $value, 'UTF-8' ) ? $value : '';
			$value = (string) preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]/u', '', str_replace( array( "\r\n", "\r" ), "\n", $value ) );

			$texts[ $key ] = trim( mb_substr( $value, 0, $max ) );
		}

		$organizer = null;

		if ( is_array( $event['organizer'] ?? null ) && self::is_email( (string) ( $event['organizer']['email'] ?? '' ) ) ) {
			$organizer = array(
				'email' => (string) $event['organizer']['email'],
				'name'  => is_scalar( $event['organizer']['name'] ?? null ) ? (string) $event['organizer']['name'] : '',
			);
		}

		$attendees = array();

		foreach ( is_array( $event['attendees'] ?? null ) ? $event['attendees'] : array() as $email ) {
			$email = is_string( $email ) ? strtolower( trim( $email ) ) : '';

			if ( self::is_email( $email ) && ! in_array( $email, $attendees, true ) && count( $attendees ) < self::MAX_ATTENDEES ) {
				$attendees[] = $email;
			}
		}

		return array(
			'organizer'   => $organizer,
			'attendees'   => $attendees,
			'uid'         => substr( $uid, 0, 200 ),
			'sequence'    => max( 0, (int) ( $event['sequence'] ?? 0 ) ),
			'cancelled'   => ! empty( $event['cancelled'] ),
			'all_day'     => $all_day,
			'start'       => $start,
			'end'         => $end,
			'summary'     => $texts['summary'],
			'location'    => $texts['location'],
			'description' => $texts['description'],
		);
	}

	/**
	 * Indirizzo semplice e sicuro in una riga `mailto:` (nessun spazio, `;`, `:` o virgolette, che chiuderebbero la
	 * proprietà).
	 *
	 * @param string $email Indirizzo.
	 * @return bool
	 */
	private static function is_email( string $email ): bool {
		return strlen( $email ) <= 254 && 1 === preg_match( '/^[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/', $email );
	}

	/**
	 * Parametro `CN` del nome, tra virgolette (RFC 5545 §3.2: le virgolette non sono ammesse nel valore), vuoto senza nome.
	 *
	 * @param string $name Nome.
	 * @return string
	 */
	private static function cn( string $name ): string {
		$name = trim( (string) preg_replace( '/[\x00-\x1F\x7F"]/u', '', mb_check_encoding( $name, 'UTF-8' ) ? $name : '' ) );

		return '' === $name ? '' : ';CN="' . mb_substr( $name, 0, 100 ) . '"';
	}

	/**
	 * @param string $datetime `Y-m-d H:i:s` in UTC.
	 * @return string `YYYYMMDDTHHMMSSZ`.
	 */
	private static function utc( string $datetime ): string {
		return gmdate( 'Ymd\THis\Z', (int) strtotime( $datetime . ' UTC' ) );
	}

	/**
	 * Escaping di un valore TEXT (RFC 5545 §3.3.11).
	 *
	 * @param string $value Testo.
	 * @return string
	 */
	private static function text( string $value ): string {
		return str_replace( array( '\\', ';', ',', "\n" ), array( '\\\\', '\\;', '\\,', '\\n' ), $value );
	}

	/**
	 * Piega una riga a 75 ottetti senza spezzare un carattere UTF-8.
	 *
	 * @param string $line Riga intera.
	 * @return string
	 */
	private static function fold( string $line ): string {
		if ( strlen( $line ) <= self::LINE_OCTETS ) {
			return $line;
		}

		$out   = '';
		$limit = self::LINE_OCTETS;
		$chunk = '';

		foreach ( (array) preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY ) as $char ) {
			if ( strlen( $chunk ) + strlen( (string) $char ) > $limit ) {
				$out  .= $chunk . "\r\n ";
				$chunk = '';
				// Le righe di continuazione cominciano con uno spazio, che conta.
				$limit = self::LINE_OCTETS - 1;
			}

			$chunk .= $char;
		}

		return $out . $chunk;
	}
}
