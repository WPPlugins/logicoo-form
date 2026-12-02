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

use LogicooForm\Entries\SearchIndexer;
use LogicooForm\Admin\AttachmentDownloadController;
use LogicooForm\Database\EntryDataFormatter;
use LogicooForm\Database\EntryRepository;
use LogicooForm\Form\FormRepository;
use LogicooForm\ImportExport\CsvEntriesExporter;
use LogicooForm\Entries\EntryListQuery;
use LogicooForm\Entries\EntryStatus;
use LogicooForm\PostType\FormCategoryTaxonomy;
use LogicooForm\Places\PlacesSummary;
use LogicooForm\Places\Recount;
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
	 * Nome del parametro GET delle risposte che un'azione in blocco sugli stati non ha cambiato (BK-032).
	 *
	 * @var string
	 */
	private const NOTICE_FAILED_ARG = 'logicoo_form_notice_failed';

	/**
	 * Stato della lista in stampa, per link e campi nascosti (ES-010, FC-006).
	 *
	 * @var EntriesListState|null
	 */
	private static $state = null;

	/**
	 * Azione AJAX dell'aggiornamento in tempo reale della lista (ES-005).
	 *
	 * @var string
	 */
	public const LIST_ACTION = 'logicoo_form_entries_list';

	/**
	 * Aggancia l'endpoint della lista (solo utenti collegati).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::LIST_ACTION, array( self::class, 'handle_list' ) );
		EntriesStatus::register();
	}

	/**
	 * Lista per lo stato richiesto, stampata da `render_results()` come nella pagina (docs/ARCHITECTURE.md §53.5):
	 * nonce, poi capability, poi `{ html, total, announce, url }`. Il termine non va nei log né in un'opzione (ES-012).
	 *
	 * @return void
	 */
	public static function handle_list(): void {
		if ( false === check_ajax_referer( Nonces::ENTRIES_LIST, 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}

		if ( ! Capabilities::current_user_can_manage() ) {
			wp_send_json_error( null, 403 );
		}

		$state = EntriesListState::from_request( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificato sopra; ogni valore è pulito in EntriesListState::from_request().

		ob_start();
		$total = self::render_results( $state );
		$html  = (string) ob_get_clean();

		wp_send_json_success(
			array(
				'html'     => $html,
				'total'    => $total,
				'announce' => sprintf(
					/* translators: %s: number of entries matching the filters and the search. */
					_n( '%s entry found', '%s entries found', $total, 'logicoo-form' ),
					number_format_i18n( $total )
				),
				'url'      => $state->url(),
			)
		);
	}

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

		// ES — dichiarazioni degli addon cambiate: indice da ricostruire (docs/ARCHITECTURE.md §53.4).
		SearchIndexer::check_signature();

		// No-op se il parametro dell'export non è presente; esce internamente (header CSV + exit) se lo è.
		CsvEntriesExporter::maybe_handle();

		// No-op se il parametro del download non è presente; esce internamente (header binario + exit) se lo è.
		AttachmentDownloadController::maybe_handle();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo marcatore di presenza, il nonce è verificato dentro process_places_recount() prima di qualunque scrittura.
		if ( isset( $_POST[ PlacesSummary::RECOUNT_FIELD ] ) ) {
			self::process_places_recount();
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo marcatore di presenza, il nonce è verificato dentro process_status_bulk() prima di qualunque scrittura.
		if ( isset( $_POST[ EntriesStatus::BULK_FIELD ] ) ) {
			self::process_status_bulk();
			return;
		}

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
	 * BK-028 — "Recount" del riepilogo dei posti: nonce del form, capability già verificata da `handle_actions()`.
	 *
	 * @return void
	 */
	private static function process_places_recount(): void {
		$form_id = absint( wp_unslash( $_POST[ PlacesSummary::RECOUNT_FIELD ] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- il nonce, legato a questo id, è verificato sulla riga successiva.

		check_admin_referer( PlacesSummary::nonce_action( $form_id ) );

		$done = Recount::form( $form_id );

		wp_safe_redirect(
			add_query_arg(
				array(
					self::FILTER_FIELD     => $form_id,
					self::NOTICE_QUERY_ARG => $done ? 'places_recounted' : 'places_recount_failed',
				),
				admin_url( 'edit.php?post_type=' . FormPostType::POST_TYPE . '&page=logicoo-form-entries' )
			)
		);
		exit;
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

		self::redirect_with_notice( 'bulk_deleted', $deleted, EntriesListState::from_request( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato sopra, i filtri servono solo a ritrovare la stessa lista dopo il redirect.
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
		$action = sanitize_key( wp_unslash( (string) ( $_POST[ EntriesAddons::BULK_ACTION_FIELD ] ?? '' ) ) );
		$ids    = array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST[ self::BULK_IDS_FIELD ] ?? array() ) ) ) );
		// EL — il form filtrato, oppure quello della risposta guardata da sola (docs/ARCHITECTURE.md §55.2).
		$state = EntriesListState::from_request( $_POST );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$form_id = $state->form_id;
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

		self::redirect_with_notice( 'bulk_action', count( $ids ), $state );
	}

	/**
	 * BK-032 — "Mark as confirmed" e "Cancel" in blocco: stesso nonce del form in blocco, capability già verificata da
	 * `handle_actions()`, solo le risposte selezionate del form filtrato (o della risposta guardata da sola) e solo se il
	 * form tiene gli stati.
	 *
	 * @return void
	 */
	private static function process_status_bulk(): void {
		check_admin_referer( Nonces::ENTRIES_BULK_DELETE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verificato dalla riga precedente.
		$action = sanitize_key( wp_unslash( (string) ( $_POST[ EntriesStatus::BULK_FIELD ] ?? '' ) ) );
		$ids    = array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST[ self::BULK_IDS_FIELD ] ?? array() ) ) ) );
		$state  = EntriesListState::from_request( $_POST );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$ids    = in_array( $action, array( 'confirm', 'cancel' ), true ) && EntriesStatus::tracking( $state->form_id ) ? self::ids_of_form( $ids, $state->form_id ) : array();
		$result = EntriesStatus::apply_bulk( $action, $ids );

		self::redirect_with_notice( 'status_changed', $result['changed'], $state, array( self::NOTICE_FAILED_ARG => $result['failed'] ) );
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

		self::redirect_with_notice( 'deleted', 1, EntriesListState::from_request( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce già verificato sopra, i filtri servono solo a ritrovare la stessa lista dopo il redirect.
	}

	/**
	 * @param string             $notice         `'deleted'` o `'bulk_deleted'`.
	 * @param int                $count          Numero di risposte effettivamente eliminate.
	 * @param EntriesListState   $state Filtri e ricerca da ritrovare dopo il redirect (ES-010, FC-006).
	 * @param array<string, int> $extra Argomenti in più dell'avviso.
	 * @return void
	 */
	private static function redirect_with_notice( string $notice, int $count, EntriesListState $state, array $extra = array() ): void {
		wp_safe_redirect(
			$state->url(
				array_merge(
					array(
						self::NOTICE_QUERY_ARG => $notice,
						self::NOTICE_COUNT_ARG => $count,
					),
					$extra
				)
			)
		);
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

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filtri di sola lettura, nessuna scrittura.
		$state = EntriesListState::from_request( $_GET );

		echo '<div class="wrap logicoo-form-entries">';
		echo '<h1>' . esc_html__( 'Entries', 'logicoo-form' ) . '</h1>';

		self::render_notice();
		self::render_filter_bar( $state );
		// ES-009 — fuori dai risultati, così sopravvive all'aggiornamento: riceve il numero di risposte trovate.
		echo '<p class="screen-reader-text" data-role="entries-status" aria-live="polite" aria-atomic="true"></p>';
		echo '<div data-role="entries-results">';
		self::render_results( $state );
		echo '</div>';

		self::render_modal_shell();
		echo '</div>';
	}

	/**
	 * Risultati della lista per uno stato: avviso del recupero dell'indice, tabella o messaggio vuoto, paginazione
	 * (docs/ARCHITECTURE.md §53.5). Lo stesso metodo serve la pagina e l'aggiornamento in tempo reale (`handle_list()`).
	 *
	 * @param EntriesListState $state Filtri, ricerca e pagina.
	 * @return int Risposte trovate.
	 */
	public static function render_results( EntriesListState $state ): int {
		self::$state = $state;

		if ( $state->is_single_entry() && null !== $state->entry_row ) {
			return self::render_single_entry( $state );
		}

		if ( $state->entry_missing ) {
			// EL-004 — stesso testo per ogni id non trovato, senza dire perché.
			printf( '<div class="notice notice-warning inline"><p>%s</p></div>', esc_html__( 'This entry no longer exists.', 'logicoo-form' ) );
		}

		if ( $state->has_search() && SearchIndexer::pending_count() > 0 ) {
			// L'indice avanza anche con WP-Cron spento: un lotto breve prima di cercare.
			SearchIndexer::backfill( SearchIndexer::BATCH_SIZE, 5 );
			$pending = SearchIndexer::pending_count();

			if ( $pending > 0 ) {
				printf(
					'<div class="notice notice-info inline"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %s: number of entries not yet searchable. */
							_n( 'Search is still being prepared: %s entry is not searchable yet.', 'Search is still being prepared: %s entries are not searchable yet.', $pending, 'logicoo-form' ),
							number_format_i18n( $pending )
						)
					)
				);
			}
		}

		// BK-028 — riepilogo dei posti del form filtrato (nessuna stampa per i form senza posti).
		PlacesSummary::render( $state->form_id );

		$value_filter = null !== $state->value_filter
			? array(
				'addon' => $state->value_filter['addon'],
				'key'   => $state->value_filter['key'],
				'value' => $state->value_filter['value'],
			)
			: null;
		$query        = new EntryListQuery( $state->form_ids(), $value_filter, $state->terms(), $state->status, $state->locale );

		// AU-M5 — elenco paginato (il totale è un COUNT, mai tutte le righe in memoria).
		$per_page = self::per_page();
		$total    = $query->count();
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$paged    = min( $pages, $state->paged );
		$entries  = $query->page( $per_page, ( $paged - 1 ) * $per_page );

		self::render_export_bar( $state, array() !== $entries );

		if ( array() === $entries ) {
			if ( $state->has_search() ) {
				$message = __( 'No entries match your search.', 'logicoo-form' );
			} elseif ( $state->has_category() || null !== $state->value_filter || '' !== $state->status ) {
				$message = __( 'No entries match the selected filters.', 'logicoo-form' );
			} else {
				$message = __( 'No entries received yet.', 'logicoo-form' );
			}

			echo '<p class="logicoo-form-entries-empty">' . esc_html( $message ) . '</p>';

			return $total;
		}

		self::render_table( $entries, $state->form_id );
		self::render_pagination( $total, $paged, $pages, $state );

		return $total;
	}

	/**
	 * Traccia EL — la sola risposta dell'indirizzo (docs/ARCHITECTURE.md §55.3): avviso con "Show all entries" prima
	 * della tabella (EL-009), CSV del suo form (D2), la riga già letta dallo stato, niente paginazione.
	 *
	 * @param EntriesListState $state Stato con `entry_row`.
	 * @return int Sempre 1.
	 */
	private static function render_single_entry( EntriesListState $state ): int {
		printf(
			'<div class="notice notice-info inline"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %d: entry ID. */
					__( 'Showing entry #%d.', 'logicoo-form' ),
					$state->entry_id
				)
			),
			esc_url( ( new EntriesListState() )->url() ),
			esc_html__( 'Show all entries', 'logicoo-form' )
		);

		self::render_export_bar( $state, true );
		self::render_table( array( $state->entry_row ), $state->form_id );

		return 1;
	}

	/**
	 * CSV e "Delete selected" sopra la tabella, dentro i risultati: seguono la lista anche quando cambia senza
	 * ricaricare la pagina (M4).
	 *
	 * @param EntriesListState $state       Stato della lista.
	 * @param bool             $has_entries Ci sono risposte da selezionare.
	 * @return void
	 */
	private static function render_export_bar( EntriesListState $state, bool $has_entries ): void {
		$categories = FormCategoryTaxonomy::enabled();

		/*
		 * Il CSV rispetta form e categoria, mai la ricerca né il filtro per risultato (ES-011, FC-008). Il pulsante
		 * "Elimina selezionati" in alto appartiene al form in blocco tramite l'attributo `form`.
		 */
		printf(
			'<p class="logicoo-form-entries-export"><a href="%1$s" class="button">%2$s</a>%3$s</p>',
			esc_url( CsvEntriesExporter::export_url( $state->form_id, $state->has_category() ? $state->category : 0 ) ),
			esc_html( $categories ? __( 'Export CSV (form and category filters only)', 'logicoo-form' ) : __( 'Export CSV (form filter only)', 'logicoo-form' ) ),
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
	 * @param int              $total          Risposte totali (con il filtro attivo).
	 * @param int              $paged          Pagina corrente.
	 * @param int              $pages          Pagine totali.
	 * @param EntriesListState $state          Filtri e ricerca, riportati nei link.
	 * @return void
	 */
	private static function render_pagination( int $total, int $paged, int $pages, EntriesListState $state ): void {
		if ( $pages < 2 ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'    => $state->url( array( 'paged' => '%#%' ) ),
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
		} elseif ( 'places_recounted' === $notice ) {
			$message = __( 'Places recounted from the saved entries.', 'logicoo-form' );
		} elseif ( 'places_recount_failed' === $notice ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html__( 'The places could not be recounted. Try again in a moment.', 'logicoo-form' ) );

			return;
		} elseif ( 'status_changed' === $notice ) {
			$failed = isset( $_GET[ self::NOTICE_FAILED_ARG ] ) ? absint( $_GET[ self::NOTICE_FAILED_ARG ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- vedi sopra.

			if ( $failed > 0 ) {
				printf(
					'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %d: number of entries whose status did not change. */
							_n( 'The status of %d entry could not be changed, for example because its places are no longer free. Open the entry to see why.', 'The status of %d entries could not be changed, for example because their places are no longer free. Open each entry to see why.', $failed, 'logicoo-form' ),
							$failed
						)
					)
				);
			}

			$message = sprintf(
				/* translators: %d: number of entries whose status changed. */
				_n( 'Status changed for %d entry.', 'Status changed for %d entries.', $count, 'logicoo-form' ),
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
	 * Barra dei filtri: ricerca (ES-001), categoria (FC-006), form, risultato di un addon, "Filter" e "Reset"; sotto,
	 * CSV e "Delete selected".
	 *
	 * @param EntriesListState $state Stato della lista.
	 * @return void
	 */
	private static function render_filter_bar( EntriesListState $state ): void {
		/** @var FormRepository $form_repository */
		$form_repository = Plugin::instance()->container()->get( 'form.repository' );
		$forms           = $form_repository->get_filter_options();
		$categories      = FormCategoryTaxonomy::enabled();
		$form_category   = $categories ? FormCategoryTaxonomy::of_forms( array_keys( $forms ) ) : array();

		/*
		 * FC-006 — con una categoria scelta, i form delle altre sono nascosti e disattivati (più quello già scelto, per
		 * non nasconderlo). Restano nel DOM perché `entries.js` li rimostra quando cambia la categoria.
		 */
		$allowed = $categories && $state->has_category() ? array_flip( FormCategoryTaxonomy::form_ids( $state->category ) ) : null;

		echo '<form method="get" class="logicoo-form-entries-filter" data-role="entries-filter">';
		printf( '<input type="hidden" name="post_type" value="%s">', esc_attr( FormPostType::POST_TYPE ) );
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( self::MENU_SLUG ) );

		// ES-001 — ricerca, nel form GET dei filtri: funziona anche senza JavaScript (ES-006).
		$declared    = array_filter( wp_list_pluck( SearchIndexer::declarations(), 'label' ) );
		$describedby = array() !== $declared ? ' aria-describedby="logicoo-form-search-help"' : '';

		printf(
			'<label for="%1$s" class="screen-reader-text">%2$s</label><input type="search" id="%1$s" name="%1$s" value="%3$s" maxlength="%4$d"%5$s data-role="entries-search"> ',
			esc_attr( EntriesListState::SEARCH_FIELD ),
			esc_html__( 'Search entries', 'logicoo-form' ),
			esc_attr( $state->search ),
			(int) EntriesListState::MAX_SEARCH_LENGTH,
			$describedby // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributo costante.
		);

		if ( $categories ) {
			printf(
				'<label for="%1$s" class="screen-reader-text">%2$s</label><select id="%1$s" name="%1$s" data-role="entries-category"><option value="">%3$s</option>',
				esc_attr( EntriesListState::CATEGORY_FIELD ),
				esc_html__( 'Filter by category', 'logicoo-form' ),
				esc_html__( 'All categories', 'logicoo-form' )
			);

			foreach ( FormCategoryTaxonomy::options() as $term_id => $name ) {
				printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $term_id, selected( $state->category, $term_id, false ), esc_html( $name ) );
			}

			printf( '<option value="%1$s"%2$s>%3$s</option></select> ', esc_attr( FormCategoryTaxonomy::NONE ), selected( $state->category, FormCategoryTaxonomy::NONE, false ), esc_html__( 'No category', 'logicoo-form' ) );
		}

		printf(
			'<label for="%1$s" class="screen-reader-text">%2$s</label>',
			esc_attr( self::FILTER_FIELD ),
			esc_html__( 'Filter by form', 'logicoo-form' )
		);
		printf( '<select id="%1$s" name="%1$s" data-role="entries-form">', esc_attr( self::FILTER_FIELD ) );
		printf( '<option value="0">%s</option>', esc_html__( 'All forms', 'logicoo-form' ) );

		foreach ( $forms as $form_id => $label ) {
			printf(
				'<option value="%1$d"%2$s%3$s%4$s>%5$s</option>',
				$form_id, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ID post (int), reso sicuro dalla coercizione numerica di "%1$d".
				selected( $state->form_id, $form_id, false ),
				$categories ? sprintf( ' data-lf-category="%s"', esc_attr( 0 === ( $form_category[ $form_id ] ?? 0 ) ? FormCategoryTaxonomy::NONE : (string) $form_category[ $form_id ] ) ) : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributo escapato qui.
				null !== $allowed && ! isset( $allowed[ $form_id ] ) && $form_id !== $state->form_id ? ' hidden disabled' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributi costanti.
				esc_html( $label )
			);
		}

		echo '</select> ';
		self::render_value_filter( $state->form_id, $state->value_filter );
		EntriesStatus::render_filter( $state );
		self::render_locale_filter( $state );
		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Filter', 'logicoo-form' ) );

		if ( $state->is_filtered() ) {
			printf(
				' <a href="%s" class="button">%s</a>',
				esc_url( ( new EntriesListState() )->url() ),
				esc_html__( 'Reset', 'logicoo-form' )
			);
		}

		if ( array() !== $declared ) {
			printf(
				'<p class="description" id="logicoo-form-search-help">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: comma-separated list of extra data searched (e.g. "Transaction ID"). */
						__( 'The search also looks in: %s.', 'logicoo-form' ),
						implode( ', ', $declared )
					)
				)
			);
		}

		echo '</form>';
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
		// Senza `_wp_http_referer`: nell'aggiornamento in tempo reale sarebbe `admin-ajax.php`; il redirect usa lo stato.
		wp_nonce_field( Nonces::ENTRIES_BULK_DELETE, '_wpnonce', false );
		// ES-010, FC-006 — tutti i filtri, così il redirect dopo l'eliminazione ritrova la stessa lista.
		echo self::state()->hidden_fields(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- campi già escapati in EntriesListState::hidden_fields().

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

		// ML-004 — lingua della risposta, solo con un plugin multilingue e più lingue.
		if ( \LogicooForm\I18n\EntryLocale::shown_in_admin() ) {
			echo '<th>' . esc_html__( 'Language', 'logicoo-form' ) . '</th>';
		}

		// BK-032 — stato, solo con il filtro per form attivo su un form che tiene gli stati (come le colonne degli addon).
		$status_column = $filter_form_id > 0 && EntriesStatus::tracking( $filter_form_id );

		if ( $status_column ) {
			echo '<th>' . esc_html__( 'Status', 'logicoo-form' ) . '</th>';
		}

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

			self::render_row( $entry, $field_meta[ $form_id ], $filter_form_id, $columns, $status_column );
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

		// BK-032 — stati in blocco, nello stesso form (stesso nonce).
		EntriesStatus::render_bulk_buttons( $filter_form_id );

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
	 * @param bool                                $status_column  Cella dello stato (BK-032).
	 * @return void
	 */
	private static function render_row( object $entry, array $field_meta, int $filter_form_id, array $columns = array(), bool $status_column = false ): void {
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
				// ML-004 — lingua, solo quando Risposte la mostra.
				'language'  => \LogicooForm\I18n\EntryLocale::shown_in_admin() ? \LogicooForm\I18n\EntryLocale::label_of( $entry_id ) : '',
				'fields'    => $rows,
				'deleteUrl' => $delete_url,
				'pdfUrl'    => $pdf_url,
				'zipUrl'    => $zip_url,
				// BK-032 — stato, storico e pulsanti, solo per i form che tengono gli stati.
				'status'    => EntriesStatus::payload( $entry_id, (int) $entry->form_id ),
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);

		// EL-002 — vista dal link di una risposta: `entries.js` apre subito la sua modale (docs/ARCHITECTURE.md §55.4).
		printf(
			'<tr class="logicoo-form-entries-row" data-entry="%1$s"%2$s>',
			esc_attr( (string) $payload ),
			self::state()->entry_id === $entry_id ? ' data-lf-open="1"' : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributo costante.
		);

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

		if ( \LogicooForm\I18n\EntryLocale::shown_in_admin() ) {
			printf( '<td>%s</td>', esc_html( \LogicooForm\I18n\EntryLocale::label_of( $entry_id ) ) );
		}

		if ( $status_column ) {
			printf( '<td data-role="entry-status">%s</td>', esc_html( EntryStatus::label( EntryStatus::get( $entry_id ) ) ) );
		}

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
	 * Tendina del filtro per lingua (ML-004), solo quando Risposte mostra le lingue.
	 *
	 * @param EntriesListState $state Stato della lista.
	 * @return void
	 */
	private static function render_locale_filter( EntriesListState $state ): void {
		if ( ! \LogicooForm\I18n\EntryLocale::shown_in_admin() ) {
			return;
		}

		printf(
			'<label for="%1$s" class="screen-reader-text">%2$s</label><select id="%1$s" name="%1$s"><option value="">%3$s</option>',
			esc_attr( EntriesListState::LOCALE_FIELD ),
			esc_html__( 'Filter by language', 'logicoo-form' ),
			esc_html__( 'All languages', 'logicoo-form' )
		);

		foreach ( \LogicooForm\I18n\Backends::active()->languages() as $locale => $name ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $locale ), selected( $state->locale, $locale, false ), esc_html( $name ) );
		}

		echo '</select> ';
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
		unset( $filter_form_id );

		return html_entity_decode( wp_nonce_url( self::state()->url( array( self::DELETE_QUERY_ARG => $entry_id ) ), Nonces::entry_delete( $entry_id ) ), ENT_QUOTES );
	}

	/**
	 * Stato della lista che si sta stampando (vuoto fuori da `render_results()`).
	 *
	 * @return EntriesListState
	 */
	private static function state(): EntriesListState {
		return self::$state ?? new EntriesListState();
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
