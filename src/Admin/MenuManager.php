<?php
/**
 * Menu di amministrazione e sotto-voci.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Admin\Pages\EntriesPage;
use LogicooForm\Admin\Pages\ImportPage;
use LogicooForm\Admin\Pages\SettingsPage;
use LogicooForm\Admin\Pages\StatisticsPage;
use LogicooForm\Admin\Pages\SupportPage;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Support\Capabilities;

/**
 * Registra le sotto-voci di menu agganciate al menu generato automaticamente
 * da `FormPostType` (`show_in_menu => true`). Le prime 3 (Impostazioni,
 * Risposte ricevute, Importazione) coprono la gestione principale del
 * plugin; "Statistiche" compare solo se attivata; "Supporto" è una
 * schermata statica.
 */
final class MenuManager {

	/**
	 * Hook suffix restituito da `add_submenu_page()` per "Impostazioni" —
	 * stesso principio di `$entries_hook_suffix`, usato da
	 * `Admin\Assets::maybe_enqueue_settings()` per l'enhancement JS a schede
	 * della schermata.
	 *
	 * @var string
	 */
	private static string $settings_hook_suffix = '';

	/**
	 * Hook suffix restituito da `add_submenu_page()` per "Risposte ricevute"
	 * — fonte unica di verità per `Admin\Assets::maybe_enqueue_entries()`,
	 * invece di ricalcolare/indovinare la stessa stringa altrove (il formato
	 * esatto dipende da come WordPress sanitizza lo slug del menu padre, non
	 * è un dettaglio da riprodurre a mano in due punti).
	 *
	 * @var string
	 */
	private static string $entries_hook_suffix = '';

	/**
	 * Hook suffix restituito da `add_submenu_page()` per "Importazione" —
	 * stesso principio di `$entries_hook_suffix`, usato solo internamente
	 * per agganciare `Admin\Pages\ImportPage::handle_import()` a `load-{hook}`
	 * (nessun consumatore esterno ha bisogno di leggerlo, a differenza di
	 * quello delle Risposte ricevute che serve anche a `Admin\Assets`).
	 *
	 * @var string
	 */
	private static string $import_hook_suffix = '';

	/**
	 * Hook suffix restituito da `add_submenu_page()` per "Statistiche" (ST-XXX)
	 * — stesso principio di `$entries_hook_suffix`, usato da
	 * `Admin\Assets::maybe_enqueue_statistics()`.
	 *
	 * @var string
	 */
	private static string $statistics_hook_suffix = '';

	/**
	 * Registra gli hook di questa classe — chiamato una sola volta da
	 * `Plugin::register_hooks()`.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_submenus' ) );
	}

	/**
	 * @return string
	 */
	public static function entries_hook_suffix(): string {
		return self::$entries_hook_suffix;
	}

	/**
	 * @return string
	 */
	public static function settings_hook_suffix(): string {
		return self::$settings_hook_suffix;
	}

	/**
	 * Pubblico per permettere a `Admin\Assets::maybe_enqueue_import()` di condizionare
	 * l'enqueue di `import.css` alla sola schermata "Importazione" — stesso
	 * principio già usato per `entries_hook_suffix()`/`settings_hook_suffix()`.
	 *
	 * @return string
	 */
	public static function import_hook_suffix(): string {
		return self::$import_hook_suffix;
	}

	/**
	 * @return string
	 */
	public static function statistics_hook_suffix(): string {
		return self::$statistics_hook_suffix;
	}

	/**
	 * Aggiunge le sotto-voci sotto il menu del CPT formulario. Ogni voce
	 * dichiara la capability richiesta (prima linea di difesa); ogni
	 * callback di rendering la verifica di nuovo internamente (seconda linea
	 * di difesa — vedi `Capabilities::require_or_die()`).
	 *
	 * @return void
	 */
	public static function add_submenus(): void {
		$capability = Capabilities::required();
		$parent     = self::parent_slug();

		self::$settings_hook_suffix = (string) add_submenu_page(
			$parent,
			__( 'Logicoo Form Settings', 'logicoo-form' ),
			__( 'Settings', 'logicoo-form' ),
			$capability,
			'logicoo-form-settings',
			array( self::class, 'render_settings_page' )
		);

		self::$entries_hook_suffix = (string) add_submenu_page(
			$parent,
			__( 'Entries', 'logicoo-form' ),
			__( 'Entries', 'logicoo-form' ),
			$capability,
			EntriesPage::MENU_SLUG,
			array( self::class, 'render_entries_page' )
		);

		add_action( 'load-' . self::$entries_hook_suffix, array( EntriesPage::class, 'handle_actions' ) );

		// Voce di menu condizionale: la pagina "Statistiche" si attiva da
		// "Impostazioni" → "Generale", **default disattivata** — a differenza di
		// ogni altra sotto-voce di questo menu, sempre presente.
		// `StatisticsPage::render()` verifica di nuovo la stessa impostazione come
		// seconda linea di difesa (stesso principio già in uso per la capability),
		// nel caso l'URL venga raggiunto direttamente mentre la voce è nascosta.
		if ( ( new SettingsRepository() )->get( 'logicoo_form_enable_statistics_page' ) === '1' ) {
			self::$statistics_hook_suffix = (string) add_submenu_page(
				$parent,
				__( 'Statistics', 'logicoo-form' ),
				__( 'Statistics', 'logicoo-form' ),
				$capability,
				StatisticsPage::MENU_SLUG,
				array( self::class, 'render_statistics_page' )
			);
		}

		self::$import_hook_suffix = (string) add_submenu_page(
			$parent,
			__( 'Form import', 'logicoo-form' ),
			__( 'Import', 'logicoo-form' ),
			$capability,
			ImportPage::MENU_SLUG,
			array( self::class, 'render_import_page' )
		);

		add_action( 'load-' . self::$import_hook_suffix, array( ImportPage::class, 'handle_import' ) );

		/**
		 * Un addon aggiunge qui le proprie pagine sotto il menu di Logicoo Form, prima di "Supporto" (AP-008).
		 *
		 * @since 1.1.0
		 *
		 * @param string $parent_slug Slug del padre da passare a `add_submenu_page()`.
		 * @param string $capability  Capability di gestione dei form (`logicoo_form_manage_capability`).
		 */
		do_action( 'logicoo_form_admin_menu', $parent, $capability );

		add_submenu_page(
			$parent,
			__( 'Support', 'logicoo-form' ),
			__( 'Support', 'logicoo-form' ),
			$capability,
			SupportPage::MENU_SLUG,
			array( self::class, 'render_support_page' )
		);
	}

	/**
	 * Delega il rendering della pagina Impostazioni a `SettingsPage`.
	 *
	 * @return void
	 */
	public static function render_settings_page(): void {
		SettingsPage::render();
	}

	/**
	 * Delega il rendering della pagina Risposte ricevute a `EntriesPage`. L'eventuale
	 * eliminazione (singola o bulk) è già stata elaborata prima di questo
	 * punto, su `load-{hook}` (vedi `$entries_hook_suffix`).
	 *
	 * @return void
	 */
	public static function render_entries_page(): void {
		EntriesPage::render();
	}

	/**
	 * Delega il rendering della pagina Statistiche a `StatisticsPage`
	 * (ST-XXX) — pagina di sola lettura, nessuna azione da elaborare prima
	 * di questo punto.
	 *
	 * @return void
	 */
	public static function render_statistics_page(): void {
		StatisticsPage::render();
	}

	/**
	 * Delega il rendering della pagina Importazione a `ImportPage`. L'eventuale
	 * importazione è già stata elaborata prima di questo punto, su
	 * `load-{hook}` (vedi `$import_hook_suffix`).
	 *
	 * @return void
	 */
	public static function render_import_page(): void {
		ImportPage::render();
	}

	/**
	 * Delega il rendering della pagina Supporto a `SupportPage` (schermata
	 * statica, nessuna elaborazione da agganciare a `load-{hook}`).
	 *
	 * @return void
	 */
	public static function render_support_page(): void {
		SupportPage::render();
	}

	/**
	 * Slug della pagina padre a cui agganciare le sotto-voci.
	 *
	 * @return string
	 */
	private static function parent_slug(): string {
		return 'edit.php?post_type=' . FormPostType::POST_TYPE;
	}
}
