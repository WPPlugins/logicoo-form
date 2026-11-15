<?php
/**
 * API pubblica dei dati degli addon legati alle risposte (QC-014).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;
use LogicooForm\Database\EntryMetaTable;

/**
 * Dati di un addon per una risposta, cercabili per valore senza leggere `entry_data` (docs/ARCHITECTURE.md §34.2).
 * **API stabile dal core 1.4.0** (`ecosystem/CONTRATTO-ADDON.md` §1.1).
 *
 * - `addon` è lo slug dell'addon (`/^[a-z0-9-]{1,64}$/`), `key` una chiave `/^[a-z0-9_:.-]{1,64}$/`.
 * - Un valore è una stringa (un numero si salva come stringa con il punto decimale) di al massimo 64 KB: una
 *   struttura si codifica in JSON a cura dell'addon.
 * - Le righe di una risposta si cancellano con la risposta, in ogni percorso (manuale, in blocco, Autoclean, privacy,
 *   eliminazione del form), prima dell'azione `logicoo_form_entries_deleted`.
 * - Nessun dato che il gestore non veda già: la tabella non compare in esportazioni o pagine del core.
 */
final class EntryMeta {

	/**
	 * Vero dentro `update()`: l'indice di ricerca si aggiorna una volta sola, alla fine.
	 *
	 * @var bool
	 */
	private static $quiet = false;

	/**
	 * Dimensione massima di un valore, in byte.
	 *
	 * @var int
	 */
	public const MAX_VALUE_BYTES = 65535;

	/**
	 * Numero massimo di righe restituite da una ricerca o da un conteggio per valore.
	 *
	 * @var int
	 */
	public const MAX_RESULTS = 500;

	/**
	 * Confronti ammessi in `entry_ids_where()`; quelli d'ordine confrontano i valori come numeri.
	 *
	 * @var string[]
	 */
	private const COMPARES = array( '=', '!=', '>', '>=', '<', '<=' );

	/**
	 * Form di ogni risposta già letta in questa richiesta.
	 *
	 * @var array<int, int>
	 */
	private static array $form_of = array();

	/**
	 * Aggiunge una riga (più righe con la stessa chiave sono ammesse).
	 *
	 * @param int              $entry_id Id della risposta.
	 * @param string           $addon    Slug dell'addon.
	 * @param string           $key      Chiave.
	 * @param string|int|float $value    Valore.
	 * @return bool `false` se la risposta non esiste, i nomi o il valore non sono validi, o la scrittura fallisce.
	 */
	public static function add( int $entry_id, string $addon, string $key, $value ): bool {
		$value   = self::value( $value );
		$form_id = self::form_id( $entry_id );

		if ( null === $value || 0 === $form_id || ! self::valid_names( $addon, $key ) ) {
			return false;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- scrittura sulla tabella custom del plugin: nessuna API WordPress equivalente.
		$inserted = false !== $wpdb->insert(
			EntryMetaTable::table_name(),
			array(
				'entry_id'   => $entry_id,
				'form_id'    => $form_id,
				'addon'      => $addon,
				'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- colonna della tabella del plugin, non `wp_postmeta`.
				'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- vedi sopra.
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);

		if ( $inserted && ! self::$quiet ) {
			SearchIndexer::meta_changed( $entry_id, $addon, $key );
		}

		return $inserted;
	}

	/**
	 * Sostituisce tutte le righe di una chiave con un solo valore.
	 *
	 * @param int              $entry_id Id della risposta.
	 * @param string           $addon    Slug dell'addon.
	 * @param string           $key      Chiave.
	 * @param string|int|float $value    Valore.
	 * @return bool
	 */
	public static function update( int $entry_id, string $addon, string $key, $value ): bool {
		if ( null === self::value( $value ) || 0 === self::form_id( $entry_id ) || ! self::valid_names( $addon, $key ) ) {
			return false;
		}

		// Un solo aggiornamento dell'indice di ricerca per la coppia cancellazione e inserimento.
		self::$quiet = true;
		self::delete( $entry_id, $addon, $key );
		$added       = self::add( $entry_id, $addon, $key, $value );
		self::$quiet = false;

		if ( $added ) {
			SearchIndexer::meta_changed( $entry_id, $addon, $key );
		}

		return $added;
	}

	/**
	 * Primo valore di una chiave.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $addon    Slug dell'addon.
	 * @param string $key      Chiave.
	 * @return string|null `null` se assente.
	 */
	public static function get( int $entry_id, string $addon, string $key ): ?string {
		if ( $entry_id <= 0 || ! self::valid_names( $addon, $key ) ) {
			return null;
		}

		global $wpdb;

		$table = EntryMetaTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella (costante interna) è interpolato; lettura della tabella del plugin, sempre aggiornata.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM `{$table}` WHERE entry_id = %d AND addon = %s AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", $entry_id, $addon, $key ) );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Tutte le righe di un addon per una risposta.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $addon    Slug dell'addon.
	 * @return array<string, string[]> Chiave => valori, nell'ordine di scrittura.
	 */
	public static function get_all( int $entry_id, string $addon ): array {
		if ( $entry_id <= 0 || ! self::valid_names( $addon, 'x' ) ) {
			return array();
		}

		global $wpdb;

		$table = EntryMetaTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi `get()`.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM `{$table}` WHERE entry_id = %d AND addon = %s ORDER BY meta_id ASC", $entry_id, $addon ) );
		$all  = array();

		foreach ( $rows as $row ) {
			$all[ (string) $row->meta_key ][] = (string) $row->meta_value;
		}

		return $all;
	}

	/**
	 * Cancella le righe di un addon per una risposta: tutte, o solo quelle di una chiave.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $addon    Slug dell'addon.
	 * @param string $key      Chiave; vuota = tutte le chiavi dell'addon.
	 * @return int Righe cancellate.
	 */
	public static function delete( int $entry_id, string $addon, string $key = '' ): int {
		if ( $entry_id <= 0 || ! self::valid_names( $addon, '' === $key ? 'x' : $key ) ) {
			return 0;
		}

		global $wpdb;

		$where = array(
			'entry_id' => $entry_id,
			'addon'    => $addon,
		);

		if ( '' !== $key ) {
			$where['meta_key'] = $key; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- colonna della tabella del plugin, non `wp_postmeta`.
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella custom del plugin.
		$deleted = $wpdb->delete( EntryMetaTable::table_name(), $where );
		$deleted = is_int( $deleted ) ? $deleted : 0;

		if ( $deleted > 0 && ! self::$quiet ) {
			SearchIndexer::meta_changed( $entry_id, $addon, $key );
		}

		return $deleted;
	}

	/**
	 * Risposte di un form con un valore che soddisfa il confronto, dalla più recente.
	 *
	 * @param int    $form_id Id del form.
	 * @param string $addon   Slug dell'addon.
	 * @param string $key     Chiave.
	 * @param string $value   Valore di confronto.
	 * @param string $compare Uno fra `=`, `!=`, `>`, `>=`, `<`, `<=` (gli ultimi quattro confrontano numeri).
	 * @param int    $limit   Massimo di id (fino a `MAX_RESULTS`).
	 * @param int    $offset  Id da saltare.
	 * @return int[]
	 */
	public static function entry_ids_where( int $form_id, string $addon, string $key, string $value, string $compare = '=', int $limit = 100, int $offset = 0 ): array {
		if ( $form_id <= 0 || ! self::valid_names( $addon, $key ) || ! in_array( $compare, self::COMPARES, true ) ) {
			return array();
		}

		global $wpdb;

		$table  = EntryMetaTable::table_name();
		$limit  = max( 1, min( self::MAX_RESULTS, $limit ) );
		$offset = max( 0, $offset );
		$number = (float) $value;

		/*
		 * Una sola query fissa con i sei confronti: quello voluto lo sceglie il parametro `$compare` (già in
		 * `COMPARES`), così nessun frammento SQL viene interpolato oltre al nome della tabella (Plugin Check,
		 * `UnescapedDBParameter`). I quattro confronti numerici leggono il valore come numero.
		 */
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi `get()`; solo il nome della tabella è interpolato.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT entry_id FROM `{$table}` WHERE form_id = %d AND addon = %s AND meta_key = %s AND ( ( %s = '=' AND meta_value = %s ) OR ( %s = '!=' AND meta_value != %s ) OR ( %s = '>' AND CAST(meta_value AS DECIMAL(20,4)) > %f ) OR ( %s = '>=' AND CAST(meta_value AS DECIMAL(20,4)) >= %f ) OR ( %s = '<' AND CAST(meta_value AS DECIMAL(20,4)) < %f ) OR ( %s = '<=' AND CAST(meta_value AS DECIMAL(20,4)) <= %f ) ) ORDER BY entry_id DESC LIMIT %d OFFSET %d", $form_id, $addon, $key, $compare, $value, $compare, $value, $compare, $number, $compare, $number, $compare, $number, $compare, $number, $limit, $offset ) );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Numero di risposte per valore di una chiave in un form (i valori più frequenti, fino a `MAX_RESULTS`).
	 *
	 * @param int    $form_id Id del form.
	 * @param string $addon   Slug dell'addon.
	 * @param string $key     Chiave.
	 * @return array<string, int> Valore => numero di risposte.
	 */
	public static function count_by_value( int $form_id, string $addon, string $key ): array {
		if ( $form_id <= 0 || ! self::valid_names( $addon, $key ) ) {
			return array();
		}

		global $wpdb;

		$table = EntryMetaTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi `get()`; un riepilogo si mette in cache a cura dell'addon.
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_value, COUNT(DISTINCT entry_id) AS total FROM `{$table}` WHERE form_id = %d AND addon = %s AND meta_key = %s GROUP BY meta_value ORDER BY total DESC LIMIT %d", $form_id, $addon, $key, self::MAX_RESULTS ) );
		$counts = array();

		foreach ( $rows as $row ) {
			$counts[ (string) $row->meta_value ] = (int) $row->total;
		}

		return $counts;
	}

	/**
	 * Media numerica dei valori di una chiave in un form.
	 *
	 * @param int    $form_id Id del form.
	 * @param string $addon   Slug dell'addon.
	 * @param string $key     Chiave.
	 * @return float|null `null` senza righe.
	 */
	public static function average( int $form_id, string $addon, string $key ): ?float {
		if ( $form_id <= 0 || ! self::valid_names( $addon, $key ) ) {
			return null;
		}

		global $wpdb;

		$table = EntryMetaTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi `count_by_value()`.
		$average = $wpdb->get_var( $wpdb->prepare( "SELECT AVG(CAST(meta_value AS DECIMAL(20,4))) FROM `{$table}` WHERE form_id = %d AND addon = %s AND meta_key = %s", $form_id, $addon, $key ) );

		return null === $average ? null : (float) $average;
	}

	/**
	 * Cancella le righe di risposte appena eliminate. Interno: lo chiama `Database\EntryRepository`.
	 *
	 * @internal
	 * @param int[] $entry_ids Id delle risposte.
	 * @return void
	 */
	public static function delete_for_entries( array $entry_ids ): void {
		$entry_ids = array_values( array_filter( array_map( 'intval', $entry_ids ) ) );

		foreach ( $entry_ids as $entry_id ) {
			unset( self::$form_of[ $entry_id ] );
		}

		if ( array() === $entry_ids || ! EntryMetaTable::exists() ) {
			return;
		}

		global $wpdb;

		$table        = EntryMetaTable::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $entry_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- solo il nome tabella è interpolato; {$placeholders} è una sequenza di %d, uno per id intero.
		$sql = $wpdb->prepare( "DELETE FROM `{$table}` WHERE entry_id IN ({$placeholders})", $entry_ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql è il risultato di prepare() qui sopra.
		$wpdb->query( $sql );
	}

	/**
	 * @param string $addon Slug dell'addon.
	 * @param string $key   Chiave.
	 * @return bool
	 */
	/**
	 * Coppia `addon`/`key` valida per questa tabella (usata dalle dichiarazioni della ricerca, ES-014).
	 *
	 * @param string $addon Slug dell'addon.
	 * @param string $key   Chiave.
	 * @return bool
	 */
	public static function is_valid_pair( string $addon, string $key ): bool {
		return self::valid_names( $addon, $key );
	}

	/**
	 * @param string $addon Slug dell'addon.
	 * @param string $key   Chiave.
	 * @return bool
	 */
	private static function valid_names( string $addon, string $key ): bool {
		return 1 === preg_match( '/^[a-z0-9-]{1,64}$/', $addon ) && 1 === preg_match( '/^[a-z0-9_:.-]{1,64}$/', $key );
	}

	/**
	 * @param mixed $value Valore grezzo.
	 * @return string|null `null` se non è uno scalare ammesso o supera il limite.
	 */
	private static function value( $value ): ?string {
		if ( is_float( $value ) ) {
			if ( ! is_finite( $value ) ) {
				return null;
			}

			$value = rtrim( rtrim( sprintf( '%.4F', $value ), '0' ), '.' );
		}

		if ( is_int( $value ) ) {
			$value = (string) $value;
		}

		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_VALUE_BYTES || wp_check_invalid_utf8( $value ) !== $value ) {
			return null;
		}

		return $value;
	}

	/**
	 * @param int $entry_id Id della risposta.
	 * @return int Id del form, 0 se la risposta non esiste.
	 */
	private static function form_id( int $entry_id ): int {
		if ( $entry_id <= 0 ) {
			return 0;
		}

		if ( ! isset( self::$form_of[ $entry_id ] ) ) {
			global $wpdb;

			$table = EntriesTable::table_name();

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella è interpolato; lettura puntuale della tabella del plugin.
			$form_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT form_id FROM `{$table}` WHERE id = %d", $entry_id ) );

			if ( 0 === $form_id ) {
				return 0;
			}

			self::$form_of[ $entry_id ] = $form_id;
		}

		return self::$form_of[ $entry_id ];
	}
}
