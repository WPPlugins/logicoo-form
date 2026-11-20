<?php
/**
 * Date ISO degli intervalli di date di una risposta (BK-008).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Plugin;
use LogicooForm\Validation\Rules\DateCalendarRules;

/**
 * Salva con la risposta le due date ISO di ogni intervallo di date (campo Data con "start date and end date"), così
 * segnaposto, CSV, `.ics` e chi legge una risposta più tardi non dipendono dal formato attuale del campo: il valore
 * salvato è nel formato del momento dell'invio, e il gestore può cambiarlo dopo (docs/ARCHITECTURE.md §56.2).
 *
 * - Una sola riga di `EntryMeta` (addon del core, chiave `_date_ranges`): JSON `{ "<chiave>": "aaaa-mm-gg/aaaa-mm-gg" }`
 *   (intervallo ISO 8601). Chiave = id del campo, oppure `{id del figlio}__{n}` per la riga n (da 1) di un gruppo,
 *   come `_accessory`. Gli id dei campi ammettono maiuscole e 64 caratteri, che un nome di chiave non contiene.
 * - Scritta dopo ogni salvataggio (invio, risposta creata o aggiornata da un addon), prima delle notifiche e del PDF;
 *   si cancella con la risposta, in ogni percorso, come tutta `EntryMeta`.
 * - Lettura con ripiego: una risposta salvata senza la riga (prima della 1.8.0, o con `disable_storage`) usa il valore
 *   letto con il formato attuale del campo.
 */
final class DateRanges {

	/**
	 * "Addon" della riga di `EntryMeta`.
	 *
	 * @var string
	 */
	private const OWNER = 'logicoo-form';

	/**
	 * Chiave della riga di `EntryMeta`.
	 *
	 * @var string
	 */
	public const META_KEY = '_date_ranges';

	/**
	 * Aggancia la scrittura ai salvataggi, prima di PDF (5) e notifiche (10).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'logicoo_form_after_submission', array( self::class, 'on_saved' ), 1, 3 );
		add_action( 'logicoo_form_entry_created', array( self::class, 'on_saved' ), 1, 3 );
		add_action( 'logicoo_form_entry_updated', array( self::class, 'on_updated' ), 1, 2 );
	}

	/**
	 * Dopo un invio o una risposta creata da un addon.
	 *
	 * @param int                  $entry_id   Id della risposta (0 con `disable_storage`: nulla da salvare).
	 * @param int                  $form_id    Id del form.
	 * @param array<string, mixed> $entry_data Dati salvati.
	 * @return void
	 */
	public static function on_saved( $entry_id, $form_id, $entry_data ): void {
		if ( (int) $entry_id > 0 && is_array( $entry_data ) ) {
			self::store( (int) $entry_id, (int) $form_id, $entry_data );
		}
	}

	/**
	 * Dopo l'aggiornamento di una risposta: i dati si rileggono, perché l'azione passa solo gli id cambiati.
	 *
	 * @param int $entry_id Id della risposta.
	 * @param int $form_id  Id del form.
	 * @return void
	 */
	public static function on_updated( $entry_id, $form_id ): void {
		$row = Plugin::instance()->container()->get( 'entries.repository' )->find( (int) $entry_id );

		if ( null === $row ) {
			return;
		}

		$entry_data = json_decode( (string) $row->entry_data, true );

		if ( is_array( $entry_data ) ) {
			self::store( (int) $entry_id, (int) $form_id, $entry_data );
		}
	}

	/**
	 * Calcola e salva le date ISO degli intervalli; toglie la riga se la risposta non ne ha.
	 *
	 * @param int                  $entry_id   Id della risposta.
	 * @param int                  $form_id    Id del form.
	 * @param array<string, mixed> $entry_data Dati salvati.
	 * @return void
	 */
	public static function store( int $entry_id, int $form_id, array $entry_data ): void {
		/** @var FormRepository $forms */
		$forms  = Plugin::instance()->container()->get( 'form.repository' );
		$fields = $forms->fields_by_id( $form_id );

		// Form senza intervalli (quasi tutti): nessuna query in più a ogni invio.
		if ( ! self::has_range_field( $fields ) ) {
			return;
		}

		$ranges = self::collect( $fields, $entry_data );

		if ( array() === $ranges ) {
			EntryMeta::delete( $entry_id, self::OWNER, self::META_KEY );
			return;
		}

		$json = wp_json_encode( $ranges );

		if ( is_string( $json ) && EntryMeta::get( $entry_id, self::OWNER, self::META_KEY ) !== $json ) {
			EntryMeta::update( $entry_id, self::OWNER, self::META_KEY, $json );
		}
	}

	/**
	 * Date ISO degli intervalli presenti nei dati, per chiave (campo o `{figlio}__{n}`).
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi del form (`FormRepository::fields_by_id()`).
	 * @param array<string, mixed>                $entry_data   Dati salvati.
	 * @return array<string, string> Chiave → `aaaa-mm-gg/aaaa-mm-gg`.
	 */
	public static function collect( array $fields_by_id, array $entry_data ): array {
		$ranges = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			$field_id = (string) $field_id;
			$type     = (string) ( $field['type'] ?? '' );

			if ( self::is_range_field( $field ) && isset( $entry_data[ $field_id ] ) && is_string( $entry_data[ $field_id ] ) ) {
				$iso = self::to_interval( $entry_data[ $field_id ], $field );

				if ( '' !== $iso ) {
					$ranges[ $field_id ] = $iso;
				}

				continue;
			}

			if ( RepeaterField::TYPE !== $type || ! isset( $entry_data[ $field_id ] ) || ! is_array( $entry_data[ $field_id ] ) ) {
				continue;
			}

			$children = array_filter( RepeaterExpander::children( $field ), array( self::class, 'is_range_field' ) );

			foreach ( array_values( $entry_data[ $field_id ] ) as $index => $row ) {
				foreach ( is_array( $row ) ? $children : array() as $child ) {
					$child_id = (string) $child['id'];
					$iso      = isset( $row[ $child_id ] ) && is_string( $row[ $child_id ] ) ? self::to_interval( $row[ $child_id ], $child ) : '';

					if ( '' !== $iso ) {
						$ranges[ $child_id . '__' . ( $index + 1 ) ] = $iso;
					}
				}
			}
		}

		return $ranges;
	}

	/**
	 * Date ISO di un intervallo di una risposta: quelle salvate, altrimenti ricavate dal valore con il formato attuale.
	 *
	 * @param array<string, string> $stored Date salvate della risposta (`for_entry()`).
	 * @param string                $key    Id del campo, o `{figlio}__{n}` in un gruppo.
	 * @param string                $value  Valore salvato del campo.
	 * @param array<string, mixed>  $field  Configurazione del campo.
	 * @return array{start: string, end: string}|null
	 */
	public static function resolve( array $stored, string $key, string $value, array $field ): ?array {
		if ( isset( $stored[ $key ] ) && 1 === preg_match( '/^(\d{4}-\d{2}-\d{2})\/(\d{4}-\d{2}-\d{2})$/', $stored[ $key ], $match ) ) {
			return array(
				'start' => $match[1],
				'end'   => $match[2],
			);
		}

		return DateCalendarRules::range_iso( $value, $field );
	}

	/**
	 * Date salvate di una risposta.
	 *
	 * @param int $entry_id Id della risposta (0 = nessuna).
	 * @return array<string, string> Chiave → `aaaa-mm-gg/aaaa-mm-gg`.
	 */
	public static function for_entry( int $entry_id ): array {
		$json   = $entry_id > 0 ? EntryMeta::get( $entry_id, self::OWNER, self::META_KEY ) : null;
		$ranges = null === $json ? null : json_decode( $json, true );

		return is_array( $ranges ) ? array_filter( array_map( 'strval', $ranges ) ) : array();
	}

	/**
	 * @param array<string, array<string, mixed>> $fields_by_id Campi del form.
	 * @return bool Vero se un campo, anche dentro un gruppo, è un intervallo di date.
	 */
	public static function has_range_field( array $fields_by_id ): bool {
		foreach ( $fields_by_id as $field ) {
			if ( self::is_range_field( $field ) || ( RepeaterField::TYPE === ( $field['type'] ?? '' ) && array() !== array_filter( RepeaterExpander::children( $field ), array( self::class, 'is_range_field' ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param mixed $field Configurazione di un campo.
	 * @return bool
	 */
	public static function is_range_field( $field ): bool {
		return is_array( $field ) && 'datemanual' === ( $field['type'] ?? '' ) && DateCalendarRules::is_range( $field );
	}

	/**
	 * @param string               $value Valore salvato.
	 * @param array<string, mixed> $field Campo.
	 * @return string `aaaa-mm-gg/aaaa-mm-gg`, vuoto se il valore non è un intervallo valido.
	 */
	private static function to_interval( string $value, array $field ): string {
		$dates = DateCalendarRules::range_iso( $value, $field );

		return null === $dates ? '' : $dates['start'] . '/' . $dates['end'];
	}
}
