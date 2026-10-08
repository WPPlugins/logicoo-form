<?php
/**
 * Accesso ai dati delle viste aggregate.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unico punto di accesso alla tabella delle viste (`ViewsTable`), stesso
 * principio di incapsulamento di `EntryRepository` (docs/ARCHITECTURE.md
 * §4.3/§13.2).
 */
final class ViewsRepository {

	/**
	 * Registra una vista per il formulario nella data indicata, con un
	 * incremento atomico (`INSERT ... ON DUPLICATE KEY UPDATE`) che sfrutta
	 * la chiave univoca `(form_id, view_date)` di `ViewsTable` — nessuna
	 * corsa critica sotto richieste concorrenti, a differenza di un pattern
	 * "leggi poi scrivi".
	 *
	 * @param int         $form_id Identificativo del formulario.
	 * @param string|null $date    Data nel formato `Y-m-d`; se assente, usa la data corrente (ora locale del sito).
	 * @return void
	 */
	public function record_view( int $form_id, ?string $date = null ): void {
		global $wpdb;

		$date  = $date ?? current_time( 'Y-m-d' );
		$table = ViewsTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; form_id/view_date passano da segnaposto.
		$sql = $wpdb->prepare( "INSERT INTO `{$table}` (form_id, view_date, view_count) VALUES (%d, %s, 1) ON DUPLICATE KEY UPDATE view_count = view_count + 1", $form_id, $date );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql è già il risultato di $wpdb->prepare() sopra, non una stringa grezza.
		$wpdb->query( $sql );
	}

	/**
	 * Elimina le viste registrate per un formulario (D-01).
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @return void
	 */
	public function delete_by_form( int $form_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scrittura sulla tabella custom del plugin, nessuna API WordPress equivalente.
		$wpdb->delete( ViewsTable::table_name(), array( 'form_id' => $form_id ), array( '%d' ) );
	}

	/**
	 * Viste per giorno in un intervallo, per un formulario o per tutti.
	 *
	 * @param int    $form_id Identificativo del formulario, `0` per tutti i formulari.
	 * @param string $from    Data di inizio intervallo (`Y-m-d`), inclusa.
	 * @param string $to      Data di fine intervallo (`Y-m-d`), inclusa.
	 * @return array<string, int> Mappa `view_date => totale viste` di quel giorno.
	 */
	public function daily_counts( int $form_id, string $from, string $to ): array {
		global $wpdb;

		$table = ViewsTable::table_name();

		if ( $form_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT view_date, SUM(view_count) AS total FROM `{$table}` WHERE form_id = %d AND view_date BETWEEN %s AND %s GROUP BY view_date", $form_id, $from, $to ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT view_date, SUM(view_count) AS total FROM `{$table}` WHERE view_date BETWEEN %s AND %s GROUP BY view_date", $from, $to ) );
		}

		$counts = array();

		foreach ( $rows as $row ) {
			$counts[ $row->view_date ] = (int) $row->total;
		}

		return $counts;
	}

	/**
	 * Totale viste in un intervallo, per un formulario o per tutti.
	 *
	 * @param int    $form_id Identificativo del formulario, `0` per tutti i formulari.
	 * @param string $from    Data di inizio intervallo (`Y-m-d`), inclusa.
	 * @param string $to      Data di fine intervallo (`Y-m-d`), inclusa.
	 * @return int
	 */
	public function total_in_range( int $form_id, string $from, string $to ): int {
		global $wpdb;

		$table = ViewsTable::table_name();

		if ( $form_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			$total = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(view_count) FROM `{$table}` WHERE form_id = %d AND view_date BETWEEN %s AND %s", $form_id, $from, $to ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella (costante interna) è interpolato; il resto passa da segnaposto.
			$total = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(view_count) FROM `{$table}` WHERE view_date BETWEEN %s AND %s", $from, $to ) );
		}

		return null === $total ? 0 : (int) $total;
	}
}
