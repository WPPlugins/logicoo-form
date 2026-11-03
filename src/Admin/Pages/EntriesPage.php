<?php
/**
 * Schermata "Risposte ricevute" — elenco, filtro ed eliminazione delle
 * risposte salvate.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Admin\AttachmentDownloadController;
use LogicooForm\Database\EntryDataFormatter;
use LogicooForm\Database\EntryRepository;
use LogicooForm\Form\FormRepository;
use LogicooForm\ImportExport\CsvEntriesExporter;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Support\Capabilities;
use LogicooForm\Support\EntryAttachmentArchive;
use LogicooForm\Support\EntryDataKeys;
use LogicooForm\Support\EntryFileCleaner;
use LogicooForm\Support\Nonces;

/**
 * Schermata "Risposte ricevute" (l'export CSV è delegato a
 * `ImportExport\CsvEntriesExporter`, invocato da `handle_actions()` sullo
 * stesso `load-{hook}` di eliminazione/filtro).
 *
 * **Deviazione deliberata rispetto a `Admin\Pages\SettingsPage`**: l'
 * eliminazione (singola e bulk) non viene elaborata dentro `render()`, ma in
 * `handle_actions()`, agganciato all'azione `load-{hook}` da `Admin\MenuManager`
 * — quel hook viene eseguito **prima** che `admin-header.php` invii
 * l'intestazione della pagina, a differenza del callback della sotto-pagina
 * stessa (dove `SettingsPage::render()` è costretta a rinunciare al pattern
 * PRG, vedi il suo stesso docblock). Qui un vero redirect (`wp_safe_redirect()`
 * + `exit`) è quindi possibile ed è la scelta corretta per un'azione
 * distruttiva: evita il "Confermi di voler reinviare i dati del modulo?" del
 * browser se l'amministratore ricarica la pagina dopo un'eliminazione bulk.
 *
 * Elenco paginato (AU-M5): 50 risposte per pagina (filtro
 * `logicoo_form_entries_per_page`), `EntryRepository::find_page()` + `COUNT`.
 *
 * La cancellazione (singola e bulk) elimina anche i file collegati
 * (allegati/firma/PDF, AC-010) con `Support\EntryFileCleaner`, lo stesso
 * servizio di `Autoclean\AutocleanRunner`.
 */
final class EntriesPage {

	/**
	 * Slug della sotto-pagina di menu — unica fonte di verità, letta anche
	 * da `Admin\MenuManager` invece di ripetere la stringa.
	 *
	 * @var string
	 */
	public const MENU_SLUG = 'logicoo-form-entries';

	/**
	 * Nome del parametro GET/POST del filtro per formulario — `public`
	 * perché riusato anche da `ImportExport\CsvEntriesExporter` per rispettare
	 * lo stesso filtro nell'export, invece di ripetere la stringa.
	 *
	 * @var string
	 */
	public const FILTER_FIELD = 'logicoo_form_filter_form';

	/**
	 * Nome del parametro GET dell'eliminazione singola (id della risposta).
	 *
	 * @var string
	 */
	private const DELETE_QUERY_ARG = 'logicoo_form_delete';

	/**
	 * Nome/valore del pulsante che marca l'invio dell'eliminazione bulk.
	 *
	 * @var string
	 */
	private const BULK_SUBMIT_FIELD = 'logicoo_form_bulk_delete_submit';

	/**
	 * Nome del campo (array) degli id selezionati per l'eliminazione bulk.
	 *
	 * @var string
	 */
	private const BULK_IDS_FIELD = 'logicoo_form_entry_ids';

	/**
	 * Nome del parametro GET dell'esito mostrato dopo un redirect —
	 * distinto da `Admin\Notices::QUERY_KEY` (sistema di notice generico,
	 * non usato da questa pagina) per non confondere i due.
	 *
	 * @var string
	 */
	private const NOTICE_QUERY_ARG = 'logicoo_form_entries_notice';

	/**
	 * Nome del parametro GET del conteggio associato all'esito.
	 *
	 * @var string
	 */
	private const NOTICE_COUNT_ARG = 'logicoo_form_notice_count';

	/**
	 * Elabora un'eventuale eliminazione (singola o bulk) e redirige — mai
	 * chiamato direttamente, ma agganciato da `Admin\MenuManager` a
	 * `load-{hook}` della sotto-pagina, prima che qualunque output sia
	 * inviato (vedi il docblock della classe).
	 *
	 * @return void
	 */
	public static function handle_actions(): void {
		Capabilities::require_or_die();

		// No-op se il parametro dell'export non è presente; esce internamente (header CSV + exit) se lo è.
		CsvEntriesExporter::maybe_handle();

		// No-op se il parametro del download non è presente; esce internamente (header binario + exit) se lo è.
		AttachmentDownloadController::maybe_handle();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo marcatore di presenza, il nonce è verificato dentro process_addon_bulk_action() prima di qualunque azione.
		if ( isset( $_POST[ EntriesAddons::BULK_ACTION_FIELD ] ) ) {
			self::process_addon_bulk_action();
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo marcatore di presenza, il nonce è verificato dentro process_bulk_delete() prima di qualunque scrittura.
		if ( isset( $_POST[ self::BULK_SUBMIT_FIELD ] ) ) {
			self::process_bulk_delete();
			return;
		}

		if ( isset( $_GET[ self::DELETE_QUERY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo marcatore di presenza, il nonce è verificato dentro process_single_delete() prima di qualunque scrittura.
			self::process_single_delete();
		}
	}

	/**
	 * @return void
	 */
	private static function process_bulk_delete(): void {
		check_admin_referer( Nonces::ENTRIES_BULK_DELETE );

		$ids = array_map( 'absint', (array) wp_unslash( $_POST[ self::BULK_IDS_FIELD ] ?? array() ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato dalla riga precedente.

		// AC-010: file collegati (allegati/firma/PDF) eliminati prima delle righe, come in Autoclean.
		foreach ( self::repository()->find_by_ids( $ids ) as $row ) {
			EntryFileCleaner::delete_files_for_entry( $row );
		}

		$deleted = self::repository()->bulk_delete( $ids );

		self::redirect_with_notice( 'bulk_deleted', $deleted, absint( $_POST[ self::FILTER_FIELD ] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato sopra, questo valore serve solo a preservare il filtro attivo nel redirect.
	}

	/**
	 * QC-010 — azione in blocco di un addon: stesso nonce e stessa capability dell'eliminazione, azione fra quelle
	 * dichiarate per il form filtrato (mai senza un form scelto), poi `logicoo_form_entries_bulk_action` con i soli id
	 * selezionati che appartengono a quel form (QC-SEC-2).
	 *
	 * @return void
	 */
	private static function process_addon_bulk_action(): void {
		check_admin_referer( Nonces::ENTRIES_BULK_DELETE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verificato dalla riga precedente.
		$action  = sanitize_key( wp_unslash( (string) ( $_POST[ EntriesAddons::BULK_ACTION_FIELD ] ?? '' ) ) );
		$form_id = absint( $_POST[ self::FILTER_FIELD ] ?? 0 );
		$ids     = array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST[ self::BULK_IDS_FIELD ] ?? array() ) ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$actions = EntriesAddons::bulk_actions( $form_id );
		$ids     = isset( $actions[ $action ] ) ? self::ids_of_form( $ids, $form_id ) : array();

		if ( array() !== $ids ) {
			/**
			 * Azione in blocco di un addon sulle risposte selezionate (QC-010), dopo nonce e capability del core.
			 *
			 * @since 1.4.0
			 *
			 * @param string $action  Azione dichiarata con `logicoo_form_entries_bulk_actions`.
			 * @param int[]  $ids     Id delle risposte selezionate che appartengono a `$form_id`.
			 * @param int    $form_id Id del form filtrato (sempre > 0).
			 */
			do_action( 'logicoo_form_entries_bulk_action', $action, $ids, $form_id );
		}

		self::redirect_with_notice( 'bulk_action', count( $ids ), $form_id );
	}

	/**
	 * @param int[] $ids     Id selezionati.
	 * @param int   $form_id Id del form.
	 * @return int[] Gli id che esistono e appartengono a `$form_id`, nell'ordine ricevuto.
	 */
	private static function ids_of_form( array $ids, int $form_id ): array {
		$owned = array();

		foreach ( self::repository()->find_by_ids( $ids ) as $row ) {
			if ( (int) $row->form_id === $form_id ) {
				$owned[ (int) $row->id ] = true;
			}
		}

		return array_values(
			array_filter(
				array_unique( $ids ),
				static function ( int $id ) use ( $owned ): bool {
					return isset( $owned[ $id ] );
				}
			)
		);
	}

	/**
	 * @return void
	 */
	private static function process_single_delete(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- il valore seleziona solo quale azione nonce verificare subito sotto; nessuna scrittura avviene prima del controllo.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- questo metodo è invocato solo se isset( $_GET[ self::DELETE_QUERY_ARG ] ) è già vero (vedi `handle_actions()`), la chiave esiste sempre qui.
		$entry_id = absint( $_GET[ self::DELETE_QUERY_ARG ] );

		check_admin_referer( Nonces::entry_delete( $entry_id ) );

		// AC-010: stessa pulizia file di process_bulk_delete() sopra, per singola risposta.
		$row = self::repository()->find( $entry_id );

		if ( null !== $row ) {
			EntryFileCleaner::delete_files_for_entry( $row );
		}

		self::repository()->delete( $entry_id );

		self::redirect_with_notice( 'deleted', 1, absint( $_GET[ self::FILTER_FIELD ] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato sopra, questo valore serve solo a preservare il filtro attivo nel redirect.
	}

	/**
	 * @param string $notice         `'deleted'` o `'bulk_deleted'`.
	 * @param int    $count          Numero di risposte effettivamente eliminate.
	 * @param int    $filter_form_id Filtro per formulario attivo, da preservare nel redirect (`0` = nessun filtro).
	 * @return void
	 */
	private static function redirect_with_notice( string $notice, int $count, int $filter_form_id ): void {
		$args = array(
			'post_type'            => FormPostType::POST_TYPE,
			'page'                 => self::MENU_SLUG,
			self::NOTICE_QUERY_ARG => $notice,
			self::NOTICE_COUNT_ARG => $count,
		);

		if ( $filter_form_id > 0 ) {
			$args[ self::FILTER_FIELD ] = $filter_form_id;
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'edit.php' ) ) );
		exit;
	}

	/**
	 * Renderizza la schermata — chiamata dal callback registrato in
	 * `Admin\MenuManager`, dopo che `handle_actions()` ha già elaborato ed
	 * eventualmente rediretto.
	 *
	 * @return void
	 */
	public static function render(): void {
		Capabilities::require_or_die();

		$filter_form_id = isset( $_GET[ self::FILTER_FIELD ] ) ? absint( $_GET[ self::FILTER_FIELD ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filtro di sola lettura, nessuna scrittura.

		// AU-M5 — elenco paginato (il totale è un COUNT, mai tutte le righe in memoria).
		$per_page = self::per_page();
		// QC-010 — filtro per valore di un addon: totale e pagina da `EntryMeta`, mai leggendo tutte le risposte.
		$value_filter = EntriesAddons::selected_filter( $filter_form_id );
		$total        = null !== $value_filter
			? EntriesAddons::filtered_page( $filter_form_id, $value_filter, 1, 0 )['total']
			: ( $filter_form_id > 0 ? self::repository()->count_by_form( $filter_form_id ) : self::repository()->count_all() );
		$pages        = max( 1, (int) ceil( $total / $per_page ) );
		$paged        = min( $pages, max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filtro di sola lettura, nessuna scrittura.
		$entries      = null !== $value_filter
			? self::repository()->find_full_by_ids( EntriesAddons::filtered_page( $filter_form_id, $value_filter, $per_page, ( $paged - 1 ) * $per_page )['ids'] )
			: self::repository()->find_page( $filter_form_id, $per_page, ( $paged - 1 ) * $per_page );

		echo '<div class="wrap logicoo-form-entries">';
		echo '<h1>' . esc_html__( 'Entries', 'logicoo-form' ) . '</h1>';

		self::render_notice();
		self::render_filter_bar( $filter_form_id, array() !== $entries, $value_filter );

		if ( array() === $entries ) {
			echo '<p>' . esc_html__( 'No entries received yet.', 'logicoo-form' ) . '</p>';
		} else {
			self::render_table( $entries, $filter_form_id );
			self::render_pagination( $total, $paged, $pages, $filter_form_id, $value_filter );
		}

		self::render_modal_shell();
		echo '</div>';
	}

	/**
	 * Risposte per pagina (filtrabile).
	 *
	 * @return int
	 */
	private static function per_page(): int {
		/**
		 * Numero di risposte mostrate per pagina in "Risposte ricevute".
		 *
		 * @param int $per_page Valore predefinito (50).
		 */
		return max( 1, (int) apply_filters( 'logicoo_form_entries_per_page', 50 ) );
	}

	/**
	 * Navigazione tra le pagine dell'elenco (solo se ce n'è più di una).
	 *
	 * @param int                                   $total          Risposte totali (con il filtro attivo).
	 * @param int                                   $paged          Pagina corrente.
	 * @param int                                   $pages          Pagine totali.
	 * @param int                                   $filter_form_id Formulario selezionato (`0` = tutti).
	 * @param array{id: string, value: string}|null $value_filter Filtro per valore di un addon (QC-010), `null` se assente.
	 * @return void
	 */
	private static function render_pagination( int $total, int $paged, int $pages, int $filter_form_id, ?array $value_filter = null ): void {
		if ( $pages < 2 ) {
			return;
		}

		$base_args = array(
			'post_type' => FormPostType::POST_TYPE,
			'page'      => self::MENU_SLUG,
		);

		if ( $filter_form_id > 0 ) {
			$base_args[ self::FILTER_FIELD ] = $filter_form_id;
		}

		if ( null !== $value_filter ) {
			$base_args[ EntriesAddons::VALUE_FILTER_FIELD ] = rawurlencode( $value_filter['id'] . ':' . $value_filter['value'] );
		}

		$links = paginate_links(
			array(
				'base'    => add_query_arg( array_merge( $base_args, array( 'paged' => '%#%' ) ), admin_url( 'edit.php' ) ),
				'format'  => '',
				'current' => $paged,
				'total'   => $pages,
			)
		);

		echo '<div class="tablenav"><div class="tablenav-pages">';
		printf(
			'<span class="displaying-num">%s</span> ',
			esc_html(
				sprintf(
					/* translators: %s: total number of entries. */
					__( 'Total entries: %s', 'logicoo-form' ),
					number_format_i18n( $total )
				)
			)
		);
		echo wp_kses_post( (string) $links );
		echo '</div></div>';
	}

	/**
	 * Notice di conferma dopo un redirect di eliminazione (sola lettura,
	 * nessuna azione: il parametro GET viene solo letto e mai riutilizzato
	 * per una scrittura).
	 *
	 * @return void
	 */
	private static function render_notice(): void {
		if ( ! isset( $_GET[ self::NOTICE_QUERY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- sola lettura per un messaggio di conferma, nessuna scrittura.
			return;
		}

		$notice = sanitize_key( wp_unslash( (string) $_GET[ self::NOTICE_QUERY_ARG ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- vedi sopra.
		$count  = isset( $_GET[ self::NOTICE_COUNT_ARG ] ) ? absint( $_GET[ self::NOTICE_COUNT_ARG ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- vedi sopra.

		if ( 'deleted' === $notice ) {
			$message = __( 'Entry deleted.', 'logicoo-form' );
		} elseif ( 'bulk_deleted' === $notice ) {
			$message = sprintf(
				/* translators: %d: number of deleted entries. */
				_n( '%d entry deleted.', '%d entries deleted.', $count, 'logicoo-form' ),
				$count
			);
		} elseif ( 'bulk_action' === $notice ) {
			$message = sprintf(
				/* translators: %d: number of selected entries. */
				_n( 'Action applied to %d entry.', 'Action applied to %d entries.', $count, 'logicoo-form' ),
				$count
			);
		} else {
			return;
		}

		printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $message ) );
	}

	/**
	 * @param int                                   $filter_form_id Formulario attualmente selezionato (`0` = tutti).
	 * @param bool                                  $has_entries    Se `false`, il form di eliminazione bulk (`render_table()`) non viene
	 *                                                              renderizzato affatto: il pulsante "Elimina selezionate" qui sotto, che vi
	 *                                                              fa riferimento tramite l'attributo `form`, va quindi omesso.
	 * @param array{id: string, value: string}|null $value_filter Filtro per valore scelto (QC-010).
	 * @return void
	 */
	private static function render_filter_bar( int $filter_form_id, bool $has_entries, ?array $value_filter = null ): void {
		/** @var FormRepository $form_repository */
		$form_repository = Plugin::instance()->container()->get( 'form.repository' );
		$forms           = $form_repository->get_filter_options();

		echo '<form method="get" class="logicoo-form-entries-filter">';
		printf( '<input type="hidden" name="post_type" value="%s">', esc_attr( FormPostType::POST_TYPE ) );
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( self::MENU_SLUG ) );

		printf(
			'<label for="%1$s" class="screen-reader-text">%2$s</label>',
			esc_attr( self::FILTER_FIELD ),
			esc_html__( 'Filter by form', 'logicoo-form' )
		);
		printf( '<select id="%1$s" name="%1$s">', esc_attr( self::FILTER_FIELD ) );
		printf( '<option value="0">%s</option>', esc_html__( 'All forms', 'logicoo-form' ) );

		foreach ( $forms as $form_id => $label ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				$form_id, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ID post (int), reso sicuro dalla coercizione numerica di "%1$d".
				selected( $filter_form_id, $form_id, false ),
				esc_html( $label )
			);
		}

		echo '</select> ';
		self::render_value_filter( $filter_form_id, $value_filter );
		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Filter', 'logicoo-form' ) );

		if ( $filter_form_id > 0 ) {
			printf(
				' <a href="%s" class="button">%s</a>',
				esc_url(
					add_query_arg(
						array(
							'post_type' => FormPostType::POST_TYPE,
							'page'      => self::MENU_SLUG,
						),
						admin_url( 'edit.php' )
					)
				),
				esc_html__( 'Reset', 'logicoo-form' )
			);
		}

		echo '</form>';

		/*
		 * "Elimina selezionate" a destra di "Esporta CSV". Il pulsante
		 * vive fuori dal `<form class="logicoo-form-entries-bulk-form">`
		 * (che apre più sotto, in `render_table()`, solo se ci sono risposte):
		 * l'attributo HTML5 `form="…"` lo associa comunque a quel form per
		 * l'invio (nonce/checkbox selezionati inclusi), esattamente come se vi
		 * fosse annidato — nessuna differenza funzionale, solo di posizione nel
		 * markup. Omesso interamente se non ci sono risposte: il form a cui
		 * farebbe riferimento non esisterebbe.
		 */
		printf(
			'<p class="logicoo-form-entries-export"><a href="%s" class="button">%s</a>%s</p>',
			esc_url( CsvEntriesExporter::export_url( $filter_form_id ) ),
			esc_html__( 'Export CSV (respects the active filter)', 'logicoo-form' ),
			$has_entries
				? sprintf(
					' <button type="submit" name="%1$s" value="1" form="logicoo-form-entries-bulk-form" class="button" data-role="bulk-delete">%2$s</button>',
					esc_attr( self::BULK_SUBMIT_FIELD ),
					esc_html__( 'Delete selected', 'logicoo-form' )
				)
				: ''
		);
	}

	/**
	 * QC-010 — tendina dei filtri per valore degli addon, un gruppo per filtro (uno alla volta).
	 *
	 * @param int                                   $filter_form_id Form filtrato.
	 * @param array{id: string, value: string}|null $value_filter   Filtro scelto.
	 * @return void
	 */
	private static function render_value_filter( int $filter_form_id, ?array $value_filter ): void {
		$filters = EntriesAddons::filters( $filter_form_id );

		if ( array() === $filters ) {
			return;
		}

		$current = null !== $value_filter ? $value_filter['id'] . ':' . $value_filter['value'] : '';

		printf(
			'<label for="%1$s" class="screen-reader-text">%2$s</label><select id="%1$s" name="%1$s"><option value="">%3$s</option>',
			esc_attr( EntriesAddons::VALUE_FILTER_FIELD ),
			esc_html__( 'Filter by result', 'logicoo-form' ),
			esc_html__( 'All results', 'logicoo-form' )
		);

		foreach ( $filters as $id => $filter ) {
			printf( '<optgroup label="%s">', esc_attr( $filter['label'] ) );

			foreach ( $filter['options'] as $value => $label ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $id . ':' . $value ), selected( $current, $id . ':' . $value, false ), esc_html( $label ) );
			}

			echo '</optgroup>';
		}

		echo '</select> ';
	}

	/**
	 * @param object[] $entries        Righe grezze da `Database\EntryRepository`.
	 * @param int      $filter_form_id Filtro attivo, riportato come campo hidden nel form bulk (preservato nel redirect dopo l'eliminazione).
	 * @return void
	 */
	private static function render_table( array $entries, int $filter_form_id ): void {
		/** @var FormRepository $forms */
		$forms      = Plugin::instance()->container()->get( 'form.repository' );
		$field_meta = array();

		echo '<form method="post" id="logicoo-form-entries-bulk-form" class="logicoo-form-entries-bulk-form">';
		wp_nonce_field( Nonces::ENTRIES_BULK_DELETE );
		printf( '<input type="hidden" name="%1$s" value="%2$d">', esc_attr( self::FILTER_FIELD ), $filter_form_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $filter_form_id è tipizzato int, reso sicuro dalla coercizione numerica di "%2$d".

		echo '<table class="widefat striped logicoo-form-entries-table">';
		echo '<thead><tr>';
		printf(
			'<th class="check-column"><label class="screen-reader-text" for="logicoo-form-select-all-head">%1$s</label><input type="checkbox" id="logicoo-form-select-all-head" data-role="select-all"></th>',
			esc_html__( 'Select all', 'logicoo-form' )
		);
		echo '<th>' . esc_html__( 'ID', 'logicoo-form' ) . '</th>';
		echo '<th>' . esc_html__( 'Reference', 'logicoo-form' ) . '</th>';
		echo '<th>' . esc_html__( 'Form', 'logicoo-form' ) . '</th>';
		echo '<th>' . esc_html__( 'Date', 'logicoo-form' ) . '</th>';
		echo '<th>' . esc_html__( 'IP', 'logicoo-form' ) . '</th>';

		// QC-010 — colonne di un addon, solo con il filtro per form attivo.
		$columns = EntriesAddons::columns( $filter_form_id );

		foreach ( $columns as $label ) {
			echo '<th>' . esc_html( $label ) . '</th>';
		}

		echo '<th>' . esc_html__( 'Actions', 'logicoo-form' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $entries as $entry ) {
			$form_id = (int) $entry->form_id;

			if ( ! isset( $field_meta[ $form_id ] ) ) {
				$field_meta[ $form_id ] = EntryDataFormatter::build_field_meta_map( $form_id, $forms );
			}

			self::render_row( $entry, $field_meta[ $form_id ], $filter_form_id, $columns );
		}

		echo '</tbody></table>';

		self::render_bulk_toolbar( $filter_form_id );

		echo '</form>';
	}

	/**
	 * Barra con checkbox "seleziona tutto" + pulsante di eliminazione bulk,
	 * stampata sotto la tabella (decisione esplicita di
	 * `docs/UX-SPECIFICATION.md` §3.4, non solo in alto).
	 * La controparte "sopra" è divisa in due punti: il checkbox "Seleziona
	 * tutto" sta nella cella `.check-column` della riga di intestazione
	 * (`render_table()` — testo `screen-reader-text`, stesso pattern di
	 * WordPress core nelle proprie liste, allineamento con la colonna di
	 * selezione delle righe garantito dalla tabella stessa), mentre
	 * "Elimina selezionate" sta accanto a "Esporta CSV"
	 * (`render_filter_bar()`): non annidato dentro
	 * `<form id="logicoo-form-entries-bulk-form">`, vi resta associato
	 * tramite l'attributo HTML5 `form="…"`. Tutti i controlli sono
	 * sincronizzati da `assets/admin/js/entries.js`
	 * (`initSelectAll()`/`initBulkDeleteButtons()` interrogano
	 * `[data-role="select-all"]`/`[data-role="bulk-delete"]` ovunque si
	 * trovino nel DOM).
	 *
	 * @param int $filter_form_id Form filtrato, per le azioni in blocco degli addon (QC-010).
	 * @return void
	 */
	private static function render_bulk_toolbar( int $filter_form_id = 0 ): void {
		echo '<div class="logicoo-form-entries-toolbar">';
		printf(
			'<label><input type="checkbox" data-role="select-all"> %s</label> ',
			esc_html__( 'Select all', 'logicoo-form' )
		);
		printf(
			'<button type="submit" name="%1$s" value="1" class="button" data-role="bulk-delete">%2$s</button>',
			esc_attr( self::BULK_SUBMIT_FIELD ),
			esc_html__( 'Delete selected', 'logicoo-form' )
		);

		// QC-010 — azioni in blocco degli addon, nello stesso form (stesso nonce).
		foreach ( EntriesAddons::bulk_actions( $filter_form_id ) as $action => $label ) {
			printf(
				' <button type="submit" name="%1$s" value="%2$s" class="button">%3$s</button>',
				esc_attr( EntriesAddons::BULK_ACTION_FIELD ),
				esc_attr( $action ),
				esc_html( $label )
			);
		}

		echo '</div>';
	}

	/**
	 * @param object                              $entry          Riga grezza da `Database\EntryRepository`.
	 * @param array<string, array<string, mixed>> $field_meta      Mappa prodotta da `Database\EntryDataFormatter::build_field_meta_map()` per il formulario di questa risposta.
	 * @param int                                 $filter_form_id Filtro attivo, riportato nel link di eliminazione singola.
	 * @param array<string, string>               $columns        Colonne degli addon (QC-010).
	 * @return void
	 */
	private static function render_row( object $entry, array $field_meta, int $filter_form_id, array $columns = array() ): void {
		$entry_id  = (int) $entry->id;
		$data      = json_decode( (string) $entry->entry_data, true );
		$parts     = EntryDataKeys::split( is_array( $data ) ? $data : array() );
		$reference = $parts['reference'];

		$form_title = FormRepository::plain_title( (int) $entry->form_id );

		$rows = array_merge(
			EntryDataFormatter::build_detail_rows( $parts['values'], $field_meta, $parts['accessory'] ),
			EntryDataFormatter::result_rows( $parts['results'] ),
			// QC-010 — sezioni di un addon, dopo i risultati.
			EntriesAddons::detail_rows( (int) $entry->form_id, $entry_id, is_array( $data ) ? $data : array() )
		);
		$rows = self::resolve_attachment_urls( $rows, $entry_id );

		$delete_url = self::delete_url( $entry_id, $filter_form_id );
		// PD-006: stringa vuota se questa risposta non ha un PDF generato (funzionalità
		// disattivata per il form, o generazione fallita — Pdf\PdfGenerator::maybe_generate() lascia
		// `pdf_path` semplicemente vuoto in quel caso, mai un errore) — `entries.js` mostra il pulsante di
		// download solo quando questa stringa non è vuota, stesso principio già in uso per `signature`.
		$pdf_url = '' !== (string) $entry->pdf_path ? AttachmentDownloadController::url( $entry_id, 'pdf' ) : '';
		// AZ-002: "Download attachments" solo con almeno un allegato su disco e l'estensione zip.
		$zip_url = EntryAttachmentArchive::has_attachments( $entry ) ? AttachmentDownloadController::url( $entry_id, 'zip' ) : '';

		$payload = wp_json_encode(
			array(
				'id'        => $entry_id,
				'reference' => '' !== $reference ? $reference : '—',
				'form'      => $form_title,
				'date'      => self::format_date( (string) $entry->created_at ),
				'ip'        => '' !== (string) $entry->user_ip ? (string) $entry->user_ip : '—',
				'fields'    => $rows,
				'deleteUrl' => $delete_url,
				'pdfUrl'    => $pdf_url,
				'zipUrl'    => $zip_url,
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);

		printf( '<tr class="logicoo-form-entries-row" data-entry="%s">', esc_attr( (string) $payload ) );

		// Etichetta per i lettori di schermo, come le tabelle del core ("Seleziona …").
		printf(
			'<td class="check-column"><label class="screen-reader-text" for="logicoo-form-entry-cb-%2$d">%3$s</label><input type="checkbox" id="logicoo-form-entry-cb-%2$d" name="%1$s[]" value="%2$d"></td>',
			esc_attr( self::BULK_IDS_FIELD ),
			$entry_id, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $entry_id è tipizzato int, reso sicuro dalla coercizione numerica di "%2$d".
			esc_html(
				sprintf(
					/* translators: %s: entry number (e.g. "#42"). */
					__( 'Select entry %s', 'logicoo-form' ),
					'#' . $entry_id
				)
			)
		);
		printf( '<td>#%d</td>', $entry_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $entry_id è tipizzato int, reso sicuro dalla coercizione numerica di "%d".
		printf( '<td><code>%s</code></td>', esc_html( '' !== $reference ? $reference : '—' ) );
		printf( '<td>%s</td>', esc_html( $form_title ) );
		printf( '<td>%s</td>', esc_html( self::format_date( (string) $entry->created_at ) ) );
		printf( '<td>%s</td>', esc_html( '' !== (string) $entry->user_ip ? (string) $entry->user_ip : '—' ) );

		foreach ( array_keys( $columns ) as $key ) {
			printf( '<td>%s</td>', esc_html( EntriesAddons::cell( $key, $entry, is_array( $data ) ? $data : array(), $filter_form_id ) ) );
		}

		echo '<td class="logicoo-form-entries-actions">';
		printf(
			'<button type="button" class="button button-small" data-role="view-details">%s</button> ',
			esc_html__( 'Details', 'logicoo-form' )
		);
		printf(
			'<a href="%1$s" class="button button-small logicoo-form-entries-delete" data-role="delete-entry">%2$s</a>',
			esc_url( $delete_url ),
			esc_html__( 'Delete', 'logicoo-form' )
		);
		echo '</td>';
		echo '</tr>';
	}

	/**
	 * @return void
	 */
	private static function render_modal_shell(): void {
		echo '<div class="logicoo-form-entries-modal-overlay" data-role="entries-modal" hidden>';
		echo '<div class="logicoo-form-entries-modal" role="dialog" aria-modal="true" aria-labelledby="logicoo-form-entries-modal-title">';
		echo '<div class="logicoo-form-entries-modal-header">';
		echo '<h2 id="logicoo-form-entries-modal-title"></h2>';
		printf(
			'<button type="button" class="logicoo-form-entries-modal-close" data-role="close-modal" aria-label="%s">&times;</button>',
			esc_attr__( 'Close', 'logicoo-form' )
		);
		echo '</div>';
		// EM-001: il corpo scorre, quindi deve poter prendere il fuoco (tastiera: frecce, Pagina su/giù) e avere un nome.
		echo '<div class="logicoo-form-entries-modal-body" data-role="modal-body" tabindex="0" role="region" aria-labelledby="logicoo-form-entries-modal-title"></div>';
		echo '<div class="logicoo-form-entries-modal-footer" data-role="modal-footer"></div>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Formatta un `created_at` (formato SQL `YYYY-MM-DD HH:MM:SS`) secondo il
	 * formato data scelto nelle impostazioni globali del plugin
	 * (`logicoo_form_date_format`). M-02: `created_at` è UTC,
	 * `wp_date()` lo mostra nel fuso del sito e con i nomi dei mesi della
	 * lingua corrente. Usata anche dal CSV e dal dettaglio della risposta.
	 *
	 * @param string $created_at Valore grezzo di `created_at` (UTC).
	 * @return string
	 */
	public static function format_date( string $created_at ): string {
		/** @var SettingsRepository $settings */
		$settings  = Plugin::instance()->container()->get( 'settings.repository' );
		$format    = (string) $settings->get( 'logicoo_form_date_format' );
		$timestamp = strtotime( $created_at . ' UTC' );

		return false === $timestamp ? $created_at : (string) wp_date( $format . ' H:i', $timestamp );
	}

	/**
	 * Sostituisce `value` con un vero URL di download protetto per ogni riga
	 * "firma digitale" e aggiunge `files` (link di download protetti) per ogni riga "Allegati" (SG-006, docs/ARCHITECTURE.md §17.5/§17.7) — e rimuove
	 * sempre la chiave `raw` (`Database\EntryDataFormatter::build_detail_rows()`)
	 * prima che l'array raggiunga il payload JSON inviato al browser: il nome
	 * file interno nello storage protetto non deve mai essere esposto al
	 * client, solo l'URL nonceato che lo risolve lato server.
	 *
	 * @param array<int, array<string, mixed>> $rows     Righe prodotte da `Database\EntryDataFormatter::build_detail_rows()`.
	 * @param int                              $entry_id Identificativo della risposta.
	 * @return array<int, array<string, mixed>>
	 */
	private static function resolve_attachment_urls( array $rows, int $entry_id ): array {
		foreach ( $rows as &$row ) {
			// Un figlio di un gruppo (RP-015) porta id del campo, gruppo e posizione della riga.
			$field_id = (string) ( $row['field'] ?? $row['id'] );
			$group    = (string) ( $row['group'] ?? '' );
			$position = (int) ( $row['row'] ?? 0 );

			if ( 'signature' === ( $row['type'] ?? '' ) ) {
				$raw  = $row['raw'] ?? null;
				$path = is_array( $raw ) ? (string) ( $raw['path'] ?? '' ) : '';

				$row['value'] = '' !== $path
					? AttachmentDownloadController::url( $entry_id, 'signature', $field_id, 0, $group, $position )
					: '';
			}

			if ( 'file' === ( $row['type'] ?? '' ) ) {
				// Un link di download protetto (nonce + capability) per ogni file, mai il percorso interno.
				// Le risposte precedenti allo storage privato (solo `url` pubblico) non hanno un file
				// scaricabile: restano visibili solo per nome, nel testo già in `value`.
				$links = array();

				foreach ( array_values( (array) ( $row['raw'] ?? array() ) ) as $index => $file ) {
					if ( is_array( $file ) && '' !== (string) ( $file['path'] ?? '' ) ) {
						$links[] = array(
							'name' => sanitize_file_name( (string) ( $file['name'] ?? '' ) ),
							'url'  => AttachmentDownloadController::url( $entry_id, 'file', $field_id, (int) $index, $group, $position ),
						);
					}
				}

				$row['files'] = $links;
			}

			unset( $row['raw'], $row['field'], $row['group'], $row['row'] );
		}

		unset( $row );

		return $rows;
	}

	/**
	 * URL grezzo (non escapato) del link "Elimina". `wp_nonce_url()` applica
	 * sempre `esc_html()` (`&` → `&amp;`): va bene per il link nella riga
	 * della tabella (`esc_url()` all'output gestisce entrambe le forme), ma
	 * non per lo stesso valore nel payload JSON della modale (`deleteUrl`),
	 * che `entries.js` assegna a `deleteLink.href` senza ridecodificarlo.
	 * `html_entity_decode()` riporta il valore alla forma grezza (stessa
	 * soluzione di `Admin\AttachmentDownloadController::url()`).
	 *
	 * @param int $entry_id       Identificativo della risposta.
	 * @param int $filter_form_id Filtro attivo, riportato nel link di eliminazione singola.
	 * @return string
	 */
	private static function delete_url( int $entry_id, int $filter_form_id ): string {
		$args = array( self::DELETE_QUERY_ARG => $entry_id );

		if ( $filter_form_id > 0 ) {
			$args[ self::FILTER_FIELD ] = $filter_form_id;
		}

		$base = admin_url( 'edit.php?post_type=' . FormPostType::POST_TYPE . '&page=' . self::MENU_SLUG );

		return html_entity_decode( wp_nonce_url( add_query_arg( $args, $base ), Nonces::entry_delete( $entry_id ) ), ENT_QUOTES );
	}

	/**
	 * @return EntryRepository
	 */
	private static function repository(): EntryRepository {
		/** @var EntryRepository $repository */
		$repository = Plugin::instance()->container()->get( 'entries.repository' );

		return $repository;
	}
}
