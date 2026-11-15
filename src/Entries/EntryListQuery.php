<?php
/**
 * Interrogazione della lista delle Risposte (tracce ES e FC).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;
use LogicooForm\Database\EntryMetaTable;
use LogicooForm\Database\EntrySearchTable;

/**
 * Un solo `WHERE` per totale e pagina della lista (docs/ARCHITECTURE.md §53.3): form (o form di una categoria),
 * filtro per risultato di un addon (QC-010) e termini di ricerca, tutti insieme. Ogni termine è un blocco: tutti
 * richiesti (D1); un termine di sole cifre trova anche la risposta con quell'ID (D2). Nessuna lettura di tutte le
 * risposte in memoria.
 */
final class EntryListQuery {

	/**
	 * Form ammessi: `null` = tutti, lista vuota = nessuno.
	 *
	 * @var int[]|null
	 */
	private $form_ids;

	/**
	 * Filtro per risultato di un addon.
	 *
	 * @var array{addon: string, key: string, value: string}|null
	 */
	private $value_filter;

	/**
	 * Termini già normalizzati.
	 *
	 * @var string[]
	 */
	private $terms;

	/**
	 * @param int[]|null                                            $form_ids     Form ammessi.
	 * @param array{addon: string, key: string, value: string}|null $value_filter Filtro QC-010.
	 * @param string[]                                              $terms        Termini normalizzati.
	 */
	public function __construct( ?array $form_ids, ?array $value_filter, array $terms ) {
		$this->form_ids     = null === $form_ids ? null : array_values( array_unique( array_filter( array_map( 'intval', $form_ids ) ) ) );
		$this->value_filter = $value_filter;
		$this->terms        = array_values( $terms );
	}

	/**
	 * Risposte che rispettano i filtri.
	 *
	 * @return int
	 */
	public function count(): int {
		if ( array() === $this->form_ids ) {
			return 0;
		}

		global $wpdb;

		$entries = EntriesTable::table_name();
		$search  = EntrySearchTable::table_name();
		$meta    = EntryMetaTable::table_name();
		$args    = $this->args();

		// Struttura fissa (Plugin Check, `UnescapedDBParameter`): un filtro spento vale "vero" dentro l'SQL; nella query
		// entrano solo nomi di tabella e sequenze di segnaposto create qui, ogni valore passa da prepare().
		$forms = implode( ',', array_fill( 0, max( 1, count( (array) $this->form_ids ) ), '%d' ) );

		if ( array() === $this->terms ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabelle del plugin; solo nomi interni e segnaposto.
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$entries}` e WHERE ( %d = 1 OR e.form_id IN ({$forms}) ) AND ( %d = 0 OR EXISTS (SELECT 1 FROM `{$meta}` m WHERE m.entry_id = e.id AND m.addon = %s AND m.meta_key = %s AND m.meta_value = %s) )", $args ) );
		}

		$terms = implode( ' AND ', array_fill( 0, count( $this->terms ), '( s.search_text LIKE %s OR e.id = %d )' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi sopra.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$entries}` e LEFT JOIN `{$search}` s ON s.entry_id = e.id WHERE ( %d = 1 OR e.form_id IN ({$forms}) ) AND ( %d = 0 OR EXISTS (SELECT 1 FROM `{$meta}` m WHERE m.entry_id = e.id AND m.addon = %s AND m.meta_key = %s AND m.meta_value = %s) ) AND {$terms}", $args ) );
	}

	/**
	 * Una pagina di risposte, dalla più recente.
	 *
	 * @param int $limit  Righe.
	 * @param int $offset Righe da saltare.
	 * @return object[]
	 */
	public function page( int $limit, int $offset ): array {
		if ( array() === $this->form_ids || $limit <= 0 ) {
			return array();
		}

		global $wpdb;

		$entries = EntriesTable::table_name();
		$search  = EntrySearchTable::table_name();
		$meta    = EntryMetaTable::table_name();
		$args    = $this->args();
		$args[]  = $limit;
		$args[]  = max( 0, $offset );
		$forms   = implode( ',', array_fill( 0, max( 1, count( (array) $this->form_ids ) ), '%d' ) );

		if ( array() === $this->terms ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi count().
			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT e.* FROM `{$entries}` e WHERE ( %d = 1 OR e.form_id IN ({$forms}) ) AND ( %d = 0 OR EXISTS (SELECT 1 FROM `{$meta}` m WHERE m.entry_id = e.id AND m.addon = %s AND m.meta_key = %s AND m.meta_value = %s) ) ORDER BY e.id DESC LIMIT %d OFFSET %d", $args ) );
		}

		$terms = implode( ' AND ', array_fill( 0, count( $this->terms ), '( s.search_text LIKE %s OR e.id = %d )' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi count().
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT e.* FROM `{$entries}` e LEFT JOIN `{$search}` s ON s.entry_id = e.id WHERE ( %d = 1 OR e.form_id IN ({$forms}) ) AND ( %d = 0 OR EXISTS (SELECT 1 FROM `{$meta}` m WHERE m.entry_id = e.id AND m.addon = %s AND m.meta_key = %s AND m.meta_value = %s) ) AND {$terms} ORDER BY e.id DESC LIMIT %d OFFSET %d", $args ) );
	}

	/**
	 * Valori dei segnaposto, nell'ordine della query: tutti i form (1/0) e i loro id (0 se tutti), filtro per risultato
	 * (1/0, addon, chiave, valore), poi per ogni termine il `LIKE` e l'ID cercato (D2; 0 = nessuno, gli ID partono da 1).
	 *
	 * @return array<int, string|int>
	 */
	private function args(): array {
		global $wpdb;

		$args = array_merge( array( null === $this->form_ids ? 1 : 0 ), null === $this->form_ids ? array( 0 ) : $this->form_ids );

		$args[] = null === $this->value_filter ? 0 : 1;
		$args[] = null === $this->value_filter ? '' : $this->value_filter['addon'];
		$args[] = null === $this->value_filter ? '' : $this->value_filter['key'];
		$args[] = null === $this->value_filter ? '' : $this->value_filter['value'];

		foreach ( $this->terms as $term ) {
			$args[] = '%' . $wpdb->esc_like( $term ) . '%';
			$args[] = ctype_digit( $term ) && strlen( $term ) <= 18 ? (int) $term : 0;
		}

		return $args;
	}
}
