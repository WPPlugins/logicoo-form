<?php
/**
 * Enqueue degli asset admin.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Admin\MetaBoxes\FormCategoryMetaBox;
use LogicooForm\Admin\Pages\EntriesPage;
use LogicooForm\Fields\ChoiceOptions;
use LogicooForm\Fields\FieldTypeRegistry;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Form\AddonConfig;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Form\FormRepository;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\PostType\FormCategoryTaxonomy;
use LogicooForm\Submission\EntryResults;
use LogicooForm\Support\AssetVersion;
use LogicooForm\Support\Nonces;
use LogicooForm\Support\PhonePrefixes;

/**
 * Carica CSS/JS admin solo sulle schermate del plugin che ne hanno
 * davvero bisogno — mai su tutte le pagine di wp-admin (vedi
 * docs/ARCHITECTURE.md §4.15). Enqueue condizionato: schermata di modifica
 * di un formulario (builder, notifiche email, limiti, configurazione, CSS
 * personalizzato) e schermate del plugin (Risposte, Importazione,
 * Statistiche, Impostazioni).
 */
final class Assets {

	/**
	 * Handle di `assets/admin/js/escape.js` (A-03), pubblico: un addon lo può
	 * dichiarare come dipendenza per usare `window.LogicooFormEscape`.
	 */
	public const ESCAPE_HANDLE = 'logicoo-form-admin-escape';

	/**
	 * Handle di `assets/admin/js/preserve-focus.js` (P-18): ridisegno dei pannelli Notifiche e Limiti senza perdere il fuoco.
	 */
	private const PRESERVE_FOCUS_HANDLE = 'logicoo-form-admin-preserve-focus';

	/**
	 * Handle di `assets/admin/js/conditions-editor.js` (QC-026), pubblico: un addon lo dichiara come dipendenza per
	 * usare `window.LogicooFormConditionsEditor` nella modifica di un form (stesso editor delle notifiche).
	 */
	public const CONDITIONS_EDITOR_HANDLE = 'logicoo-form-conditions-editor';

	/**
	 * Stringhe delle notifiche passate all'editor comune (il suggerimento "nessuna condizione" lo dà chi lo usa).
	 *
	 * @var string[]
	 */
	private const CONDITIONS_EDITOR_STRINGS = array( 'conditionsTitle', 'conditionsLogicAnd', 'conditionsLogicOr', 'addCondition', 'removeCondition', 'conditionTargetLabel', 'conditionTypeLabel', 'conditionTypeAny', 'conditionTypeSpecific', 'conditionTypeNot', 'conditionTypeGreater', 'conditionTypeGte', 'conditionTypeLess', 'conditionValuePlaceholder' );

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'maybe_enqueue_builder' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'maybe_enqueue_entries' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'maybe_enqueue_settings' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'maybe_enqueue_import' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'maybe_enqueue_statistics' ) );
	}

	/**
	 * Carica gli asset del builder solo sulla schermata di modifica di un
	 * formulario (`post.php`/`post-new.php` con post type `logicoo_form_form`).
	 *
	 * @param string $hook_suffix Identificativo della schermata admin corrente.
	 * @return void
	 */
	public static function maybe_enqueue_builder( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$screen = get_current_screen();

		if ( ! $screen instanceof \WP_Screen || FormPostType::POST_TYPE !== $screen->post_type ) {
			return;
		}

		self::enqueue_builder_assets();
		self::enqueue_notifications_assets();
		self::enqueue_form_settings_assets();
		self::enqueue_limits_assets();
		self::enqueue_unsaved_changes_assets();
		self::enqueue_category_assets();
	}

	/**
	 * Creazione rapida della categoria nel riquadro "Category" (FC-003), solo con la funzione accesa.
	 *
	 * @return void
	 */
	private static function enqueue_category_assets(): void {
		if ( ! FormCategoryTaxonomy::enabled() ) {
			return;
		}

		$base_dir = LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/';

		wp_enqueue_script( 'logicoo-form-category', LOGICOO_FORM_PLUGIN_URL . 'assets/admin/js/form-category.js', array(), AssetVersion::for_file( $base_dir . 'js/form-category.js' ), true );
		wp_localize_script(
			'logicoo-form-category',
			'LogicooFormCategoryData',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'action'       => FormCategoryMetaBox::AJAX_ACTION,
				'nonce'        => wp_create_nonce( Nonces::FORM_CATEGORY_ADD ),
				'emptyName'    => __( 'Enter a category name.', 'logicoo-form' ),
				'genericError' => __( 'The category could not be created.', 'logicoo-form' ),
				/* translators: %s: category name. */
				'created'      => __( 'Category "%s" created and selected.', 'logicoo-form' ),
			)
		);
	}

	/**
	 * Avviso di modifiche non salvate su tutta la schermata del form (UC, `docs/ARCHITECTURE.md` §40): modulo autonomo,
	 * nessuna dipendenza, nessuna stringa (la finestra è quella del browser).
	 *
	 * @return void
	 */
	private static function enqueue_unsaved_changes_assets(): void {
		$base_dir = LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/';

		wp_enqueue_script( 'logicoo-form-unsaved-changes', LOGICOO_FORM_PLUGIN_URL . 'assets/admin/js/unsaved-changes.js', array(), AssetVersion::for_file( $base_dir . 'js/unsaved-changes.js' ), true );
	}

	/**
	 * Enqueue di CSS/JS del builder, nell'ordine di dipendenza corretto —
	 * nessuna pipeline di build: i file sorgente sono gli stessi serviti
	 * (docs/ARCHITECTURE.md §4.21).
	 *
	 * @return void
	 */
	private static function enqueue_builder_assets(): void {
		$base_url = LOGICOO_FORM_PLUGIN_URL . 'assets/admin/';
		$base_dir = LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/';

		self::enqueue_admin_tokens();
		self::register_escape_script();

		wp_enqueue_style( 'logicoo-form-builder', $base_url . 'css/builder.css', array( 'logicoo-form-admin-tokens' ), AssetVersion::for_file( $base_dir . 'css/builder.css' ) );

		wp_enqueue_script( 'logicoo-form-builder-state', $base_url . 'js/builder/state.js', array( self::ESCAPE_HANDLE ), AssetVersion::for_file( $base_dir . 'js/builder/state.js' ), true );

		wp_enqueue_script(
			'logicoo-form-builder-conditions',
			$base_url . 'js/builder/conditions.js',
			array( 'logicoo-form-builder-state' ),
			AssetVersion::for_file( $base_dir . 'js/builder/conditions.js' ),
			true
		);

		/*
		 * SC-001–SC-007 (docs/ARCHITECTURE.md §15.6): editor delle opzioni
		 * (incluse le fasce di prezzo a scaglioni), estratto da `fields.js`.
		 * Caricato prima di `source-fields.js`: `fieldHasNumericOption()`
		 * (un'opzione a scaglioni è una sorgente valida del Totale) chiama
		 * `LFB.Options.tiersAreValid()`.
		 */
		wp_enqueue_script(
			'logicoo-form-builder-options',
			$base_url . 'js/builder/options-editor.js',
			array( 'logicoo-form-builder-state' ),
			AssetVersion::for_file( $base_dir . 'js/builder/options-editor.js' ),
			true
		);

		wp_enqueue_script(
			'logicoo-form-builder-source-fields',
			$base_url . 'js/builder/source-fields.js',
			array( 'logicoo-form-builder-state', 'logicoo-form-builder-options' ),
			AssetVersion::for_file( $base_dir . 'js/builder/source-fields.js' ),
			true
		);

		// HD-010 (docs/ARCHITECTURE.md §38.3): barra di formattazione della descrizione, usata da `fields.js`.
		wp_enqueue_script(
			'logicoo-form-builder-description-toolbar',
			$base_url . 'js/builder/description-toolbar.js',
			array( 'logicoo-form-builder-state' ),
			AssetVersion::for_file( $base_dir . 'js/builder/description-toolbar.js' ),
			true
		);

		// BK-001…BK-008 (docs/ARCHITECTURE.md §56.2): regole del calendario del campo Data, usate da `fields.js`.
		wp_enqueue_script(
			'logicoo-form-builder-date-calendar',
			$base_url . 'js/builder/date-calendar-editor.js',
			array( 'logicoo-form-builder-state' ),
			AssetVersion::for_file( $base_dir . 'js/builder/date-calendar-editor.js' ),
			true
		);

		wp_enqueue_script(
			'logicoo-form-builder-fields',
			$base_url . 'js/builder/fields.js',
			array( 'logicoo-form-builder-state', 'logicoo-form-builder-conditions', 'logicoo-form-builder-source-fields', 'logicoo-form-builder-options', 'logicoo-form-builder-description-toolbar', 'logicoo-form-builder-date-calendar' ),
			AssetVersion::for_file( $base_dir . 'js/builder/fields.js' ),
			true
		);

		wp_enqueue_script(
			'logicoo-form-builder-move-menu',
			$base_url . 'js/builder/move-menu.js',
			array( 'logicoo-form-builder-state' ),
			AssetVersion::for_file( $base_dir . 'js/builder/move-menu.js' ),
			true
		);

		wp_enqueue_script(
			'logicoo-form-builder-placement-modal',
			$base_url . 'js/builder/placement-modal.js',
			array( 'logicoo-form-builder-state' ),
			AssetVersion::for_file( $base_dir . 'js/builder/placement-modal.js' ),
			true
		);

		wp_enqueue_script(
			'logicoo-form-builder-resize',
			$base_url . 'js/builder/resize.js',
			array( 'logicoo-form-builder-state' ),
			AssetVersion::for_file( $base_dir . 'js/builder/resize.js' ),
			true
		);

		// RO-001…RO-004 (docs/ARCHITECTURE.md §37): funzioni pure del riordino delle pagine, usate da `render.js`.
		wp_enqueue_script(
			'logicoo-form-builder-page-order',
			$base_url . 'js/builder/page-order.js',
			array( 'logicoo-form-builder-state' ),
			AssetVersion::for_file( $base_dir . 'js/builder/page-order.js' ),
			true
		);

		wp_enqueue_script(
			'logicoo-form-builder-render',
			$base_url . 'js/builder/render.js',
			array(
				'logicoo-form-builder-state',
				'logicoo-form-builder-fields',
				'logicoo-form-builder-move-menu',
				'logicoo-form-builder-placement-modal',
				'logicoo-form-builder-resize',
				'logicoo-form-builder-page-order',
				'wp-a11y',
			),
			AssetVersion::for_file( $base_dir . 'js/builder/render.js' ),
			true
		);

		wp_localize_script( 'logicoo-form-builder-state', 'LogicooFormBuilderData', self::builder_data() );
	}

	/**
	 * Enqueue di CSS/JS della meta box "Notifiche Email" —
	 * modulo autonomo, nessuna dipendenza dagli script del builder (namespace
	 * JS separato, `window.LogicooFormNotifications`).
	 *
	 * @return void
	 */
	private static function enqueue_notifications_assets(): void {
		$base_url = LOGICOO_FORM_PLUGIN_URL . 'assets/admin/';
		$base_dir = LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/';

		self::enqueue_admin_tokens();
		self::register_escape_script();

		wp_enqueue_style( 'logicoo-form-notifications', $base_url . 'css/notifications.css', array( 'logicoo-form-admin-tokens' ), AssetVersion::for_file( $base_dir . 'css/notifications.css' ) );
		$data = self::notifications_data();

		// QC-026 — editor delle condizioni comune, con gli stessi bersagli e le stesse stringhe delle notifiche.
		wp_register_script( self::CONDITIONS_EDITOR_HANDLE, $base_url . 'js/conditions-editor.js', array( self::ESCAPE_HANDLE, self::PRESERVE_FOCUS_HANDLE ), AssetVersion::for_file( $base_dir . 'js/conditions-editor.js' ), true );
		wp_localize_script(
			self::CONDITIONS_EDITOR_HANDLE,
			'LogicooFormConditionsEditorData',
			array(
				'targets' => $data['fields'],
				'i18n'    => array_merge( array_intersect_key( $data['i18n'], array_flip( self::CONDITIONS_EDITOR_STRINGS ) ), array( 'noConditions' => '' ) ),
			)
		);

		// NB-001, NB-002 — editor classico di WordPress per il corpo; Libreria media solo per chi può caricare file.
		wp_enqueue_editor();

		if ( current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}

		wp_enqueue_script( 'logicoo-form-notifications', $base_url . 'js/notifications.js', array( self::ESCAPE_HANDLE, self::PRESERVE_FOCUS_HANDLE, self::CONDITIONS_EDITOR_HANDLE, 'editor', 'wp-a11y' ), AssetVersion::for_file( $base_dir . 'js/notifications.js' ), true );

		wp_localize_script( 'logicoo-form-notifications', 'LogicooFormNotificationsData', $data );
	}

	/**
	 * Enqueue di CSS/JS della meta box "Limiti di invio" (LI-XXX) — modulo
	 * autonomo, nessuna dipendenza dagli script del builder o delle notifiche
	 * (namespace JS separato, `window.LogicooFormLimits`).
	 *
	 * @return void
	 */
	private static function enqueue_limits_assets(): void {
		$base_url = LOGICOO_FORM_PLUGIN_URL . 'assets/admin/';
		$base_dir = LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/';

		self::enqueue_admin_tokens();
		self::register_escape_script();

		wp_enqueue_style( 'logicoo-form-limits', $base_url . 'css/limits.css', array( 'logicoo-form-admin-tokens' ), AssetVersion::for_file( $base_dir . 'css/limits.css' ) );
		wp_enqueue_script( 'logicoo-form-limits', $base_url . 'js/limits.js', array( self::ESCAPE_HANDLE, self::PRESERVE_FOCUS_HANDLE ), AssetVersion::for_file( $base_dir . 'js/limits.js' ), true );

		wp_localize_script( 'logicoo-form-limits', 'LogicooFormLimitsData', self::limits_data() );
	}

	/**
	 * Enqueue del CSS della meta box "Configurazione formulario" + il color
	 * picker nativo di WordPress sui campi colore (vedi
	 * `enqueue_color_picker()`). Gli altri controlli restano nativi
	 * (`<select>`, testo, ecc.), stesso approccio già scelto per
	 * `Admin\Pages\SettingsPage`.
	 *
	 * @return void
	 */
	private static function enqueue_form_settings_assets(): void {
		self::enqueue_admin_tokens();

		/*
		 * PD-003/PD-004: registra gli script/stili
		 * core del frame `wp.media` (libreria immagini) — unico consumatore
		 * attuale, il controllo `pdf_logo_id` (`FormSettingsMetaBox::render_media()`).
		 * Condizionato alla stessa schermata delle altre asset di questo
		 * metodo, mai globale (docs/ARCHITECTURE.md §4.15).
		 */
		wp_enqueue_media();

		wp_enqueue_style(
			'logicoo-form-form-settings',
			LOGICOO_FORM_PLUGIN_URL . 'assets/admin/css/form-settings.css',
			array( 'logicoo-form-admin-tokens' ),
			AssetVersion::for_file( LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/css/form-settings.css' )
		);

		/*
		 * Raggruppamento visivo del gruppo "Pulsanti":
		 * deve girare prima dell'inizializzazione del color picker (Iris
		 * avvolge ogni `.logicoo-form-color-picker` in un wrapper proprio
		 * al `DOMContentLoaded`) — dichiarato come dipendenza di
		 * `logicoo-form-color-picker` cosi il tag <script> di questo file
		 * precede quello di `color-picker.js` nel markup, ed entrambi gli
		 * handler `DOMContentLoaded` eseguono nello stesso ordine di
		 * registrazione.
		 */
		wp_enqueue_script(
			'logicoo-form-form-settings-groups',
			LOGICOO_FORM_PLUGIN_URL . 'assets/admin/js/form-settings.js',
			array(),
			AssetVersion::for_file( LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/js/form-settings.js' ),
			true
		);

		wp_localize_script( 'logicoo-form-form-settings-groups', 'LogicooFormFormSettingsData', self::form_settings_data() );

		self::enqueue_color_picker( array( 'logicoo-form-form-settings-groups' ) );
	}

	/**
	 * @return array<string, array<string, string>>
	 */
	private static function form_settings_data(): array {
		return array(
			'buttonLabels' => array(
				'next'          => __( 'Next', 'logicoo-form' ),
				'prev'          => __( 'Back', 'logicoo-form' ),
				'submit'        => __( 'Submit', 'logicoo-form' ),
				// Pulsante "Cancella" del campo "Firma digitale".
				'clear'         => __( 'Clear (signature)', 'logicoo-form' ),
				// Pulsante "Salva e continua" (SV-XXX) — stesso schema visivo di next/prev/submit/clear.
				'save_continue' => __( 'Save and continue', 'logicoo-form' ),
			),
			// PD-003/PD-004: testi del frame `wp.media` per il controllo `pdf_logo_id`.
			'media'        => array(
				'title'  => __( 'Choose the PDF logo', 'logicoo-form' ),
				'button' => __( 'Use this image', 'logicoo-form' ),
			),
		);
	}

	/**
	 * Registra `assets/admin/js/escape.js` (A-03): l'unico helper di escape
	 * delle schermate admin, dipendenza di builder, notifiche e limiti, e
	 * disponibile agli addon come `window.LogicooFormEscape`
	 * (docs/ARCHITECTURE.md §26.2). Registrato una volta sola, insieme a
	 * `preserve-focus.js` (P-18), dipendenza di notifiche e limiti.
	 *
	 * @return void
	 */
	private static function register_escape_script(): void {
		if ( ! wp_script_is( self::PRESERVE_FOCUS_HANDLE, 'registered' ) ) {
			wp_register_script(
				self::PRESERVE_FOCUS_HANDLE,
				LOGICOO_FORM_PLUGIN_URL . 'assets/admin/js/preserve-focus.js',
				array(),
				AssetVersion::for_file( LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/js/preserve-focus.js' ),
				true
			);
		}

		if ( wp_script_is( self::ESCAPE_HANDLE, 'registered' ) ) {
			return;
		}

		wp_register_script(
			self::ESCAPE_HANDLE,
			LOGICOO_FORM_PLUGIN_URL . 'assets/admin/js/escape.js',
			array(),
			AssetVersion::for_file( LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/js/escape.js' ),
			true
		);
	}

	/**
	 * Carica il foglio di tokens condiviso dell'interfaccia admin (colori,
	 * spaziature, tipografia) — dipendenza comune di `settings.css` e
	 * `form-settings.css`, registrata una sola volta anche se entrambe le
	 * schermate lo richiedono nella stessa richiesta.
	 *
	 * @return void
	 */
	private static function enqueue_admin_tokens(): void {
		wp_enqueue_style(
			'logicoo-form-admin-tokens',
			LOGICOO_FORM_PLUGIN_URL . 'assets/admin/css/logicoo-form-admin.css',
			array(),
			AssetVersion::for_file( LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/css/logicoo-form-admin.css' )
		);
	}

	/**
	 * Registra il color picker nativo di WordPress (`wp-color-picker`, Iris)
	 * sui campi colore renderizzati con la classe `logicoo-form-color-picker`
	 * — condiviso da "Configurazione form" e dalla schermata Impostazioni,
	 * unico punto invece di duplicare l'enqueue in entrambi i metodi
	 * chiamanti.
	 *
	 * @param array<int, string> $extra_deps Handle JS aggiuntivi da cui far dipendere `color-picker.js` (per farlo girare dopo l'eventuale riorganizzazione visiva dei campi).
	 * @return void
	 */
	private static function enqueue_color_picker( array $extra_deps = array() ): void {
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script(
			'logicoo-form-color-picker',
			LOGICOO_FORM_PLUGIN_URL . 'assets/admin/js/color-picker.js',
			array_merge( array( 'wp-color-picker' ), $extra_deps ),
			AssetVersion::for_file( LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/js/color-picker.js' ),
			true
		);
	}

	/**
	 * Carica CSS/JS della schermata "Risposte ricevute" —
	 * modulo autonomo, namespace JS proprio (`window.LogicooFormEntries`),
	 * confrontato con `Admin\MenuManager::entries_hook_suffix()` (fonte unica
	 * di verità per l'identificativo esatto della schermata, evita di
	 * ricalcolare/indovinare la stessa stringa qui).
	 *
	 * @param string $hook_suffix Identificativo della schermata admin corrente.
	 * @return void
	 */
	public static function maybe_enqueue_entries( string $hook_suffix ): void {
		if ( '' === $hook_suffix || MenuManager::entries_hook_suffix() !== $hook_suffix ) {
			return;
		}

		$base_url = LOGICOO_FORM_PLUGIN_URL . 'assets/admin/';
		$base_dir = LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/';

		self::enqueue_admin_tokens();

		wp_enqueue_style( 'logicoo-form-entries', $base_url . 'css/entries.css', array( 'logicoo-form-admin-tokens' ), AssetVersion::for_file( $base_dir . 'css/entries.css' ) );
		wp_enqueue_script( 'logicoo-form-entries', $base_url . 'js/entries.js', array(), AssetVersion::for_file( $base_dir . 'js/entries.js' ), true );

		wp_localize_script( 'logicoo-form-entries', 'LogicooFormEntriesData', self::entries_i18n_strings() );
	}

	/**
	 * Carica il CSS della schermata "Importazione" — nessun JS dedicato
	 * (submission classica). Confrontato con
	 * `Admin\MenuManager::import_hook_suffix()`, stesso principio di
	 * `maybe_enqueue_entries()`/`maybe_enqueue_settings()`.
	 *
	 * @param string $hook_suffix Identificativo della schermata admin corrente.
	 * @return void
	 */
	public static function maybe_enqueue_import( string $hook_suffix ): void {
		if ( '' === $hook_suffix || MenuManager::import_hook_suffix() !== $hook_suffix ) {
			return;
		}

		self::enqueue_admin_tokens();

		wp_enqueue_style(
			'logicoo-form-import',
			LOGICOO_FORM_PLUGIN_URL . 'assets/admin/css/import.css',
			array( 'logicoo-form-admin-tokens' ),
			AssetVersion::for_file( LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/css/import.css' )
		);
	}

	/**
	 * Carica il CSS della schermata "Statistiche" (ST-XXX) — nessun JS
	 * dedicato, nessuna libreria di grafici (barre CSS pure, vedi
	 * `Admin\Pages\StatisticsPage::bar_cell()`). Confrontato con
	 * `Admin\MenuManager::statistics_hook_suffix()`, stesso principio di
	 * `maybe_enqueue_import()`.
	 *
	 * @param string $hook_suffix Identificativo della schermata admin corrente.
	 * @return void
	 */
	public static function maybe_enqueue_statistics( string $hook_suffix ): void {
		if ( '' === $hook_suffix || MenuManager::statistics_hook_suffix() !== $hook_suffix ) {
			return;
		}

		self::enqueue_admin_tokens();

		wp_enqueue_style(
			'logicoo-form-statistics',
			LOGICOO_FORM_PLUGIN_URL . 'assets/admin/css/statistics.css',
			array( 'logicoo-form-admin-tokens' ),
			AssetVersion::for_file( LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/css/statistics.css' )
		);
	}

	/**
	 * Carica CSS/JS della schermata "Impostazioni" (schede tematiche): pura
	 * progressive enhancement — senza JS le sezioni restano tutte visibili
	 * impilate (nessuna funzionalità persa, solo la navigazione a schede),
	 * stesso principio già applicato al frontend del formulario (markup di
	 * base sempre completo, il JS lo trasforma in wizard/schede).
	 *
	 * @param string $hook_suffix Identificativo della schermata admin corrente.
	 * @return void
	 */
	public static function maybe_enqueue_settings( string $hook_suffix ): void {
		if ( '' === $hook_suffix || MenuManager::settings_hook_suffix() !== $hook_suffix ) {
			return;
		}

		$base_url = LOGICOO_FORM_PLUGIN_URL . 'assets/admin/';
		$base_dir = LOGICOO_FORM_PLUGIN_DIR . 'assets/admin/';

		self::enqueue_admin_tokens();

		wp_enqueue_style( 'logicoo-form-settings', $base_url . 'css/settings.css', array( 'logicoo-form-admin-tokens' ), AssetVersion::for_file( $base_dir . 'css/settings.css' ) );
		wp_enqueue_script( 'logicoo-form-settings', $base_url . 'js/settings.js', array(), AssetVersion::for_file( $base_dir . 'js/settings.js' ), true );
		wp_localize_script( 'logicoo-form-settings', 'LogicooFormSettingsData', self::settings_i18n_strings() );

		self::enqueue_color_picker();
	}

	/**
	 * @return array<string, string>
	 */
	private static function settings_i18n_strings(): array {
		return array(
			'resetStyleConfirm' => __( 'Reset all "Global form style" settings to their default values? This action cannot be undone.', 'logicoo-form' ),
			'copyReportSuccess' => __( '✓ Copied!', 'logicoo-form' ),
			'orphansDelete'     => __( 'Delete the orphaned files from the private folder? This action cannot be undone.', 'logicoo-form' ),
		);
	}

	/**
	 * @return array<string, string>
	 */
	private static function entries_i18n_strings(): array {
		return array(
			'deleteConfirm'       => __( 'Delete this entry? This action cannot be undone.', 'logicoo-form' ),
			'bulkDeleteConfirm'   => __( 'Delete the selected entries? This action cannot be undone.', 'logicoo-form' ),
			'modalTitlePrefix'    => __( 'Entry', 'logicoo-form' ),
			'reference'           => __( 'Reference (REF)', 'logicoo-form' ),
			'form'                => __( 'Form', 'logicoo-form' ),
			'date'                => __( 'Date', 'logicoo-form' ),
			'ip'                  => __( 'IP address', 'logicoo-form' ),
			'language'            => __( 'Language', 'logicoo-form' ),
			'noFields'            => __( 'No entries saved for this form yet.', 'logicoo-form' ),
			'delete'              => __( 'Delete entry', 'logicoo-form' ),
			'closeModal'          => __( 'Close', 'logicoo-form' ),
			'otherFields'         => __( 'Other fields', 'logicoo-form' ),
			// PD-006: link di download nel footer della modale di dettaglio.
			'downloadPdf'         => __( 'Download PDF', 'logicoo-form' ),
			'downloadAttachments' => __( 'Download attachments', 'logicoo-form' ),
			// ES-005 — aggiornamento in tempo reale della lista.
			'ajaxUrl'             => admin_url( 'admin-ajax.php' ),
			'listAction'          => EntriesPage::LIST_ACTION,
			'listNonce'           => wp_create_nonce( Nonces::ENTRIES_LIST ),
			// BK-032 — stato delle prenotazioni nel dettaglio.
			'statusAction'        => \LogicooForm\Admin\Pages\EntriesStatus::AJAX_ACTION,
			'statusNonce'         => wp_create_nonce( Nonces::ENTRY_STATUS ),
			'status'              => __( 'Status', 'logicoo-form' ),
			'statusHistory'       => __( 'Status history', 'logicoo-form' ),
			'statusActions'       => __( 'Booking status', 'logicoo-form' ),
			'statusCancelConfirm' => __( 'Cancel this booking? Its places become free for other people.', 'logicoo-form' ),
			'bulkCancelConfirm'   => __( 'Cancel the selected bookings? Their places become free for other people.', 'logicoo-form' ),
			'statusWorking'       => __( 'Saving the status…', 'logicoo-form' ),
			'statusError'         => __( 'The status could not be saved. Reload the page and try again.', 'logicoo-form' ),
		);
	}

	/**
	 * Dati passati al JS delle notifiche: elenco dei campi del formulario
	 * corrente (per i menu destinatario/Reply-To/condizioni) e stringhe
	 * i18n.
	 *
	 * **Elenco campi letto dalla struttura così com'è salvata** (`Form\FormRepository`),
	 * non dallo stato in-memoria non ancora salvato del builder nella stessa
	 * schermata — vedi il docblock di `Admin\MetaBoxes\EmailNotificationsMetaBox`.
	 *
	 * @return array<string, mixed>
	 */
	private static function notifications_data(): array {
		$post = get_post();

		return array(
			'fields'       => $post instanceof \WP_Post ? array_merge( self::flatten_fields_for_notifications( $post->ID ), EntryResults::catalogue( $post->ID ) ) : array(),
			'replyTo'      => $post instanceof \WP_Post ? self::reply_to_options( $post->ID ) : array(
				'fields' => array(),
				'groups' => array(),
			),
			'i18n'         => self::notifications_i18n_strings(),
			// ML-006 (M4) — la scelta della lingua dell'email si vede solo con un plugin multilingue attivo.
			'multilingual' => \LogicooForm\I18n\Backends::is_multilingual(),
			// NB-001…NB-003 — editor visuale (se l'utente non lo ha spento nel profilo), Libreria, segnaposto del corpo.
			'editor'       => array(
				'rich'         => user_can_richedit(),
				'canUpload'    => current_user_can( 'upload_files' ),
				'placeholders' => $post instanceof \WP_Post ? self::body_placeholders( $post->ID ) : array(),
			),
		);
	}

	/**
	 * Segnaposto del menu "Insert field" (NB-003): campi del form (un gruppo ripetibile dà le sue righe), risultati degli
	 * addon, poi `{all_fields}`, `{summary}`, `{ref}`, `{entry_status}`.
	 *
	 * @param int $post_id ID del formulario.
	 * @return array<int, array{tag: string, label: string}>
	 */
	private static function body_placeholders( int $post_id ): array {
		/** @var FormRepository $repository */
		$repository = Plugin::instance()->container()->get( 'form.repository' );
		$items      = array();

		foreach ( $repository->get_active_pages( $post_id ) as $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				if ( ! is_array( $field ) || ! empty( $field['exclude_from_data'] ) || in_array( (string) ( $field['type'] ?? '' ), array( 'section', 'html' ), true ) ) {
					continue;
				}

				$subs = 'text2col' === ( $field['type'] ?? '' ) ? (array) ( $field['sub'] ?? array() ) : array( $field );

				foreach ( $subs as $sub ) {
					$id = (string) ( $sub['id'] ?? '' );

					if ( '' !== $id && empty( $sub['exclude_from_data'] ) ) {
						$items[] = array(
							'tag'   => '{' . $id . '}',
							'label' => '' !== (string) ( $sub['label'] ?? '' ) ? (string) $sub['label'] : $id,
						);
					}
				}
			}
		}

		foreach ( EntryResults::catalogue( $post_id ) as $result ) {
			$items[] = array(
				'tag'   => '{' . $result['id'] . '}',
				'label' => $result['label'],
			);
		}

		$specials = array(
			'{all_fields}'   => __( 'All fields', 'logicoo-form' ),
			'{summary}'      => __( 'All fields, by page', 'logicoo-form' ),
			'{ref}'          => __( 'Reference number', 'logicoo-form' ),
			'{entry_status}' => __( 'Entry status', 'logicoo-form' ),
		);

		foreach ( $specials as $tag => $label ) {
			$items[] = array(
				'tag'   => $tag,
				'label' => $label,
			);
		}

		return $items;
	}

	/**
	 * Voci del menu "Reply-To" (RA-001, RA-004): i campi di primo livello senza le voci "numero di righe" dei gruppi
	 * né i risultati degli addon (non danno mai un indirizzo), più, per ogni gruppo, la riga 1 e tutte le righe di
	 * ciascun figlio di tipo Email.
	 *
	 * @param int $post_id ID del formulario.
	 * @return array{fields: array<int, array<string, string>>, groups: array<int, array{label: string, options: array<int, array{id: string, label: string}>}>}
	 */
	private static function reply_to_options( int $post_id ): array {
		$fields = array_values(
			array_filter(
				self::flatten_fields_for_notifications( $post_id ),
				static function ( array $field ): bool {
					return RepeaterField::TYPE !== $field['type'];
				}
			)
		);

		/** @var FormRepository $repository */
		$repository = Plugin::instance()->container()->get( 'form.repository' );
		$groups     = array();

		foreach ( $repository->get_active_pages( $post_id ) as $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				if ( ! is_array( $field ) || RepeaterField::TYPE !== ( $field['type'] ?? '' ) || ! empty( $field['exclude_from_data'] ) ) {
					continue;
				}

				$group_id = (string) ( $field['id'] ?? '' );
				$options  = array();

				foreach ( RepeaterExpander::children( $field ) as $child ) {
					if ( 'email' !== ( $child['type'] ?? '' ) || ! empty( $child['exclude_from_data'] ) ) {
						continue;
					}

					$label     = (string) ( $child['label'] ?? '' );
					$label     = '' !== $label ? $label : (string) $child['id'];
					$options[] = array(
						'id'    => $group_id . ':1:' . $child['id'],
						/* translators: %s: label of an Email field inside a repeating group. */
						'label' => sprintf( __( '%s (first item)', 'logicoo-form' ), $label ),
					);
					$options[] = array(
						'id'    => $group_id . ':*:' . $child['id'],
						/* translators: %s: label of an Email field inside a repeating group. */
						'label' => sprintf( __( '%s (all items)', 'logicoo-form' ), $label ),
					);
				}

				if ( '' !== $group_id && array() !== $options ) {
					$groups[] = array(
						'label'   => '' !== (string) ( $field['label'] ?? '' ) ? (string) $field['label'] : $group_id,
						'options' => $options,
					);
				}
			}
		}

		return array(
			'fields' => $fields,
			'groups' => $groups,
		);
	}

	/**
	 * Elenco `{id, label, type}` dei campi disponibili per un formulario —
	 * i sotto-campi `text2col` sono inclusi con il proprio id/etichetta
	 * indipendente (coerente con `Email\PlaceholderReplacer::build_context()`,
	 * che li rende raggiungibili tramite il proprio placeholder `{sub_id}`),
	 * mai il campo padre `text2col` stesso (non ha un valore proprio
	 * utilizzabile come destinatario/segnaposto). Campi puramente visivi
	 * (`section`/`html`) ed esclusi (`exclude_from_data`) non compaiono.
	 *
	 * @param int $post_id ID del formulario.
	 * @return array<int, array<string, string>>
	 */
	private static function flatten_fields_for_notifications( int $post_id ): array {
		/** @var FormRepository $repository */
		$repository = Plugin::instance()->container()->get( 'form.repository' );
		$fields     = array();

		foreach ( $repository->get_active_pages( $post_id ) as $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}

				$type = (string) ( $field['type'] ?? '' );

				// RP-012 (d) — un gruppo è un bersaglio delle condizioni solo come numero di righe.
				if ( RepeaterField::TYPE === $type && empty( $field['exclude_from_data'] ) ) {
					$fields[] = self::group_count_entry( $field );
					continue;
				}

				if ( in_array( $type, array( 'section', 'html', RepeaterField::TYPE ), true ) || ! empty( $field['exclude_from_data'] ) ) {
					continue;
				}

				if ( 'text2col' === $type ) {
					foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
						$sub_id = (string) ( $sub['id'] ?? '' );

						if ( '' === $sub_id || ! empty( $sub['exclude_from_data'] ) ) {
							continue;
						}

						$fields[] = array(
							'id'    => $sub_id,
							'label' => (string) ( $sub['label'] ?? '' ),
							'type'  => 'text',
						);
					}

					continue;
				}

				$fields[] = array(
					'id'    => (string) ( $field['id'] ?? '' ),
					'label' => (string) ( $field['label'] ?? '' ),
					'type'  => $type,
				);
			}
		}

		return $fields;
	}

	/**
	 * @return array<string, string>
	 */
	private static function notifications_i18n_strings(): array {
		return array(
			'addNotification'           => __( '+ Add notification', 'logicoo-form' ),
			'deleteNotification'        => __( 'Delete notification', 'logicoo-form' ),
			'deleteConfirm'             => __( 'Delete this notification?', 'logicoo-form' ),
			'notificationTitle'         => __( 'Notification', 'logicoo-form' ),
			'to'                        => __( 'Recipient', 'logicoo-form' ),
			'toHint'                    => __( 'Email addresses and {field_id} (the value of a form field), separated by commas, for example: admin@example.com, {field_id}. For a field in a repeating group: {group_id:item:field_id}.', 'logicoo-form' ),
			'cc'                        => __( 'Cc', 'logicoo-form' ),
			'bcc'                       => __( 'Bcc', 'logicoo-form' ),
			'ccBccHint'                 => __( 'Optional. Same format as the recipient.', 'logicoo-form' ),
			'replyTo'                   => __( 'Reply-To', 'logicoo-form' ),
			'replyToNone'               => __( '— none —', 'logicoo-form' ),
			'subject'                   => __( 'Subject', 'logicoo-form' ),
			'subjectHint'               => __( 'Supports {ref}, {entry_status} and {field_id}', 'logicoo-form' ),
			'body'                      => __( 'Message body', 'logicoo-form' ),
			'bodyHint'                  => __( 'Supports {all_fields}, {summary}, {ref}, {entry_status} and {field_id}', 'logicoo-form' ),
			// NB-003, NB-004, NB-010 — editor del corpo.
			'insertField'               => __( 'Insert field', 'logicoo-form' ),
			/* translators: %s: placeholder inserted in the message, for example {name}. */
			'inserted'                  => __( 'Inserted %s', 'logicoo-form' ),
			'bodyHtmlHint'              => __( 'Formatting, links and images reach the email; scripts, forms and page styles are removed when you save. Insert images from the Media Library or with a web address: many email programs show them only after the reader allows it. A simple layout reads well everywhere, Outlook included.', 'logicoo-form' ),
			// NB-005 — blocchi condizionali.
			'blocksTitle'               => __( 'Conditional blocks', 'logicoo-form' ),
			'blocksHint'                => __( 'Text that appears in the message only when its conditions are met. Put {if:name} in the message, or use "Insert block", where the text should appear.', 'logicoo-form' ),
			'addBlock'                  => __( '+ Add conditional block', 'logicoo-form' ),
			'insertBlock'               => __( 'Insert block', 'logicoo-form' ),
			/* translators: %d: number of the conditional block in the notification (replaced in JavaScript). */
			'blockTitle'                => __( 'Block %d', 'logicoo-form' ),
			'blockName'                 => __( 'Block name', 'logicoo-form' ),
			'blockNameHint'             => __( 'Lowercase letters, numbers, hyphens and underscores. In the message:', 'logicoo-form' ),
			'blockNameEmpty'            => __( 'Give the block a name, otherwise it is not saved.', 'logicoo-form' ),
			'blockNameDuplicate'        => __( 'Another block of this notification has the same name: only the first one is saved.', 'logicoo-form' ),
			'blockText'                 => __( 'Text shown when the conditions are met', 'logicoo-form' ),
			'blockElse'                 => __( 'Text shown otherwise', 'logicoo-form' ),
			'blockElseAdd'              => __( 'Add text for when the conditions are not met', 'logicoo-form' ),
			'blockElseRemove'           => __( 'Remove the text for when the conditions are not met', 'logicoo-form' ),
			'deleteBlock'               => __( 'Delete block', 'logicoo-form' ),
			'deleteBlockConfirm'        => __( 'Delete this block? Where the message uses it, nothing will be shown.', 'logicoo-form' ),
			'blockConditionsTitle'      => __( 'Show this text only if…', 'logicoo-form' ),
			'blockNoConditions'         => __( 'No conditions: the text is always shown.', 'logicoo-form' ),
			/* translators: %s: one or more placeholders such as {if:offer}, separated by commas. */
			'blockUnknown'              => __( 'The message uses %s, but no block has that name: nothing will be shown there.', 'logicoo-form' ),
			'mediaNotInEmail'           => __( 'Galleries, playlists, audio, video and embeds do not appear in emails and are left out when the notification is sent: insert single images instead.', 'logicoo-form' ),
			'imageNoAltOne'             => __( '1 image has no alternative text. Select it and use the pencil icon to describe it for people who cannot see it.', 'logicoo-form' ),
			/* translators: %d: number of images without alternative text (replaced in JavaScript). Used when %d is not 1. */
			'imageNoAltMany'            => __( '%d images have no alternative text. Select each one and use the pencil icon to describe it for people who cannot see it.', 'logicoo-form' ),
			// BK-034 — momento d'invio.
			'sendOn'                    => __( 'When to send', 'logicoo-form' ),
			'sendOnSaved'               => __( 'When the entry is saved', 'logicoo-form' ),
			'sendOnConfirmed'           => __( 'When the entry is confirmed', 'logicoo-form' ),
			'sendOnCancelled'           => __( 'When the entry is cancelled', 'logicoo-form' ),
			// ML-006 (M4) — lingua dell'email.
			'language'                  => __( 'Language', 'logicoo-form' ),
			'languageAuto'              => __( 'Automatic', 'logicoo-form' ),
			'languageSite'              => __( 'Site language', 'logicoo-form' ),
			'languageVisitor'           => __( "Visitor's language", 'logicoo-form' ),
			'languageHint'              => __( 'Automatic: the language of the page where the form was filled in when "Recipient" contains a form field (the visitor), otherwise the site language. Cc and Bcc receive the same email.', 'logicoo-form' ),
			'sendOnHint'                => __( 'An entry is confirmed when it is saved, unless an add-on keeps it pending (for example until payment) or you change its status in Entries. "Cancelled" needs "Track the status of entries" in the form settings. {entry_status} shows the status at the time of sending.', 'logicoo-form' ),
			// PD-007: allegato PDF opt-in per singola notifica.
			'attachPdf'                 => __( 'Attach the generated PDF to this notification', 'logicoo-form' ),
			'attachPdfHint'             => __( 'Only effective if PDF Generation is enabled for this form (Form Settings → PDF Generation) and generation succeeds — otherwise the notification is still sent, without an attachment.', 'logicoo-form' ),
			// BK-040 — evento di calendario `.ics`.
			'icsEnabled'                => __( 'Attach a calendar event (.ics)', 'logicoo-form' ),
			'icsEnabledHint'            => __( 'The event is sent as a calendar invitation from the email address of your notifications: Google Calendar, Outlook and Apple Calendar add it, and a later notification sent when the entry is cancelled removes it. If a recipient answers the invitation, the answer goes to that address.', 'logicoo-form' ),
			'icsLegend'                 => __( 'Calendar event', 'logicoo-form' ),
			'icsNoDateField'            => __( 'This form has no Date field. Add one in the builder and update the form to choose it here; until then the notification is sent without the event.', 'logicoo-form' ),
			'icsDateField'              => __( 'Date field', 'logicoo-form' ),
			'icsChooseDate'             => __( '— choose a Date field —', 'logicoo-form' ),
			'icsDateFieldHint'          => __( 'With a date range, the event lasts all day from the first to the last day. Lists the fields of the saved form.', 'logicoo-form' ),
			'icsTimeField'              => __( 'Start time field', 'logicoo-form' ),
			'icsLink'                   => __( 'Also offer it on the confirmation page', 'logicoo-form' ),
			'icsLinkHint'               => __( 'After sending the form, the visitor sees an "Add to calendar" link that downloads this event for one hour. The downloaded file contains no email addresses. If several notifications offer it, the first one that applies to the entry is used.', 'logicoo-form' ),
			'icsAllDay'                 => __( '— none (all-day event) —', 'logicoo-form' ),
			'icsEndField'               => __( 'End time field', 'logicoo-form' ),
			'icsUseDuration'            => __( '— none (use a duration) —', 'logicoo-form' ),
			'icsDuration'               => __( 'Duration (minutes)', 'logicoo-form' ),
			'icsTitle'                  => __( 'Event title', 'logicoo-form' ),
			'icsTitleHint'              => __( 'Empty: the form title.', 'logicoo-form' ),
			'icsLocation'               => __( 'Location', 'logicoo-form' ),
			'icsDescription'            => __( 'Description', 'logicoo-form' ),
			'icsTextsHint'              => __( 'Title, location and description support {ref}, {entry_status} and {field_id}. The event contains only these texts and the date, no other data of the entry.', 'logicoo-form' ),
			'icsCancelHint'             => __( 'In a notification sent when the entry is cancelled, the file removes the event that earlier notifications added to the recipient\'s calendar.', 'logicoo-form' ),
			'attachFiles'               => __( 'Files uploaded by the visitor', 'logicoo-form' ),
			'attachFilesAuto'           => __( 'Attach only if all recipients (including Cc and Bcc) are fixed addresses', 'logicoo-form' ),
			'attachFilesYes'            => __( 'Always attach', 'logicoo-form' ),
			'attachFilesNo'             => __( 'Never attach', 'logicoo-form' ),
			'attachFilesHint'           => __( 'When a recipient is taken from a form field, whoever fills in the form chooses where the files are sent: choose "Always attach" only if that is intended.', 'logicoo-form' ),
			'conditionsTitle'           => __( 'Only send if…', 'logicoo-form' ),
			'conditionsLogicAnd'        => __( 'All conditions (AND)', 'logicoo-form' ),
			'conditionsLogicOr'         => __( 'At least one condition (OR)', 'logicoo-form' ),
			'addCondition'              => __( '+ Add condition', 'logicoo-form' ),
			'removeCondition'           => __( 'Remove condition', 'logicoo-form' ),
			'conditionTargetLabel'      => __( 'If field', 'logicoo-form' ),
			'conditionTypeLabel'        => __( 'Comparison', 'logicoo-form' ),
			'conditionTypeAny'          => __( 'is filled in', 'logicoo-form' ),
			'conditionTypeSpecific'     => __( 'is = to', 'logicoo-form' ),
			'conditionTypeNot'          => __( 'is different from', 'logicoo-form' ),
			'conditionTypeGreater'      => __( 'is > than', 'logicoo-form' ),
			'conditionTypeGte'          => __( 'is > or = to', 'logicoo-form' ),
			'conditionTypeLess'         => __( 'is < than', 'logicoo-form' ),
			'conditionValuePlaceholder' => __( 'value (comma-separate for multiple values)', 'logicoo-form' ),
			'noConditions'              => __( 'No conditions: the notification is always sent.', 'logicoo-form' ),
			'noFields'                  => __( 'Add at least one field to the form to use it here.', 'logicoo-form' ),
		);
	}

	/**
	 * Dati passati a `limits.js`: elenco dei campi idonei come sorgente del
	 * limite cumulativo (LI-006) e stringhe i18n. Stessa limitazione
	 * pragmatica di `notifications_data()`: letto dalla struttura salvata,
	 * non dallo stato in-memoria del builder nella stessa schermata.
	 *
	 * @return array<string, mixed>
	 */
	private static function limits_data(): array {
		$post = get_post();

		return array(
			'fields' => $post instanceof \WP_Post ? self::eligible_fields_for_limits( $post->ID ) : array(),
			'i18n'   => self::limits_i18n_strings(),
		);
	}

	/**
	 * Elenco `{id, label, type}` dei soli campi idonei come sorgente del
	 * limite cumulativo (LI-006, docs/ARCHITECTURE.md §14.5): `quantity`,
	 * `total`, `total_quantity`, o un campo a scelta
	 * (`radio`/`checkbox`/`select`) con almeno un'opzione a valore numerico
	 * (LF-001/LF-002) — stesso principio
	 * "elenco sorgente limitato ai campi idonei" già applicato a LF-007
	 * (`assets/admin/js/builder/source-fields.js`), qui lato server perché
	 * questa meta box legge la struttura salvata come `EmailNotificationsMetaBox`,
	 * non lo stato in-memoria del builder.
	 *
	 * @param int $post_id ID del formulario.
	 * @return array<int, array<string, string>>
	 */
	private static function eligible_fields_for_limits( int $post_id ): array {
		/** @var FormRepository $repository */
		$repository = Plugin::instance()->container()->get( 'form.repository' );
		$fields     = array();

		foreach ( $repository->get_active_pages( $post_id ) as $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}

				$type = (string) ( $field['type'] ?? '' );

				// RP-023 — il numero di righe di un gruppo e le Quantità al suo interno (sommate su tutte le righe).
				if ( RepeaterField::TYPE === $type ) {
					$fields = array_merge( $fields, self::group_count_and_quantities( $field ) );
					continue;
				}

				if ( 'quantity' !== $type && 'total' !== $type && 'total_quantity' !== $type && ! self::has_numeric_choice_value( $field, $type ) ) {
					continue;
				}

				$fields[] = array(
					'id'    => (string) ( $field['id'] ?? '' ),
					'label' => (string) ( $field['label'] ?? '' ),
					'type'  => $type,
				);
			}
		}

		return $fields;
	}

	/**
	 * Voce "numero di righe" di un gruppo per i selettori di notifiche e regole di limite (RP-012, RP-023).
	 *
	 * @param array<string, mixed> $group Configurazione del gruppo.
	 * @return array<string, string>
	 */
	private static function group_count_entry( array $group ): array {
		return array(
			'id'    => (string) ( $group['id'] ?? '' ),
			/* translators: %s: label of a repeatable group. */
			'label' => sprintf( __( 'Number of items in %s', 'logicoo-form' ), (string) ( $group['label'] ?? '' ) ),
			'type'  => RepeaterField::TYPE,
		);
	}

	/**
	 * Numero di righe di un gruppo e sue Quantità, per le regole di limite cumulative (RP-023).
	 *
	 * @param array<string, mixed> $group Configurazione del gruppo.
	 * @return array<int, array<string, string>>
	 */
	private static function group_count_and_quantities( array $group ): array {
		$fields = array( self::group_count_entry( $group ) );

		foreach ( RepeaterExpander::children( $group ) as $child ) {
			if ( 'quantity' === ( $child['type'] ?? '' ) ) {
				$fields[] = array(
					'id'    => (string) $child['id'],
					'label' => (string) ( $group['label'] ?? '' ) . ' – ' . (string) ( $child['label'] ?? '' ),
					'type'  => 'quantity',
				);
			}
		}

		return $fields;
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @param string               $type  Tipo del campo (già estratto dal chiamante).
	 * @return bool
	 */
	private static function has_numeric_choice_value( array $field, string $type ): bool {
		if ( ! in_array( $type, array( 'radio', 'checkbox', 'select' ), true ) ) {
			return false;
		}

		foreach ( ChoiceOptions::normalize( (array) ( $field['options'] ?? array() ) ) as $option ) {
			if ( null !== $option['value'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<string, string>
	 */
	private static function limits_i18n_strings(): array {
		return array(
			'addRule'             => __( '+ Add rule', 'logicoo-form' ),
			'deleteRule'          => __( 'Delete rule', 'logicoo-form' ),
			'deleteConfirm'       => __( 'Delete this rule?', 'logicoo-form' ),
			'ruleTitle'           => __( 'Rule', 'logicoo-form' ),
			'typeLabel'           => __( 'Limit type', 'logicoo-form' ),
			'typeIp'              => __( 'Limit per IP address', 'logicoo-form' ),
			'typeSession'         => __( 'Limit per anonymous session (browser)', 'logicoo-form' ),
			'typeAccount'         => __( 'Limit per WordPress account', 'logicoo-form' ),
			'typeTotalCount'      => __( 'Total number of submissions received', 'logicoo-form' ),
			'typeCumulativeValue' => __( 'Cumulative value reached', 'logicoo-form' ),
			/* translators: %s: internal key of a limit type this version does not know. */
			'typeUnknown'         => __( 'Unrecognized rule (%s)', 'logicoo-form' ),
			'unknownHelp'         => __( 'This version of Logicoo Form does not know this rule type: it is kept but never blocks a submission. Choose another type or delete the rule.', 'logicoo-form' ),
			'enabledLabel'        => __( 'Rule active', 'logicoo-form' ),
			'maxTotalLabel'       => __( 'Maximum allowed', 'logicoo-form' ),
			'sourceFieldLabel'    => __( 'Source field', 'logicoo-form' ),
			'sourceFieldNone'     => __( '— select a field —', 'logicoo-form' ),
			'thresholdLabel'      => __( 'Threshold', 'logicoo-form' ),
			'messageLabel'        => __( 'Custom block message (optional)', 'logicoo-form' ),
			'messageHint'         => __( 'If empty, a generic message is shown.', 'logicoo-form' ),
			'noFields'            => __( 'No eligible field (Quantity, Total value(s), Total quantity, or a choice field with a numeric value) found in this form.', 'logicoo-form' ),
			'ipHelp'              => __( 'Additional to the rate limit that is already always active. IPv6 addresses of the same /64 network count as one address. If the IP address is anonymized in the global settings, this rule can never block.', 'logicoo-form' ),
			'sessionHelp'         => __( 'Tied to the visitor\'s browser via a cookie: easily bypassed by clearing cookies or browsing in a private window — a light friction, not a security guarantee.', 'logicoo-form' ),
			'accountHelp'         => __( 'Applies only to logged-in users: an anonymous visitor is never blocked by this rule.', 'logicoo-form' ),
			'totalCountHelp'      => __( 'If the form has entry saving disabled, this rule can never block.', 'logicoo-form' ),
			'cumulativeValueHelp' => __( 'Blocks if this submission\'s value, added to what has already been received for the chosen field, would exceed the threshold.', 'logicoo-form' ),
		);
	}

	/**
	 * Dati passati al builder JS: schema dei tipi di campo (letto da
	 * `FieldTypeRegistry`, unica fonte di verità — nessuna lista di tipi
	 * duplicata lato JS) e stringhe i18n, già tradotte lato server tramite
	 * `__()` (REQ-T-02).
	 *
	 * @return array<string, mixed>
	 */
	private static function builder_data(): array {
		$field_types = array();

		foreach ( FieldTypeRegistry::all() as $key => $field_type ) {
			$field_types[ $key ] = array(
				'type'      => $field_type->type(),
				'label'     => $field_type->label(),
				'default'   => $field_type->default_properties(),
				// UR-C1 — un valore sensibile non è bersaglio di condizioni né di scelte di campo, e resta escluso dai dati.
				'sensitive' => $field_type instanceof \LogicooForm\Fields\SensitiveValueInterface,
			);
		}

		$post = get_post();

		/** @var \LogicooForm\Settings\SettingsRepository $settings */
		$settings = Plugin::instance()->container()->get( 'settings.repository' );

		return array(
			'fieldTypes'         => $field_types,
			'i18n'               => self::i18n_strings(),
			'phonePrefixes'      => self::phone_prefix_options(),
			// QC-001/QC-003, RP-001: stato iniziale degli interruttori; poi lo aggiorna la meta box sulla stessa pagina.
			'features'           => $post instanceof \WP_Post ? FormFeatures::switches( $post->ID ) : array(),
			// QC-022: configurazione iniziale dei pannelli degli addon (`LFB.Features.getConfig()`).
			'featureConfigs'     => $post instanceof \WP_Post ? (object) AddonConfig::for_builder( $post->ID ) : new \stdClass(),
			// RP-002, RP-003, RP-005 (docs/ARCHITECTURE.md §31.5).
			'repeaterChildTypes' => RepeaterField::builder_child_types( FieldTypeRegistry::all() ),
			'repeaterCeiling'    => RepeaterField::ceiling( $settings->get( 'logicoo_form_repeater_ceiling' ) ),
			// BK-004: giorni della settimana nell'ordine del calendario del sito.
			'startOfWeek'        => (int) get_option( 'start_of_week', 1 ),
		);
	}

	/**
	 * Elenco `[prefisso, nome paese]` per il selettore "Prefisso prestabilito"
	 * del campo "Numero di telefono" nel pannello proprietà del builder —
	 * stessa fonte di verità di `Support\PhonePrefixes::all()` (già usata dal
	 * frontend per il menu a tendina reale, `Fields\TelField`), qui privata
	 * della bandiera (non necessaria per un singolo selettore admin). Nomi
	 * già tradotti server-side nella lingua dell'utente admin corrente
	 * (`get_user_locale()`, la stessa usata da `load_plugin_textdomain()` in
	 * area admin): il builder non ha un proprio elenco da tradurre.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function phone_prefix_options(): array {
		return array_map(
			static function ( array $entry ): array {
				return array( $entry['dial'], $entry['name'] );
			},
			PhonePrefixes::all()
		);
	}

	/**
	 * Stringhe usate dal builder JS.
	 *
	 * @return array<string, string>
	 */
	private static function i18n_strings(): array {
		return array(
			'paletteTitle'                 => __( 'Add field', 'logicoo-form' ),
			'collapsePalette'              => __( 'Minimize the "Add field" panel', 'logicoo-form' ),
			'expandPalette'                => __( 'Expand the "Add field" panel', 'logicoo-form' ),
			'addPage'                      => __( '+ New page', 'logicoo-form' ),
			/* translators: {n} is a placeholder kept as is: the number of the page. Name of a page without a title. */
			'pageNumber'                   => __( 'Page {n}', 'logicoo-form' ),
			'pageTitlePlaceholder'         => __( 'Page title', 'logicoo-form' ),
			/* translators: %d: page number. Accessible name of the button that shows or hides the fields of a page. */
			'pageFieldsToggle'             => __( 'Fields of page %d', 'logicoo-form' ),
			'deletePage'                   => __( 'Delete page', 'logicoo-form' ),
			'deletePageConfirm'            => __( 'Delete this page and all its fields?', 'logicoo-form' ),
			/* translators: %s: page number, or page number and title (for example "2 (Details)"). Accessible name of a button. */
			'movePageUp'                   => __( 'Move page %s up', 'logicoo-form' ),
			/* translators: %s: page number, or page number and title (for example "2 (Details)"). Accessible name of a button. */
			'movePageDown'                 => __( 'Move page %s down', 'logicoo-form' ),
			/* translators: 1: page number, 2: page title. Used inside "Move page %s up" and "Move page %s down". */
			'pageLabelTitled'              => __( '%1$d (%2$s)', 'logicoo-form' ),
			/* translators: 1: new position of the page, 2: number of pages. Announced to screen readers after a page is moved. */
			'pageMoved'                    => __( 'Page moved to position %1$d of %2$d.', 'logicoo-form' ),
			'enablePage'                   => __( 'Enable', 'logicoo-form' ),
			'disablePage'                  => __( 'Disable', 'logicoo-form' ),
			'pageDisabledBadge'            => __( 'Disabled', 'logicoo-form' ),
			// PC-002/PC-003: condizioni di una pagina intera.
			'pageConditions'               => __( 'Conditions', 'logicoo-form' ),
			/* translators: %s: page number, or page number and title (for example "2 (Details)"). Accessible name of the button that shows or hides the conditions of a page. */
			'pageConditionsFor'            => __( 'Conditions for page %s', 'logicoo-form' ),
			'pageConditionsLegend'         => __( 'Show this page only if…', 'logicoo-form' ),
			'pageConditionalBadge'         => __( 'Conditional', 'logicoo-form' ),
			'pageConditionsInvalid'        => __( 'A condition of this page uses a field that is not on an earlier page or no longer exists. Check the conditions of this page.', 'logicoo-form' ),
			'pageConditionsNoTargets'      => __( 'Add fields to an earlier page to use them in the conditions of this page.', 'logicoo-form' ),
			'collapseAll'                  => __( '− Collapse all', 'logicoo-form' ),
			'expandAll'                    => __( '+ Expand all', 'logicoo-form' ),
			'noFields'                     => __( 'No fields on this page', 'logicoo-form' ),
			'edit'                         => __( 'Edit', 'logicoo-form' ),
			'delete'                       => __( 'Delete', 'logicoo-form' ),
			'moveUp'                       => __( 'Move up', 'logicoo-form' ),
			'moveDown'                     => __( 'Move down', 'logicoo-form' ),
			'move'                         => __( '↕ Move', 'logicoo-form' ),
			'moveToPageEnd'                => __( 'Move to end of page', 'logicoo-form' ),
			'moveBefore'                   => __( 'Move before…', 'logicoo-form' ),
			'moveAfter'                    => __( 'Move after…', 'logicoo-form' ),
			'closeMenu'                    => __( 'Close menu', 'logicoo-form' ),
			'placementTitle'               => __( 'Where do you want to place the field?', 'logicoo-form' ),
			/* translators: %s: title of the form page (replaced in JavaScript). */
			'placementPageStart'           => __( 'Start of page "%s"', 'logicoo-form' ),
			/* translators: %s: title of the form page (replaced in JavaScript). */
			'placementPageEnd'             => __( 'End of page "%s"', 'logicoo-form' ),
			/* translators: %s: label of the field after which the new field will be inserted (replaced in JavaScript). */
			'placementAfterField'          => __( 'After: %s', 'logicoo-form' ),
			'cancel'                       => __( 'Cancel', 'logicoo-form' ),
			'closeModal'                   => __( 'Close', 'logicoo-form' ),
			'propertiesTitle'              => __( 'Field properties', 'logicoo-form' ),
			'propertiesEmpty'              => __( 'Select a field to edit its properties', 'logicoo-form' ),
			'propertiesGroupGeneral'       => __( 'General', 'logicoo-form' ),
			'propertiesGroupField'         => __( 'Field settings', 'logicoo-form' ),
			'fieldSelectNone'              => __( '— None —', 'logicoo-form' ),
			/* translators: %s: ID of a field that no longer exists in the form. */
			'fieldSelectDeleted'           => __( '(deleted field: %s)', 'logicoo-form' ),
			'unregisteredFieldType'        => __( 'This field belongs to an add-on that is not active. It is kept, but the form cannot be sent until the add-on is activated again.', 'logicoo-form' ),
			'label'                        => __( 'Label', 'logicoo-form' ),
			'description'                  => __( 'Description', 'logicoo-form' ),
			'descriptionPosition'          => __( 'Description position', 'logicoo-form' ),
			'descAfterLabel'               => __( 'After the label', 'logicoo-form' ),
			'descAfterField'               => __( 'After the field', 'logicoo-form' ),
			'descFormatting'               => __( 'Description formatting', 'logicoo-form' ),
			'descBold'                     => __( 'Bold', 'logicoo-form' ),
			'descItalic'                   => __( 'Italic', 'logicoo-form' ),
			'descLink'                     => __( 'Link', 'logicoo-form' ),
			'descLinkUrl'                  => __( 'Link address', 'logicoo-form' ),
			'descLinkInsert'               => __( 'Insert link', 'logicoo-form' ),
			'descFormatHint'               => __( 'Allowed: links, bold, italic, line breaks.', 'logicoo-form' ),
			'required'                     => __( 'Required field', 'logicoo-form' ),
			'excludeFromData'              => __( 'Exclude from saved entries and email notifications', 'logicoo-form' ),
			'columnWidth'                  => __( 'Column width', 'logicoo-form' ),
			'width1_1'                     => __( 'Full width', 'logicoo-form' ),
			'width1_2'                     => __( 'Half width', 'logicoo-form' ),
			'width1_3'                     => __( 'One third', 'logicoo-form' ),
			'shortcodeCopy'                => __( 'Copy field ID', 'logicoo-form' ),
			'shortcodeCopied'              => __( 'Copied!', 'logicoo-form' ),
			'groupItemId'                  => __( 'Field ID in a group item', 'logicoo-form' ),
			'groupItemIdHint'              => __( 'Change 1 to the item number. Use it in notification recipients, subject and message.', 'logicoo-form' ),
			'groupItemIdCopy'              => __( 'Copy field ID in a group item', 'logicoo-form' ),
			'options'                      => __( 'Options (one per line)', 'logicoo-form' ),
			'addOption'                    => __( '+ Add option', 'logicoo-form' ),
			'removeOption'                 => __( 'Remove option', 'logicoo-form' ),
			/* translators: %d: sequential number of the option just added (replaced in JavaScript). */
			'newOptionLabel'               => __( 'Option %d', 'logicoo-form' ),
			'optionValueLabel'             => __( 'Value', 'logicoo-form' ),
			'optionValueInvalid'           => __( 'The value must be a number (e.g. 5 or -2.5), or empty.', 'logicoo-form' ),
			// SC-001–SC-007 (docs/ARCHITECTURE.md §15.6): editor delle fasce di prezzo a scaglioni di quantità per opzione.
			'tieredPricingLabel'           => __( 'Tiered quantity pricing', 'logicoo-form' ),
			// QU-C1 (docs/ARCHITECTURE.md §56.8): riga sotto un'opzione già a scaglioni in un form dove un addon li dichiara inutili.
			'tieredPricingNotNeeded'       => __( 'Tiered pricing is usually not needed here.', 'logicoo-form' ),
			// QU-C3: pulsante di chiusura degli avvisi del builder per gli addon.
			'noticeDismiss'                => __( 'Dismiss this notice', 'logicoo-form' ),
			'tiersConfigure'               => __( 'Configure tiers', 'logicoo-form' ),
			'tiersHide'                    => __( 'Hide tiers', 'logicoo-form' ),
			'tiersDone'                    => __( 'Done', 'logicoo-form' ),
			/* translators: %d: number of configured price tiers (replaced in JavaScript). Used when %d is 1. */
			'tiersCountOne'                => __( '%d tier', 'logicoo-form' ),
			/* translators: %d: number of configured price tiers (replaced in JavaScript). Used when %d is not 1. */
			'tiersCountOther'              => __( '%d tiers', 'logicoo-form' ),
			'addTier'                      => __( '+ Add tier', 'logicoo-form' ),
			'tierRemove'                   => __( 'Remove tier', 'logicoo-form' ),
			'tierMinPlaceholder'           => __( 'From (quantity)', 'logicoo-form' ),
			'tierMaxPlaceholder'           => __( 'To (quantity)', 'logicoo-form' ),
			'tierCalcModeLabel'            => __( 'Calculation mode', 'logicoo-form' ),
			'tierCalcModeUnit'             => __( 'Unit price for the reached tier', 'logicoo-form' ),
			'tierCalcModeProgressive'      => __( 'Progressive tiers (like tax brackets)', 'logicoo-form' ),
			'tierCalcModePackage'          => __( 'Fixed price for the whole tier', 'logicoo-form' ),
			'tierOverflowLabel'            => __( 'If the quantity exceeds the last tier', 'logicoo-form' ),
			'tierOverflowBlock'            => __( 'Block submission', 'logicoo-form' ),
			'tierOverflowExtend'           => __( 'Extend the last tier', 'logicoo-form' ),
			'tiersErrorEmpty'              => __( 'Add at least one tier.', 'logicoo-form' ),
			'tiersErrorRow'                => __( 'Each tier must have integer minimum and maximum values, with the minimum not greater than the maximum.', 'logicoo-form' ),
			'tiersErrorOverlap'            => __( 'Tiers cannot overlap.', 'logicoo-form' ),
			'tiersErrorGap'                => __( 'Tiers must be contiguous: each tier\'s maximum must be exactly 1 less than the next tier\'s minimum, leaving no uncovered quantities.', 'logicoo-form' ),
			// SC-005 (docs/ARCHITECTURE.md §15.7): validazione incrociata scaglioni ↔ "somma automaticamente tutti i campi".
			'tieredPricingDisabledHint'    => __( 'Not available: a Total field in this form already has automatic summing of all fields enabled (the two modes are not compatible).', 'logicoo-form' ),
			'conditionsTitle'              => __( 'Conditional logic', 'logicoo-form' ),
			'conditionsLogicAnd'           => __( 'All conditions (AND)', 'logicoo-form' ),
			'conditionsLogicOr'            => __( 'At least one condition (OR)', 'logicoo-form' ),
			'addCondition'                 => __( '+ Add condition', 'logicoo-form' ),
			'removeCondition'              => __( 'Remove condition', 'logicoo-form' ),
			'conditionTargetLabel'         => __( 'If field', 'logicoo-form' ),
			'conditionTypeLabel'           => __( 'Comparison', 'logicoo-form' ),
			'conditionTypeAny'             => __( 'is filled in', 'logicoo-form' ),
			'conditionTypeSpecific'        => __( 'is = to', 'logicoo-form' ),
			'conditionTypeNot'             => __( 'is different from', 'logicoo-form' ),
			'conditionTypeGreater'         => __( 'is > than', 'logicoo-form' ),
			'conditionTypeGte'             => __( 'is > or = to', 'logicoo-form' ),
			'conditionTypeLess'            => __( 'is < than', 'logicoo-form' ),
			'conditionValuePlaceholder'    => __( 'value (comma-separate for multiple values)', 'logicoo-form' ),
			'sub1Label'                    => __( 'Sub-field 1', 'logicoo-form' ),
			'sub2Label'                    => __( 'Sub-field 2', 'logicoo-form' ),
			'placeholder'                  => __( 'Placeholder', 'logicoo-form' ),
			'minLength'                    => __( 'Minimum length', 'logicoo-form' ),
			'maxLength'                    => __( 'Maximum length', 'logicoo-form' ),
			'inputType'                    => __( 'Character type', 'logicoo-form' ),
			'inputTypeAny'                 => __( 'Any', 'logicoo-form' ),
			'inputTypeLetters'             => __( 'Letters only', 'logicoo-form' ),
			'inputTypeNumbers'             => __( 'Numbers only', 'logicoo-form' ),
			'inputTypeAlphanumeric'        => __( 'Letters and numbers', 'logicoo-form' ),
			'singleLine'                   => __( 'Show on a single line', 'logicoo-form' ),
			'selectionMode'                => __( 'Selection type', 'logicoo-form' ),
			'selectionSingle'              => __( 'Single', 'logicoo-form' ),
			'selectionMultiple'            => __( 'Multiple', 'logicoo-form' ),
			'selectPlaceholder'            => __( 'Placeholder text', 'logicoo-form' ),
			'selectSearchable'             => __( 'Enable search among options on the frontend', 'logicoo-form' ),
			'htmlContent'                  => __( 'HTML code', 'logicoo-form' ),
			'fileExtensions'               => __( 'Allowed extensions (comma-separated)', 'logicoo-form' ),
			'fileMaxCount'                 => __( 'Maximum number of files', 'logicoo-form' ),
			'fileMaxSize'                  => __( 'Maximum file size (MB)', 'logicoo-form' ),
			'telPrefixEnabled'             => __( 'Enable the international prefix', 'logicoo-form' ),
			'telPrefixRestrictEnabled'     => __( 'Restrict to a preset prefix', 'logicoo-form' ),
			'telPrefixRestrictValue'       => __( 'Preset prefix', 'logicoo-form' ),
			'telDigitsExactEnabled'        => __( 'Require an exact number of digits', 'logicoo-form' ),
			'telDigitsExactCount'          => __( 'Required number of digits', 'logicoo-form' ),
			'timeFormat'                   => __( 'Format', 'logicoo-form' ),
			'timeFormat24'                 => __( '24-hour', 'logicoo-form' ),
			'timeFormat12'                 => __( '12-hour (AM/PM)', 'logicoo-form' ),
			'timeMode'                     => __( 'Input mode', 'logicoo-form' ),
			'timeModeSelect'               => __( 'Dropdown menu', 'logicoo-form' ),
			'timeModeText'                 => __( 'Text fields', 'logicoo-form' ),
			'timeMinuteStep'               => __( 'Selectable minute interval', 'logicoo-form' ),
			'timeStep1'                    => __( 'Every minute', 'logicoo-form' ),
			'timeStep5'                    => __( 'Every 5 minutes', 'logicoo-form' ),
			'timeStep10'                   => __( 'Every 10 minutes', 'logicoo-form' ),
			'timeStep15'                   => __( 'Every 15 minutes', 'logicoo-form' ),
			'timeStep20'                   => __( 'Every 20 minutes', 'logicoo-form' ),
			'timeStep30'                   => __( 'Every 30 minutes', 'logicoo-form' ),
			'dateFormat'                   => __( 'Date format', 'logicoo-form' ),
			'dateFormatDMY'                => __( 'DD/MM/YYYY', 'logicoo-form' ),
			'dateFormatMDY'                => __( 'MM/DD/YYYY', 'logicoo-form' ),
			'dateFormatYMD'                => __( 'YYYY-MM-DD', 'logicoo-form' ),
			'dateCheckValid'               => __( 'Verify the date is real', 'logicoo-form' ),
			'dateLimitEnabled'             => __( 'Limit the allowed period', 'logicoo-form' ),
			'dateLimitType'                => __( 'Limit type', 'logicoo-form' ),
			'dateLimitAfter'               => __( 'After', 'logicoo-form' ),
			'dateLimitBefore'              => __( 'Before', 'logicoo-form' ),
			'dateLimitValue'               => __( 'Reference date', 'logicoo-form' ),

			// BK-001…BK-008: modalità e regole del calendario (`builder/date-calendar-editor.js`).
			'dateInput'                    => __( 'Input', 'logicoo-form' ),
			'dateInputTyped'               => __( 'Typed', 'logicoo-form' ),
			'dateInputCalendar'            => __( 'Calendar', 'logicoo-form' ),
			// ---- Posti limitati (BK-020…BK-024; `fields.js`, `options-editor.js`) ------------------------------
			'placesEnabled'                => __( 'Limited places', 'logicoo-form' ),
			'placesEnabledHint'            => __( 'Give each option a number of places in the Places column. A full option stays visible but can no longer be chosen.', 'logicoo-form' ),
			'placesNoStorage'              => __( 'This form does not save entries (Don\'t save entries), so no places are taken.', 'logicoo-form' ),
			// BK-031 — gli stati si accendono con i posti.
			'trackStatusOn'                => __( '"Track the status of entries" is now on in the form settings: you can confirm and cancel bookings in Entries. Save the form to keep it.', 'logicoo-form' ),
			'placesDateField'              => __( 'Count places per day of', 'logicoo-form' ),
			'placesDateFieldHint'          => __( 'With a Date field, the places of each option are counted for every day. Without one, they are counted in total.', 'logicoo-form' ),
			'placesQuantityField'          => __( 'Places taken per entry', 'logicoo-form' ),
			'placesQuantityFieldHint'      => __( 'For example a "Number of people" field. Without a field, each entry takes 1 place.', 'logicoo-form' ),
			'placesShow'                   => __( 'Show places left', 'logicoo-form' ),
			'placesShowAlways'             => __( 'Always', 'logicoo-form' ),
			'placesShowBelow'              => __( 'Only when few are left', 'logicoo-form' ),
			'placesShowNever'              => __( 'Never', 'logicoo-form' ),
			'placesShowBelowValue'         => __( 'Show when fewer places than this are left', 'logicoo-form' ),
			/* translators: bookable places (seats), not locations. */
			'placesColumn'                 => __( 'Places', 'logicoo-form' ),
			/* translators: %s: option label. */
			'placesOptionLabel'            => __( 'for %s', 'logicoo-form' ),
			'placesUnlimited'              => __( 'Unlimited', 'logicoo-form' ),
			'placesInvalid'                => __( 'Enter a whole number of places, or leave it empty for unlimited places.', 'logicoo-form' ),
			'dayPlaces'                    => __( 'Places per day', 'logicoo-form' ),
			'dayPlacesHint'                => __( 'Places for each day across all options, for example 30 people a day. Leave it empty for no daily limit.', 'logicoo-form' ),
			'calWeekdaysOff'               => __( 'Days of the week not available', 'logicoo-form' ),
			'calWeekdays'                  => array(
				__( 'Sunday', 'logicoo-form' ),
				__( 'Monday', 'logicoo-form' ),
				__( 'Tuesday', 'logicoo-form' ),
				__( 'Wednesday', 'logicoo-form' ),
				__( 'Thursday', 'logicoo-form' ),
				__( 'Friday', 'logicoo-form' ),
				__( 'Saturday', 'logicoo-form' ),
			),
			'calNoticeDays'                => __( 'Minimum notice (days)', 'logicoo-form' ),
			'calNoticeDaysHint'            => __( '0 = today can be chosen.', 'logicoo-form' ),
			'calCutoff'                    => __( 'Cutoff time', 'logicoo-form' ),
			'calCutoffHint'                => __( 'Optional. From this time of day (site time zone), the first date that can be chosen moves one day later.', 'logicoo-form' ),
			'calStart'                     => __( 'First date that can be chosen', 'logicoo-form' ),
			'calHorizon'                   => __( 'Last date that can be chosen', 'logicoo-form' ),
			'calHorizonNone'               => __( 'No limit', 'logicoo-form' ),
			'calHorizonDays'               => __( 'A number of days from today', 'logicoo-form' ),
			'calHorizonDate'               => __( 'A fixed date', 'logicoo-form' ),
			'calHorizonDaysValue'          => __( 'Days from today', 'logicoo-form' ),
			'calHorizonDateValue'          => __( 'Last date', 'logicoo-form' ),
			'calExclusions'                => __( 'Dates not available', 'logicoo-form' ),
			/* translators: %d: position of the unavailable date in the list. */
			'calExclusionN'                => __( 'Date not available %d', 'logicoo-form' ),
			'calExclusionFrom'             => __( 'From', 'logicoo-form' ),
			'calExclusionTo'               => __( 'To (optional)', 'logicoo-form' ),
			'calExclusionYearly'           => __( 'Every year', 'logicoo-form' ),
			'calExclusionRemove'           => __( 'Remove', 'logicoo-form' ),
			'calExclusionAdd'              => __( 'Add a date not available', 'logicoo-form' ),
			/* translators: 1: number of unavailable dates, 2: maximum number. */
			'calExclusionsCount'           => __( '%1$d of %2$d dates.', 'logicoo-form' ),
			'calRange'                     => __( 'Ask for a start date and an end date (check-in / check-out)', 'logicoo-form' ),
			'calRangeUnit'                 => __( 'Count the length in', 'logicoo-form' ),
			'calRangeNights'               => __( 'Nights', 'logicoo-form' ),
			'calRangeDays'                 => __( 'Days', 'logicoo-form' ),
			'calRangeMin'                  => __( 'Minimum length', 'logicoo-form' ),
			'calRangeMax'                  => __( 'Maximum length', 'logicoo-form' ),
			'calRangeZeroHint'             => __( '0 = no limit.', 'logicoo-form' ),
			'calRangeCheckout'             => __( 'The end date can fall on a day that is not available', 'logicoo-form' ),

			/*
			 * Stessi msgid del placeholder d'esempio usato lato frontend
			 * (`Validation\Rules\DateFormatSupport::example()`,
			 * `DateManualField::render()`): una sola traduzione per entrambi.
			 */
			'dateLimitPlaceholderDMY'      => __( 'dd/mm/yyyy', 'logicoo-form' ),
			'dateLimitPlaceholderMDY'      => __( 'mm/dd/yyyy', 'logicoo-form' ),
			'dateLimitPlaceholderYMD'      => __( 'yyyy-mm-dd', 'logicoo-form' ),
			'ratingMode'                   => __( 'Rating mode', 'logicoo-form' ),
			'ratingModeStars'              => __( 'Star system (1 to 5)', 'logicoo-form' ),
			'ratingModeSlider'             => __( 'Score system (1 to 10)', 'logicoo-form' ),
			'ratingSliderDefault'          => __( 'Slider starting value (1-10)', 'logicoo-form' ),
			// UR-001 (docs/ARCHITECTURE.md §22.8): pannello proprietà del campo "Sito web".
			'urlDefaultValue'              => __( 'Default value', 'logicoo-form' ),
			'hiddenDefaultValue'           => __( 'Value', 'logicoo-form' ),
			'hiddenDefaultValueHint'       => __( 'Not shown to visitors and saved with the entry. An add-on or a script on the page can change it.', 'logicoo-form' ),
			'urlStrictFormatEnabled'       => __( 'Require a valid URL format (http:// or https://)', 'logicoo-form' ),
			'qtyMin'                       => __( 'Minimum', 'logicoo-form' ),
			'qtyMax'                       => __( 'Maximum', 'logicoo-form' ),
			'qtyDefault'                   => __( 'Default value', 'logicoo-form' ),
			'qtyStep'                      => __( 'Step', 'logicoo-form' ),
			'qtyShowLimits'                => __( 'Show limits', 'logicoo-form' ),
			'qtyManualInput'               => __( 'Allow manual entry (hides the +/− buttons)', 'logicoo-form' ),
			// QP-001–QP-005 (docs/ARCHITECTURE.md §24): prezzo proprio del campo Quantità.
			'qtyPricingMode'               => __( 'Price', 'logicoo-form' ),
			'qtyPricingNone'               => __( 'No price', 'logicoo-form' ),
			'qtyPricingFixed'              => __( 'Unit price', 'logicoo-form' ),
			'qtyPricingTiered'             => __( 'Tiered quantity pricing', 'logicoo-form' ),
			'qtyUnitPrice'                 => __( 'Unit price', 'logicoo-form' ),
			'sourceFieldModeOwnPrice'      => __( 'Field price × quantity', 'logicoo-form' ),
			'sectionShowDivider'           => __( 'Add a divider line', 'logicoo-form' ),
			'totalDisplayMode'             => __( 'Display mode', 'logicoo-form' ),
			'totalDisplayModeNumber'       => __( 'Number', 'logicoo-form' ),
			'totalDisplayModeCurrency'     => __( 'Currency', 'logicoo-form' ),
			'totalDecimals'                => __( 'Number of decimals', 'logicoo-form' ),
			'totalCurrencySymbol'          => __( 'Currency symbol', 'logicoo-form' ),
			'totalCurrencyPosition'        => __( 'Symbol position', 'logicoo-form' ),
			'totalCurrencyPositionBefore'  => __( 'Before the number', 'logicoo-form' ),
			'totalCurrencyPositionAfter'   => __( 'After the number', 'logicoo-form' ),
			'totalSumAll'                  => __( 'Automatically sum every value field in the form (ignores the source fields below)', 'logicoo-form' ),
			// SC-005 (docs/ARCHITECTURE.md §15.7): validazione incrociata scaglioni ↔ "somma automaticamente tutti i campi".
			'totalSumAllDisabledHint'      => __( 'Not available: the form contains at least one option with tiered quantity pricing (the two modes are not compatible).', 'logicoo-form' ),
			'sourceFieldsTitle'            => __( 'Source fields', 'logicoo-form' ),
			'sourceFieldSelectLabel'       => __( 'Source field', 'logicoo-form' ),
			'sourceFieldSelectPlaceholder' => __( '— Select a field —', 'logicoo-form' ),
			'sourceFieldQuantityLabel'     => __( 'Multiply by', 'logicoo-form' ),
			'sourceFieldQuantityNone'      => __( 'Direct sum', 'logicoo-form' ),
			'sourceFieldModeSum'           => __( 'Direct sum', 'logicoo-form' ),
			/* translators: %s: label of the linked Quantity field (replaced in JavaScript). */
			'sourceFieldModeMultiply'      => __( '× %s', 'logicoo-form' ),
			'sourceFieldRemove'            => __( 'Remove source field', 'logicoo-form' ),
			/* translators: %d: recommended maximum for the linked Quantity field, calculated from the last price tier (replaced in JavaScript). */
			'sourceFieldTierQtyMaxWarning' => __( 'A linked option has price tiers that block submission beyond a certain quantity: to avoid this, set "Maximum" on the linked Quantity field to %d or less.', 'logicoo-form' ),
			'addSourceField'               => __( '+ Add source field', 'logicoo-form' ),
			'sourceFieldsEmpty'            => __( 'No field available: add a numeric value to an option of a Select, Checkbox, or Radio button field to use it here.', 'logicoo-form' ),
			'deleteFieldConfirm'           => __( 'Delete this field?', 'logicoo-form' ),
			// RP-001…RP-005 (docs/ARCHITECTURE.md §31.5): gruppo ripetibile nel builder.
			'deleteGroupConfirm'           => __( 'Delete this repeatable group and all its fields?', 'logicoo-form' ),
			'featureDisabled'              => __( 'Feature disabled', 'logicoo-form' ),
			'groupEmpty'                   => __( 'No fields in this group yet: add one below or drag a field here.', 'logicoo-form' ),
			'groupAddField'                => __( 'Add a field to this group', 'logicoo-form' ),
			'moveIntoGroup'                => __( 'Move into group', 'logicoo-form' ),
			'repeaterMin'                  => __( 'Minimum number of items (0 = optional group)', 'logicoo-form' ),
			/* translators: %d: highest number of items allowed by the plugin settings. */
			'repeaterMax'                  => __( 'Maximum number of items (up to %d)', 'logicoo-form' ),
			'repeaterAddLabel'             => __( '"Add" button text', 'logicoo-form' ),
			'repeaterAddPlaceholder'       => __( 'Add', 'logicoo-form' ),
			'repeaterItemTitle'            => __( 'Title of each item', 'logicoo-form' ),
			/* translators: {n} is a placeholder kept as is: the number of the item. */
			'repeaterItemPlaceholder'      => __( 'Item {n}', 'logicoo-form' ),
			'repeaterItemTitleHint'        => __( '{n} = item number; {field_id} = value of a field of the same item.', 'logicoo-form' ),
			'repeaterRemoveLabel'          => __( '"Remove" button text', 'logicoo-form' ),
			'repeaterRemovePlaceholder'    => __( 'Remove', 'logicoo-form' ),
			'repeaterAddFullWidth'         => __( 'Full-width "Add" button', 'logicoo-form' ),
			'repeaterHideDuplicate'        => __( 'Hide the "Duplicate" button', 'logicoo-form' ),
			'repeaterHideCollapse'         => __( 'Hide the "Collapse" / "Expand" button', 'logicoo-form' ),
			'repeaterHideMove'             => __( 'Hide the "Move up" / "Move down" buttons', 'logicoo-form' ),
			'repeaterSubtotal'             => __( 'Show a subtotal in each item', 'logicoo-form' ),
			'repeaterSubtotalQuantity'     => __( 'Multiply the subtotal by (Quantity of the item)', 'logicoo-form' ),
			/* translators: %s: label of a repeatable group (replaced in JavaScript). */
			'numberOfItemsIn'              => __( 'Number of items in %s', 'logicoo-form' ),
			/* translators: %d: number of fields in the form (replaced in JavaScript). Used when %d is 1. */
			'summaryFieldsOne'             => __( '%d field', 'logicoo-form' ),
			/* translators: %d: number of fields in the form (replaced in JavaScript). Used when %d is not 1. */
			'summaryFieldsOther'           => __( '%d fields', 'logicoo-form' ),
			/* translators: %d: number of conditions set in the form (replaced in JavaScript). Used when %d is 1. */
			'summaryConditionsOne'         => __( '%d condition', 'logicoo-form' ),
			/* translators: %d: number of conditions set in the form (replaced in JavaScript). Used when %d is not 1. */
			'summaryConditionsOther'       => __( '%d conditions', 'logicoo-form' ),
			/* translators: %d: number of pages in the form (replaced in JavaScript). Used when %d is 1. */
			'summaryPagesOne'              => __( '%d page', 'logicoo-form' ),
			/* translators: %d: number of pages in the form (replaced in JavaScript). Used when %d is not 1. */
			'summaryPagesOther'            => __( '%d pages', 'logicoo-form' ),
			/* translators: %d: number of email notifications of the form (replaced in JavaScript). Used when %d is 1. */
			'summaryNotificationsOne'      => __( '%d email notification', 'logicoo-form' ),
			/* translators: %d: number of email notifications of the form (replaced in JavaScript). Used when %d is not 1. */
			'summaryNotificationsOther'    => __( '%d email notifications', 'logicoo-form' ),
		);
	}
}
