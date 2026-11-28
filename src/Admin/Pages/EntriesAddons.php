<?php
/**
 * Punti di estensione degli addon nella schermata "Risposte".
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Entries\EntryMeta;

/**
 * QC-010 (`docs/ARCHITECTURE.md` §34.3): sezioni del dettaglio, colonne e filtri per valore (solo con il filtro per form
 * attivo), azioni in blocco. Tutto in testo semplice: la modale scrive con `textContent`, le celle con `esc_html()`.
 * I filtri per valore leggono soltanto `EntryMeta` (`count_by_value()`, `entry_ids_where()`), mai tutte le risposte.
 */
final class EntriesAddons {

	/**
	 * Campo GET del filtro per valore: `id:valore`.
	 *
	 * @var string
	 */
	public const VALUE_FILTER_FIELD = 'logicoo_form_entries_value';

	/**
	 * Campo POST dell'azione in blocco di un addon.
	 *
	 * @var string
	 */
	public const BULK_ACTION_FIELD = 'logicoo_form_bulk_action';

	private const NAME_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';
	private const MAX_COLUMNS  = 5;
	private const MAX_ACTIONS  = 10;
	private const MAX_SECTIONS = 20;
	private const MAX_ROWS     = 200;

	/**
	 * Righe del dettaglio aggiunte da un addon, nella forma di `EntryDataFormatter::build_detail_rows()`.
	 *
	 * @param int                  $form_id    Id del form.
	 * @param int                  $entry_id   Id della risposta.
	 * @param array<string, mixed> $entry_data Dati salvati.
	 * @return array<int, array<string, mixed>>
	 */
	public static function detail_rows( int $form_id, int $entry_id, array $entry_data ): array {
		/**
		 * Sezioni in più nel dettaglio di una risposta (QC-010), in testo.
		 *
		 * @since 1.4.0
		 *
		 * @param array<int, array{title: string, rows: array<int, array{label: string, value: string, url?: string}>}> $sections   Sezioni (vuoto); `url` dalla 1.9.0 (UR-C6), solo stesso host.
		 * @param int                                                                                     $form_id    Id del form.
		 * @param int                                                                                     $entry_id   Id della risposta.
		 * @param array<string, mixed>                                                                    $entry_data Dati salvati.
		 */
		$sections = apply_filters( 'logicoo_form_entry_detail_sections', array(), $form_id, $entry_id, $entry_data );
		$rows     = array();

		foreach ( is_array( $sections ) ? array_slice( array_values( $sections ), 0, self::MAX_SECTIONS ) : array() as $index => $section ) {
			if ( ! is_array( $section ) || ! is_scalar( $section['title'] ?? null ) || ! is_array( $section['rows'] ?? null ) ) {
				continue;
			}

			foreach ( array_slice( array_values( $section['rows'] ), 0, self::MAX_ROWS ) as $position => $row ) {
				if ( is_array( $row ) && is_scalar( $row['label'] ?? null ) && is_scalar( $row['value'] ?? null ) ) {
					$item = array(
						'id'    => '_addon_section:' . $index . ':' . $position,
						'label' => (string) $row['label'],
						'value' => (string) $row['value'],
						'page'  => (string) $section['title'],
						'type'  => 'addon',
						'raw'   => (string) $row['value'],
					);
					$url  = self::safe_link( $row['url'] ?? null );

					// UR-C6: link solo verso lo stesso host dell'amministrazione; altrimenti la riga resta testo.
					if ( '' !== $url ) {
						$item['type'] = 'addon_link';
						$item['url']  = $url;
					}

					$rows[] = $item;
				}
			}
		}

		return $rows;
	}

	/**
	 * URL di una riga di sezione (UR-C6), se è assoluto, `http`/`https` e dello stesso host di `admin_url()`.
	 *
	 * @param mixed $url Valore dato dall'addon.
	 * @return string URL ripulito, vuoto se non ammesso.
	 */
	public static function safe_link( $url ): string {
		if ( ! is_string( $url ) || '' === $url || false === wp_http_validate_url( $url ) ) {
			return '';
		}

		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$admin  = strtolower( (string) wp_parse_url( admin_url(), PHP_URL_HOST ) );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || $host !== $admin ) {
			return '';
		}

		return esc_url_raw( $url, array( 'http', 'https' ) );
	}

	/**
	 * Colonne in più dell'elenco, solo con il filtro per form attivo.
	 *
	 * @param int $form_id Id del form filtrato (`0` = tutti: nessuna colonna).
	 * @return array<string, string> `chiave => etichetta`.
	 */
	public static function columns( int $form_id ): array {
		if ( $form_id <= 0 ) {
			return array();
		}

		/**
		 * Colonne in più nell'elenco delle risposte di un form (QC-010).
		 *
		 * @since 1.4.0
		 *
		 * @param array<string, string> $columns `chiave => etichetta` (vuoto).
		 * @param int                   $form_id Id del form filtrato.
		 */
		return self::labels( apply_filters( 'logicoo_form_entries_columns', array(), $form_id ), self::MAX_COLUMNS );
	}

	/**
	 * @param string               $key        Chiave della colonna.
	 * @param object               $entry      Riga della risposta.
	 * @param array<string, mixed> $entry_data Dati salvati.
	 * @param int                  $form_id    Id del form.
	 * @return string Testo della cella.
	 */
	public static function cell( string $key, object $entry, array $entry_data, int $form_id ): string {
		/**
		 * Valore di una colonna aggiunta da un addon (QC-010), in testo.
		 *
		 * @since 1.4.0
		 *
		 * @param string               $value      Valore (vuoto).
		 * @param string               $key        Chiave della colonna.
		 * @param object               $entry      Riga della risposta.
		 * @param array<string, mixed> $entry_data Dati salvati.
		 * @param int                  $form_id    Id del form.
		 */
		$value = apply_filters( 'logicoo_form_entries_column_value', '', $key, $entry, $entry_data, $form_id );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Filtri per valore dichiarati per il form.
	 *
	 * @param int $form_id Id del form filtrato (`0` = nessuno).
	 * @return array<string, array{label: string, addon: string, key: string, options: array<string, string>}>
	 */
	public static function filters( int $form_id ): array {
		if ( $form_id <= 0 ) {
			return array();
		}

		/**
		 * Filtri per valore nell'elenco delle risposte di un form (QC-010), letti da `EntryMeta`.
		 *
		 * @since 1.4.0
		 *
		 * @param array<string, array{label: string, addon: string, key: string, options: array<string, string>}> $filters Filtri (vuoto).
		 * @param int                                                                                             $form_id Id del form filtrato.
		 */
		$raw     = apply_filters( 'logicoo_form_entries_filters', array(), $form_id );
		$filters = array();

		foreach ( is_array( $raw ) ? $raw : array() as $id => $filter ) {
			if ( ! is_string( $id ) || 1 !== preg_match( self::NAME_PATTERN, $id ) || ! is_array( $filter ) || ! is_string( $filter['label'] ?? null )
				|| ! is_string( $filter['addon'] ?? null ) || ! is_string( $filter['key'] ?? null ) || ! is_array( $filter['options'] ?? null ) ) {
				continue;
			}

			$options = array();

			foreach ( $filter['options'] as $value => $label ) {
				if ( is_scalar( $label ) && '' !== (string) $value ) {
					$options[ (string) $value ] = (string) $label;
				}
			}

			if ( array() !== $options ) {
				$filters[ $id ] = array(
					'label'   => $filter['label'],
					'addon'   => $filter['addon'],
					'key'     => $filter['key'],
					'options' => $options,
				);
			}
		}

		return $filters;
	}

	/**
	 * Filtro per valore scelto nella richiesta, se valido per il form.
	 *
	 * @param int $form_id Id del form filtrato.
	 * @return array{id: string, addon: string, key: string, value: string}|null
	 */
	public static function selected_filter( int $form_id ): ?array {
		return self::selected_filter_from( $form_id, isset( $_GET[ self::VALUE_FILTER_FIELD ] ) ? wp_unslash( $_GET[ self::VALUE_FILTER_FIELD ] ) : null ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- filtro di sola lettura; pulito in selected_filter_from().
	}

	/**
	 * Filtro per valore da un valore già tolto dagli slash (pagina, form in blocco, AJAX), se valido per il form.
	 *
	 * @param int   $form_id Id del form filtrato.
	 * @param mixed $value   Valore `id:valore`.
	 * @return array{id: string, addon: string, key: string, value: string}|null
	 */
	public static function selected_filter_from( int $form_id, $value ): ?array {
		$raw = is_string( $value ) ? sanitize_text_field( $value ) : '';
		$pos = strpos( $raw, ':' );

		if ( false === $pos ) {
			return null;
		}

		$id      = substr( $raw, 0, $pos );
		$value   = substr( $raw, $pos + 1 );
		$filters = self::filters( $form_id );

		if ( ! isset( $filters[ $id ]['options'][ $value ] ) ) {
			return null;
		}

		return array(
			'id'    => $id,
			'addon' => $filters[ $id ]['addon'],
			'key'   => $filters[ $id ]['key'],
			'value' => $value,
		);
	}

	/**
	 * Totale e id della pagina per un filtro per valore, dal più recente.
	 *
	 * @param int                                                          $form_id  Id del form.
	 * @param array{id: string, addon: string, key: string, value: string} $filter   Filtro scelto.
	 * @param int                                                          $per_page Righe per pagina.
	 * @param int                                                          $offset   Righe da saltare.
	 * @return array{total: int, ids: int[]}
	 */
	public static function filtered_page( int $form_id, array $filter, int $per_page, int $offset ): array {
		$counts = EntryMeta::count_by_value( $form_id, $filter['addon'], $filter['key'] );

		return array(
			'total' => (int) ( $counts[ $filter['value'] ] ?? 0 ),
			'ids'   => EntryMeta::entry_ids_where( $form_id, $filter['addon'], $filter['key'], $filter['value'], '=', $per_page, $offset ),
		);
	}

	/**
	 * Azioni in blocco di un addon: solo con un form scelto nel filtro (QC-SEC-2).
	 *
	 * @param int $form_id Id del form filtrato (`0` = tutti: nessuna azione).
	 * @return array<string, string> `azione => etichetta del pulsante`.
	 */
	public static function bulk_actions( int $form_id ): array {
		if ( $form_id <= 0 ) {
			return array();
		}

		/**
		 * Azioni in blocco in più nell'elenco delle risposte (QC-010); si eseguono con l'azione
		 * `logicoo_form_entries_bulk_action( string $action, int[] $ids, int $form_id )`, dopo nonce e capability del core.
		 * Chiamato solo con un form scelto nel filtro.
		 *
		 * @since 1.4.0
		 *
		 * @param array<string, string> $actions `azione => etichetta` (vuoto).
		 * @param int                   $form_id Id del form filtrato (sempre > 0).
		 */
		return self::labels( apply_filters( 'logicoo_form_entries_bulk_actions', array(), $form_id ), self::MAX_ACTIONS );
	}

	/**
	 * @param mixed $raw   Coppie `chiave => etichetta`.
	 * @param int   $limit Massimo di voci.
	 * @return array<string, string>
	 */
	private static function labels( $raw, int $limit ): array {
		$labels = array();

		foreach ( is_array( $raw ) ? $raw : array() as $key => $label ) {
			if ( count( $labels ) >= $limit ) {
				break;
			}

			if ( is_string( $key ) && 1 === preg_match( self::NAME_PATTERN, $key ) && is_string( $label ) && '' !== $label ) {
				$labels[ $key ] = $label;
			}
		}

		return $labels;
	}
}
