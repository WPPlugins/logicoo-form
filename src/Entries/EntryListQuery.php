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
	 * Stato effettivo richiesto (BK-032), vuoto = tutti.
	 *
	 * @var string
	 */
	private $status;

	/**
	 * Lingua (ML-004), vuota = tutte.
	 *
	 * @var string
	 */
	private $locale;

	/**
	 * @param int[]|null                                            $form_ids     Form ammessi.
	 * @param array{addon: string, key: string, value: string}|null $value_filter Filtro QC-010.
	 * @param string[]                                              $terms        Termini normalizzati.
	 * @param string                                                $status       Stato effettivo (`EntryStatus::ALL`), vuoto = tutti.
	 * @param string                                                $locale       Lingua (ML-004), vuota = tutte.
	 */
	public function __construct( ?array $form_ids, ?array $value_filter, array $terms, string $status = '', string $locale = '' ) {
		$this->status       = in_array( $status, EntryStatus::ALL, true ) ? $status : '';
		$this->locale       = \LogicooForm\I18n\Locale::normalize( $locale );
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
		// BK-032 — condizione sullo stato scritta per intero (Plugin Check non segue un SQL costruito da un metodo): la
		// stessa di `EntryStatus::sql_condition()` per ogni stato, nell'ordine di `EntryStatus::ALL`; i valori in args().
		$status = "( %s = '' OR ( %s = 'pending' AND NOT EXISTS (SELECT 1 FROM `{$meta}` sm WHERE sm.entry_id = e.id AND sm.addon = %s AND sm.meta_key = %s) AND EXISTS (SELECT 1 FROM `{$meta}` sp WHERE sp.entry_id = e.id AND sp.addon = %s AND sp.meta_key LIKE %s AND sp.meta_value = %s) ) OR ( %s = 'confirmed' AND NOT EXISTS (SELECT 1 FROM `{$meta}` sc WHERE sc.entry_id = e.id AND sc.addon = %s AND sc.meta_key = %s AND sc.meta_value = %s) AND ( EXISTS (SELECT 1 FROM `{$meta}` sf WHERE sf.entry_id = e.id AND sf.addon = %s AND sf.meta_key = %s AND sf.meta_value = %s) OR NOT EXISTS (SELECT 1 FROM `{$meta}` sp WHERE sp.entry_id = e.id AND sp.addon = %s AND sp.meta_key LIKE %s AND sp.meta_value = %s) ) ) OR ( %s = 'cancelled' AND EXISTS (SELECT 1 FROM `{$meta}` sc WHERE sc.entry_id = e.id AND sc.addon = %s AND sc.meta_key = %s AND sc.meta_value = %s) ) )";

		// ML-004 — lingua: meta `_locale` uguale; per la lingua del sito anche le risposte senza meta (salvate prima).
		$locale = "( %s = '' OR EXISTS (SELECT 1 FROM `{$meta}` lm WHERE lm.entry_id = e.id AND lm.addon = %s AND lm.meta_key = %s AND lm.meta_value = %s) OR ( %d = 1 AND NOT EXISTS (SELECT 1 FROM `{$meta}` ln WHERE ln.entry_id = e.id AND ln.addon = %s AND ln.meta_key = %s) ) )";

		// Struttura fissa (Plugin Check, `UnescapedDBParameter`): un filtro spento vale "vero" dentro l'SQL; nella query
		// entrano solo nomi di tabella e sequenze di segnaposto create qui, ogni valore passa da prepare().
		$forms = implode( ',', array_fill( 0, max( 1, count( (array) $this->form_ids ) ), '%d' ) );

		if ( array() === $this->terms ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabelle del plugin; solo nomi interni e segnaposto.
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$entries}` e WHERE ( %d = 1 OR e.form_id IN ({$forms}) ) AND ( %d = 0 OR EXISTS (SELECT 1 FROM `{$meta}` m WHERE m.entry_id = e.id AND m.addon = %s AND m.meta_key = %s AND m.meta_value = %s) ) AND {$status} AND {$locale}", $args ) );
		}

		$terms = implode( ' AND ', array_fill( 0, count( $this->terms ), '( s.search_text LIKE %s OR e.id = %d )' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi sopra.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$entries}` e LEFT JOIN `{$search}` s ON s.entry_id = e.id WHERE ( %d = 1 OR e.form_id IN ({$forms}) ) AND ( %d = 0 OR EXISTS (SELECT 1 FROM `{$meta}` m WHERE m.entry_id = e.id AND m.addon = %s AND m.meta_key = %s AND m.meta_value = %s) ) AND {$status} AND {$locale} AND {$terms}", $args ) );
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
		// BK-032 — condizione sullo stato scritta per intero (Plugin Check non segue un SQL costruito da un metodo): la
		// stessa di `EntryStatus::sql_condition()` per ogni stato, nell'ordine di `EntryStatus::ALL`; i valori in args().
		$status = "( %s = '' OR ( %s = 'pending' AND NOT EXISTS (SELECT 1 FROM `{$meta}` sm WHERE sm.entry_id = e.id AND sm.addon = %s AND sm.meta_key = %s) AND EXISTS (SELECT 1 FROM `{$meta}` sp WHERE sp.entry_id = e.id AND sp.addon = %s AND sp.meta_key LIKE %s AND sp.meta_value = %s) ) OR ( %s = 'confirmed' AND NOT EXISTS (SELECT 1 FROM `{$meta}` sc WHERE sc.entry_id = e.id AND sc.addon = %s AND sc.meta_key = %s AND sc.meta_value = %s) AND ( EXISTS (SELECT 1 FROM `{$meta}` sf WHERE sf.entry_id = e.id AND sf.addon = %s AND sf.meta_key = %s AND sf.meta_value = %s) OR NOT EXISTS (SELECT 1 FROM `{$meta}` sp WHERE sp.entry_id = e.id AND sp.addon = %s AND sp.meta_key LIKE %s AND sp.meta_value = %s) ) ) OR ( %s = 'cancelled' AND EXISTS (SELECT 1 FROM `{$meta}` sc WHERE sc.entry_id = e.id AND sc.addon = %s AND sc.meta_key = %s AND sc.meta_value = %s) ) )";
		// ML-004 — lingua: meta `_locale` uguale; per la lingua del sito anche le risposte senza meta (salvate prima).
		$locale = "( %s = '' OR EXISTS (SELECT 1 FROM `{$meta}` lm WHERE lm.entry_id = e.id AND lm.addon = %s AND lm.meta_key = %s AND lm.meta_value = %s) OR ( %d = 1 AND NOT EXISTS (SELECT 1 FROM `{$meta}` ln WHERE ln.entry_id = e.id AND ln.addon = %s AND ln.meta_key = %s) ) )";
		$forms  = implode( ',', array_fill( 0, max( 1, count( (array) $this->form_ids ) ), '%d' ) );

		if ( array() === $this->terms ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi count().
			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT e.* FROM `{$entries}` e WHERE ( %d = 1 OR e.form_id IN ({$forms}) ) AND ( %d = 0 OR EXISTS (SELECT 1 FROM `{$meta}` m WHERE m.entry_id = e.id AND m.addon = %s AND m.meta_key = %s AND m.meta_value = %s) ) AND {$status} AND {$locale} ORDER BY e.id DESC LIMIT %d OFFSET %d", $args ) );
		}

		$terms = implode( ' AND ', array_fill( 0, count( $this->terms ), '( s.search_text LIKE %s OR e.id = %d )' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi count().
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT e.* FROM `{$entries}` e LEFT JOIN `{$search}` s ON s.entry_id = e.id WHERE ( %d = 1 OR e.form_id IN ({$forms}) ) AND ( %d = 0 OR EXISTS (SELECT 1 FROM `{$meta}` m WHERE m.entry_id = e.id AND m.addon = %s AND m.meta_key = %s AND m.meta_value = %s) ) AND {$status} AND {$locale} AND {$terms} ORDER BY e.id DESC LIMIT %d OFFSET %d", $args ) );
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

		// BK-032 — condizione sullo stato, sempre presente (spenta con lo stato vuoto), come gli altri filtri.
		$args[] = $this->status;

		foreach ( EntryStatus::ALL as $state ) {
			$args[] = $this->status;
			$args   = array_merge( $args, EntryStatus::sql_condition( $state )['args'] );
		}

		$args[] = $this->locale;
		$args[] = \LogicooForm\I18n\EntryLocale::OWNER;
		$args[] = \LogicooForm\I18n\EntryLocale::KEY;
		$args[] = $this->locale;
		$args[] = '' !== $this->locale && \LogicooForm\I18n\Locale::site() === $this->locale ? 1 : 0;
		$args[] = \LogicooForm\I18n\EntryLocale::OWNER;
		$args[] = \LogicooForm\I18n\EntryLocale::KEY;

		foreach ( $this->terms as $term ) {
			$args[] = '%' . $wpdb->esc_like( $term ) . '%';
			$args[] = ctype_digit( $term ) && strlen( $term ) <= 18 ? (int) $term : 0;
		}

		return $args;
	}
}
