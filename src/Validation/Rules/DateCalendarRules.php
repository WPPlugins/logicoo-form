<?php
/**
 * Regole del calendario del campo Data (traccia BK, BK-001…BK-012).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DateTimeImmutable;
use DateTimeZone;

/**
 * Un solo punto per le regole del campo Data in modalità "Calendar" (`docs/ARCHITECTURE.md` §56.2–§56.3):
 * normalizzazione della configurazione (con la conversione del vecchio limite di data, BK-007), finestra delle date
 * permesse nel fuso del sito, motivo per cui un giorno non è permesso, validazione autorevole sul server (BK-010) e
 * indicazione delle date permesse stampata sotto il campo (BK-003). Le stesse regole sono replicate in
 * `assets/frontend/js/date-calendar.js`, che riceve la configurazione normalizzata da `config()`.
 *
 * Le date interne sono sempre ISO `aaaa-mm-gg`: si confrontano come stringhe. Un intervallo (BK-008) si salva come
 * due date nel formato del campo separate da `RANGE_SEPARATOR`; le date ISO si ricavano dal valore con
 * `range_iso()`, senza dati salvati a parte.
 */
final class DateCalendarRules implements RuleInterface {

	public const MAX_EXCLUSIONS = 200;

	public const MAX_DAYS = 3660;

	public const RANGE_SEPARATOR = ' – ';

	/**
	 * Ora corrente nel fuso del sito; `null` = `current_datetime()` a ogni controllo.
	 *
	 * @var DateTimeImmutable|null
	 */
	private $now;

	/**
	 * @param DateTimeImmutable|null $now Ora corrente fissata (test); `null` = ora del sito.
	 */
	public function __construct( ?DateTimeImmutable $now = null ) {
		$this->now = $now;
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return bool
	 */
	public static function is_calendar( array $field ): bool {
		return 'calendar' === ( $field['date_input'] ?? 'typed' );
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return bool
	 */
	public static function is_range( array $field ): bool {
		return self::is_calendar( $field ) && self::flag( $field['date_range'] ?? false );
	}

	/**
	 * Configurazione normalizzata delle regole: valori nei limiti, date valide, al massimo `MAX_EXCLUSIONS` esclusioni.
	 * BK-007: finché il gestore non salva le regole nuove, un vecchio limite "dopo/prima di una data" vale come
	 * prima data (`start`) oppure orizzonte fisso.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, mixed>
	 */
	public static function normalize( array $field ): array {
		$weekdays = array();

		foreach ( (array) ( $field['date_weekdays_off'] ?? array() ) as $day ) {
			if ( is_numeric( $day ) && (int) $day >= 0 && (int) $day <= 6 ) {
				$weekdays[ (int) $day ] = true;
			}
		}

		$weekdays = array_keys( $weekdays );
		sort( $weekdays );

		$exclusions = array();

		foreach ( (array) ( $field['date_exclusions'] ?? array() ) as $row ) {
			if ( count( $exclusions ) >= self::MAX_EXCLUSIONS ) {
				break;
			}

			if ( ! is_array( $row ) ) {
				continue;
			}

			$from = self::iso_or_empty( $row['from'] ?? '' );
			$to   = self::iso_or_empty( $row['to'] ?? '' );

			if ( '' === $from ) {
				continue;
			}

			$to = '' === $to ? $from : $to;

			if ( $to < $from ) {
				list( $from, $to ) = array( $to, $from );
			}

			$exclusions[] = array(
				'from'   => $from,
				'to'     => $to,
				'yearly' => self::flag( $row['yearly'] ?? false ),
			);
		}

		$horizon_type  = (string) ( $field['date_horizon_type'] ?? 'none' );
		$horizon_type  = in_array( $horizon_type, array( 'none', 'days', 'date' ), true ) ? $horizon_type : 'none';
		$horizon_value = '';

		if ( 'days' === $horizon_type ) {
			$horizon_value = (string) self::bounded_int( $field['date_horizon_value'] ?? 0 );
		} elseif ( 'date' === $horizon_type ) {
			$horizon_value = self::iso_or_empty( $field['date_horizon_value'] ?? '' );
			$horizon_type  = '' === $horizon_value ? 'none' : 'date';
		}

		$start = self::iso_or_empty( $field['date_start'] ?? '' );

		// BK-007: conversione senza perdite del vecchio limite, solo se il gestore non ha ancora salvato le regole nuove.
		if ( ! array_key_exists( 'date_horizon_type', $field ) && ! array_key_exists( 'date_start', $field )
			&& self::flag( $field['date_limit_enabled'] ?? false ) ) {
			$limit = self::iso_or_empty( $field['date_limit_value'] ?? '' );

			if ( '' !== $limit && 'before' === ( $field['date_limit_type'] ?? 'after' ) ) {
				$horizon_type  = 'date';
				$horizon_value = $limit;
			} elseif ( '' !== $limit ) {
				$start = $limit;
			}
		}

		$cutoff = (string) ( $field['date_notice_cutoff'] ?? '' );

		return array(
			'weekdays_off' => $weekdays,
			'exclusions'   => $exclusions,
			'notice_days'  => self::bounded_int( $field['date_notice_days'] ?? 0 ),
			'cutoff'       => 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $cutoff ) ? $cutoff : '',
			'start'        => $start,
			'horizon_type' => $horizon_type,
			'horizon'      => $horizon_value,
			'range'        => self::flag( $field['date_range'] ?? false ),
			'range_unit'   => 'days' === ( $field['date_range_unit'] ?? 'nights' ) ? 'days' : 'nights',
			'range_min'    => self::bounded_int( $field['date_range_min'] ?? 0 ),
			'range_max'    => self::bounded_int( $field['date_range_max'] ?? 0 ),
			'checkout'     => self::flag( $field['date_range_checkout_on_excluded'] ?? false ),
		);
	}

	/**
	 * Finestra delle date permesse: prima data (oggi più il preavviso, con l'ora limite, oppure la data fissa se più
	 * tarda; BK-006: preavviso 0 = oggi, i giorni passati non si scelgono mai) e ultima (orizzonte), ISO o `''` per
	 * "nessun limite". `notice` dice se la prima data viene da un preavviso di almeno un giorno o dall'ora limite.
	 *
	 * @param array<string, mixed> $config Configurazione da `normalize()`.
	 * @param DateTimeImmutable    $now    Ora corrente nel fuso del sito.
	 * @return array{start: string, end: string, notice: bool}
	 */
	public static function window( array $config, DateTimeImmutable $now ): array {
		$today  = $now->format( 'Y-m-d' );
		$offset = (int) $config['notice_days'];

		if ( '' !== $config['cutoff'] && $now->format( 'H:i' ) >= $config['cutoff'] ) {
			++$offset;
		}

		$start  = self::add_days( $today, $offset );
		$notice = $offset > 0;

		if ( '' !== $config['start'] && $config['start'] > $start ) {
			$start  = $config['start'];
			$notice = false;
		}

		$end = '';

		if ( 'days' === $config['horizon_type'] ) {
			$end = self::add_days( $today, (int) $config['horizon'] );
		} elseif ( 'date' === $config['horizon_type'] ) {
			$end = (string) $config['horizon'];
		}

		return array(
			'start'  => $start,
			'end'    => $end,
			'notice' => $notice,
		);
	}

	/**
	 * Motivo per cui un giorno non è permesso: `before`, `after`, `weekday`, `excluded`, oppure `null`.
	 *
	 * @param string               $iso      Giorno ISO valido.
	 * @param array<string, mixed> $config   Configurazione da `normalize()`.
	 * @param array<string, mixed> $window   Finestra da `window()`.
	 * @param bool                 $checkout Giorno di uscita di un intervallo che può cadere in un giorno escluso.
	 * @return string|null
	 */
	public static function day_reason( string $iso, array $config, array $window, bool $checkout = false ): ?string {
		if ( '' !== $window['start'] && $iso < $window['start'] ) {
			return 'before';
		}

		if ( '' !== $window['end'] && $iso > $window['end'] ) {
			return 'after';
		}

		if ( $checkout ) {
			return null;
		}

		if ( in_array( self::weekday( $iso ), $config['weekdays_off'], true ) ) {
			return 'weekday';
		}

		$month_day = substr( $iso, 5 );

		foreach ( $config['exclusions'] as $row ) {
			if ( ! $row['yearly'] ) {
				if ( $iso >= $row['from'] && $iso <= $row['to'] ) {
					return 'excluded';
				}

				continue;
			}

			$from = substr( $row['from'], 5 );
			$to   = substr( $row['to'], 5 );

			// Un'esclusione annuale che passa da un anno all'altro (24/12 → 06/01) vale ai due estremi dell'anno.
			$inside = $from <= $to ? ( $month_day >= $from && $month_day <= $to ) : ( $month_day >= $from || $month_day <= $to );

			if ( $inside || ( $row['from'] < $row['to'] && self::add_days( $row['from'], 365 ) <= $row['to'] ) ) {
				return 'excluded';
			}
		}

		return null;
	}

	/**
	 * Divide il valore di un intervallo nelle due date, accettando anche il trattino con gli spazi o il trattino lungo.
	 *
	 * @param string $value Valore inviato.
	 * @return string[]|null Le due parti, già senza spazi, oppure `null`.
	 */
	public static function split_range( string $value ): ?array {
		$parts = preg_split( '/\s*[–—]\s*|\s+-\s+/u', trim( $value ) );

		if ( ! is_array( $parts ) || 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			return null;
		}

		return array( $parts[0], $parts[1] );
	}

	/**
	 * Date ISO di un intervallo valido nella forma (inizio, fine), per segnaposto ed evento.
	 *
	 * @param string               $value Valore salvato.
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array{start: string, end: string}|null
	 */
	public static function range_iso( string $value, array $field ): ?array {
		$parts = self::split_range( $value );

		if ( null === $parts ) {
			return null;
		}

		$format = DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) );
		$start  = self::to_iso( $parts[0], $format );
		$end    = self::to_iso( $parts[1], $format );

		return null === $start || null === $end ? null : array(
			'start' => $start,
			'end'   => $end,
		);
	}

	/**
	 * Valore di un intervallo con il separatore canonico; un valore non riconosciuto torna com'è.
	 *
	 * @param string $value Valore inviato.
	 * @return string
	 */
	public static function canonical_range( string $value ): string {
		$parts = self::split_range( $value );

		return null === $parts ? trim( $value ) : $parts[0] . self::RANGE_SEPARATOR . $parts[1];
	}

	/**
	 * {@inheritDoc}
	 *
	 * Solo in modalità "Calendar". Per una data singola il formato e la realtà della data li controlla prima
	 * `RealDateRule`: qui un valore non conforme non produce un secondo errore.
	 *
	 * @param string               $value Valore già stringa, trim-ato, non vuoto.
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string|null
	 */
	public function check( string $value, array $field ): ?string {
		if ( ! self::is_calendar( $field ) ) {
			return null;
		}

		$config = self::normalize( $field );
		$format = DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) );
		$window = self::window( $config, $this->now ?? current_datetime() );

		if ( ! $config['range'] ) {
			$iso = self::to_iso( $value, $format );

			if ( null === $iso ) {
				return null;
			}

			$reason = self::day_reason( $iso, $config, $window );

			return null === $reason ? null : self::message( self::messages( $field, $config ), $reason, $iso, $config, $window, $format, false );
		}

		return $this->check_range( $value, $field, $config, $window, $format );
	}

	/**
	 * @param string               $value  Valore inviato.
	 * @param array<string, mixed> $field  Configurazione del campo.
	 * @param array<string, mixed> $config Configurazione normalizzata.
	 * @param array<string, mixed> $window Finestra delle date permesse.
	 * @param string               $format Formato del campo.
	 * @return string|null
	 */
	private function check_range( string $value, array $field, array $config, array $window, string $format ): ?string {
		$messages = self::messages( $field, $config );
		$dates    = self::range_iso( $value, $field );

		if ( null === $dates ) {
			return $messages['range_format'];
		}

		$nights = self::days_between( $dates['start'], $dates['end'] );

		if ( 'nights' === $config['range_unit'] && $nights < 1 ) {
			return $messages['range_after'];
		}

		if ( $nights < 0 ) {
			return $messages['range_on_or_after'];
		}

		$length = 'nights' === $config['range_unit'] ? $nights : $nights + 1;

		if ( $config['range_min'] > 0 && $length < $config['range_min'] ) {
			return $messages['range_min'];
		}

		if ( $config['range_max'] > 0 && $length > $config['range_max'] ) {
			return $messages['range_max'];
		}

		if ( $nights > self::MAX_DAYS ) {
			return $messages['too_long'];
		}

		for ( $day = $dates['start']; $day <= $dates['end']; $day = self::add_days( $day, 1 ) ) {
			$checkout = $config['checkout'] && $day === $dates['end'] && 'nights' === $config['range_unit'];
			$reason   = self::day_reason( $day, $config, $window, $checkout );

			if ( null !== $reason ) {
				return self::message( $messages, $reason, $day, $config, $window, $format, true );
			}
		}

		return null;
	}

	/**
	 * Messaggio come istruzione (BK-010) per un giorno non permesso.
	 *
	 * @param array<string, mixed> $messages Modelli da `messages()`.
	 * @param string               $reason   Motivo da `day_reason()`.
	 * @param string               $iso      Giorno non permesso.
	 * @param array<string, mixed> $config   Configurazione normalizzata.
	 * @param array<string, mixed> $window   Finestra delle date permesse.
	 * @param string               $format   Formato del campo.
	 * @param bool                 $in_range Il giorno è dentro un intervallo.
	 * @return string
	 */
	private static function message( array $messages, string $reason, string $iso, array $config, array $window, string $format, bool $in_range ): string {
		if ( 'before' === $reason ) {
			$key = $window['notice'] && $config['notice_days'] > 0 ? 'notice' : 'from';

			return str_replace( '{date}', self::display( $window['start'], $format ), $messages[ $key ] );
		}

		if ( 'after' === $reason ) {
			return str_replace( '{date}', self::display( $window['end'], $format ), $messages['until'] );
		}

		if ( $in_range ) {
			return str_replace( '{date}', self::display( $iso, $format ), $messages['in_range'] );
		}

		if ( 'weekday' === $reason ) {
			return $messages['weekday'][ self::weekday( $iso ) ];
		}

		return str_replace( '{date}', self::display( $iso, $format ), $messages['excluded'] );
	}

	/**
	 * Modelli dei messaggi del campo, già tradotti e con i numeri del campo; `{date}` è la data nel formato del
	 * campo. Gli stessi testi vanno a `date-calendar.js`, così browser e server dicono la stessa cosa.
	 *
	 * @param array<string, mixed> $field  Configurazione del campo.
	 * @param array<string, mixed> $config Configurazione normalizzata.
	 * @return array<string, mixed>
	 */
	public static function messages( array $field, array $config ): array {
		$format   = DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) );
		$example  = DateFormatSupport::example( $format );
		$notice   = (int) $config['notice_days'];
		$min      = (int) $config['range_min'];
		$max      = (int) $config['range_max'];
		$nights   = 'nights' === $config['range_unit'];
		$weekdays = array();

		foreach ( self::weekday_plurals() as $name ) {
			/* translators: %s: day of the week in the plural, e.g. "Sundays". */
			$weekdays[] = sprintf( __( '%s are not available: choose another day.', 'logicoo-form' ), $name );
		}

		return array(
			'notice'            => sprintf(
				/* translators: 1: first available date, 2: number of days of notice. */
				_n( 'Choose a date from %1$s: bookings need %2$d day\'s notice.', 'Choose a date from %1$s: bookings need %2$d days\' notice.', max( 1, $notice ), 'logicoo-form' ),
				'{date}',
				$notice
			),
			/* translators: %s: first available date. */
			'from'              => sprintf( __( 'Choose a date from %s.', 'logicoo-form' ), '{date}' ),
			/* translators: %s: last available date. */
			'until'             => sprintf( __( 'Choose a date until %s.', 'logicoo-form' ), '{date}' ),
			/* translators: %s: a date that is not available. */
			'in_range'          => sprintf( __( '%s is not available: choose dates that do not include it.', 'logicoo-form' ), '{date}' ),
			/* translators: %s: a date that is not available. */
			'excluded'          => sprintf( __( '%s is not available: choose another day.', 'logicoo-form' ), '{date}' ),
			'weekday'           => $weekdays,
			'range_format'      => sprintf(
				/* translators: 1: field label, 2: expected format of the two dates (e.g. dd/mm/yyyy – dd/mm/yyyy). */
				__( 'The field "%1$s" must contain a start date and an end date in the %2$s format.', 'logicoo-form' ),
				(string) ( $field['label'] ?? '' ),
				$example . self::RANGE_SEPARATOR . $example
			),
			'range_after'       => __( 'Choose an end date after the start date.', 'logicoo-form' ),
			'range_on_or_after' => __( 'Choose an end date on or after the start date.', 'logicoo-form' ),
			'range_min'         => $nights
				/* translators: %d: minimum number of nights. */
				? sprintf( _n( 'Choose at least %d night.', 'Choose at least %d nights.', max( 1, $min ), 'logicoo-form' ), $min )
				/* translators: %d: minimum number of days. */
				: sprintf( _n( 'Choose at least %d day.', 'Choose at least %d days.', max( 1, $min ), 'logicoo-form' ), $min ),
			'range_max'         => $nights
				/* translators: %d: maximum number of nights. */
				? sprintf( _n( 'Choose at most %d night.', 'Choose at most %d nights.', max( 1, $max ), 'logicoo-form' ), $max )
				/* translators: %d: maximum number of days. */
				: sprintf( _n( 'Choose at most %d day.', 'Choose at most %d days.', max( 1, $max ), 'logicoo-form' ), $max ),
			'too_long'          => __( 'Choose a shorter period.', 'logicoo-form' ),
		);
	}

	/**
	 * Indicazione delle date permesse sotto il campo (BK-003), letta anche dagli screen reader con il campo.
	 *
	 * @param array<string, mixed>   $field Configurazione del campo.
	 * @param DateTimeImmutable|null $now   Ora corrente fissata (test).
	 * @return string Testo semplice, vuoto se non ci sono regole da dire.
	 */
	public static function hint( array $field, ?DateTimeImmutable $now = null ): string {
		$config    = self::normalize( $field );
		$format    = DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) );
		$window    = self::window( $config, $now ?? current_datetime() );
		$sentences = array();

		if ( '' !== $window['start'] && '' !== $window['end'] ) {
			/* translators: 1: first available date, 2: last available date. */
			$sentences[] = sprintf( __( 'Dates from %1$s to %2$s.', 'logicoo-form' ), self::display( $window['start'], $format ), self::display( $window['end'], $format ) );
		} elseif ( '' !== $window['start'] ) {
			/* translators: %s: first available date. */
			$sentences[] = sprintf( __( 'Dates from %s.', 'logicoo-form' ), self::display( $window['start'], $format ) );
		} elseif ( '' !== $window['end'] ) {
			/* translators: %s: last available date. */
			$sentences[] = sprintf( __( 'Dates until %s.', 'logicoo-form' ), self::display( $window['end'], $format ) );
		}

		if ( array() !== $config['weekdays_off'] ) {
			$names = self::weekday_plurals();
			$off   = array();

			// Dal primo giorno della settimana del sito, come nel calendario.
			$first = (int) get_option( 'start_of_week', 1 );

			for ( $i = 0; $i < 7; $i++ ) {
				$day = ( $first + $i ) % 7;

				if ( in_array( $day, $config['weekdays_off'], true ) ) {
					$off[] = $names[ $day ];
				}
			}

			/* translators: %s: list of days of the week in the plural, e.g. "Saturdays and Sundays". */
			$sentences[] = sprintf( __( 'Not available on %s.', 'logicoo-form' ), wp_sprintf( '%l', $off ) );
		}

		if ( array() !== $config['exclusions'] ) {
			$sentences[] = array() === $config['weekdays_off']
				? __( 'Some dates are not available.', 'logicoo-form' )
				: __( 'Some other dates are not available.', 'logicoo-form' );
		}

		if ( $config['range'] ) {
			$unit_nights = 'nights' === $config['range_unit'];

			if ( $config['range_min'] > 0 ) {
				$sentences[] = $unit_nights
					/* translators: %d: minimum number of nights. */
					? sprintf( _n( 'Minimum %d night.', 'Minimum %d nights.', $config['range_min'], 'logicoo-form' ), $config['range_min'] )
					/* translators: %d: minimum number of days. */
					: sprintf( _n( 'Minimum %d day.', 'Minimum %d days.', $config['range_min'], 'logicoo-form' ), $config['range_min'] );
			}

			if ( $config['range_max'] > 0 ) {
				$sentences[] = $unit_nights
					/* translators: %d: maximum number of nights. */
					? sprintf( _n( 'Maximum %d night.', 'Maximum %d nights.', $config['range_max'], 'logicoo-form' ), $config['range_max'] )
					/* translators: %d: maximum number of days. */
					: sprintf( _n( 'Maximum %d day.', 'Maximum %d days.', $config['range_max'], 'logicoo-form' ), $config['range_max'] );
			}
		}

		return implode( ' ', $sentences );
	}

	/**
	 * Configurazione per `date-calendar.js`: regole normalizzate e modelli dei messaggi, senza la finestra già
	 * calcolata (la calcola il browser con l'ora del sito, così una pagina in cache non porta un "oggi" vecchio).
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, mixed>
	 */
	public static function config( array $field ): array {
		$config             = self::normalize( $field );
		$config['messages'] = self::messages( $field, $config );

		return $config;
	}

	/**
	 * Giorno della settimana (0 = domenica) di una data ISO.
	 *
	 * @param string $iso Data ISO valida.
	 * @return int
	 */
	public static function weekday( string $iso ): int {
		return (int) self::date( $iso )->format( 'w' );
	}

	/**
	 * @param string $iso  Data ISO valida.
	 * @param int    $days Giorni da aggiungere.
	 * @return string
	 */
	public static function add_days( string $iso, int $days ): string {
		return self::date( $iso )->modify( ( $days >= 0 ? '+' : '' ) . $days . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * Data nel formato del campo.
	 *
	 * @param string $iso    Data ISO valida.
	 * @param string $format Formato normalizzato.
	 * @return string
	 */
	public static function display( string $iso, string $format ): string {
		return self::date( $iso )->format( $format );
	}

	/**
	 * Data nel formato del campo → ISO, `null` se il formato non è rispettato o la data non esiste.
	 *
	 * @param string $value  Data digitata.
	 * @param string $format Formato normalizzato.
	 * @return string|null
	 */
	public static function to_iso( string $value, string $format ): ?string {
		$value = trim( $value );

		if ( 1 !== preg_match( DateFormatSupport::regex( $format ), $value ) ) {
			return null;
		}

		$parts = DateFormatSupport::extract( $value, $format );

		if ( ! checkdate( $parts['month'], $parts['day'], $parts['year'] ) ) {
			return null;
		}

		return sprintf( '%04d-%02d-%02d', $parts['year'], $parts['month'], $parts['day'] );
	}

	/**
	 * Nomi dei giorni della settimana al plurale, indice 0 = domenica.
	 *
	 * @return string[]
	 */
	private static function weekday_plurals(): array {
		return array(
			__( 'Sundays', 'logicoo-form' ),
			__( 'Mondays', 'logicoo-form' ),
			__( 'Tuesdays', 'logicoo-form' ),
			__( 'Wednesdays', 'logicoo-form' ),
			__( 'Thursdays', 'logicoo-form' ),
			__( 'Fridays', 'logicoo-form' ),
			__( 'Saturdays', 'logicoo-form' ),
		);
	}

	/**
	 * @param string $from Data ISO.
	 * @param string $to   Data ISO.
	 * @return int Giorni da `$from` a `$to` (negativo se `$to` viene prima).
	 */
	private static function days_between( string $from, string $to ): int {
		return (int) self::date( $from )->diff( self::date( $to ) )->format( '%r%a' );
	}

	/**
	 * @param string $iso Data ISO valida.
	 * @return DateTimeImmutable Mezzanotte UTC del giorno: nessun cambio dell'ora legale nei calcoli.
	 */
	private static function date( string $iso ): DateTimeImmutable {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $iso, new DateTimeZone( 'UTC' ) );

		return false === $date ? new DateTimeImmutable( '@0' ) : $date;
	}

	/**
	 * @param mixed $value Valore grezzo.
	 * @return string Data ISO valida oppure `''`.
	 */
	private static function iso_or_empty( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';

		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * @param mixed $value Valore grezzo.
	 * @return int Intero tra 0 e `MAX_DAYS`.
	 */
	private static function bounded_int( $value ): int {
		return is_numeric( $value ) ? max( 0, min( self::MAX_DAYS, (int) $value ) ) : 0;
	}

	/**
	 * @param mixed $value Valore grezzo (booleano dello stato del builder o stringa).
	 * @return bool
	 */
	private static function flag( $value ): bool {
		return true === $value || 1 === $value || '1' === $value || 'true' === $value;
	}
}
