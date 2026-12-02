<?php
/**
 * Enqueue degli asset frontend pubblici.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Places\Availability;
use LogicooForm\PostType\FormPostType;
use LogicooForm\SaveContinue\SaveProgressHandler;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Submission\AjaxSubmissionHandler;
use LogicooForm\Submission\NonceRefreshHandler;
use LogicooForm\Support\AssetVersion;

/**
 * Carica CSS/JS frontend solo sulle pagine dove il contenuto contiene
 * effettivamente lo shortcode `[logicoo_form]` (docs/ARCHITECTURE.md §4.14):
 * il CSS statico è un file enqueued una
 * sola volta, i valori dinamici delle impostazioni di stile globale sono
 * iniettati come custom property CSS in un blocco `<style>` minimo via
 * `wp_add_inline_style()`, scoped su `.logicoo-form` — mai duplicati per
 * ogni istanza dello shortcode.
 *
 * `has_shortcode()` contro `post_content` del post corrente (`is_singular()`)
 * resta il percorso veloce (CSS/JS enqueued in tempo per `wp_head`, nessun
 * FOUC): copre il caso comune, ma non uno shortcode il cui testo letterale
 * non compare in `post_content` — es. l'elemento "Codice HTML" di WPBakery
 * Page Builder (`[vc_raw_html]`), che memorizza il proprio contenuto
 * base64+urlencoded (`[logicoo_form id="88"]` diventa
 * `JTVCY29ubm...`), decodificato solo al momento del rendering: WPBakery
 * esegue `do_shortcode()` sul contenuto decodificato, e senza un ripiego il
 * form comparirebbe senza CSS/JS (wizard multi-pagina mostrato come un
 * unico form appiattito, nessuno stile). `ensure_enqueued()`
 * sotto è il fallback generale per questa intera famiglia di casi (qualunque
 * meccanismo — non solo WPBakery — che produca lo shortcode senza lasciarne
 * il testo letterale in `post_content`): richiamato da
 * `Frontend\ShortcodeRenderer::render()` ogni volta che lo shortcode produce
 * davvero un formulario, indipendentemente da cosa ha già rilevato il
 * pre-scan qui sopra — idempotente (una sola esecuzione reale per richiesta,
 * `self::$done`), quindi innocuo chiamarlo anche quando il pre-scan aveva già
 * fatto il proprio lavoro.
 */
final class Assets {

	/**
	 * Evita un doppio enqueue reale nella stessa richiesta — sia il pre-scan
	 * su `wp_enqueue_scripts` sia il fallback da `ShortcodeRenderer::render()`
	 * possono provare a innescarlo, deve accadere una volta sola (soprattutto
	 * per `wp_add_inline_style()`, che accumula ad ogni chiamata invece di
	 * sostituire — un doppio enqueue duplicherebbe il blocco `:root{...}`).
	 *
	 * @var bool
	 */
	private static bool $done = false;

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'maybe_enqueue' ) );
		add_action( 'wp_footer', array( self::class, 'print_late_styles' ), 1 );
	}

	/**
	 * @return void
	 */
	public static function maybe_enqueue(): void {
		if ( ! self::current_page_has_shortcode() ) {
			return;
		}

		self::ensure_enqueued();
	}

	/**
	 * Punto di ingresso idempotente: il pre-scan sopra lo chiama quando
	 * rileva lo shortcode in tempo per `wp_head` (percorso comune, nessun
	 * costo aggiuntivo); `Frontend\ShortcodeRenderer::render()` lo richiama
	 * di nuovo, senza condizioni, ogni volta che lo shortcode produce
	 * davvero un formulario — fallback per i casi che il pre-scan non vede
	 * (vedi il blocco di commento in cima al file). Nessun effetto se già
	 * eseguito in questa richiesta.
	 *
	 * @return void
	 */
	public static function ensure_enqueued(): void {
		if ( self::$done ) {
			return;
		}

		self::$done = true;

		self::enqueue_frontend_assets();
	}

	/**
	 * Rete di sicurezza per il CSS enqueued troppo tardi per `wp_head`
	 * (fallback innescato durante il rendering del contenuto, dopo che
	 * `wp_head()` ha già stampato gli stili in coda): `wp_print_styles()` su
	 * un handle specifico stampa solo se non è già stato stampato — nessun
	 * doppio `<link>` nel caso comune (pre-scan riuscito, già stampato in
	 * `wp_head`), nessun costo su una pagina dove il plugin non è mai stato
	 * enqueued (`self::$done` resta `false`). Gli script non necessitano
	 * dello stesso trattamento: sono tutti registrati `in_footer => true`,
	 * quindi `wp_print_footer_scripts()` (già agganciato a `wp_footer` da
	 * WordPress core) li stampa correttamente indipendentemente da quando
	 * sono stati enqueued.
	 *
	 * @return void
	 */
	public static function print_late_styles(): void {
		if ( ! self::$done ) {
			return;
		}

		wp_print_styles( 'logicoo-form-frontend' );
	}

	/**
	 * @return bool
	 */
	private static function current_page_has_shortcode(): bool {
		if ( ! is_singular() ) {
			return false;
		}

		$post = get_post();

		return $post instanceof \WP_Post && has_shortcode( (string) $post->post_content, FormPostType::SHORTCODE_TAG );
	}

	/**
	 * Enqueue di CSS/JS frontend, nell'ordine di dipendenza corretto —
	 * nessuna pipeline di build, stessi file sorgente serviti
	 * (docs/ARCHITECTURE.md §4.21).
	 *
	 * @return void
	 */
	private static function enqueue_frontend_assets(): void {
		$base_url = LOGICOO_FORM_PLUGIN_URL . 'assets/frontend/';
		$base_dir = LOGICOO_FORM_PLUGIN_DIR . 'assets/frontend/';

		wp_enqueue_style( 'logicoo-form-frontend', $base_url . 'css/base.css', array(), AssetVersion::for_file( $base_dir . 'css/base.css' ) );
		wp_add_inline_style( 'logicoo-form-frontend', self::style_variables() );

		wp_enqueue_script( 'logicoo-form-frontend-native-select-guard', $base_url . 'js/native-select-guard.js', array(), AssetVersion::for_file( $base_dir . 'js/native-select-guard.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-conditions', $base_url . 'js/conditions.js', array(), AssetVersion::for_file( $base_dir . 'js/conditions.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-calculations', $base_url . 'js/calculations.js', array( 'logicoo-form-frontend-conditions' ), AssetVersion::for_file( $base_dir . 'js/calculations.js' ), true );
		// VE — testi d'errore dal catalogo nella pagina (`Frontend\ErrorTexts`).
		wp_enqueue_script( 'logicoo-form-frontend-error-texts', $base_url . 'js/error-texts.js', array(), AssetVersion::for_file( $base_dir . 'js/error-texts.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-validation', $base_url . 'js/validation.js', array( 'logicoo-form-frontend-conditions', 'logicoo-form-frontend-error-texts' ), AssetVersion::for_file( $base_dir . 'js/validation.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-file-upload', $base_url . 'js/file-upload.js', array(), AssetVersion::for_file( $base_dir . 'js/file-upload.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-quantity-stepper', $base_url . 'js/quantity-stepper.js', array(), AssetVersion::for_file( $base_dir . 'js/quantity-stepper.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-date-calendar', $base_url . 'js/date-calendar.js', array( 'logicoo-form-frontend-error-texts' ), AssetVersion::for_file( $base_dir . 'js/date-calendar.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-date-field', $base_url . 'js/date-field.js', array( 'logicoo-form-frontend-date-calendar' ), AssetVersion::for_file( $base_dir . 'js/date-field.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-places', $base_url . 'js/places.js', array( 'logicoo-form-frontend-date-calendar' ), AssetVersion::for_file( $base_dir . 'js/places.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-rating-field', $base_url . 'js/rating-field.js', array(), AssetVersion::for_file( $base_dir . 'js/rating-field.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-signature-field', $base_url . 'js/signature-field.js', array(), AssetVersion::for_file( $base_dir . 'js/signature-field.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-select-search', $base_url . 'js/select-search.js', array(), AssetVersion::for_file( $base_dir . 'js/select-search.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-repeater-expand', $base_url . 'js/repeater-expand.js', array(), AssetVersion::for_file( $base_dir . 'js/repeater-expand.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-repeater', $base_url . 'js/repeater.js', array( 'logicoo-form-frontend-repeater-expand', 'logicoo-form-frontend-validation' ), AssetVersion::for_file( $base_dir . 'js/repeater.js' ), true );
		wp_enqueue_script( 'logicoo-form-frontend-recaptcha', $base_url . 'js/recaptcha.js', array(), AssetVersion::for_file( $base_dir . 'js/recaptcha.js' ), true );
		wp_enqueue_script(
			'logicoo-form-frontend-summary',
			$base_url . 'js/summary.js',
			array( 'logicoo-form-frontend-conditions', 'logicoo-form-frontend-validation' ),
			AssetVersion::for_file( $base_dir . 'js/summary.js' ),
			true
		);
		// AP-010: scrittura e fotografia dei valori, condivise da "Salva e continua" e dal ripristino pubblico.
		wp_enqueue_script( 'logicoo-form-frontend-state', $base_url . 'js/form-state.js', array( 'logicoo-form-frontend-validation' ), AssetVersion::for_file( $base_dir . 'js/form-state.js' ), true );

		wp_enqueue_script(
			'logicoo-form-frontend-save-continue',
			$base_url . 'js/save-continue.js',
			array( 'logicoo-form-frontend-conditions', 'logicoo-form-frontend-validation', 'logicoo-form-frontend-state' ),
			AssetVersion::for_file( $base_dir . 'js/save-continue.js' ),
			true
		);

		wp_enqueue_script(
			'logicoo-form-frontend-form-core',
			$base_url . 'js/form-core.js',
			array(
				'logicoo-form-frontend-native-select-guard',
				'logicoo-form-frontend-conditions',
				'logicoo-form-frontend-calculations',
				'logicoo-form-frontend-validation',
				'logicoo-form-frontend-file-upload',
				'logicoo-form-frontend-quantity-stepper',
				'logicoo-form-frontend-date-field',
				'logicoo-form-frontend-rating-field',
				'logicoo-form-frontend-signature-field',
				'logicoo-form-frontend-select-search',
				'logicoo-form-frontend-recaptcha',
				'logicoo-form-frontend-repeater-expand',
				'logicoo-form-frontend-repeater',
				'logicoo-form-frontend-summary',
				'logicoo-form-frontend-state',
				'logicoo-form-frontend-save-continue',
			),
			AssetVersion::for_file( $base_dir . 'js/form-core.js' ),
			true
		);

		/*
		 * Agganciato a `logicoo-form-frontend-conditions` (il primo script
		 * enqueued, nessuna dipendenza propria) invece che a `form-core`
		 * (l'ultimo): `calculations.js` (LF-005) legge `numberFormat` dallo
		 * stesso oggetto globale al proprio livello top, alla propria
		 * esecuzione — deve quindi essere già presente prima che qualunque
		 * script che lo consuma (incluso `calculations.js` stesso) vada in
		 * esecuzione, non solo prima di `form-core.js`.
		 */
		wp_localize_script( 'logicoo-form-frontend-conditions', 'LogicooFormFrontendData', self::localized_data() );
	}

	/**
	 * Dati passati al JS frontend: endpoint AJAX (REQ-T-04) e stringhe
	 * i18n, già tradotte lato server tramite `__()` (REQ-T-02).
	 *
	 * @return array<string, mixed>
	 */
	private static function localized_data(): array {
		return array(
			'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
			'action'             => AjaxSubmissionHandler::ACTION,
			'saveContinueAction' => SaveProgressHandler::ACTION,
			'refreshNonceAction' => NonceRefreshHandler::ACTION,
			'availabilityAction' => Availability::ACTION,
			'i18n'               => self::i18n_strings(),
			'numberFormat'       => self::number_format_data(),
			'calendar'           => self::calendar_data(),
		);
	}

	/**
	 * BK-002: lingua dei nomi di giorni e mesi, primo giorno della settimana e fuso del sito per
	 * `assets/frontend/js/date-calendar.js` (che calcola "oggi" nel fuso del sito, come il server).
	 *
	 * @return array<string, mixed>
	 */
	private static function calendar_data(): array {
		return array(
			'locale'      => str_replace( '_', '-', determine_locale() ),
			'startOfWeek' => (int) get_option( 'start_of_week', 1 ),
			'timezone'    => wp_timezone_string(),
		);
	}

	/**
	 * Separatore decimale/migliaia della locale corrente (LF-005) — esattamente
	 * la stessa fonte usata internamente da `number_format_i18n()` (mai
	 * ridichiarata qui): `assets/frontend/js/calculations.js` la usa per
	 * formattare l'anteprima del Totale in modo identico a
	 * `Fields\TotalField::format_total()` lato server.
	 *
	 * @return array<string, string>
	 */
	private static function number_format_data(): array {
		global $wp_locale;

		if ( ! isset( $wp_locale ) || ! isset( $wp_locale->number_format ) ) {
			return array(
				'decimalPoint' => '.',
				'thousandsSep' => ',',
			);
		}

		return array(
			'decimalPoint' => (string) ( $wp_locale->number_format['decimal_point'] ?? '.' ),
			'thousandsSep' => (string) ( $wp_locale->number_format['thousands_sep'] ?? ',' ),
		);
	}

	/**
	 * Titolo del riepilogo dal vivo: valore personalizzato per la lingua
	 * corrente (impostazioni globali), altrimenti "Summary" tradotto.
	 *
	 * @return string
	 */
	private static function summary_title(): string {
		$language = substr( determine_locale(), 0, 2 );
		$language = in_array( $language, array( 'it', 'es', 'fr', 'de' ), true ) ? $language : 'en';
		$custom   = trim( (string) ( new SettingsRepository() )->get( 'logicoo_form_summary_title_' . $language ) );

		return '' !== $custom ? $custom : __( 'Summary', 'logicoo-form' );
	}

	/**
	 * Testi dell'interfaccia del JavaScript (anche per il catalogo nella pagina, `PageTexts::ui_texts()`).
	 *
	 * @return array<string, string>
	 */
	public static function ui_strings(): array {
		return self::i18n_strings();
	}

	/**
	 * @return array<string, string>
	 */
	private static function i18n_strings(): array {
		return array(
			'next'                      => __( 'Next', 'logicoo-form' ),
			'prev'                      => __( 'Back', 'logicoo-form' ),
			'sending'                   => __( 'Submitting…', 'logicoo-form' ),
			'progressText'              => __( 'Page {current} of {total}', 'logicoo-form' ),
			'progressLabel'             => __( 'Form progress', 'logicoo-form' ),
			'successDefault'            => __( 'Thank you, your message has been sent successfully.', 'logicoo-form' ),
			'referenceLabel'            => __( 'Reference number:', 'logicoo-form' ),
			'calendarLabel'             => __( 'Add to calendar', 'logicoo-form' ),
			'errorDefault'              => __( 'An error occurred. Please check your details and try again.', 'logicoo-form' ),
			'networkError'              => __( 'Unable to reach the server. Please try again later.', 'logicoo-form' ),
			'timeoutError'              => __( 'The server is taking too long to respond. Your answers are still in the form: you can submit again safely.', 'logicoo-form' ),
			/* translators: %s: the word "browse" shown as a link (replaced in JavaScript). */
			'dropHint'                  => __( 'Drag your files here or %s', 'logicoo-form' ),
			'dropBrowse'                => __( 'browse', 'logicoo-form' ),
			'filesSelectedOne'          => __( '1 file selected', 'logicoo-form' ),
			'filesSelectedMany'         => __( '{count} files selected', 'logicoo-form' ),
			'removeFile'                => __( 'Remove', 'logicoo-form' ),
			// Traccia CK: caselle obbligatorie a più opzioni (`validation.js::syncRequiredChoice()`).
			'checkboxRequired'          => __( 'Please select at least one option.', 'logicoo-form' ),
			'quantityIncrease'          => __( 'Increase', 'logicoo-form' ),
			'quantityDecrease'          => __( 'Decrease', 'logicoo-form' ),
			'recaptchaError'            => __( 'Anti-spam verification failed (script not loaded or service unreachable). Reload the page and try again.', 'logicoo-form' ),
			'progressPercent'           => __( '{percent}%', 'logicoo-form' ),
			'summaryTitle'              => self::summary_title(),
			'summaryEmpty'              => __( 'Filled-in fields will appear here.', 'logicoo-form' ),
			'reviewTitle'               => __( 'Review your answers', 'logicoo-form' ),
			'repeaterExpand'            => __( 'Expand', 'logicoo-form' ),
			'repeaterCollapse'          => __( 'Collapse', 'logicoo-form' ),
			'repeaterConfirmRemove'     => __( 'Remove this item and the data entered in it?', 'logicoo-form' ),
			/* translators: {item} is the title of the item, for example "Item 2"; keep the placeholder as it is. */
			'repeaterAdded'             => __( '{item} added.', 'logicoo-form' ),
			/* translators: {item} is the title of the item, for example "Item 2"; keep the placeholder as it is. */
			'repeaterRemoved'           => __( '{item} removed.', 'logicoo-form' ),
			/* translators: {position} is the new position of the item that has just been moved; keep the placeholder as it is. */
			'repeaterMoved'             => __( 'Moved to position {position}.', 'logicoo-form' ),
			'reviewEdit'                => __( 'Edit', 'logicoo-form' ),
			'selectSearchPlaceholder'   => __( 'Search…', 'logicoo-form' ),
			'selectSearchLabel'         => __( 'Search among options', 'logicoo-form' ),
			'selectClear'               => __( 'Clear selection', 'logicoo-form' ),
			'selectSearchNoResults'     => __( 'No results.', 'logicoo-form' ),
			'selectPlaceholderMultiple' => __( 'Select one or more options…', 'logicoo-form' ),
			/* translators: {count}: number of chosen options (always 2 or more). */
			'comboboxSelectedMany'      => __( '{count} selected', 'logicoo-form' ),
			/* translators: {option}: label of the chosen option, {field}: label of the linked Quantity field. */
			'tierOverflowBlocked'       => __( 'The quantity entered does not fall within any price tier configured for "{option}" (field "{field}").', 'logicoo-form' ),

			/*
			 * Mirror JS di `Validation\Rules\RealDateRule`/`DateLimitRule`
			 * (`assets/frontend/js/date-field.js`) — stesso identico testo dei messaggi
			 * server (solo `sprintf()` → sostituzione token `{field}`/`{date}`),
			 * così l'errore mostrato durante la compilazione (pagina del campo
			 * Data, via `setCustomValidity()`) e quello eventualmente ancora
			 * mostrato dal fallback server-side coincidono parola per parola.
			 */
			/* translators: {field}: label of the Date field. */
			'dateInvalidReal'           => __( 'The field "{field}" must contain a real, valid date.', 'logicoo-form' ),
			/* translators: {field}: label of the Date field, {date}: limit date in the dd/mm/yyyy format. */
			'dateLimitBefore'           => __( 'The field "{field}" must contain a date earlier than {date}.', 'logicoo-form' ),
			/* translators: {field}: label of the Date field, {date}: limit date in the dd/mm/yyyy format. */
			'dateLimitAfter'            => __( 'The field "{field}" must contain a date later than {date}.', 'logicoo-form' ),

			// ---- Calendario del campo Data (BK-002, BK-011; `assets/frontend/js/date-calendar.js`) ---------------
			'calendarDialog'            => __( 'Choose a date', 'logicoo-form' ),
			'calendarDialogRange'       => __( 'Choose the start and end dates', 'logicoo-form' ),
			'calendarPrevMonth'         => __( 'Previous month', 'logicoo-form' ),
			'calendarNextMonth'         => __( 'Next month', 'logicoo-form' ),
			'calendarClose'             => __( 'Close', 'logicoo-form' ),
			'calendarNotAvailable'      => __( 'not available', 'logicoo-form' ),
			'calendarToday'             => __( 'today', 'logicoo-form' ),
			// ---- Posti limitati (BK-009, BK-024; `assets/frontend/js/places.js`) -----------------------------------
			'calendarFullyBooked'       => __( 'fully booked', 'logicoo-form' ),
			'calendarFullDay'           => __( '{date} is fully booked: choose another date.', 'logicoo-form' ),
			'placesLeftOne'             => __( '1 place left', 'logicoo-form' ),
			/* translators: {n}: number of places still free (2 or more). */
			'placesLeftMany'            => __( '{n} places left', 'logicoo-form' ),
			'placesFull'                => __( 'Full', 'logicoo-form' ),
			/* translators: {option}: option label. */
			'placesChosenFull'          => __( '{option} is full: choose another option.', 'logicoo-form' ),
			/* translators: {n}: number of places still free. */
			'placesQuantityMax'         => __( 'Only {n} places are left: choose fewer places.', 'logicoo-form' ),
			'placesQuantityMaxOne'      => __( 'Only 1 place is left: choose fewer places.', 'logicoo-form' ),
			'calendarSelected'          => __( 'selected', 'logicoo-form' ),
			// M3c — annunci con una data scelta: parte fissa (nel catalogo della pagina) seguita dalla data.
			/* translators: followed by the chosen date, read by screen readers. */
			'calendarChosenLabel'       => __( 'Chosen date:', 'logicoo-form' ),
			/* translators: followed by the chosen start date, read by screen readers. */
			'calendarStartLabel'        => __( 'Start date:', 'logicoo-form' ),
			'calendarChooseEnd'         => __( 'Now choose the end date.', 'logicoo-form' ),
			/* translators: followed by the chosen start and end dates, read by screen readers. */
			'calendarRangeLabel'        => __( 'Chosen dates:', 'logicoo-form' ),
			'calendarHelp'              => __( 'Arrow keys move between days, Page Up and Page Down change month, Enter chooses, Escape closes.', 'logicoo-form' ),

			// ---- Salva e Continua (SV-002/SV-003) -------------------------------------------------
			'saveContinueButton'        => __( 'Save and continue later', 'logicoo-form' ),
			'saveContinueDialogTitle'   => __( 'Continue later', 'logicoo-form' ),
			'saveContinueDialogHint'    => __( 'We\'ll send you a link to resume filling in the form from where you left off.', 'logicoo-form' ),
			'saveContinueEmailLabel'    => __( 'Your email address', 'logicoo-form' ),
			'saveContinueConfirm'       => __( 'Send the link', 'logicoo-form' ),
			'saveContinueCancel'        => __( 'Cancel', 'logicoo-form' ),
			'saveContinueSuccess'       => __( 'Progress saved. Check your email for the resume link.', 'logicoo-form' ),
			'saveContinueSending'       => __( 'Submitting…', 'logicoo-form' ),
		);
	}

	/**
	 * Blocco `.logicoo-form{...}` con le custom property CSS delle
	 * impostazioni di stile globale (`Settings\SettingsSchema`, gruppo
	 * `style`). La mappa qui sotto associa ogni chiave alla sua custom
	 * property: una nuova impostazione di stile va aggiunta anche qui, e poi
	 * usata in `assets/frontend/css/base.css`.
	 *
	 * I valori sono già passati da `SettingsRepository::get()`, che applica
	 * il sanitizzatore dichiarato anche in lettura (difesa in profondità,
	 * vedi `Settings\SettingsRepository`): colori sempre `#rgb`/`#rrggbb`
	 * (`sanitize_hex_color()`), allineamenti sempre uno tra
	 * `left`/`center`/`right`, pesi/dimensioni sempre interi in range — nessun
	 * valore può contenere caratteri pericolosi per un contesto CSS.
	 *
	 * @return string
	 */
	private static function style_variables(): string {
		$settings = new SettingsRepository();

		// key => [nome custom property, unità da appendere].
		$map = array(
			'logicoo_form_field_spacing'                   => array( '--lf-field-spacing', 'px' ),
			'logicoo_form_label_input_gap'                 => array( '--lf-label-gap', 'px' ),
			'logicoo_form_label_font_size'                 => array( '--lf-label-size', 'px' ),
			'logicoo_form_label_font_weight'               => array( '--lf-label-weight', '' ),
			'logicoo_form_desc_font_size'                  => array( '--lf-desc-size', 'px' ),
			'logicoo_form_desc_font_weight'                => array( '--lf-desc-weight', '' ),
			'logicoo_form_submit_font_size'                => array( '--lf-submit-size', 'px' ),
			'logicoo_form_submit_font_weight'              => array( '--lf-submit-weight', '' ),
			'logicoo_form_next_font_size'                  => array( '--lf-next-size', 'px' ),
			'logicoo_form_next_font_weight'                => array( '--lf-next-weight', '' ),
			'logicoo_form_prev_font_size'                  => array( '--lf-prev-size', 'px' ),
			'logicoo_form_prev_font_weight'                => array( '--lf-prev-weight', '' ),
			'logicoo_form_btn_margin_v'                    => array( '--lf-btn-margin-v', 'px' ),
			'logicoo_form_btn_margin_h'                    => array( '--lf-btn-margin-h', 'px' ),
			'logicoo_form_next_submit_margin_v'            => array( '--lf-next-submit-margin-v', 'px' ),
			'logicoo_form_next_submit_margin_h'            => array( '--lf-next-submit-margin-h', 'px' ),
			'logicoo_form_nav_btns_gap'                    => array( '--lf-nav-gap', 'px' ),
			'logicoo_form_nav_btns_margin_top'             => array( '--lf-nav-margin-top', 'px' ),
			'logicoo_form_label_text_align'                => array( '--lf-label-align', '' ),
			'logicoo_form_input_text_align'                => array( '--lf-input-align', '' ),
			'logicoo_form_submit_align'                    => array( '--lf-submit-align', '' ),
			'logicoo_form_label_color'                     => array( '--lf-label-color', '' ),
			'logicoo_form_required_mark_color'             => array( '--lf-required-mark-color', '' ),
			'logicoo_form_input_text_color'                => array( '--lf-input-color', '' ),
			'logicoo_form_input_font_size'                 => array( '--lf-input-size', 'px' ),
			'logicoo_form_desc_color'                      => array( '--lf-desc-color', '' ),
			'logicoo_form_desc_margin_bottom'              => array( '--lf-desc-margin-bottom', 'px' ),
			'logicoo_form_checkbox_option_font_size'       => array( '--lf-choice-size', 'px' ),
			'logicoo_form_input_border_width'              => array( '--lf-input-border-width', 'px' ),
			'logicoo_form_input_border_color'              => array( '--lf-input-border-color', '' ),
			'logicoo_form_input_bg_color'                  => array( '--lf-input-bg', '' ),
			'logicoo_form_choice_input_size'               => array( '--lf-choice-input-size', 'px' ),
			'logicoo_form_total_font_size'                 => array( '--lf-total-size', 'px' ),
			'logicoo_form_total_font_weight'               => array( '--lf-total-weight', '' ),
			'logicoo_form_total_color'                     => array( '--lf-total-color', '' ),
			'logicoo_form_total_font_family'               => array( '--lf-total-font-family', '' ),
			'logicoo_form_rating_star_color'               => array( '--lf-rating-star-color', '' ),
			'logicoo_form_rating_star_size'                => array( '--lf-rating-star-size', 'px' ),
			'logicoo_form_rating_star_align'               => array( '--lf-rating-star-align', '' ),
			'logicoo_form_rating_star_gap'                 => array( '--lf-rating-star-gap', 'px' ),
			'logicoo_form_rating_slider_track_color'       => array( '--lf-rating-track-color', '' ),
			'logicoo_form_rating_slider_thumb_color'       => array( '--lf-rating-thumb-color', '' ),
			'logicoo_form_rating_slider_thumb_size'        => array( '--lf-rating-thumb-size', 'px' ),
			'logicoo_form_rating_slider_value_font_size'   => array( '--lf-rating-value-size', 'px' ),
			'logicoo_form_rating_slider_value_font_weight' => array( '--lf-rating-value-weight', '' ),
			'logicoo_form_signature_pen_color'             => array( '--lf-signature-pen-color', '' ),
			'logicoo_form_signature_pen_width'             => array( '--lf-signature-pen-width', 'px' ),
			'logicoo_form_signature_bg_color'              => array( '--lf-signature-bg-color', '' ),
			'logicoo_form_signature_height'                => array( '--lf-signature-height', 'px' ),
			'logicoo_form_signature_clear_font_size'       => array( '--lf-signature-clear-size', 'px' ),
			'logicoo_form_signature_clear_font_weight'     => array( '--lf-signature-clear-weight', '' ),
			'logicoo_form_signature_clear_font_family'     => array( '--lf-signature-clear-font-family', '' ),
			'logicoo_form_signature_clear_align'           => array( '--lf-signature-clear-align', '' ),
			'logicoo_form_signature_clear_padding_v'       => array( '--lf-signature-clear-padding-v', 'px' ),
			'logicoo_form_signature_clear_padding_h'       => array( '--lf-signature-clear-padding-h', 'px' ),
			'logicoo_form_save_continue_font_size'         => array( '--lf-save-continue-size', 'px' ),
			'logicoo_form_save_continue_font_weight'       => array( '--lf-save-continue-weight', '' ),
			'logicoo_form_save_continue_font_family'       => array( '--lf-save-continue-font-family', '' ),
			'logicoo_form_save_continue_padding_v'         => array( '--lf-save-continue-padding-v', 'px' ),
			'logicoo_form_save_continue_padding_h'         => array( '--lf-save-continue-padding-h', 'px' ),
			'logicoo_form_form_title_desc_gap'             => array( '--lf-title-desc-gap', 'px' ),
			'logicoo_form_form_title_color'                => array( '--lf-form-title-color', '' ),
			'logicoo_form_form_title_font_weight'          => array( '--lf-form-title-weight', '' ),
			'logicoo_form_form_subtitle_color'             => array( '--lf-form-subtitle-color', '' ),
			'logicoo_form_form_subtitle_font_weight'       => array( '--lf-form-subtitle-weight', '' ),
			'logicoo_form_page_title_font_size'            => array( '--lf-page-title-size', 'px' ),
			'logicoo_form_page_title_font_weight'          => array( '--lf-page-title-weight', '' ),
			'logicoo_form_page_title_color'                => array( '--lf-page-title-color', '' ),
			'logicoo_form_form_title_font_size'            => array( '--lf-form-title-size', 'px' ),
			'logicoo_form_form_subtitle_font_size'         => array( '--lf-form-subtitle-size', 'px' ),
			'logicoo_form_nav_btn_font_family'             => array( '--lf-nav-btn-font-family', '' ),
			'logicoo_form_label_font_family'               => array( '--lf-label-font-family', '' ),
			'logicoo_form_desc_font_family'                => array( '--lf-desc-font-family', '' ),
			'logicoo_form_form_title_font_family'          => array( '--lf-form-title-font-family', '' ),
			'logicoo_form_form_subtitle_font_family'       => array( '--lf-form-subtitle-font-family', '' ),
			'logicoo_form_page_title_font_family'          => array( '--lf-page-title-font-family', '' ),
			'logicoo_form_summary_bg_color'                => array( '--lf-summary-bg', '' ),
			'logicoo_form_summary_border_color'            => array( '--lf-summary-border', '' ),
			'logicoo_form_summary_title_font_size'         => array( '--lf-summary-title-size', 'px' ),
			'logicoo_form_summary_title_font_weight'       => array( '--lf-summary-title-weight', '' ),
			'logicoo_form_summary_title_font_family'       => array( '--lf-summary-title-font-family', '' ),
			'logicoo_form_summary_title_color'             => array( '--lf-summary-title-color', '' ),
			'logicoo_form_summary_label_font_size'         => array( '--lf-summary-label-size', 'px' ),
			'logicoo_form_summary_label_font_weight'       => array( '--lf-summary-label-weight', '' ),
			'logicoo_form_summary_label_font_family'       => array( '--lf-summary-label-font-family', '' ),
			'logicoo_form_summary_label_color'             => array( '--lf-summary-label-color', '' ),
			'logicoo_form_summary_value_font_size'         => array( '--lf-summary-value-size', 'px' ),
			'logicoo_form_summary_value_font_weight'       => array( '--lf-summary-value-weight', '' ),
			'logicoo_form_summary_value_font_family'       => array( '--lf-summary-value-font-family', '' ),
			'logicoo_form_summary_value_color'             => array( '--lf-summary-value-color', '' ),
		);

		$declarations = array();

		foreach ( $map as $key => $definition ) {
			list( $variable, $unit ) = $definition;
			$value                   = (string) $settings->get( $key );

			// Valore vuoto o dimensione 0 del riepilogo = "come il tema": nessuna dichiarazione, vale il ripiego `var()` del CSS.
			if ( '' === $value || ( 'px' === $unit && '0' === $value && false !== strpos( $variable, '--lf-summary-' ) ) ) {
				continue;
			}

			$declarations[] = sprintf( '%s:%s%s;', $variable, $value, $unit );
		}

		return '.logicoo-form{' . implode( '', $declarations ) . '}';
	}
}
