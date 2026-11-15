<?php
/**
 * API pubblica di lettura di una risposta salvata (traccia ER).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;
use LogicooForm\Database\EntryRepository;

/**
 * Una risposta salvata, letta per id (docs/SPECIFICATION.md §44, docs/ARCHITECTURE.md §44). **API stabile dal core
 * 1.5.0** (`ecosystem/CONTRATTO-ADDON.md` §1.1).
 *
 * - Restituisce solo ciò che serve a mostrare di nuovo una risposta: id, form, data di invio (UTC) e i dati salvati,
 *   risultati degli addon compresi (`_results`, `_reference`…). Mai IP, user agent, utente o file del PDF.
 * - `query()` (dal core 1.7.0, WD-C7, `docs/ARCHITECTURE.md` §52.5): le risposte di un form a pagine, nella stessa forma.
 * - **Nessun controllo di accesso**: chi la chiama decide chi può vedere la risposta (capability in admin, un token
 *   proprio in una pagina pubblica). Non stampa nulla: i valori vanno ancora sottoposti a escaping.
 */
final class EntryReader {

	/**
	 * Risposte al massimo per pagina in `query()`.
	 *
	 * @var int
	 */
	public const MAX_PER_PAGE = 200;

	/**
	 * @param int $entry_id Id della risposta.
	 * @return array{id: int, form_id: int, created_at: string, entry_data: array<string, mixed>}|null `null` se la risposta
	 *         non esiste (anche dopo una cancellazione); `entry_data` vuoto se il dato salvato non è leggibile.
	 */
	public static function get( int $entry_id ): ?array {
		if ( $entry_id <= 0 ) {
			return null;
		}

		$row = ( new EntryRepository() )->find( $entry_id );

		if ( null === $row ) {
			return null;
		}

		$data = json_decode( (string) $row->entry_data, true );

		return array(
			'id'         => (int) $row->id,
			'form_id'    => (int) $row->form_id,
			'created_at' => (string) $row->created_at,
			'entry_data' => is_array( $data ) ? $data : array(),
		);
	}

	/**
	 * Risposte di un form, una pagina alla volta (WD-C7). **API stabile dal core 1.7.0**.
	 *
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $args    `page` (da 1, default 1), `per_page` (1–200, default 50), `after` e `before`
	 *                                      (data UTC `Y-m-d H:i:s`, estremi esclusi; un valore di altra forma si ignora),
	 *                                      `order` (`desc`, default: più recenti prima; `asc`).
	 * @return array{items: array<int, array{id: int, form_id: int, created_at: string, entry_data: array<string, mixed>}>, total: int}
	 *         `total` = risposte che rispettano `after`/`before`, su tutte le pagine.
	 */
	public static function query( int $form_id, array $args = array() ): array {
		if ( $form_id <= 0 ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}

		global $wpdb;

		$table     = EntriesTable::table_name();
		$page      = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page  = min( self::MAX_PER_PAGE, max( 1, (int) ( $args['per_page'] ?? 50 ) ) );
		$ascending = 'asc' === strtolower( (string) ( $args['order'] ?? '' ) );
		$after     = (string) self::utc_date( $args['after'] ?? null );
		$before    = (string) self::utc_date( $args['before'] ?? null );
		$offset    = ( $page - 1 ) * $per_page;

		// Query fisse: un estremo vuoto vale "nessun limite" dentro l'SQL, così non si interpola nessun frammento oltre
		// al nome della tabella (Plugin Check, `UnescapedDBParameter`).
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella del plugin, solo il nome è interpolato.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE form_id = %d AND ( %s = '' OR created_at > %s ) AND ( %s = '' OR created_at < %s )", $form_id, $after, $after, $before, $before ) );
		$items = array();

		if ( $total > $offset ) {
			if ( $ascending ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi sopra; IP, user agent e utente non si leggono.
				$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, form_id, created_at, entry_data FROM `{$table}` WHERE form_id = %d AND ( %s = '' OR created_at > %s ) AND ( %s = '' OR created_at < %s ) ORDER BY id ASC LIMIT %d OFFSET %d", $form_id, $after, $after, $before, $before, $per_page, $offset ) );
			} else {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi sopra; IP, user agent e utente non si leggono.
				$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, form_id, created_at, entry_data FROM `{$table}` WHERE form_id = %d AND ( %s = '' OR created_at > %s ) AND ( %s = '' OR created_at < %s ) ORDER BY id DESC LIMIT %d OFFSET %d", $form_id, $after, $after, $before, $before, $per_page, $offset ) );
			}

			foreach ( $rows as $row ) {
				$data    = json_decode( (string) $row->entry_data, true );
				$items[] = array(
					'id'         => (int) $row->id,
					'form_id'    => (int) $row->form_id,
					'created_at' => (string) $row->created_at,
					'entry_data' => is_array( $data ) ? $data : array(),
				);
			}
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * @param mixed $value Data indicata da chi chiama.
	 * @return string|null `Y-m-d H:i:s` valida, altrimenti `null`.
	 */
	private static function utc_date( $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
			return null;
		}

		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );

		return false !== $date && $date->format( 'Y-m-d H:i:s' ) === $value ? $value : null;
	}
}
