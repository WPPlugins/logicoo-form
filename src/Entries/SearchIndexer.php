<?php
/**
 * Aggiornamento dell'indice di ricerca delle risposte (traccia ES).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;
use LogicooForm\Database\EntrySearchTable;
use LogicooForm\Logging\Logger;

/**
 * Scrive, cancella e ricostruisce le righe di `EntrySearchTable` (docs/ARCHITECTURE.md §53.2, §53.4).
 *
 * Un errore dell'indice viene scritto nel registro e non blocca mai il salvataggio della risposta. Le risposte senza
 * riga (salvate prima della 1.7.0) o con `stale = 1` le riprende il recupero, a lotti: con l'evento cron
 * `HOOK` e con un lotto sincrono quando si cerca (M3).
 */
final class SearchIndexer {

	/**
	 * Evento cron singolo del recupero.
	 */
	public const HOOK = 'logicoo_form_search_index_backfill';

	/**
	 * Opzione con la firma delle dichiarazioni e della versione dell'indice.
	 */
	public const SIGNATURE_OPTION = 'logicoo_form_search_index_signature';

	/**
	 * Versione della costruzione del testo: cambiarla fa ricostruire l'indice.
	 */
	public const INDEX_VERSION = '2';

	/**
	 * Risposte per lotto del recupero.
	 */
	public const BATCH_SIZE = 200;

	/**
	 * Voci `EntryMeta` dichiarabili al massimo (ES-014).
	 */
	public const MAX_DECLARATIONS = 20;

	/**
	 * Secondi massimi di un giro del recupero.
	 */
	private const TIME_LIMIT = 20;

	/**
	 * Esistenza della tabella, letta una volta per richiesta.
	 *
	 * @var bool|null
	 */
	private static $table_ready = null;

	/**
	 * Aggancia l'evento del recupero.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run_backfill' ) );
		// BK-036 — lo stato fa parte del testo delle risposte dei form che tengono gli stati.
		add_action( 'logicoo_form_entry_status_changed', array( self::class, 'status_changed' ), 20, 2 );

		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'form_meta_changed' ), 10, 3 );
		}
	}

	/**
	 * Stato di una risposta cambiato: riga riscritta se il form tiene gli stati.
	 *
	 * @param int $entry_id Id della risposta.
	 * @param int $form_id  Id del form.
	 * @return void
	 */
	public static function status_changed( $entry_id, $form_id ): void {
		if ( StatusActions::tracking( (int) $form_id ) ) {
			self::refresh( (int) $entry_id );
		}
	}

	/**
	 * "Track the status of entries" acceso o spento: righe del form da riscrivere (con o senza lo stato).
	 *
	 * @param int|int[] $meta_id   Id del meta (non usato).
	 * @param int       $object_id Id del post.
	 * @param string    $meta_key  Chiave.
	 * @return void
	 */
	public static function form_meta_changed( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );

		if ( \LogicooForm\Form\FormMetaSchema::meta_key( 'track_status' ) !== $meta_key || ! self::table_ready() ) {
			return;
		}

		global $wpdb;

		$table = EntrySearchTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella del plugin, nome interno.
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET stale = 1 WHERE form_id = %d", (int) $object_id ) );
		SearchText::forget_tracking();
		self::schedule_backfill();
	}

	/**
	 * Voci `EntryMeta` che gli addon dichiarano cercabili (ES-014), validate.
	 *
	 * @return array<int, array{addon: string, key: string, label: string}>
	 */
	public static function declarations(): array {
		/**
		 * Dati salvati da un addon per una risposta (righe `EntryMeta`) che la ricerca nelle Risposte deve includere.
		 *
		 * Solo dati che chi gestisce le risposte può già vedere: mai token, chiavi o altri valori interni. Al massimo
		 * 20 voci; `addon` e `key` con le stesse regole di `EntryMeta`.
		 *
		 * @since 1.7.0
		 *
		 * @param array<int, array{addon: string, key: string, label: string}> $items Voci (vuoto).
		 */
		$raw   = apply_filters( 'logicoo_form_entries_search_meta', array() );
		$items = array();
		$seen  = array();

		foreach ( is_array( $raw ) ? $raw : array() as $item ) {
			if ( count( $items ) >= self::MAX_DECLARATIONS ) {
				break;
			}

			if ( ! is_array( $item ) || ! is_string( $item['addon'] ?? null ) || ! is_string( $item['key'] ?? null ) || ! EntryMeta::is_valid_pair( $item['addon'], $item['key'] ) ) {
				continue;
			}

			$id = $item['addon'] . '|' . $item['key'];

			if ( isset( $seen[ $id ] ) ) {
				continue;
			}

			$seen[ $id ] = true;
			$items[]     = array(
				'addon' => $item['addon'],
				'key'   => $item['key'],
				'label' => is_string( $item['label'] ?? null ) ? sanitize_text_field( $item['label'] ) : '',
			);
		}

		return $items;
	}

	/**
	 * Indica se una coppia (o, con `$key` vuota, un addon) ha voci dichiarate.
	 *
	 * @param string $addon Addon.
	 * @param string $key   Chiave, vuota = qualsiasi.
	 * @return bool
	 */
	public static function is_declared( string $addon, string $key = '' ): bool {
		foreach ( self::declarations() as $item ) {
			if ( $item['addon'] === $addon && ( '' === $key || $item['key'] === $key ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Riscrive la riga di una risposta.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return bool Falso se la risposta non c'è o la scrittura non è riuscita.
	 */
	public static function refresh( int $entry_id ): bool {
		if ( $entry_id <= 0 || ! self::table_ready() ) {
			return false;
		}

		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella del plugin, nome interno; lettura fresca della risposta appena scritta.
		$entry = $wpdb->get_row( $wpdb->prepare( "SELECT id, form_id, entry_data FROM `{$table}` WHERE id = %d", $entry_id ) );

		if ( ! is_object( $entry ) ) {
			return false;
		}

		$cache = array();

		return self::write( $entry, $cache, self::declarations() );
	}

	/**
	 * Aggiorna l'indice dopo una scrittura `EntryMeta`, solo se la voce è dichiarata.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $addon    Addon.
	 * @param string $key      Chiave, vuota = tutte quelle dell'addon.
	 * @return void
	 */
	public static function meta_changed( int $entry_id, string $addon, string $key ): void {
		if ( self::is_declared( $addon, $key ) ) {
			self::refresh( $entry_id );
		}
	}

	/**
	 * Cancella le righe delle risposte eliminate.
	 *
	 * @param int[] $entry_ids Id.
	 * @return void
	 */
	public static function delete_for_entries( array $entry_ids ): void {
		$entry_ids = array_values( array_filter( array_map( 'intval', $entry_ids ) ) );

		if ( array() === $entry_ids || ! self::table_ready() ) {
			return;
		}

		global $wpdb;

		$table        = EntrySearchTable::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $entry_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella del plugin; {$placeholders} è una sequenza di %d, uno per id intero.
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE entry_id IN ({$placeholders})", $entry_ids ) );
	}

	/**
	 * Risposte senza riga o da ricostruire.
	 *
	 * @return int
	 */
	public static function pending_count(): int {
		if ( ! self::table_ready() ) {
			return 0;
		}

		global $wpdb;

		$entries = EntriesTable::table_name();
		$search  = EntrySearchTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabelle del plugin, nomi interni, nessun valore esterno; il conteggio deve essere aggiornato.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$entries}` e LEFT JOIN `{$search}` s ON s.entry_id = e.id WHERE s.entry_id IS NULL OR s.stale = 1" );
	}

	/**
	 * Indicizza un lotto di risposte senza riga o da ricostruire, dalle più recenti.
	 *
	 * @param int $limit   Risposte al massimo.
	 * @param int $seconds Tempo massimo.
	 * @return int Risposte indicizzate.
	 */
	public static function backfill( int $limit = self::BATCH_SIZE, int $seconds = self::TIME_LIMIT ): int {
		if ( $limit <= 0 || ! self::table_ready() ) {
			return 0;
		}

		global $wpdb;

		$entries = EntriesTable::table_name();
		$search  = EntrySearchTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabelle del plugin, nomi interni; lettura a lotti.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT e.id, e.form_id, e.entry_data FROM `{$entries}` e LEFT JOIN `{$search}` s ON s.entry_id = e.id WHERE s.entry_id IS NULL OR s.stale = 1 ORDER BY e.id DESC LIMIT %d", $limit ) );

		$started  = microtime( true );
		$cache    = array();
		$declared = self::declarations();
		$done     = 0;

		foreach ( $rows as $row ) {
			if ( self::write( $row, $cache, $declared ) ) {
				++$done;
			}

			if ( microtime( true ) - $started > $seconds ) {
				break;
			}
		}

		return $done;
	}

	/**
	 * Evento cron: un giro di recupero, poi di nuovo finché resta lavoro.
	 *
	 * @return void
	 */
	public static function run_backfill(): void {
		$started = microtime( true );

		do {
			$done = self::backfill( self::BATCH_SIZE, (int) max( 1, self::TIME_LIMIT - ( microtime( true ) - $started ) ) );
		} while ( $done > 0 && microtime( true ) - $started < self::TIME_LIMIT );

		if ( self::pending_count() > 0 ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Programma il recupero, se non è già in coda.
	 *
	 * @return void
	 */
	public static function schedule_backfill(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * Firma attuale: versione dell'indice e dichiarazioni ordinate.
	 *
	 * @return string
	 */
	public static function signature(): string {
		$pairs = array_map(
			static function ( array $item ): string {
				return $item['addon'] . '|' . $item['key'];
			},
			self::declarations()
		);
		sort( $pairs );

		return md5( self::INDEX_VERSION . '#' . implode( ',', $pairs ) );
	}

	/**
	 * Se la firma è cambiata (addon nuovo o aggiornato, costruzione del testo diversa), segna l'indice da ricostruire.
	 *
	 * @return bool Vero se la firma è cambiata.
	 */
	public static function check_signature(): bool {
		$signature = self::signature();

		if ( get_option( self::SIGNATURE_OPTION ) === $signature ) {
			return false;
		}

		if ( self::table_ready() ) {
			global $wpdb;

			$table = EntrySearchTable::table_name();

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella del plugin, nome interno, nessun valore esterno.
			$wpdb->query( "UPDATE `{$table}` SET stale = 1" );
		}

		update_option( self::SIGNATURE_OPTION, $signature, true );
		self::schedule_backfill();

		return true;
	}

	/**
	 * Dimentica l'esistenza della tabella letta in questa richiesta (test, disinstallazione).
	 *
	 * @return void
	 */
	public static function reset_cache(): void {
		self::$table_ready = null;
	}

	/**
	 * Scrive la riga di una risposta.
	 *
	 * @param object                                                       $entry    Riga con `id`, `form_id`, `entry_data`.
	 * @param array<int, array<string, mixed>>                             $cache    Mappe dei campi per form.
	 * @param array<int, array{addon: string, key: string, label: string}> $declared Voci dichiarate.
	 * @return bool
	 */
	private static function write( object $entry, array &$cache, array $declared ): bool {
		global $wpdb;

		try {
			$text = SearchText::for_entry( $entry, $cache, $declared );
		} catch ( \Throwable $error ) {
			Logger::error( sprintf( 'Search index: entry #%d could not be indexed (%s).', (int) $entry->id, get_class( $error ) ) );

			// Mai lasciare il testo di prima (dopo un'anonimizzazione conterrebbe i dati tolti): riga vuota e non
			// `stale`, così il recupero non ci riprova all'infinito; la prossima scrittura della risposta la rifà.
			self::clear_row( $entry );

			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella del plugin: nessuna API WordPress equivalente, e una scrittura non si mette in cache.
		$written = $wpdb->replace(
			EntrySearchTable::table_name(),
			array(
				'entry_id'    => (int) $entry->id,
				'form_id'     => (int) $entry->form_id,
				'search_text' => $text,
				'stale'       => 0,
			),
			array( '%d', '%d', '%s', '%d' )
		);

		if ( false === $written ) {
			Logger::error( sprintf( 'Search index: entry #%d could not be saved.', (int) $entry->id ) );
			self::clear_row( $entry );

			return false;
		}

		return true;
	}

	/**
	 * Toglie il testo di una risposta dopo un errore: riga vuota, oppure eliminata se nemmeno questo riesce.
	 *
	 * @param object $entry Riga con `id`, `form_id`.
	 * @return void
	 */
	private static function clear_row( object $entry ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella del plugin.
		$cleared = $wpdb->replace(
			EntrySearchTable::table_name(),
			array(
				'entry_id'    => (int) $entry->id,
				'form_id'     => (int) $entry->form_id,
				'search_text' => '',
				'stale'       => 0,
			),
			array( '%d', '%d', '%s', '%d' )
		);

		if ( false === $cleared ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella del plugin.
			$wpdb->delete( EntrySearchTable::table_name(), array( 'entry_id' => (int) $entry->id ), array( '%d' ) );
		}
	}

	/**
	 * La tabella c'è (letto una volta per richiesta).
	 *
	 * @return bool
	 */
	private static function table_ready(): bool {
		if ( null === self::$table_ready ) {
			self::$table_ready = EntrySearchTable::exists();
		}

		return self::$table_ready;
	}
}
