<?php
/**
 * Evento di calendario di una notifica (BK-040…BK-045).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Calendar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Email\PlaceholderReplacer;
use LogicooForm\Entries\DateRanges;
use LogicooForm\Entries\EntryStatus;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Validation\Rules\DateCalendarRules;
use LogicooForm\Validation\Rules\DateFormatSupport;

/**
 * Ricava l'evento di un file `.ics` da una notifica e da una risposta (docs/ARCHITECTURE.md §56.7).
 *
 * Impostazioni lette dalla notifica: `ics_enabled`, `ics_date_field` (campo Data di primo livello), `ics_time_field`
 * (campo Ora, facoltativo: senza ora l'evento dura tutto il giorno), `ics_end_field` (campo Ora di fine) oppure
 * `ics_duration` (minuti, 60 se manca), `ics_title` (default il titolo del form), `ics_location`, `ics_description`.
 * Titolo, luogo e descrizione sono testi con i segnaposto, risolti come l'oggetto dell'email: solo ciò che il gestore
 * ha scelto, nessun altro dato della risposta (BK-044; `{all_fields}` e `{summary}` non si risolvono).
 *
 * - Un intervallo di date (BK-041) è un evento di giornata intera dal primo giorno al giorno di uscita compreso; l'ora
 *   non conta.
 * - Le ore sono nel fuso del sito e diventano UTC (BK-042).
 * - `UID` stabile per risposta, `SEQUENCE` = numero di cambi di stato nello storico (un annullamento la fa crescere).
 */
final class IcsEvent {

	/**
	 * Durata predefinita, in minuti.
	 *
	 * @var int
	 */
	public const DEFAULT_DURATION = 60;

	/**
	 * Durata massima, in minuti (una settimana).
	 *
	 * @var int
	 */
	public const MAX_DURATION = 10080;

	/**
	 * Evento della notifica per una risposta, `null` se la notifica non allega un evento o la data manca.
	 *
	 * @param array<string, mixed> $notification Notifica normalizzata.
	 * @param array<string, mixed> $args         `form_id`, `entry_id` (0 se non salvata), `entry_data`, `fields_by_id`,
	 *                                           `context` (`PlaceholderReplacer::build_context()`), `reference`,
	 *                                           `cancelled` (bool), `addon` (segnaposto degli addon, facoltativo),
	 *                                           `organizer` (`email`, `name`) e `attendees` (indirizzi), facoltativi:
	 *                                           con l'organizzatore il file è un invito (BK-042).
	 * @return array<string, mixed>|null Evento per `IcsBuilder::build()`.
	 */
	public static function for_notification( array $notification, array $args ): ?array {
		if ( empty( $notification['ics_enabled'] ) ) {
			return null;
		}

		$form_id      = (int) ( $args['form_id'] ?? 0 );
		$entry_id     = (int) ( $args['entry_id'] ?? 0 );
		$entry_data   = is_array( $args['entry_data'] ?? null ) ? $args['entry_data'] : array();
		$fields_by_id = is_array( $args['fields_by_id'] ?? null ) ? $args['fields_by_id'] : array();
		$reference    = (string) ( $args['reference'] ?? '' );
		$when         = self::when( $notification, $fields_by_id, $entry_data, $entry_id );

		if ( null === $when ) {
			return null;
		}

		$context  = is_array( $args['context'] ?? null ) ? $args['context'] : array();
		$addon    = is_array( $args['addon'] ?? null ) ? $args['addon'] : array();
		$replacer = new PlaceholderReplacer();
		$title    = trim( (string) ( $notification['ics_title'] ?? '' ) );
		$title    = '' === $title ? (string) get_the_title( $form_id ) : $replacer->replace_subject( $title, $context, $reference, $addon );
		$lines    = array();

		foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $notification['ics_description'] ?? '' ) ) as $line ) {
			$lines[] = $replacer->replace_subject( (string) $line, $context, $reference, $addon );
		}

		$event = array(
			'uid'         => self::uid( $entry_id, $reference ),
			'sequence'    => $entry_id > 0 ? count( EntryStatus::history( $entry_id ) ) : 0,
			'cancelled'   => ! empty( $args['cancelled'] ),
			'all_day'     => $when['all_day'],
			'start'       => $when['start'],
			'end'         => $when['end'],
			'summary'     => wp_specialchars_decode( $title, ENT_QUOTES ),
			'location'    => $replacer->replace_subject( (string) ( $notification['ics_location'] ?? '' ), $context, $reference, $addon ),
			'description' => implode( "\n", $lines ),
			// BK-042 — invito: organizzatore = mittente reale dell'email, partecipanti = destinatari visibili.
			'organizer'   => is_array( $args['organizer'] ?? null ) ? $args['organizer'] : null,
			'attendees'   => is_array( $args['attendees'] ?? null ) ? array_values( $args['attendees'] ) : array(),
		);

		/**
		 * Evento di un file `.ics` prima della scrittura (BK-045): un addon può cambiare i testi (per esempio aggiungere
		 * un link di annullamento alla descrizione) o le date. `IcsBuilder` ricontrolla tutto: un evento non valido non
		 * produce il file.
		 *
		 * @since 1.8.0
		 *
		 * @param array<string, mixed> $event        `uid`, `sequence`, `cancelled`, `all_day`, `start`, `end` (`Y-m-d` per
		 *                                           la giornata intera, ultimo giorno compreso; altrimenti
		 *                                           `Y-m-d H:i:s` in UTC), `summary`, `location`, `description` (testo
		 *                                           semplice), `organizer` (`email`, `name`, o `null`), `attendees`
		 *                                           (indirizzi).
		 * @param int                  $entry_id     Id della risposta, `0` se non salvata.
		 * @param int                  $form_id      Id del form.
		 * @param array<string, mixed> $notification Notifica.
		 */
		$event = apply_filters( 'logicoo_form_ics_event', $event, $entry_id, $form_id, $notification );

		return is_array( $event ) ? $event : null;
	}

	/**
	 * Inizio e fine dell'evento.
	 *
	 * @param array<string, mixed>                $notification Notifica.
	 * @param array<string, array<string, mixed>> $fields_by_id Campi del form.
	 * @param array<string, mixed>                $entry_data   Dati della risposta.
	 * @param int                                 $entry_id     Id della risposta.
	 * @return array{all_day: bool, start: string, end: string}|null
	 */
	private static function when( array $notification, array $fields_by_id, array $entry_data, int $entry_id ): ?array {
		$date_id = (string) ( $notification['ics_date_field'] ?? '' );
		$field   = self::top_field( $fields_by_id, $date_id, 'datemanual' );
		$value   = null === $field ? '' : ( is_string( $entry_data[ $date_id ] ?? null ) ? trim( $entry_data[ $date_id ] ) : '' );

		if ( '' === $value ) {
			return null;
		}

		if ( DateCalendarRules::is_range( $field ) ) {
			$range = DateRanges::resolve( DateRanges::for_entry( $entry_id ), $date_id, $value, $field );

			return null === $range ? null : array(
				'all_day' => true,
				'start'   => $range['start'],
				'end'     => $range['end'],
			);
		}

		$day = DateCalendarRules::to_iso( $value, DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) ) );

		if ( null === $day ) {
			return null;
		}

		$start = self::time_value( $notification, 'ics_time_field', $fields_by_id, $entry_data );

		if ( null === $start ) {
			return array(
				'all_day' => true,
				'start'   => $day,
				'end'     => $day,
			);
		}

		$zone  = wp_timezone();
		$begin = new \DateTimeImmutable( $day . ' ' . $start, $zone );
		$until = self::time_value( $notification, 'ics_end_field', $fields_by_id, $entry_data );

		if ( null !== $until ) {
			$finish = new \DateTimeImmutable( $day . ' ' . $until, $zone );

			// Un'ora di fine uguale o precedente all'inizio è del giorno dopo (per esempio 22:00–01:00).
			if ( $finish <= $begin ) {
				$finish = $finish->modify( '+1 day' );
			}
		} else {
			$minutes = (int) ( $notification['ics_duration'] ?? 0 );
			$minutes = $minutes > 0 ? min( $minutes, self::MAX_DURATION ) : self::DEFAULT_DURATION;
			$finish  = $begin->modify( '+' . $minutes . ' minutes' );
		}

		$utc = new \DateTimeZone( 'UTC' );

		return array(
			'all_day' => false,
			'start'   => $begin->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'end'     => $finish->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * Ora di un campo Ora della risposta, `H:i`, `null` se il campo non è scelto, manca o il valore non è valido.
	 *
	 * @param array<string, mixed>                $notification Notifica.
	 * @param string                              $key          Impostazione col campo.
	 * @param array<string, array<string, mixed>> $fields_by_id Campi del form.
	 * @param array<string, mixed>                $entry_data   Dati della risposta.
	 * @return string|null
	 */
	private static function time_value( array $notification, string $key, array $fields_by_id, array $entry_data ): ?string {
		$field_id = (string) ( $notification[ $key ] ?? '' );

		if ( null === self::top_field( $fields_by_id, $field_id, 'time' ) || ! is_string( $entry_data[ $field_id ] ?? null ) ) {
			return null;
		}

		return self::parse_time( $entry_data[ $field_id ] );
	}

	/**
	 * Valore del campo Ora (`HH:MM` o `HH:MM AM/PM`) in `H:i` a 24 ore.
	 *
	 * @param string $value Valore salvato.
	 * @return string|null
	 */
	public static function parse_time( string $value ): ?string {
		if ( 1 !== preg_match( '/^(\d{1,2}):(\d{2})(?: (AM|PM))?$/', trim( $value ), $match ) ) {
			return null;
		}

		$hour   = (int) $match[1];
		$minute = (int) $match[2];
		$period = $match[3] ?? '';

		if ( '' !== $period ) {
			if ( $hour < 1 || $hour > 12 ) {
				return null;
			}

			$hour = ( 12 === $hour ? 0 : $hour ) + ( 'PM' === $period ? 12 : 0 );
		}

		return $hour > 23 || $minute > 59 ? null : sprintf( '%02d:%02d', $hour, $minute );
	}

	/**
	 * Campo di primo livello del tipo atteso.
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi del form.
	 * @param string                              $field_id     Id.
	 * @param string                              $type         Tipo.
	 * @return array<string, mixed>|null
	 */
	private static function top_field( array $fields_by_id, string $field_id, string $type ): ?array {
		$field = '' === $field_id ? null : ( $fields_by_id[ $field_id ] ?? null );

		$field_type = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';

		if ( $field_type !== $type || isset( $field[ RepeaterExpander::PARENT ] ) ) {
			return null;
		}

		return $field;
	}

	/**
	 * `UID` stabile: `lf-{risposta}-{sito}@{host}`; senza risposta salvata, dal riferimento.
	 *
	 * @param int    $entry_id  Id della risposta.
	 * @param string $reference Riferimento.
	 * @return string
	 */
	public static function uid( int $entry_id, string $reference ): string {
		$home = (string) home_url();
		$host = (string) wp_parse_url( $home, PHP_URL_HOST );
		$site = substr( hash( 'sha256', $home ), 0, 12 );
		$id   = $entry_id > 0 ? (string) $entry_id : 'ref-' . preg_replace( '/[^A-Za-z0-9-]/', '', $reference );

		return 'lf-' . $id . '-' . $site . '@' . ( '' === $host ? 'localhost' : $host );
	}
}
