<?php
/**
 * Esportazione CSV delle risposte ricevute.
 *
 * @package LogicooForm
 */

namespace LogicooForm\ImportExport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Entries\DateRanges;
use LogicooForm\Entries\EntryStatus;
use LogicooForm\Entries\StatusActions;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\PostType\FormCategoryTaxonomy;
use LogicooForm\Admin\Pages\EntriesListState;
use LogicooForm\Admin\Pages\EntriesPage;
use LogicooForm\Database\EntryDataFormatter;
use LogicooForm\Database\EntryRepository;
use LogicooForm\Form\FormRepository;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Support\Capabilities;
use LogicooForm\Support\EntryDataKeys;
use LogicooForm\Support\Nonces;

/**
 * Export CSV: rispetta il filtro per formulario eventualmente attivo,
 * colonne dinamiche basate sui campi effettivamente presenti nelle entry
 * esportate, anti-CSV-injection (prefissatura `'` sui valori a rischio),
 * header di sicurezza HTTP completi, delimitatore `;` e BOM UTF-8 (compatibili
 * con i fogli di calcolo più diffusi in ambito europeo).
 *
 * **Non invocato da un proprio hook WordPress**: `maybe_handle()` è chiamato
 * direttamente da `Admin\Pages\EntriesPage::handle_actions()`, già agganciato
 * da `Admin\MenuManager` a `load-{hook}` della sotto-pagina "Risposte
 * ricevute" — nessun meccanismo separato per un'azione che
 * vive sulla stessa schermata.
 *
 * **Colonne dinamiche costruite con `Database\EntryDataFormatter`**, la
 * stessa classe che risolve le etichette reali per la modale di dettaglio:
 * un `text2col` genera una colonna per sotto-campo, un id
 * orfano (campo eliminato dal builder dopo la submission) genera comunque
 * una colonna, con l'id grezzo come intestazione — mai una colonna persa
 * silenziosamente.
 */
final class CsvEntriesExporter {

	/**
	 * Configurazione per form dell'esportazione in corso (`form_config()`).
	 *
	 * @var array<int, array{fields: array<string, array<string, mixed>>, tracking: bool, ranges: bool}>
	 */
	private static $config = array();

	/**
	 * Nome del parametro GET che innesca l'export.
	 *
	 * @var string
	 */
	private const EXPORT_QUERY_ARG = 'logicoo_form_export_csv';

	/**
	 * Costruisce l'URL (già nonceato) del pulsante "Esporta CSV", che
	 * rispetta il filtro per formulario eventualmente attivo.
	 *
	 * @param int        $filter_form_id Filtro attivo (`0` = tutti i formulari).
	 * @param int|string $category       Categoria scelta (id, `none`, `0` = tutte), FC-008.
	 * @return string
	 */
	public static function export_url( int $filter_form_id, $category = 0 ): string {
		$args = array( self::EXPORT_QUERY_ARG => '1' );

		if ( $filter_form_id > 0 ) {
			$args[ EntriesPage::FILTER_FIELD ] = $filter_form_id;
		}

		// FC-008 — la categoria scelta conta come il form; la ricerca mai (ES-011).
		if ( FormCategoryTaxonomy::NONE === $category || ( is_int( $category ) && $category > 0 ) ) {
			$args[ EntriesListState::CATEGORY_FIELD ] = $category;
		}

		$base = admin_url( 'edit.php?post_type=' . FormPostType::POST_TYPE . '&page=' . EntriesPage::MENU_SLUG );

		return wp_nonce_url( add_query_arg( $args, $base ), Nonces::ENTRIES_EXPORT_CSV );
	}

	/**
	 * Se il parametro dell'export è presente, verifica capability + nonce,
	 * genera il CSV e termina l'esecuzione (`exit`) — altrimenti non fa
	 * nulla, lasciando che `EntriesPage::handle_actions()` prosegua con le
	 * altre azioni possibili sulla stessa schermata.
	 *
	 * @return void
	 */
	public static function maybe_handle(): void {
		if ( ! isset( $_GET[ self::EXPORT_QUERY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo marcatore di presenza, il nonce è verificato subito sotto prima di qualunque output.
			return;
		}

		Capabilities::require_or_die();
		check_admin_referer( Nonces::ENTRIES_EXPORT_CSV );

		// Solo form e categoria: la ricerca e il filtro per risultato non contano (ES-011, FC-008).
		$state               = EntriesListState::from_request( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verificato sopra; ogni valore è pulito in from_request().
		$state->search       = '';
		$state->value_filter = null;
		$form_ids            = $state->form_ids();

		/** @var EntryRepository $entries_repository */
		$entries_repository = Plugin::instance()->container()->get( 'entries.repository' );
		/** @var FormRepository $forms */
		$forms = Plugin::instance()->container()->get( 'form.repository' );

		// AU-M5 — le risposte sono lette a lotti (mai tutte in memoria): due passate, la prima per le colonne, la seconda per le righe.
		$entries = static function () use ( $entries_repository, $form_ids ) {
			if ( null === $form_ids ) {
				return $entries_repository->iterate( 0 );
			}

			return 1 === count( $form_ids ) ? $entries_repository->iterate( $form_ids[0] ) : $entries_repository->iterate_forms( $form_ids );
		};

		self::stream( $entries, $forms );
	}

	/**
	 * Una sola lettura delle risposte: ogni riga è elaborata una volta e messa in un buffer temporaneo (memoria fino a
	 * 2 MB, poi file temporaneo di PHP), mentre si raccolgono le colonne; poi si scrivono intestazione e righe.
	 * L'intestazione deve precedere le righe ma le colonne si conoscono solo a lettura finita.
	 *
	 * @param callable       $entries Restituisce lo scorrimento di `Database\EntryRepository::iterate()`.
	 * @param FormRepository $forms   Repository della struttura dei formulari.
	 * @return void
	 */
	private static function stream( callable $entries, FormRepository $forms ): void {
		$buffer = fopen( 'php://temp/maxmemory:2097152', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- buffer temporaneo di PHP, non un file scelto da noi: `WP_Filesystem` non si applica.

		$field_meta_cache = array();
		$columns          = array();

		foreach ( $entries() as $entry ) {
			$row = self::build_row( $entry, $field_meta_cache, $forms );

			foreach ( $row['labels'] as $column_id => $label ) {
				if ( ! isset( $columns[ $column_id ] ) ) {
					$columns[ $column_id ] = $label;
				}
			}

			unset( $row['labels'] );

			fwrite( $buffer, wp_json_encode( $row ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- buffer temporaneo di PHP.
		}

		rewind( $buffer );

		self::send_headers();

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flusso diretto verso l'output HTTP (download), non un file su disco: `WP_Filesystem` non si applica.

		// BOM UTF-8, così Excel (e simili) riconoscono la codifica invece di mostrare caratteri accentati corrotti.
		fwrite( $out, chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- flusso diretto verso l'output HTTP (download), non un file su disco: WP_Filesystem non si applica (stesso motivo del fopen() sopra).

		$column_ids = self::order_columns( array_keys( $columns ) );

		$header = array(
			__( 'ID', 'logicoo-form' ),
			__( 'Reference', 'logicoo-form' ),
			__( 'Form', 'logicoo-form' ),
			__( 'IP', 'logicoo-form' ),
			__( 'Date', 'logicoo-form' ),
		);

		foreach ( $column_ids as $column_id ) {
			$header[] = $columns[ $column_id ];
		}

		// B-05 — anche le etichette dei campi, scritte nel builder, possono sembrare formule.
		self::write_row( $out, array_map( array( self::class, 'csv_escape' ), $header ) );

		while ( ! feof( $buffer ) ) {
			$line = fgets( $buffer );

			if ( false === $line ) {
				break;
			}

			$row = json_decode( $line, true );

			if ( ! is_array( $row ) ) {
				continue;
			}

			$csv_row = array(
				$row['id'],
				self::csv_escape( (string) $row['reference'] ),
				self::csv_escape( (string) $row['form'] ),
				self::csv_escape( (string) $row['ip'] ),
				$row['date'],
			);

			foreach ( $column_ids as $column_id ) {
				$csv_row[] = self::csv_escape( (string) ( $row['values'][ $column_id ] ?? '' ) );
			}

			self::write_row( $out, $csv_row );
		}

		fclose( $buffer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- buffer temporaneo di PHP aperto con fopen() sopra.
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flusso di output aperto con fopen() sopra.
		exit;
	}

	/**
	 * Una riga CSV separata da `;`. P-20: nessun carattere di escape, quindi ogni `"` è raddoppiato anche dopo un
	 * backslash (`C:\Dati\"Prova"`); con l'escape predefinito `\` di `fputcsv()` la riga usciva malformata.
	 *
	 * @param resource               $handle Flusso di destinazione.
	 * @param array<int, int|string> $fields Valori della riga.
	 * @return void
	 */
	private static function write_row( $handle, array $fields ): void {
		fputcsv( $handle, $fields, ';', '"', '' );
	}

	/**
	 * @param object                           $entry            Riga grezza.
	 * @param array<int, array<string, mixed>> $field_meta_cache Cache per formulario, passata per riferimento.
	 * @param FormRepository                   $forms            Repository della struttura dei formulari.
	 * @return array<string, mixed>
	 */
	private static function build_row( object $entry, array &$field_meta_cache, FormRepository $forms ): array {
		$form_id = (int) $entry->form_id;

		if ( ! isset( $field_meta_cache[ $form_id ] ) ) {
			$field_meta_cache[ $form_id ] = EntryDataFormatter::build_field_meta_map( $form_id, $forms );
		}

		$data      = json_decode( (string) $entry->entry_data, true );
		$parts     = EntryDataKeys::split( is_array( $data ) ? $data : array() );
		$reference = $parts['reference'];

		$values = array();
		$labels = array();
		$config = self::form_config( $form_id, $forms );

		// BK-036 — stato effettivo, prima colonna dopo la data, solo per i form che tengono gli stati.
		if ( $config['tracking'] ) {
			$values['_status'] = EntryStatus::label( EntryStatus::get( (int) $entry->id ) );
			$labels['_status'] = __( 'Status', 'logicoo-form' );
		}

		// ML-004 — lingua salvata (codice di WordPress; vuota = lingua del sito), solo con un plugin multilingue.
		if ( \LogicooForm\I18n\Backends::is_multilingual() ) {
			$values['_locale'] = \LogicooForm\I18n\EntryLocale::stored( (int) $entry->id );
			$labels['_locale'] = __( 'Language', 'logicoo-form' );
		}

		$ranges = $config['ranges'] ? DateRanges::for_entry( (int) $entry->id ) : array();

		foreach ( array_merge( EntryDataFormatter::build_detail_rows( $parts['values'], $field_meta_cache[ $form_id ], $parts['accessory'] ), EntryDataFormatter::result_rows( $parts['results'] ) ) as $detail_row ) {
			$values[ $detail_row['id'] ] = $detail_row['value'];
			$labels[ $detail_row['id'] ] = '' !== $detail_row['label'] ? $detail_row['label'] : $detail_row['id'];

			if ( $config['ranges'] ) {
				self::add_range_columns( $values, $labels, $detail_row, $config['fields'], $ranges );
			}
		}

		$form_title = FormRepository::plain_title( $form_id );

		return array(
			'id'        => (int) $entry->id,
			'reference' => $reference,
			'form'      => $form_title,
			'ip'        => (string) $entry->user_ip,
			'date'      => EntriesPage::format_date( (string) $entry->created_at ),
			'values'    => $values,
			'labels'    => $labels,
		);
	}

	/**
	 * Configurazione per form letta una volta per esportazione: campi, stati accesi, intervalli di date presenti.
	 *
	 * @param int            $form_id Id del form.
	 * @param FormRepository $forms   Repository dei form.
	 * @return array{fields: array<string, array<string, mixed>>, tracking: bool, ranges: bool}
	 */
	private static function form_config( int $form_id, FormRepository $forms ): array {
		if ( ! isset( self::$config[ $form_id ] ) ) {
			$fields = $forms->fields_by_id( $form_id );

			self::$config[ $form_id ] = array(
				'fields'   => $fields,
				'tracking' => StatusActions::tracking( $form_id ),
				'ranges'   => DateRanges::has_range_field( $fields ),
			);
		}

		return self::$config[ $form_id ];
	}

	/**
	 * BK-008 — dopo la colonna di un intervallo di date, le due date ISO (`aaaa-mm-gg`) salvate con la risposta, o lette
	 * dal valore con il formato attuale per le risposte di prima: un foglio di calcolo le ordina e le confronta, qualunque
	 * sia il formato del campo. Anche nelle righe dei gruppi ripetibili (colonne `{G}:{N}:{C}:start`).
	 *
	 * @param array<string, string>               $values     Valori della riga (per riferimento).
	 * @param array<string, string>               $labels     Etichette delle colonne (per riferimento).
	 * @param array<string, mixed>                $detail_row Riga del dettaglio appena aggiunta.
	 * @param array<string, array<string, mixed>> $fields     Campi di primo livello del form.
	 * @param array<string, string>               $ranges     Date salvate della risposta (`DateRanges::for_entry()`).
	 * @return void
	 */
	private static function add_range_columns( array &$values, array &$labels, array $detail_row, array $fields, array $ranges ): void {
		$id    = (string) $detail_row['id'];
		$field = null;
		$key   = $id;

		if ( isset( $detail_row['group'], $detail_row['field'], $detail_row['row'] ) ) {
			foreach ( RepeaterExpander::children( $fields[ (string) $detail_row['group'] ] ?? array() ) as $child ) {
				if ( (string) ( $child['id'] ?? '' ) === (string) $detail_row['field'] ) {
					$field = $child;
				}
			}

			$key = $detail_row['field'] . '__' . ( (int) $detail_row['row'] + 1 );
		} else {
			$field = $fields[ $id ] ?? null;
		}

		$value = is_scalar( $detail_row['value'] ?? null ) ? (string) $detail_row['value'] : '';

		if ( ! DateRanges::is_range_field( $field ) || '' === $value ) {
			return;
		}

		$dates = DateRanges::resolve( $ranges, $key, $value, $field );

		if ( null === $dates ) {
			return;
		}

		$label = $labels[ $id ];

		$values[ $id . ':start' ] = $dates['start'];
		/* translators: %s: label of a date range field. */
		$labels[ $id . ':start' ] = sprintf( __( '%s (start, ISO)', 'logicoo-form' ), $label );
		$values[ $id . ':end' ]   = $dates['end'];
		/* translators: %s: label of a date range field. */
		$labels[ $id . ':end' ] = sprintf( __( '%s (end, ISO)', 'logicoo-form' ), $label );
	}

	/**
	 * Ordine delle colonne (RP-017): quello di prima apparizione, tranne le colonne di un gruppo ripetibile
	 * (`{G}:{N}:{C}`, `Database\EntryDataFormatter`), che restano tutte insieme dove compare il gruppo, ordinate per riga N
	 * e, dentro la riga, per prima apparizione del campo. Così una risposta con più righe delle precedenti non sposta le
	 * sue colonne in fondo al file.
	 *
	 * @param array<int, int|string> $column_ids Id delle colonne nell'ordine di prima apparizione.
	 * @return array<int, int|string>
	 */
	public static function order_columns( array $column_ids ): array {
		$group_start = array();
		$child_order = array();
		$keys        = array();

		foreach ( $column_ids as $index => $column_id ) {
			$parts = explode( ':', (string) $column_id, 3 );

			if ( 3 === count( $parts ) && ctype_digit( $parts[1] ) ) {
				$group_start[ $parts[0] ]              = $group_start[ $parts[0] ] ?? $index;
				$child_order[ $parts[0] ][ $parts[2] ] = $child_order[ $parts[0] ][ $parts[2] ] ?? $index;
				$keys[ $index ]                        = array( $group_start[ $parts[0] ], (int) $parts[1], $child_order[ $parts[0] ][ $parts[2] ] );
				continue;
			}

			$keys[ $index ] = array( $index, 0, 0 );
		}

		$indexes = array_keys( $column_ids );

		usort(
			$indexes,
			static function ( int $a, int $b ) use ( $keys ): int {
				return $keys[ $a ] <=> $keys[ $b ];
			}
		);

		return array_map(
			static function ( int $index ) use ( $column_ids ) {
				return $column_ids[ $index ];
			},
			$indexes
		);
	}

	/**
	 * @return void
	 */
	private static function send_headers(): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::filename() . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: default-src 'none'" );
		header( 'Referrer-Policy: no-referrer' );
	}

	/**
	 * @return string
	 */
	private static function filename(): string {
		return sanitize_file_name( 'logicoo-form-entries-' . gmdate( 'Y-m-d' ) . '.csv' );
	}

	/**
	 * Prefissa con un apice i valori che inizierebbero con un carattere
	 * interpretabile come formula da un foglio di calcolo (`=`, `+`, `-`,
	 * `@`, TAB, CR) — protezione anti-CSV-injection.
	 *
	 * B-05: un numero (anche negativo o con il segno `+`) e un numero di telefono (`+39 333 123 4567`,
	 * `+33 (0)1 23 45 67 89`) restano come sono: contengono solo cifre, spazi e `.,()-`, quindi nessun
	 * foglio di calcolo può eseguire una funzione o un comando da quel valore.
	 *
	 * @param string $value Valore grezzo.
	 * @return string
	 */
	private static function csv_escape( string $value ): string {
		if ( '' === $value || ! in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return $value;
		}

		if ( 1 === preg_match( '/^[+-]?[0-9]+(?:[.,][0-9]+)*$/', $value ) || 1 === preg_match( '/^\+(?=(?:\D*\d){6})[0-9 ().-]+$/', $value ) ) {
			return $value;
		}

		return "'" . $value;
	}
}
