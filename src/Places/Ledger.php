<?php
/**
 * Presa e rilascio dei posti (BK-025, BK-026).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Places;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;
use LogicooForm\Database\PlacesTables;
use LogicooForm\Logging\Logger;

/**
 * Prende i posti di una risposta nello stesso momento in cui la si salva, e li rilascia quando la risposta si elimina
 * (docs/ARCHITECTURE.md §56.3, §56.5).
 *
 * Presa (`take()`): righe contatore create prima (fuori dalla transazione), poi per ogni posto `UPDATE … SET taken =
 * taken + q WHERE posto AND taken + q <= capienza`. Un deadlock residuo fa ripetere la presa (al massimo 3 volte). Se una riga non cambia, il posto non c'è più: nessuna risposta. Altrimenti si inserisce
 * la risposta (callback del chiamante) e le righe di `bookings`.
 *
 * - Con tabelle InnoDB (`PlacesTables::transactional()`) tutto sta in una transazione: un errore o un posto mancante
 *   fanno `ROLLBACK` e nulla resta scritto. L'`UPDATE` condizionato blocca la riga del contatore fino al `COMMIT`,
 *   quindi due invii contemporanei, anche in processi diversi e senza il blocco per form, non superano mai la capienza.
 * - Senza transazioni: stessa sequenza, e se qualcosa fallisce i contatori presi si riportano indietro
 *   (compensazione). Il singolo `UPDATE` condizionato resta atomico anche lì.
 * - I posti arrivano già ordinati per chiave (`Demand`): ordine di blocco fisso, nessun deadlock fra due prese.
 */
final class Ledger {

	/**
	 * Tentativi massimi di una presa interrotta da un deadlock.
	 *
	 * @var int
	 */
	private const MAX_ATTEMPTS = 3;

	/**
	 * Prende i posti e inserisce la risposta.
	 *
	 * @param int                              $form_id Id del form.
	 * @param array<int, array<string, mixed>> $slots   Posti (`Demand::from_entry()`), non vuoto.
	 * @param callable(): int                  $insert  Inserisce la risposta e ne restituisce l'id (0 = fallito).
	 * @return array{entry_id: int, full: array<string, mixed>|null, remaining: int}
	 *         `full` = primo posto che non c'è più (con `remaining` posti ancora liberi), `entry_id` 0 se nulla è salvato.
	 * @throws \Throwable Un errore dell'inserimento, dopo aver annullato la presa.
	 */
	public static function take( int $form_id, array $slots, callable $insert ): array {
		$transactional = PlacesTables::transactional();

		// Righe contatore create prima, fuori dalla transazione: dentro restano solo `UPDATE`, che bloccano la riga in
		// esclusiva e nell'ordine fisso dei posti. Con un `INSERT IGNORE` dentro la transazione due invii prendevano un
		// blocco condiviso sulla stessa riga e poi si aspettavano a vicenda (deadlock, prova del 2026-11-16).
		self::ensure_counters( $form_id, $slots );

		for ( $attempt = 1; ; $attempt++ ) {
			$result = self::attempt( $form_id, $slots, $insert, $transactional );

			// Un deadlock residuo annulla la transazione: si riprova, non si risponde "posti finiti".
			if ( empty( $result['deadlock'] ) ) {
				return $result;
			}

			if ( $attempt >= self::MAX_ATTEMPTS ) {
				Logger::warning( sprintf( 'The places of form #%d could not be taken after %d attempts because of database deadlocks.', $form_id, self::MAX_ATTEMPTS ) );
				unset( $result['deadlock'] );

				return $result;
			}

			usleep( wp_rand( 10000, 50000 ) );
		}
	}

	/**
	 * Un tentativo di presa.
	 *
	 * @param int                              $form_id       Id del form.
	 * @param array<int, array<string, mixed>> $slots         Posti.
	 * @param callable(): int                  $insert        Inserimento della risposta.
	 * @param bool                             $transactional Transazione o compensazione.
	 * @return array{entry_id: int, full: array<string, mixed>|null, remaining: int, deadlock?: bool}
	 * @throws \Throwable Un errore dell'inserimento, dopo aver annullato la presa.
	 */
	private static function attempt( int $form_id, array $slots, callable $insert, bool $transactional ): array {
		global $wpdb;

		$places = PlacesTables::table_name( PlacesTables::PLACES );
		$taken  = array();
		$result = array(
			'entry_id'  => 0,
			'full'      => null,
			'remaining' => 0,
		);

		if ( $transactional ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione della presa dei posti.
			$wpdb->query( 'START TRANSACTION' );
		}

		try {
			foreach ( $slots as $slot ) {
				if ( null === $slot['capacity'] ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- contatore dei posti, nome interno della tabella.
					$changed = $wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = taken + %d WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s", $slot['qty'], $form_id, $slot['field_id'], $slot['option_key'], $slot['day'] ) );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- presa condizionata, nome interno della tabella.
					$changed = $wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = taken + %d WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s AND taken + %d <= %d", $slot['qty'], $form_id, $slot['field_id'], $slot['option_key'], $slot['day'], $slot['qty'], $slot['capacity'] ) );
				}

				if ( false === $changed && $transactional && self::is_deadlock( (string) $wpdb->last_error ) ) {
					self::undo( true, $form_id, $taken );
					$result['deadlock'] = true;

					return $result;
				}

				if ( 1 !== $changed ) {
					$result['full']      = $slot;
					$result['remaining'] = false === $changed ? 0 : self::remaining( $form_id, $slot );
					self::undo( $transactional, $form_id, $taken );

					return $result;
				}

				$taken[] = $slot;
			}

			$entry_id = (int) $insert();

			if ( $entry_id <= 0 || ! self::insert_bookings( $entry_id, $form_id, $slots ) ) {
				self::undo( $transactional, $form_id, $taken );

				if ( $entry_id > 0 && ! $transactional ) {
					// Compensazione: la risposta senza le sue prenotazioni non deve restare.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compensazione di un inserimento fallito.
					$wpdb->delete( EntriesTable::table_name(), array( 'id' => $entry_id ), array( '%d' ) );
				}

				return $result;
			}

			if ( $transactional ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione della presa dei posti.
				$wpdb->query( 'COMMIT' );
			}

			$result['entry_id'] = $entry_id;

			return $result;
		} catch ( \Throwable $error ) {
			self::undo( $transactional, $form_id, $taken );

			throw $error;
		}
	}

	/**
	 * Cambia i posti di una risposta che resta salvata (`EntryWriter::update()`, BK-026, BK-M4e) e scrive i suoi dati
	 * nuovi, tutto insieme o niente.
	 *
	 * - Per ogni posto (vecchio o nuovo) conta la differenza fra la quantità nuova e quella in uso, e la applica
	 *   nell'ordine fisso dei posti: sale con lo stesso `UPDATE` condizionato della presa, scende con `GREATEST`. I posti
	 *   che la risposta tiene già contano come suoi: da 2 a 3 posti dello stesso turno ne serve uno solo libero.
	 * - Le righe di `bookings` della risposta si sostituiscono con quelle nuove; poi `$write` scrive i dati.
	 * - Con `$held` falso (risposta annullata, posti già rilasciati) nessun contatore cambia: le righe nuove nascono
	 *   rilasciate, e un ripristino riprenderà proprio quei posti.
	 * - Transazione con InnoDB, altrimenti compensazione (contatori, righe vecchie rimesse). Un deadlock fa ripetere.
	 *
	 * Il chiamante tiene il blocco per form, come `Entries\StatusActions`, così un annullamento o un ripristino non si
	 * intrecciano col cambio.
	 *
	 * @param int                              $form_id  Id del form.
	 * @param int                              $entry_id Id della risposta.
	 * @param array<int, array<string, mixed>> $slots    Posti nuovi (`Demand::from_entry()`), anche vuoto.
	 * @param bool                             $held     La risposta tiene i suoi posti (non annullata).
	 * @param callable(): bool                 $write    Scrive i dati nuovi della risposta.
	 * @return array{done: bool, full: array<string, mixed>|null, remaining: int} `full` = primo posto che non basta, con
	 *         `remaining` = posti che la risposta potrebbe avere (liberi più quelli che tiene già); nulla cambiato.
	 * @throws \Throwable Un errore della scrittura, dopo aver annullato il cambio.
	 */
	public static function change( int $form_id, int $entry_id, array $slots, bool $held, callable $write ): array {
		if ( ! PlacesTables::exists_cached() ) {
			return array(
				'done'      => (bool) $write(),
				'full'      => null,
				'remaining' => 0,
			);
		}

		$transactional = PlacesTables::transactional();

		if ( $held ) {
			self::ensure_counters( $form_id, $slots );
		}

		for ( $attempt = 1; ; $attempt++ ) {
			$result = self::attempt_change( $form_id, $entry_id, $slots, $held, $write, $transactional );

			if ( empty( $result['deadlock'] ) ) {
				return $result;
			}

			if ( $attempt >= self::MAX_ATTEMPTS ) {
				Logger::warning( sprintf( 'The places of entry #%d could not be changed after %d attempts because of database deadlocks.', $entry_id, self::MAX_ATTEMPTS ) );
				unset( $result['deadlock'] );

				return $result;
			}

			usleep( wp_rand( 10000, 50000 ) );
		}
	}

	/**
	 * Un tentativo di cambio dei posti.
	 *
	 * @param int                              $form_id       Id del form.
	 * @param int                              $entry_id      Id della risposta.
	 * @param array<int, array<string, mixed>> $slots         Posti nuovi.
	 * @param bool                             $held          La risposta tiene i suoi posti.
	 * @param callable(): bool                 $write         Scrittura dei dati.
	 * @param bool                             $transactional Transazione o compensazione.
	 * @return array{done: bool, full: array<string, mixed>|null, remaining: int, deadlock?: bool}
	 * @throws \Throwable Un errore della scrittura, dopo aver annullato il cambio.
	 */
	private static function attempt_change( int $form_id, int $entry_id, array $slots, bool $held, callable $write, bool $transactional ): array {
		global $wpdb;

		$places   = PlacesTables::table_name( PlacesTables::PLACES );
		$bookings = PlacesTables::table_name( PlacesTables::BOOKINGS );
		$result   = array(
			'done'      => false,
			'full'      => null,
			'remaining' => 0,
		);

		if ( $transactional ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione del cambio dei posti.
			$wpdb->query( 'START TRANSACTION' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- righe della risposta, nome interno della tabella.
		$old     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT form_id, field_id, option_key, day, qty, released_at FROM `{$bookings}` WHERE entry_id = %d ORDER BY id", $entry_id ) );
		$applied = array();
		$swapped = false;

		$undo = static function () use ( $transactional, $form_id, $entry_id, $bookings, $old, &$applied, &$swapped ): void {
			global $wpdb;

			if ( $transactional ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione del cambio dei posti.
				$wpdb->query( 'ROLLBACK' );

				return;
			}

			foreach ( $applied as $step ) {
				self::shift( $form_id, $step['slot'], -$step['delta'], null );
			}

			if ( $swapped ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compensazione delle righe della risposta.
				$wpdb->delete( $bookings, array( 'entry_id' => $entry_id ), array( '%d' ) );

				foreach ( $old as $row ) {
					self::insert_booking( $entry_id, (int) $row->form_id, (array) $row, null === $row->released_at ? null : (string) $row->released_at );
				}
			}
		};

		try {
			if ( $held ) {
				foreach ( self::deltas( $old, $slots ) as $step ) {
					$changed = self::shift( $form_id, $step['slot'], $step['delta'], $step['slot']['capacity'] );

					if ( false === $changed && $transactional && self::is_deadlock( (string) $wpdb->last_error ) ) {
						$undo();
						$result['deadlock'] = true;

						return $result;
					}

					if ( 1 !== $changed ) {
						$undo();
						$result['full']      = $step['slot'];
						$result['remaining'] = ( false === $changed ? 0 : self::remaining( $form_id, $step['slot'] ) ) + $step['held'];

						return $result;
					}

					$applied[] = $step;
				}
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- righe della risposta sostituite.
			$wpdb->delete( $bookings, array( 'entry_id' => $entry_id ), array( '%d' ) );
			$swapped  = true;
			$released = $held ? null : gmdate( 'Y-m-d H:i:s' );

			foreach ( $slots as $slot ) {
				if ( ! self::insert_booking( $entry_id, $form_id, $slot, $released ) ) {
					$undo();

					return $result;
				}
			}

			if ( ! $write() ) {
				$undo();

				return $result;
			}

			if ( $transactional ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione del cambio dei posti.
				$wpdb->query( 'COMMIT' );
			}

			$result['done'] = true;

			return $result;
		} catch ( \Throwable $error ) {
			$undo();

			throw $error;
		}
	}

	/**
	 * Differenze per posto fra le righe in uso e i posti nuovi, nell'ordine fisso dei posti, senza quelle a zero.
	 *
	 * @param array<int, object>               $old   Righe di `bookings` della risposta (anche rilasciate).
	 * @param array<int, array<string, mixed>> $slots Posti nuovi.
	 * @return array<int, array{slot: array<string, mixed>, delta: int, held: int}> `held` = quantità in uso.
	 */
	private static function deltas( array $old, array $slots ): array {
		$steps = array();

		foreach ( $old as $row ) {
			if ( null !== $row->released_at ) {
				continue;
			}

			$key = $row->field_id . '|' . $row->option_key . '|' . $row->day;

			if ( ! isset( $steps[ $key ] ) ) {
				$steps[ $key ] = array(
					'slot'  => array(
						'field_id'   => (string) $row->field_id,
						'option_key' => (string) $row->option_key,
						'day'        => (string) $row->day,
						'capacity'   => null,
					),
					'delta' => 0,
					'held'  => 0,
				);
			}

			$steps[ $key ]['delta'] -= (int) $row->qty;
			$steps[ $key ]['held']  += (int) $row->qty;
		}

		foreach ( $slots as $slot ) {
			$key = $slot['field_id'] . '|' . $slot['option_key'] . '|' . $slot['day'];
			$was = $steps[ $key ] ?? array(
				'delta' => 0,
				'held'  => 0,
			);

			$steps[ $key ] = array(
				'slot'  => $slot,
				'delta' => $was['delta'] + (int) $slot['qty'],
				'held'  => $was['held'],
			);
		}

		ksort( $steps, SORT_STRING );

		return array_values(
			array_filter(
				$steps,
				static function ( array $step ): bool {
					return 0 !== $step['delta'];
				}
			)
		);
	}

	/**
	 * Sposta un contatore: in su condizionato alla capienza (se c'è), in giù senza scendere sotto zero.
	 *
	 * @param int                  $form_id  Id del form.
	 * @param array<string, mixed> $slot     Posto.
	 * @param int                  $delta    Differenza (non zero).
	 * @param int|null             $capacity Capienza di oggi, `null` = senza limite.
	 * @return int|false Righe cambiate (1 = fatto), `false` per un errore del database.
	 */
	private static function shift( int $form_id, array $slot, int $delta, ?int $capacity ) {
		global $wpdb;

		$places = PlacesTables::table_name( PlacesTables::PLACES );

		if ( $delta < 0 ) {
			// Un contatore già a zero (ricalcolo in corso) non cambia, ma il rilascio è comunque riuscito.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- contatore dei posti, nome interno della tabella.
			$changed = $wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = GREATEST( CAST( taken AS SIGNED ) - %d, 0 ) WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s", -$delta, $form_id, $slot['field_id'], $slot['option_key'], $slot['day'] ) );

			return false === $changed ? false : 1;
		}

		if ( null === $capacity ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- contatore dei posti, nome interno della tabella.
			return $wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = taken + %d WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s", $delta, $form_id, $slot['field_id'], $slot['option_key'], $slot['day'] ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- presa condizionata, nome interno della tabella.
		return $wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = taken + %d WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s AND taken + %d <= %d", $delta, $form_id, $slot['field_id'], $slot['option_key'], $slot['day'], $delta, $capacity ) );
	}

	/**
	 * Crea le righe contatore che mancano (`taken` = 0), in autocommit.
	 *
	 * @param int                              $form_id Id del form.
	 * @param array<int, array<string, mixed>> $slots   Posti.
	 * @return void
	 */
	private static function ensure_counters( int $form_id, array $slots ): void {
		global $wpdb;

		$places = PlacesTables::table_name( PlacesTables::PLACES );

		foreach ( $slots as $slot ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- contatore dei posti, nome interno della tabella.
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$places}` ( form_id, field_id, option_key, day, taken ) VALUES ( %d, %s, %s, %s, 0 )", $form_id, $slot['field_id'], $slot['option_key'], $slot['day'] ) );
		}
	}

	/**
	 * @param string $error Ultimo errore del database.
	 * @return bool Vero per un deadlock o un'attesa di blocco scaduta (transazione da ripetere).
	 */
	private static function is_deadlock( string $error ): bool {
		return false !== stripos( $error, 'deadlock' ) || false !== stripos( $error, 'lock wait timeout' );
	}

	/**
	 * Rilascia i posti delle risposte eliminate (`logicoo_form_entries_deleted`): righe tolte, contatori giù.
	 *
	 * @param int[] $entry_ids Id delle risposte eliminate.
	 * @return void
	 */
	public static function release_entries( $entry_ids ): void {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', (array) $entry_ids ) ) );

		if ( array() === $ids || ! PlacesTables::exists_cached() ) {
			return;
		}

		$bookings     = PlacesTables::table_name( PlacesTables::BOOKINGS );
		$places       = PlacesTables::table_name( PlacesTables::PLACES );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- righe delle risposte eliminate, segnaposto creati sul posto.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT form_id, field_id, option_key, day, SUM( qty ) AS qty FROM `{$bookings}` WHERE entry_id IN ({$placeholders}) AND released_at IS NULL GROUP BY form_id, field_id, option_key, day", $ids ) );

		foreach ( $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- contatore dei posti, nome interno della tabella.
			$wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = GREATEST( CAST( taken AS SIGNED ) - %d, 0 ) WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s", (int) $row->qty, (int) $row->form_id, (string) $row->field_id, (string) $row->option_key, (string) $row->day ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- righe delle risposte eliminate, segnaposto creati sul posto.
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$bookings}` WHERE entry_id IN ({$placeholders})", $ids ) );
	}

	/**
	 * Posti ancora liberi di un posto (0 se pieno o sconosciuto).
	 *
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $slot    Posto.
	 * @return int
	 */
	public static function remaining( int $form_id, array $slot ): int {
		global $wpdb;

		if ( null === $slot['capacity'] ) {
			return PHP_INT_MAX;
		}

		$places = PlacesTables::table_name( PlacesTables::PLACES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- contatore dei posti, nome interno della tabella.
		$taken = (int) $wpdb->get_var( $wpdb->prepare( "SELECT taken FROM `{$places}` WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s", $form_id, $slot['field_id'], $slot['option_key'], $slot['day'] ) );

		return max( 0, (int) $slot['capacity'] - $taken );
	}

	/**
	 * @param int                              $entry_id Id della risposta.
	 * @param int                              $form_id  Id del form.
	 * @param array<int, array<string, mixed>> $slots    Posti.
	 * @return bool
	 */
	private static function insert_bookings( int $entry_id, int $form_id, array $slots ): bool {
		foreach ( $slots as $slot ) {
			if ( ! self::insert_booking( $entry_id, $form_id, $slot, null ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Una riga di `bookings`.
	 *
	 * @param int                  $entry_id Id della risposta.
	 * @param int                  $form_id  Id del form.
	 * @param array<string, mixed> $slot     Posto (`field_id`, `option_key`, `day`, `qty`).
	 * @param string|null          $released `released_at` (UTC), `null` = posto in uso.
	 * @return bool
	 */
	private static function insert_booking( int $entry_id, int $form_id, array $slot, ?string $released ): bool {
		global $wpdb;

		$row     = array(
			'entry_id'   => $entry_id,
			'form_id'    => $form_id,
			'field_id'   => (string) $slot['field_id'],
			'option_key' => (string) $slot['option_key'],
			'day'        => (string) $slot['day'],
			'qty'        => (int) $slot['qty'],
		);
		$formats = array( '%d', '%d', '%s', '%s', '%s', '%d' );

		if ( null !== $released ) {
			$row['released_at'] = $released;
			$formats[]          = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- righe delle prenotazioni.
		$inserted = $wpdb->insert( PlacesTables::table_name( PlacesTables::BOOKINGS ), $row, $formats );

		if ( 1 !== $inserted ) {
			Logger::error( sprintf( 'Could not save the booked places of entry #%d.', $entry_id ) );

			return false;
		}

		return true;
	}

	/**
	 * Annulla una presa: `ROLLBACK`, oppure (senza transazioni) contatori riportati indietro.
	 *
	 * @param bool                             $transactional Transazione aperta.
	 * @param int                              $form_id       Id del form.
	 * @param array<int, array<string, mixed>> $taken         Posti già presi.
	 * @return void
	 */
	private static function undo( bool $transactional, int $form_id, array $taken ): void {
		global $wpdb;

		if ( $transactional ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione della presa dei posti.
			$wpdb->query( 'ROLLBACK' );

			return;
		}

		$places = PlacesTables::table_name( PlacesTables::PLACES );

		foreach ( $taken as $slot ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- compensazione, nome interno della tabella.
			$wpdb->query( $wpdb->prepare( "UPDATE `{$places}` SET taken = GREATEST( CAST( taken AS SIGNED ) - %d, 0 ) WHERE form_id = %d AND field_id = %s AND option_key = %s AND day = %s", $slot['qty'], $form_id, $slot['field_id'], $slot['option_key'], $slot['day'] ) );
		}
	}
}
