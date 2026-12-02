<?php
/**
 * Rendering frontend di un formulario.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\ChoiceOptions;
use LogicooForm\Fields\FieldTypeInterface;
use LogicooForm\Fields\FieldTypeRegistry;
use LogicooForm\Fields\QuantityField;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Fields\SensitiveFields;
use LogicooForm\Fields\TotalField;
use LogicooForm\Fields\UnregisteredFields;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Form\FormStructure;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Plugin;
use LogicooForm\SaveContinue\ResumeResolution;
use LogicooForm\SaveContinue\SaveProgressHandler;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Submission\ClassicOutcomeStore;
use LogicooForm\Submission\ClassicSubmissionHandler;
use LogicooForm\Submission\SafeRedirect;
use LogicooForm\Submission\SubmissionEdit;
use LogicooForm\Submission\SubmissionRequest;
use LogicooForm\Support\Nonces;
use LogicooForm\Places\Availability;
use LogicooForm\Places\PlaceSettings;
use LogicooForm\Validation\Rules\DateCalendarRules;
use LogicooForm\Validation\Rules\DateFormatSupport;

/**
 * Orchestratore del markup frontend di un formulario, che realizza
 * la decisione presa in docs/ARCHITECTURE.md §4.12: il markup di base è **un
 * unico form HTML scorrevole**, tutte le pagine e tutti i campi visibili e
 * raggiungibili/inviabili nativamente, senza alcun `display:none` applicato
 * lato server — già di per sé un formulario completo e funzionante senza
 * JavaScript, gestito da `Submission\ClassicSubmissionHandler`. L'enhancement
 * JavaScript (`assets/frontend/js/form-core.js`, non eseguito da questa
 * classe) trasforma poi *progressivamente* questo stesso markup in un wizard
 * a step — nessun secondo markup "per JS" da generare qui.
 *
 * Il "markup di base senza JS" è l'unico markup prodotto qui: non esiste
 * una classe separata per il markup progressivo, perché non ci sarebbe
 * nulla da separare.
 *
 * Contratto dei campi hidden emesso: vedi `Submission\SubmissionRequest`
 * (`logicoo_form_form_id`/`logicoo_form_nonce`/`FIELD_RECAPTCHA_TOKEN`)
 * e `Submission\ClassicSubmissionHandler::SUBMIT_MARKER`.
 *
 * Le impostazioni del formulario arrivano da `Form\FormSettingsRepository`
 * (titolo/sottotitolo, reCAPTCHA, barra di avanzamento, testo e colori dei
 * pulsanti, messaggio di conferma). Il ramo "redirect" della conferma non
 * passa mai da qui: lo gestiscono `ClassicSubmissionHandler` e
 * `AjaxSubmissionHandler`.
 *
 * Salva e Continua (SV-XXX): `render()` accetta un `ResumeResolution`
 * opzionale (risolto da `SaveContinue\ResumeResolver`, chiamato da
 * `ShortcodeRenderer`). Un link scaduto o non valido produce solo un avviso
 * informativo (SV-006, mai un errore); un token valido incorpora i valori
 * salvati nell'attributo `data-lf-resume` del contenitore, letto da
 * `save-continue.js`.
 */
final class FormRenderer {

	/**
	 * Contatore statico (non d'istanza: `Frontend\ShortcodeRenderer` crea una
	 * nuova `FormRenderer` ad ogni chiamata dello shortcode, azzerato
	 * naturalmente ad ogni richiesta HTTP) usato per rendere univoco l'id
	 * HTML del controllo di ogni campo quando lo stesso formulario compare
	 * più volte nella stessa pagina — REQ-T-05 (TP-078). Senza questo,
	 * `AbstractField::field_input_id()` produce lo stesso id per ogni
	 * istanza successiva dello stesso campo: il browser risolve sempre
	 * `<label for="...">` al *primo* elemento con quell'id nel documento,
	 * rompendo l'associazione label↔controllo dalla seconda istanza in poi
	 * (stesso problema evitato per il blocco di configurazione JSON, vedi
	 * `render_field_config()`).
	 *
	 * @var int
	 */
	private static int $render_count = 0;

	/**
	 * Formulari che hanno già l'ancora `logicoo-form-{id}` in questa pagina: la riceve solo la prima istanza
	 * (un id HTML è unico), che è quella a cui torna un invio senza JavaScript (P-04).
	 *
	 * @var array<int, true>
	 */
	private static array $anchored = array();

	/**
	 * Id del form in corso di rendering (per i filtri degli addon sui campi, QC-009).
	 *
	 * @var int
	 */
	private int $form_id = 0;

	/**
	 * Se questa stampa riapre una bozza salvata: i valori della bozza prevalgono sulla precompilazione (WD-C1).
	 *
	 * @var bool
	 */
	private bool $resuming = false;

	/**
	 * UR-C7 — dati salvati della risposta in modifica, `null` se il form si stampa per un invio nuovo.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $edit_values = null;

	/**
	 * @param int                              $form_id ID del formulario.
	 * @param array<int, array<string, mixed>> $pages   Pagine attive (`Form\FormRepository::get_active_pages()`).
	 * @param ResumeResolution|null            $resume  Esito della risoluzione di un eventuale link di ripresa (SV-XXX, `null` = nessuna funzionalità Salva e Continua coinvolta in questo rendering).
	 * @return string
	 */
	public function render( int $form_id, array $pages, ?ResumeResolution $resume = null ): string {
		$instance       = $form_id . '-' . ( ++self::$render_count );
		$this->form_id  = $form_id;
		$this->resuming = null !== $resume && $resume->is_valid();

		// UR-C7 — stampa per la modifica di una risposta: valori salvati, file conservabili non obbligatori.
		$this->edit_values = $this->resuming ? null : SubmissionEdit::render_target( $form_id );

		if ( null !== $this->edit_values ) {
			$pages = SubmissionEdit::prepare_pages( $pages, $this->edit_values );
			// UR-C8 — un addon può precompilare con valori diversi da quelli salvati (mai File e Firme).
			$this->edit_values = SubmissionEdit::render_values( $this->edit_values, $form_id );
		}

		/** @var FormSettingsRepository $form_settings */
		$form_settings = Plugin::instance()->container()->get( 'form.settings_repository' );
		$values        = $form_settings->get_all( $form_id );

		// B-08, M-17 — l'esito di un invio senza JavaScript arriva dal server (token monouso), non dall'URL.
		$outcome = ClassicOutcomeStore::take( $form_id );
		$sent    = null !== $outcome && $outcome['success'];

		// RP-001, RP-005 — gruppi ripetibili tolti con la funzione spenta, limiti effettivi con il tetto del plugin.
		$pages      = self::prepare_groups( $form_id, $pages );
		$has_groups = self::has_groups( $pages );

		// QC-009 — ordine di campi e opzioni deciso da un addon (solo permutazioni).
		$pages = AddonMarkup::arrange( $form_id, $pages );

		// ML-002 — testi nella lingua della pagina (opzioni: testo tradotto, valore originale); invariati senza motore.
		$locale = \LogicooForm\I18n\RequestLocale::current();
		$pages  = \LogicooForm\I18n\FormTexts::pages( $pages, $form_id, $locale );
		$values = \LogicooForm\I18n\FormTexts::settings( $values, $form_id, $locale );

		$pages_html = '';

		foreach ( $pages as $index => $page ) {
			$pages_html .= $this->render_page( $page, $index, $instance, $outcome );
		}

		$anchor = '';

		if ( ! isset( self::$anchored[ $form_id ] ) ) {
			self::$anchored[ $form_id ] = true;
			$anchor                     = sprintf( ' id="logicoo-form-%d"', $form_id );
		}

		// Azione = pagina corrente senza i parametri di query del plugin (P-10), come percorso relativo.
		// Il token di ripresa (M-21) viaggia nel POST, non nell'URL.
		$action = SafeRedirect::current_page_path();

		$progress_type   = 'steps' === $values['progress_type'] ? 'steps' : 'percent';
		$page_transition = 'fade' === (string) $values['page_transition'] ? 'fade' : 'none';

		// Stile e dati per istanza come attributi del contenitore, mai tag <style>/<script> nel contenuto (WO-002/WO-003).
		$instance_attrs = sprintf( ' style="%s"', esc_attr( self::form_style_declarations( $values ) ) )
			. $this->field_config_attribute( $pages )
			. $this->resume_config_attribute( $resume )
			/**
			 * Attributi `data-*` di un addon sul contenitore del form (QC-009).
			 *
			 * @since 1.4.0
			 *
			 * @param array<string, scalar> $attributes `data-nome => valore` (vuoto).
			 * @param int                   $form_id    Id del form.
			 */
			. AddonMarkup::attributes( apply_filters( 'logicoo_form_form_attributes', array(), $form_id ) )
			// ML-012 (M4b) — form reso in una lingua diversa da quella della pagina (ripresa di una bozza): `lang` sul
			// contenitore, per gli screen reader, il calendario e il riepilogo fuori dal form (`summary.js`).
			. self::lang_attribute();

		$html = sprintf(
			'<div class="logicoo-form%1$s"%13$s data-logicoo-form data-form-id="%2$d" data-pages="%3$d" data-progress-type="%4$s" data-progress-enabled="%5$d" data-summary-enabled="%6$d" data-summary-position="%7$s" data-review-enabled="%8$d" data-summary-hide-quantity="%9$d" data-summary-hide-total="%10$d" data-page-transition="%11$s" data-save-continue-enabled="%12$d">',
			$sent ? ' logicoo-form--sent' : '',
			$form_id,
			count( $pages ),
			esc_attr( $progress_type ),
			'1' === (string) $values['progress_enabled'] ? 1 : 0,
			'1' === (string) $values['summary_enabled'] ? 1 : 0,
			esc_attr( in_array( (string) $values['summary_position'], array( 'sidebar', 'shortcode' ), true ) ? (string) $values['summary_position'] : 'inline' ),
			'1' === (string) $values['review_enabled'] ? 1 : 0,
			'1' === (string) $values['summary_hide_quantity'] ? 1 : 0,
			'1' === (string) $values['summary_hide_total'] ? 1 : 0,
			esc_attr( $page_transition ),
			'1' === (string) $values['save_continue_enabled'] ? 1 : 0,
			$anchor . $instance_attrs
		);

		$html .= $this->render_notice( $values, $outcome, $pages_html, $instance );
		// VE — testi del form per il riepilogo degli errori e per "Salva e continua", nella pagina come quelli dei campi.
		$html .= ErrorTexts::to_html(
			array(
				'intro'      => __( 'Unable to submit the form. Please check your details and try again.', 'logicoo-form' ),
				'save_email' => SaveProgressHandler::invalid_email_message(),
			),
			ErrorTexts::FORM_OWNER
		);
		$html .= $this->render_resume_notice( $resume );
		// L'esito AJAX (`.logicoo-form-ajax-notice`, popolato da
		// `form-core.js`) sta fuori da `.logicoo-form-form`: l'`opacity`
		// applicata al form inviato (`.logicoo-form--sent .logicoo-form-form`)
		// non si può annullare su un discendente, e dentro il form il messaggio
		// di successo apparirebbe sbiadito. Nessun `role="alert"`: `form-core.js` dà sempre il fuoco al riquadro appena lo
		// mostra (AE-005, VE-005) e gli screen reader lo leggono da lì; con anche la regione live lo leggevano due volte.
		$html .= '<div class="logicoo-form-ajax-notice" data-logicoo-form-ajax-notice hidden></div>';

		// M-18 — dopo un invio riuscito senza JavaScript il form resta visibile ma non è più operabile, né da
		// tastiera né per le tecnologie assistive (`form-core.js` fa lo stesso dopo un invio AJAX).
		$html .= sprintf(
			'<form class="logicoo-form-form" method="post" enctype="multipart/form-data" action="%1$s" novalidate%2$s>',
			esc_url( $action ),
			$sent ? ' inert' : ''
		);

		// RP-009 — senza JavaScript il tasto Invio in un campo attiva il primo pulsante di invio del form: con un gruppo
		// sarebbe "Aggiungi" o "Rimuovi". Questo pulsante, primo e invisibile, invia il form come "Invia".
		if ( $has_groups ) {
			$html .= '<button type="submit" class="logicoo-form-visually-hidden logicoo-form-default-submit" tabindex="-1" aria-hidden="true">' . esc_html( (string) $values['submit_text'] ) . '</button>';
		}

		$html .= $this->render_hidden_fields( $form_id );
		$html .= $this->render_return_fields( $resume );
		// ML-003 — lingua della pagina, riportata da ogni richiesta del form (vuoto senza plugin multilingue).
		$html .= \LogicooForm\I18n\RequestLocale::hidden_field();
		// ML-007 — testi del JavaScript nel documento (una volta per pagina), letti al momento dell'uso.
		$html .= PageTexts::ui_texts( Assets::ui_strings() );
		// M3c — avanzamento già nel documento (va in aria-valuetext), per gli screen reader con un traduttore nel browser.
		$html .= PageTexts::form_texts( count( $pages ), $progress_type, Assets::ui_strings() );
		$html .= $this->render_save_continue_nonce_field( $form_id, $values );
		/**
		 * HTML di un addon in testa al form, dentro `<form>` (QC-009): per esempio un timer o un campo nascosto.
		 *
		 * @since 1.4.0
		 *
		 * @param string $html    HTML (vuoto).
		 * @param int    $form_id Id del form.
		 */
		$html .= AddonMarkup::html( apply_filters( 'logicoo_form_form_top_html', '', $form_id ) );
		$html .= $this->render_header( $values );
		$html .= '<div class="logicoo-form-progress" data-logicoo-form-progress hidden><div class="logicoo-form-progress-bar" data-logicoo-form-progress-bar></div><p class="logicoo-form-progress-text" data-logicoo-form-progress-text></p></div>';
		$html .= '<div class="logicoo-form-pages">' . $pages_html . '</div>';
		$html .= $this->render_recaptcha( $values );
		/**
		 * HTML di un addon in coda al form, prima dei pulsanti (QC-009).
		 *
		 * @since 1.4.0
		 *
		 * @param string $html    HTML (vuoto).
		 * @param int    $form_id Id del form.
		 */
		$html .= AddonMarkup::html( apply_filters( 'logicoo_form_form_bottom_html', '', $form_id ) );

		$html .= sprintf(
			'<div class="logicoo-form-nav" data-logicoo-form-nav data-next-text="%1$s" data-prev-text="%2$s" data-full-submit="%3$d" data-full-next="%4$d"><button type="submit" class="logicoo-form-button logicoo-form-button--submit" data-logicoo-form-submit>%5$s</button></div>',
			esc_attr( (string) $values['next_text'] ),
			esc_attr( (string) $values['prev_text'] ),
			'1' === (string) $values['submit_full_width'] ? 1 : 0,
			'1' === (string) $values['next_full_width'] ? 1 : 0,
			esc_html( (string) $values['submit_text'] )
		);

		$html .= '</form></div>';

		return $html;
	}

	/**
	 * Titolo/sottotitolo interni del formulario, mostrati una sola
	 * volta in testa al form (in testa alla prima pagina, per un
	 * formulario multi-pagina).
	 *
	 * @param array<string, mixed> $values Impostazioni del formulario, già sanitizzate.
	 * @return string
	 */
	private function render_header( array $values ): string {
		$title    = trim( (string) $values['title'] );
		$subtitle = trim( (string) $values['subtitle'] );

		if ( '' === $title && '' === $subtitle ) {
			return '';
		}

		// Il sottotitolo è testo semplice (`FormMetaSchema` lo sanitizza con
		// `sanitize_textarea_field()`, non `wp_kses_post()`): nessun HTML atteso
		// nel valore salvato, quindi `esc_html()` seguito da `nl2br()` (per
		// preservare gli "a capo" digitati)
		// è sufficiente — i soli tag `<br>` nel markup risultante sono inseriti
		// da questa funzione, non provengono dall'input.
		$title_html    = '' !== $title ? sprintf( '<h2 class="logicoo-form-title">%s</h2>', esc_html( $title ) ) : '';
		$subtitle_html = '' !== $subtitle ? sprintf( '<p class="logicoo-form-subtitle">%s</p>', nl2br( esc_html( $subtitle ), false ) ) : '';

		// Separatore leggero dopo titolo/descrizione, emesso solo insieme
		// all'intestazione (il metodo è già uscito sopra se entrambe vuote).
		return '<div class="logicoo-form-header">' . $title_html . $subtitle_html . '</div><hr class="logicoo-form-header-divider">';
	}

	/**
	 * Blocco reCAPTCHA, solo se attivo per questo formulario
	 * e con una site key globale configurata per la versione attiva
	 * (`Settings\SettingsSchema` — la stessa fonte già usata da
	 * `Submission\RecaptchaVerifier` per la secret key, mai esposta qui). La
	 * chiamata remota allo script di Google (`assets/frontend/js/recaptcha.js`)
	 * è dichiarata in `docs/SECURITY.md`.
	 *
	 * - v2: contenitore `.g-recaptcha` — lo script ufficiale di Google
	 *   (caricato da `recaptcha.js` solo se questo markup è presente nella
	 *   pagina) lo rileva e lo renderizza automaticamente.
	 * - v3: invisibile — solo un campo hidden col nome atteso da
	 *   `Submission\SubmissionRequest::FIELD_RECAPTCHA_TOKEN`, popolato da
	 *   `recaptcha.js` immediatamente prima dell'invio.
	 *
	 * @param array<string, mixed> $values Impostazioni del formulario, già sanitizzate.
	 * @return string
	 */
	private function render_recaptcha( array $values ): string {
		if ( '1' !== (string) $values['recaptcha_enabled'] ) {
			return '';
		}

		/** @var SettingsRepository $settings */
		$settings = Plugin::instance()->container()->get( 'settings.repository' );
		$version  = (string) $settings->get( 'logicoo_form_recaptcha_version' );

		if ( 'none' === $version ) {
			return '';
		}

		$site_key = 'v3' === $version
			? (string) $settings->get( 'logicoo_form_recaptcha_v3_site_key' )
			: (string) $settings->get( 'logicoo_form_recaptcha_site_key' );

		if ( '' === $site_key ) {
			return '';
		}

		if ( 'v3' === $version ) {
			return sprintf(
				'<input type="hidden" name="%1$s" value="" data-logicoo-form-recaptcha="v3" data-recaptcha-sitekey="%2$s">',
				esc_attr( SubmissionRequest::FIELD_RECAPTCHA_TOKEN ),
				esc_attr( $site_key )
			);
		}

		// `justify-content`, non `text-align`: il widget renderizzato da Google
		// dentro `.g-recaptcha` è un `<div>` block-level a larghezza fissa (via
		// stile inline), su cui `text-align: center` non ha effetto.
		//
		// Lo stile flex vive su un **div interno**, non su quello con
		// `data-logicoo-form-recaptcha`: `form-core.js` nasconde quest'ultimo
		// con `hidden` sulle pagine non finali, e `hidden` (il `display:none`
		// del foglio di stile del browser) perde contro qualunque `display`
		// inline sullo stesso elemento.
		$justify = 'center' === (string) ( $values['recaptcha_align'] ?? 'left' ) ? 'center' : 'flex-start';

		return sprintf(
			'<div class="logicoo-form-recaptcha" data-logicoo-form-recaptcha="v2"><div style="display:flex;justify-content:%1$s;"><div class="g-recaptcha" data-sitekey="%2$s"></div></div></div>',
			esc_attr( $justify ),
			esc_attr( $site_key )
		);
	}

	/**
	 * Dichiarazioni delle custom property CSS specifiche di **questo**
	 * formulario (colori/testo dei pulsanti, raggio angoli, colore barra di
	 * avanzamento, larghezza dei pulsanti "Invia"/"Avanti") — a differenza
	 * delle impostazioni di stile *globale* (`Frontend\Assets::style_variables()`,
	 * iniettate una sola volta per pagina), queste sono per-formulario: più
	 * formulari diversi nella stessa pagina possono avere colori diversi,
	 * quindi vanno nell'attributo `style` del contenitore di ogni istanza
	 * (vince sulle variabili globali di `.logicoo-form`). Valori già sanitizzati da `Form\FormMetaSchema` (colori sempre
	 * `#rgb`/`#rrggbb`, radius sempre un intero in range) — nessun rischio di
	 * iniezione nel contesto CSS.
	 *
	 * **`submit_full_width`/`next_full_width` (`--lf-submit-width`/`--lf-next-width`)**:
	 * pulsanti "Invia" e "Avanti" a larghezza piena, per formulario.
	 * Quando uno dei due è attivo, il pulsante "Indietro" adiacente diventa
	 * un link sottolineato invece di un pulsante bordato — gestito
	 * interamente da `assets/frontend/js/form-core.js` (`updateWizardUi()`,
	 * legge `data-full-submit`/`data-full-next` emessi qui sotto sul
	 * contenitore `.logicoo-form-nav`), perché dipende da quale dei due
	 * pulsanti è effettivamente visibile nella pagina corrente del wizard —
	 * uno stato che solo il JS conosce, non deducibile lato server.
	 *
	 * @param array<string, mixed> $values Impostazioni del formulario, già sanitizzate.
	 * @return string
	 */
	private static function form_style_declarations( array $values ): string {
		$map = array(
			'next_bg'                  => '--lf-next-bg',
			'next_text_color'          => '--lf-next-text-color',
			'next_bg_hover'            => '--lf-next-bg-hover',
			'next_text_hover'          => '--lf-next-text-hover',
			'prev_bg'                  => '--lf-prev-bg',
			'prev_text_color'          => '--lf-prev-text-color',
			'prev_bg_hover'            => '--lf-prev-bg-hover',
			'prev_text_hover'          => '--lf-prev-text-hover',
			'submit_bg'                => '--lf-submit-bg',
			'submit_text_color'        => '--lf-submit-text-color',
			'submit_bg_hover'          => '--lf-submit-bg-hover',
			'submit_text_hover'        => '--lf-submit-text-hover',
			// Pulsante "Cancella" del campo "Firma digitale": stessi 4 colori per form dei pulsanti sopra.
			'clear_bg'                 => '--lf-clear-bg',
			'clear_text_color'         => '--lf-clear-text-color',
			'clear_bg_hover'           => '--lf-clear-bg-hover',
			'clear_text_hover'         => '--lf-clear-text-hover',
			// Pulsante "Salva e continua più tardi" (SV-XXX): stessi 4 colori per form del pulsante "Cancella".
			'save_continue_bg'         => '--lf-save-continue-bg',
			'save_continue_text_color' => '--lf-save-continue-text-color',
			'save_continue_bg_hover'   => '--lf-save-continue-bg-hover',
			'save_continue_text_hover' => '--lf-save-continue-text-hover',
			'progress_color'           => '--lf-progress-color',
		);

		$declarations = '';

		foreach ( $map as $short_key => $variable ) {
			$declarations .= sprintf( '%s:%s;', $variable, (string) $values[ $short_key ] );
		}

		$declarations .= sprintf( '--lf-button-radius:%dpx;', (int) $values['button_radius'] );
		$declarations .= sprintf( '--lf-submit-width:%s;', '1' === (string) $values['submit_full_width'] ? '100%' : 'auto' );
		$declarations .= sprintf( '--lf-next-width:%s;', '1' === (string) $values['next_full_width'] ? '100%' : 'auto' );

		return $declarations;
	}

	/**
	 * Attributo `data-lf-fields` (JSON) con il solo sottoinsieme di configurazione di ogni campo di
	 * primo livello necessario a `assets/frontend/js/conditions.js` per
	 * rieseguire client-side la stessa valutazione di `Conditions\ConditionEvaluator`
	 * (`id`/`type`/`cond_logic`/`conditions`, più `sub[].id` per `text2col`,
	 * l'unico tipo la cui "lettura del valore corrente" dal DOM richiede di
	 * sapere quali sotto-campi possiede) — **e** a
	 * `assets/frontend/js/calculations.js` per rieseguire client-side la
	 * stessa somma di `Calculation\TotalCalculator` (`source_fields` e
	 * formattazione per i campi `total`, `options` — con il valore numerico,
	 * §11.1 — per i soli campi a scelta effettivamente usati come sorgente da
	 * un campo Totale). Un attributo per istanza di shortcode (non un'unica
	 * variabile globale via `wp_localize_script`), così più formulari nella
	 * stessa pagina non si sovrascrivono a vicenda.
	 *
	 * **Valori numerici delle opzioni (LF-001/§11.1)**: l'HTML del campo a
	 * scelta non espone mai il numero (`value="{label}"`, vedi
	 * `ChoiceOptions`), ma l'anteprima del totale in JavaScript non può
	 * esistere senza conoscerlo. Il compromesso è ridotto al minimo: i valori
	 * si emettono solo se il formulario ha almeno un campo `total`, e solo per
	 * i campi referenziati nel suo `source_fields` (o per ogni campo a scelta
	 * quando un Totale ha `sum_all: true`, perché in quella modalità ogni
	 * campo a scelta è una sorgente). Il totale salvato resta ricalcolato
	 * dal server (§11.2/§11.3): l'anteprima è solo un'anticipazione.
	 *
	 * `total_quantity` ha lo stesso trattamento di `total`
	 * (`source_fields`/`display_mode`/`decimals`/`currency_*`/`sum_all`) ma
	 * non estende `fields_referenced_as_total_source()`: le sue sorgenti sono
	 * campi Quantità, il cui valore è già nel DOM.
	 *
	 * `exclude` (RD-001, rispecchia `exclude_from_data` del campo e di ogni
	 * riga `sub[]` di un `text2col`) dice a `assets/frontend/js/summary.js`
	 * di non mostrare nel riepilogo un campo che non verrà salvato, la
	 * stessa condizione di `Email\PlaceholderReplacer::build_context()`.
	 *
	 * @param array<int, array<string, mixed>> $pages Pagine attive.
	 * @return string
	 */
	private function field_config_attribute( array $pages ): string {
		// esc_attr() protegge l'attributo ma non ricodifica le entità già presenti: senza JSON_HEX_AMP un "&amp;"
		// scritto in un'etichetta arriverebbe al browser come "&". Con i flag JSON_HEX_* nel JSON non resta né "&" né "<".
		return sprintf(
			' data-lf-fields="%s"',
			esc_attr( (string) wp_json_encode( self::client_field_config( $pages ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) )
		);
	}

	/**
	 * Configurazione dei campi letta da `conditions.js` e `calculations.js` (contenuto descritto sopra, in
	 * `field_config_attribute()`). Pubblica perché i vettori condivisi PHP/JS (M-06) partono da qui: il test
	 * PHP la confronta con `tests/fixtures/parity/calculations.client.json`, che il runner JS usa come ingresso.
	 *
	 * @param array<int, array<string, mixed>> $pages      Pagine attive.
	 * @param array<string, true>|null         $source_ids Uso interno (figli di un gruppo): campi con prezzo da portare al client, calcolati sull'intero form.
	 * @return array<int, array<string, mixed>>
	 */
	public static function client_field_config( array $pages, ?array $source_ids = null ): array {
		$flat_fields = array();

		foreach ( array_values( $pages ) as $page_index => $page ) {
			$gate = is_array( $page ) ? FormStructure::page_gate( $page, $page_index ) : null;

			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				if ( is_array( $field ) && '' !== (string) ( $field['id'] ?? '' ) ) {
					// PC-002 — stesso cancello della pagina del server (`ServerValidationPipeline::flatten_fields()`).
					unset( $field['_lf_page'] );

					if ( null !== $gate ) {
						$field['_lf_page'] = $gate;
					}

					$flat_fields[] = $field;
				}
			}
		}

		$source_field_ids  = $source_ids ?? self::fields_referenced_as_total_source( $flat_fields );
		$fields            = array();
		$fields_by_flat_id = array_column( $flat_fields, null, 'id' );

		foreach ( $flat_fields as $field ) {
			$id   = (string) $field['id'];
			$type = (string) ( $field['type'] ?? '' );

			$entry = array(
				'id'         => $id,
				'type'       => $type,
				// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- falso positivo: 'exclude' è una chiave della mappa di configurazione dei campi (array PHP), non un parametro di get_posts().
				'exclude'    => ! empty( $field['exclude_from_data'] ),
				'cond_logic' => 'or' === ( $field['cond_logic'] ?? 'and' ) ? 'or' : 'and',
				'conditions' => array_values(
					array_map(
						static function ( array $condition ): array {
							return array(
								'target' => (string) ( $condition['target'] ?? '' ),
								'type'   => (string) ( $condition['type'] ?? 'any' ),
								'val'    => (string) ( $condition['val'] ?? '' ),
							);
						},
						array_filter( (array) ( $field['conditions'] ?? array() ), 'is_array' )
					)
				),
			);

			if ( isset( $field['_lf_page'] ) ) {
				$entry['_lf_page'] = $field['_lf_page'];
			}

			// UR-C1 — `form-state.js` non fotografa un valore sensibile (bozze, `getState()`). Chiave solo se vera: i form
			// senza campi sensibili hanno la configurazione di sempre.
			if ( SensitiveFields::is_type( $type ) ) {
				$entry['sensitive'] = true;
			}

			// RP — un gruppo porta i suoi figli (configurazione come al primo livello) e i limiti: `repeater-expand.js`
			// ne ricava i campi delle righe presenti nel DOM.
			if ( RepeaterField::TYPE === $type ) {
				$entry['label']      = (string) ( $field['label'] ?? '' );
				$entry['min']        = (int) ( $field['_lf_min'] ?? 1 );
				$entry['max']        = (int) ( $field['_lf_max'] ?? 10 );
				$entry['item_title'] = RepeaterField::item_title( $field );
				$entry['children']   = self::client_field_config( array( array( 'fields' => RepeaterExpander::children( $field ) ) ), $source_field_ids );

				// RP-010 — valore iniziale dei figli, per la regola delle righe vuote nei calcoli (`repeater-expand.js`).
				foreach ( RepeaterExpander::children( $field ) as $index => $child ) {
					$untouched = RepeaterExpander::untouched_value( $child );

					if ( null !== $untouched && isset( $entry['children'][ $index ] ) ) {
						$entry['children'][ $index ]['untouched'] = $untouched;
					}
				}

				// RP-014 — subtotale per riga, con il formato del primo Totale del form.
				if ( RepeaterField::has_subtotal( $field ) ) {
					$entry['subtotal']                   = true;
					$entry['subtotal_quantity_field_id'] = (string) ( $field['subtotal_quantity_field_id'] ?? '' );
					$entry['subtotal_format']            = TotalField::format_config( RepeaterField::subtotal_format_source( $flat_fields ) );
				}
			}

			if ( 'text2col' === $type ) {
				$entry['sub'] = array_values(
					array_map(
						static function ( array $sub ): array {
							return array(
								'id'      => (string) ( $sub['id'] ?? '' ),
								// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- falso positivo: 'exclude' è una chiave della mappa di configurazione dei campi (array PHP), non un parametro di get_posts().
								'exclude' => ! empty( $sub['exclude_from_data'] ),
							);
						},
						array_filter( (array) ( $field['sub'] ?? array() ), 'is_array' )
					)
				);
			}

			if ( in_array( $type, array( 'radio', 'checkbox', 'select' ), true ) && isset( $source_field_ids[ $id ] ) ) {
				$entry['options'] = ChoiceOptions::normalize( (array) ( $field['options'] ?? array() ) );
			}

			/*
			 * QP-001–QP-003/§24.4: un Quantità con prezzo proprio, usato come
			 * sorgente diretto di un Totale, porta al frontend solo la propria
			 * configurazione di prezzo normalizzata (mirror JS in
			 * `calculations.js`) — stessa logica di riferimento e stesso
			 * compromesso di riservatezza già descritti sopra per `options`.
			 */
			if ( 'quantity' === $type ) {
				$pricing = QuantityField::pricing_config( $field );

				if ( null !== $pricing ) {
					// Sempre emesso: il client deve sapere che un Quantità con prezzo proprio non è mai un moltiplicatore (QP-004), anche se non è sorgente di un Totale.
					$entry['own_priced'] = true;
					$entry['required']   = ! empty( $field['required'] );

					if ( isset( $source_field_ids[ $id ] ) ) {
						$entry['pricing'] = $pricing;
					}
				}
			}

			/*
			 * SC-004/§15.5: `form-core.js::updateTierOverflowValidity()` nomina
			 * il campo Quantità collegato nel messaggio di blocco lato client
			 * (`tierOverflowBlocked`, token `{field}`). L'etichetta è già visibile
			 * nel markup del campo: nessun dato nascosto.
			 */
			if ( 'quantity' === $type ) {
				$entry['label'] = (string) ( $field['label'] ?? '' );
			}

			/*
			 * `assets/frontend/js/date-field.js` replica `RealDateRule`/
			 * `DateLimitRule` (`setCustomValidity()`) così che
			 * `validation.js::validateScope()`, invocata anche al cambio pagina,
			 * segnali una data non valida sulla pagina del campo invece che solo
			 * all'invio finale.
			 */
			if ( 'datemanual' === $type ) {
				$entry['label']              = (string) ( $field['label'] ?? '' );
				$entry['date_format']        = DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) );
				$entry['date_check_valid']   = self::date_check_valid_enabled( $field );
				$entry['date_limit_enabled'] = self::date_limit_enabled( $field );
				$entry['date_limit_type']    = 'before' === ( $field['date_limit_type'] ?? 'after' ) ? 'before' : 'after';
				$entry['date_limit_value']   = (string) ( $field['date_limit_value'] ?? '' );

				// BK-002: regole del calendario per `date-calendar.js`; in questa modalità sostituiscono il limite di data.
				if ( DateCalendarRules::is_calendar( $field ) ) {
					$entry['date_input']         = 'calendar';
					$entry['calendar']           = DateCalendarRules::config( $field );
					$entry['date_limit_enabled'] = false;
				}

				// BK-009: il calendario chiede al server i giorni esauriti (mai stampati nella pagina).
				if ( Availability::date_has_places( $fields_by_flat_id, $id ) ) {
					$entry['availability'] = true;
				}
			}

			// BK-024: un campo a scelta con posti chiede i posti rimasti (`places.js`); solo le impostazioni di
			// visualizzazione e i campi collegati, mai capienze o posti presi.
			$places = PlaceSettings::read( $field );

			if ( $places['enabled'] ) {
				$entry['places'] = array(
					'date_field'     => $places['date_field'],
					'quantity_field' => $places['quantity_field'],
					'show'           => $places['show'],
					'show_below'     => $places['show_below'],
				);
			}

			if ( 'total' === $type ) {
				$entry['source_fields']     = array_values(
					array_map(
						static function ( $row ): array {
							$row = is_array( $row ) ? $row : array();

							return array(
								'field_id'          => (string) ( $row['field_id'] ?? '' ),
								'quantity_field_id' => (string) ( $row['quantity_field_id'] ?? '' ),
							);
						},
						(array) ( $field['source_fields'] ?? array() )
					)
				);
				$entry['display_mode']      = (string) ( $field['display_mode'] ?? 'number' );
				$entry['decimals']          = (int) ( $field['decimals'] ?? 0 );
				$entry['currency_symbol']   = (string) ( $field['currency_symbol'] ?? '' );
				$entry['currency_position'] = (string) ( $field['currency_position'] ?? 'before' );
				$entry['sum_all']           = ! empty( $field['sum_all'] );
			}

			if ( 'total_quantity' === $type ) {
				$entry['source_fields']     = array_values(
					array_map(
						static function ( $row ): array {
							$row = is_array( $row ) ? $row : array();

							return array( 'field_id' => (string) ( $row['field_id'] ?? '' ) );
						},
						(array) ( $field['source_fields'] ?? array() )
					)
				);
				$entry['display_mode']      = (string) ( $field['display_mode'] ?? 'number' );
				$entry['decimals']          = (int) ( $field['decimals'] ?? 0 );
				$entry['currency_symbol']   = (string) ( $field['currency_symbol'] ?? '' );
				$entry['currency_position'] = (string) ( $field['currency_position'] ?? 'before' );
				$entry['sum_all']           = ! empty( $field['sum_all'] );
			}

			$fields[] = $entry;
		}

		return $fields;
	}

	/**
	 * Stessa identica logica di `Validation\Rules\RealDateRule::should_check_real_date()`
	 * (privata lì, non riusabile direttamente) — duplicata qui apposta:
	 * `render_field_config()` deve dire a `date-field.js` se applicare il
	 * controllo "data di calendario reale" lato client, con lo stesso
	 * risultato che la validazione server-side calcolerebbe per lo stesso
	 * campo.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return bool
	 */
	private static function date_check_valid_enabled( array $field ): bool {
		if ( ! array_key_exists( 'date_check_valid', $field ) ) {
			return true;
		}

		$value = $field['date_check_valid'];

		return true === $value || 'true' === $value;
	}

	/**
	 * Stessa identica logica di `Validation\Rules\DateLimitRule::is_limit_enabled()`
	 * (privata lì, non riusabile direttamente) — vedi il docblock di
	 * `date_check_valid_enabled()` sopra per il motivo della duplicazione.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return bool
	 */
	private static function date_limit_enabled( array $field ): bool {
		if ( empty( $field['date_limit_enabled'] ) || 'false' === $field['date_limit_enabled'] ) {
			return false;
		}

		return '' !== (string) ( $field['date_limit_value'] ?? '' );
	}

	/**
	 * Id dei campi a scelta effettivamente referenziati come `field_id` nel
	 * `source_fields` di almeno un campo Totale del formulario — unico
	 * criterio per cui `render_field_config()` include il loro `options` con
	 * il valore numerico (vedi nota sopra su LF-001/LF-005).
	 *
	 * @param array<int, array<string, mixed>> $flat_fields Tutti i campi di primo livello, non annidati.
	 * @return array<string, true> Insieme (id => true) per lookup O(1).
	 */
	private static function fields_referenced_as_total_source( array $flat_fields ): array {
		$ids     = array();
		$sum_all = false;

		foreach ( $flat_fields as $field ) {
			if ( 'total' !== ( $field['type'] ?? '' ) ) {
				continue;
			}

			if ( ! empty( $field['sum_all'] ) ) {
				$sum_all = true;
			}

			foreach ( (array) ( $field['source_fields'] ?? array() ) as $row ) {
				$field_id = is_array( $row ) ? (string) ( $row['field_id'] ?? '' ) : '';

				if ( '' !== $field_id ) {
					$ids[ $field_id ] = true;
				}
			}
		}

		foreach ( $flat_fields as $field ) {
			// RP-013/RP-014 — `sum_all` vede anche i campi a scelta delle righe; il subtotale di un gruppo tutti i suoi campi con prezzo.
			$subtotal = RepeaterField::TYPE === ( $field['type'] ?? '' ) && RepeaterField::has_subtotal( $field );
			$fields   = RepeaterField::TYPE === ( $field['type'] ?? '' ) ? RepeaterExpander::children( $field ) : array( $field );

			foreach ( $fields as $candidate ) {
				$type = (string) ( $candidate['type'] ?? '' );

				if ( ( ( $sum_all || $subtotal ) && in_array( $type, array( 'radio', 'checkbox', 'select' ), true ) ) || ( $subtotal && 'quantity' === $type ) ) {
					$ids[ (string) ( $candidate['id'] ?? '' ) ] = true;
				}
			}
		}

		return $ids;
	}

	/**
	 * Banner di esito post-submit (fallback POST classico) —
	 * la controparte AJAX usa invece `.logicoo-form-ajax-notice`, popolata
	 * via JS (`form-core.js`), mai questo metodo. Il messaggio di successo
	 * usa il testo personalizzato del formulario (`after_message`)
	 * se configurato, altrimenti il messaggio generico i18n.
	 *
	 * L'esito arriva da `Submission\ClassicOutcomeStore` (B-08), mai dai parametri dell'URL. In caso di errore,
	 * sotto il messaggio l'elenco degli errori (M-17): ogni errore di un campo compare anche accanto al campo.
	 *
	 * @param array<string, mixed>      $values  Impostazioni del formulario, già sanitizzate.
	 * @param array<string, mixed>|null $outcome    Esito letto da `ClassicOutcomeStore::take()`, `null` se assente.
	 * @param string                    $pages_html Campi già resi (VE-004: link solo verso messaggi presenti).
	 * @param string                    $instance   Identificativo dell'istanza del form nella pagina.
	 * @return string
	 */
	private function render_notice( array $values, ?array $outcome, string $pages_html = '', string $instance = '' ): string {
		if ( null === $outcome ) {
			return '';
		}

		if ( $outcome['success'] ) {
			$reference = (string) $outcome['reference'];

			$reference_html = '' !== $reference
				? sprintf( '<p class="logicoo-form-notice-reference">%1$s %2$s</p>', esc_html__( 'Reference number:', 'logicoo-form' ), esc_html( $reference ) )
				: '';

			// QC-006 — messaggio dell'esito calcolato all'invio; un esito salvato prima della 1.4.0 non lo porta.
			$custom_message = trim( $outcome['message'] ?? (string) $values['after_message'] );
			$message_html   = '' !== $custom_message
				? wp_kses_post( $custom_message )
				: esc_html__( 'Thank you, your message has been sent successfully.', 'logicoo-form' );

			// BK-043 — link firmato "Add to calendar", solo per chi ha appena inviato.
			$calendar      = (string) ( $outcome['calendar'] ?? '' );
			$calendar_html = '' !== $calendar
				? sprintf( '<p class="logicoo-form-notice-calendar"><a href="%1$s" download>%2$s</a></p>', esc_url( $calendar ), esc_html__( 'Add to calendar', 'logicoo-form' ) )
				: '';

			return sprintf(
				'<div class="logicoo-form-notice logicoo-form-notice--success" role="status">%1$s%2$s%3$s</div>',
				$message_html,
				$reference_html,
				$calendar_html
			);
		}

		// RP-009 — "Aggiungi"/"Rimuovi" senza JavaScript: il form torna senza errori e senza avviso.
		if ( array() === $outcome['errors'] ) {
			return '';
		}

		$items   = '';
		$anchors = self::error_anchors( (array) ( $outcome['field_errors'] ?? array() ), $pages_html, $instance );

		foreach ( $outcome['errors'] as $error ) {
			$error  = (string) $error;
			$target = self::take_anchor( $anchors, $error );

			$items .= null !== $target
				? '<li><a href="#' . esc_attr( $target ) . '">' . esc_html( $error ) . '</a></li>'
				: '<li>' . esc_html( $error ) . '</li>';
		}

		return sprintf(
			'<div class="logicoo-form-notice logicoo-form-notice--error" role="alert"><p>%1$s</p>%2$s</div>',
			esc_html__( 'Unable to submit the form. Please check your details and try again.', 'logicoo-form' ),
			'' !== $items ? '<ul class="logicoo-form-notice-errors">' . $items . '</ul>' : ''
		);
	}

	/**
	 * VE-004 — messaggi per campo dell'esito con l'id del loro paragrafo sotto il campo, nell'ordine di
	 * `field_errors`, solo se quel paragrafo è davvero nella pagina (stessa convenzione di
	 * `AbstractField::field_input_id()`; un tipo di un addon con markup proprio resta senza link). Il link porta al
	 * messaggio sotto il campo; con JavaScript il fuoco va al controllo (`form-core.js`).
	 *
	 * @param array<string, mixed> $field_errors Errori per id di campo.
	 * @param string               $pages_html   Campi già resi.
	 * @param string               $instance     Identificativo dell'istanza del form nella pagina.
	 * @return array<int, array{id: string, message: string}>
	 */
	private static function error_anchors( array $field_errors, string $pages_html, string $instance ): array {
		$anchors = array();

		foreach ( $field_errors as $field_id => $messages ) {
			$id = 'logicoo-form-field-' . sanitize_html_class( (string) $field_id ) . ( '' !== $instance ? '-' . sanitize_html_class( $instance ) : '' ) . '-error';

			if ( false === strpos( $pages_html, 'id="' . $id . '"' ) ) {
				continue;
			}

			foreach ( (array) $messages as $message ) {
				$anchors[] = array(
					'id'      => $id,
					'message' => (string) $message,
				);
			}
		}

		return $anchors;
	}

	/**
	 * Primo messaggio per campo non ancora usato che corrisponde a una voce dell'elenco: uguale, o in coda alla voce
	 * (figlio di una riga: "titolo della riga: messaggio", `ServerValidationPipeline::row_list_item()`).
	 *
	 * @param array<int, array{id: string, message: string}> $anchors Messaggi rimasti (modificato).
	 * @param string                                         $error   Voce dell'elenco.
	 * @return string|null Id del paragrafo, `null` se nessuno.
	 */
	private static function take_anchor( array &$anchors, string $error ): ?string {
		foreach ( $anchors as $index => $anchor ) {
			$message = $anchor['message'];

			if ( '' !== $message && ( $error === $message || substr( $error, -strlen( $message ) ) === $message ) ) {
				unset( $anchors[ $index ] );

				return $anchor['id'];
			}
		}

		return null;
	}

	/**
	 * Avviso informativo per un link di ripresa presente ma non risolvibile
	 * (assente, scaduto, o di un altro formulario) — SV-006: **mai** un
	 * errore fatale, il form resta comunque completamente funzionante sotto
	 * l'avviso, esattamente come se nessun token fosse mai stato presente.
	 * Nessun avviso se nessun token era presente nell'URL (`ResumeResolution::
	 * none()`) o se il token è risolto correttamente (il prefill silenzioso è
	 * di per sé la conferma, nessun banner ridondante).
	 *
	 * @param ResumeResolution|null $resume Esito della risoluzione (`null` = funzionalità non coinvolta).
	 * @return string
	 */
	private function render_resume_notice( ?ResumeResolution $resume ): string {
		if ( null === $resume || ! $resume->is_invalid_link() ) {
			return '';
		}

		return sprintf(
			'<div class="logicoo-form-notice logicoo-form-notice--warning" role="status">%s</div>',
			esc_html__( 'The link to continue filling in the form is no longer valid or has expired. You can still fill in the form from here.', 'logicoo-form' )
		);
	}

	/**
	 * Attributo `data-lf-resume` (JSON) con i valori salvati per il prefill lato
	 * client (SV-005, `docs/ARCHITECTURE.md` §19.7 punto 2), letto da
	 * `save-continue.js` — stesso principio di sicurezza di
	 * `field_config_attribute()` (`wp_json_encode()` con gli stessi flag
	 * `JSON_HEX_*`, mai `innerHTML` sul risultato).
	 *
	 * @param ResumeResolution|null $resume Esito della risoluzione (`null` = funzionalità non coinvolta).
	 * @return string
	 */
	private function resume_config_attribute( ?ResumeResolution $resume ): string {
		if ( null === $resume || ! $resume->is_valid() ) {
			return '';
		}

		return sprintf(
			' data-lf-resume="%s"',
			esc_attr(
				(string) wp_json_encode(
					array(
						'entryData' => $resume->entry_data(),
						'pageIndex' => $resume->page_index(),
					),
					JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
				)
			)
		);
	}

	/**
	 * Attributo `lang` del contenitore, solo dentro un `Locale::run_in()` (form reso in un'altra lingua): altrimenti la
	 * lingua è quella della pagina e il markup resta invariato.
	 *
	 * @return string
	 */
	private static function lang_attribute(): string {
		$locale = \LogicooForm\I18n\Locale::composing();

		return '' === $locale ? '' : sprintf( ' lang="%s"', esc_attr( str_replace( '_', '-', $locale ) ) );
	}

	/**
	 * Campi hidden del contratto fissato da `Submission\SubmissionRequest`.
	 *
	 * @param int $form_id ID del formulario.
	 * @return string
	 */
	private function render_hidden_fields( int $form_id ): string {
		return sprintf(
			'<input type="hidden" name="%1$s" value="%2$d"><input type="hidden" name="%3$s" value="%4$s"><input type="hidden" name="%5$s" value="1">',
			esc_attr( SubmissionRequest::FIELD_FORM_ID ),
			$form_id,
			esc_attr( SubmissionRequest::FIELD_NONCE ),
			esc_attr( wp_create_nonce( Nonces::submission( $form_id ) ) ),
			esc_attr( ClassicSubmissionHandler::SUBMIT_MARKER )
		);
	}

	/**
	 * URL di ritorno (docs/ARCHITECTURE.md §26.6) e, se il form è stato
	 * riaperto da un link di ripresa valido, il suo token (M-21): all'invio
	 * riuscito la bozza si cancella, e `save-continue.js` può togliere il
	 * token dalla barra degli indirizzi.
	 *
	 * @param ResumeResolution|null $resume Esito della risoluzione di un eventuale link di ripresa.
	 * @return string
	 */
	private function render_return_fields( ?ResumeResolution $resume ): string {
		$html = sprintf(
			'<input type="hidden" name="%1$s" value="%2$s">',
			esc_attr( SafeRedirect::FIELD_RETURN ),
			esc_url( SafeRedirect::current_page_url() )
		);

		if ( null !== $resume && $resume->is_valid() && '' !== $resume->token() ) {
			$html .= sprintf(
				'<input type="hidden" name="%1$s" value="%2$s">',
				esc_attr( SubmissionRequest::FIELD_RESUME_TOKEN ),
				esc_attr( $resume->token() )
			);
		}

		return $html;
	}

	/**
	 * Nonce dedicato per l'azione di salvataggio di una bozza (SV-XXX, "Salva
	 * e Continua", `SaveContinue\SaveProgressHandler`) — emesso solo se
	 * `save_continue_enabled` è attivo per questo formulario, mai per ogni
	 * formulario indiscriminatamente (`docs/ARCHITECTURE.md` §19.4): un
	 * form senza questa opzione non deve esporre un endpoint di salvataggio
	 * che nessun pulsante frontend userà mai. Distinto dal nonce di
	 * submission (`render_hidden_fields()`) anche se emesso nello stesso
	 * markup: due azioni diverse, due nonce indipendenti.
	 *
	 * @param int                  $form_id ID del formulario.
	 * @param array<string, mixed> $values  Impostazioni del formulario, già sanitizzate.
	 * @return string
	 */
	private function render_save_continue_nonce_field( int $form_id, array $values ): string {
		if ( '1' !== (string) $values['save_continue_enabled'] ) {
			return '';
		}

		return sprintf(
			'<input type="hidden" name="%1$s" value="%2$s">',
			esc_attr( SaveProgressHandler::FIELD_NONCE ),
			esc_attr( wp_create_nonce( Nonces::save_progress( $form_id ) ) )
		);
	}

	/**
	 * @param array<string, mixed>      $page     Pagina (`title`/`fields`).
	 * @param int                       $index    Indice di pagina (0-based), usato dal JS per il wizard a step.
	 * @param string                    $instance Identificativo univoco di questa istanza di formulario nella pagina (vedi `$render_count`).
	 * @param array<string, mixed>|null $outcome Esito di un invio senza JavaScript (valori ed errori per campo), `null` se assente.
	 * @return string
	 */
	private function render_page( array $page, int $index, string $instance, ?array $outcome = null ): string {
		$title      = (string) ( $page['title'] ?? '' );
		$title_html = '' !== $title
			? sprintf( '<h2 class="logicoo-form-page-title">%s</h2>', esc_html( $title ) )
			: '';

		$fields_html = '';

		foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
			if ( is_array( $field ) ) {
				$fields_html .= $this->render_field( $field, $instance, $outcome );
			}
		}

		// PC-004 — la navigazione legge le condizioni della pagina da qui (anche per una pagina senza campi).
		$gate      = FormStructure::page_gate( $page, $index );
		$gate_attr = null !== $gate
			? sprintf( ' data-lf-page-conditions="%s"', esc_attr( (string) wp_json_encode( $gate, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) ) )
			: '';

		return sprintf(
			'<section class="logicoo-form-page" data-logicoo-form-page="%1$d"%4$s>%2$s<div class="logicoo-form-fields">%3$s</div></section>',
			$index,
			$title_html,
			$fields_html,
			$gate_attr
		);
	}

	/**
	 * @param array<string, mixed>      $field    Configurazione del campo.
	 * @param string                    $instance Identificativo univoco di questa istanza di formulario nella pagina (vedi `$render_count`).
	 * @param array<string, mixed>|null $outcome Esito di un invio senza JavaScript, `null` se assente.
	 * @param array<string, mixed>      $initial Per un figlio di un gruppo: `group`, `row`, `value` già pulito (WD-C4), oppure `template` per la riga modello.
	 * @return string
	 */
	private function render_field( array $field, string $instance, ?array $outcome = null, array $initial = array() ): string {
		$field_type = FieldTypeRegistry::get( (string) ( $field['type'] ?? '' ) );

		if ( $field_type instanceof RepeaterField ) {
			return $this->render_group( $field_type, $field, $instance, $outcome );
		}

		// UT-003 — qui arrivano solo i campi con una condizione (con un campo sempre visibile lo shortcode mostra già
		// l'avviso al posto del form): l'avviso compare e scompare con la condizione, come avrebbe fatto il campo.
		if ( null === $field_type ) {
			return UnavailableNotice::field( $field );
		}

		// Non tocca $field['id'] (usato per name/data-attribute/submission — deve restare
		// la stessa identità logica del campo indipendentemente da quante volte il
		// formulario compare nella pagina): solo un dato aggiuntivo che
		// `AbstractField::field_input_id()` legge per rendere univoco l'id HTML del
		// controllo (`$render_count`, vedi sopra).
		$field['_dom_instance'] = $instance;

		// M-17 — dopo un errore senza JavaScript: valore inviato (`$context['value']`, già letto dai tipi) ed
		// errori del campo (`_errors`, dato di solo rendering come `_dom_instance`, mostrato da
		// `AbstractField::render_wrapper()`).
		$field_id = (string) ( $field['id'] ?? '' );
		$context  = array();

		if ( null !== $outcome && ! $outcome['success'] ) {
			if ( array_key_exists( $field_id, $outcome['values'] ) ) {
				$context['value'] = $outcome['values'][ $field_id ];
			}

			$field['_errors'] = array_map( 'strval', (array) ( $outcome['field_errors'][ $field_id ] ?? array() ) );
		} elseif ( ! $this->resuming && empty( $initial['template'] ) ) {
			// WD-C1 — la bozza riscrive i valori dal browser: qui non deve restare nulla che la bozza non copre.
			$value = $initial['value'] ?? $this->edited_value( $field, $initial ) ?? InitialValues::field(
				$field,
				$this->form_id,
				array(
					'field_id' => (string) ( $initial['child'] ?? $field_id ),
					'group'    => (string) ( $initial['group'] ?? '' ),
					'row'      => $initial['row'] ?? null,
				)
			);

			if ( null !== $value ) {
				$context['value'] = $value;
			}
		}

		// VE — catalogo dei messaggi nella colonna; per i figli di un gruppo è nel gruppo, fuori dalla riga modello
		// (`render_group()`): il contenuto di un `<template>` non è nel documento e i traduttori non lo vedono.
		$in_group = '' !== (string) ( $initial['group'] ?? '' ) || ! empty( $initial['template'] );

		return sprintf(
			'<div class="logicoo-form-field-col %1$s" data-logicoo-form-field="%2$s"%4$s>%3$s</div>',
			esc_attr( self::col_width_class( $field ) ),
			esc_attr( (string) ( $field['id'] ?? '' ) ),
			$field_type->render( $field, $context ) . ( $in_group ? '' : self::error_texts( $field, $field_type ) ),
			/**
			 * Attributi `data-*` di un addon sul contenitore di un campo (QC-009).
			 *
			 * @since 1.4.0
			 *
			 * @param array<string, scalar> $attributes `data-nome => valore` (vuoto).
			 * @param array<string, mixed>  $field      Campo.
			 * @param int                   $form_id    Id del form.
			 */
			AddonMarkup::attributes( apply_filters( 'logicoo_form_field_attributes', array(), $field, $this->form_id ) )
		);
	}

	/**
	 * UR-C7 — valore salvato di un campo di primo livello nella stampa di una modifica (mai file e firme, che restano
	 * sul server finché non se ne carica uno nuovo).
	 *
	 * @param array<string, mixed> $field   Campo.
	 * @param array<string, mixed> $initial Dati della precompilazione.
	 * @return mixed `null` se nessun valore.
	 */
	private function edited_value( array $field, array $initial ) {
		$field_id = (string) ( $field['id'] ?? '' );

		if ( null === $this->edit_values || '' !== (string) ( $initial['group'] ?? '' ) || ! array_key_exists( $field_id, $this->edit_values ) || in_array( (string) ( $field['type'] ?? '' ), array( 'file', 'signature' ), true ) ) {
			return null;
		}

		return InitialValues::from_stored( $this->edit_values[ $field_id ], $field );
	}

	/**
	 * Un figlio di un gruppo, con l'id della riga.
	 *
	 * @param array<string, mixed>      $child    Configurazione virtuale del figlio (`C__r{k}`).
	 * @param string                    $instance Identificativo dell'istanza del form nella pagina.
	 * @param array<string, mixed>|null $outcome  Esito di un invio senza JavaScript, `null` se assente.
	 * @param array<string, mixed>      $initial  Dati della precompilazione (`render_field()`).
	 * @return string
	 */
	private function render_child( array $child, string $instance, ?array $outcome = null, array $initial = array() ): string {
		// RP-019 — un tipo registrato che non si può usare in un gruppo mostra l'avviso di UT-003 al suo posto; l'invio
		// si rifiuta in `SubmissionController` (`UnregisteredFields::in()`).
		if ( null !== FieldTypeRegistry::get( (string) ( $child['type'] ?? '' ) ) && ! UnregisteredFields::usable( $child, true ) ) {
			return UnavailableNotice::field( $child );
		}

		return $this->render_field( $child, $instance, $outcome, $initial );
	}

	/**
	 * Gruppo ripetibile (`ARCHITECTURE.md` §31.4): righe iniziali (il minimo, oppure quelle ripresentate dopo un invio
	 * senza JavaScript) e riga modello; ogni figlio si rende come un campo normale con l'id della riga (`C__r{k}`),
	 * quindi valori ed errori ripresentati arrivano da soli.
	 *
	 * @param RepeaterField             $field_type Tipo del gruppo.
	 * @param array<string, mixed>      $field      Configurazione del gruppo (con `_lf_min`/`_lf_max`).
	 * @param string                    $instance   Identificativo dell'istanza del form nella pagina.
	 * @param array<string, mixed>|null $outcome    Esito di un invio senza JavaScript, `null` se assente.
	 * @return string
	 */
	private function render_group( RepeaterField $field_type, array $field, string $instance, ?array $outcome ): string {
		$group_id = (string) ( $field['id'] ?? '' );
		$children = RepeaterExpander::children( $field );
		$min      = (int) ( $field['_lf_min'] ?? 1 );
		$keys     = $min > 0 ? range( 0, $min - 1 ) : array();
		$values   = array();

		$initial_rows = null;

		if ( null !== $outcome && ! $outcome['success'] ) {
			$values = (array) $outcome['values'];

			if ( isset( $values[ $group_id ] ) && is_array( $values[ $group_id ] ) ) {
				$keys = RepeaterExpander::parse_row_keys( implode( ',', array_map( 'strval', $values[ $group_id ] ) ) );
			}
		} elseif ( ! $this->resuming ) {
			$initial_rows = null !== $this->edit_values && isset( $this->edit_values[ $group_id ] )
				? InitialValues::clean_rows( $field, $children, $this->edit_values[ $group_id ] )
				: InitialValues::rows( $field, $children, $this->form_id );

			if ( null !== $initial_rows ) {
				$keys = array_keys( $initial_rows );
			}
		}

		$rows     = array();
		$position = 0;

		foreach ( $keys as $key ) {
			++$position;
			$html       = '';
			$row_values = array();

			foreach ( $children as $child ) {
				$child_id = (string) $child['id'];
				$virtual  = RepeaterExpander::virtual_child( $child, $key );
				$initial  = array(
					'child' => $child_id,
					'group' => $group_id,
					'row'   => $key,
				);

				if ( isset( $initial_rows[ $key ][ $child_id ] ) ) {
					$initial['value'] = $initial_rows[ $key ][ $child_id ];
				}

				$html .= $this->render_child( $virtual, $instance, $outcome, $initial );

				$row_values[ $child_id ] = $values[ $virtual['id'] ] ?? ( $initial['value'] ?? '' );
			}

			$rows[] = array(
				'key'   => $key,
				'title' => RepeaterExpander::row_label( $field, $children, $row_values, $position ),
				'html'  => $html,
			);
		}

		$template = '';

		foreach ( $children as $child ) {
			$template .= $this->render_child( RepeaterExpander::virtual_child( $child, RepeaterExpander::TEMPLATE_KEY ), $instance, null, array( 'template' => true ) );
		}

		$field['_dom_instance'] = $instance;

		if ( null !== $outcome && ! $outcome['success'] ) {
			$field['_errors'] = array_map( 'strval', (array) ( $outcome['field_errors'][ $group_id ] ?? array() ) );
		}

		$texts = self::error_texts( $field, $field_type );

		foreach ( $children as $child ) {
			$child_type = FieldTypeRegistry::get( (string) ( $child['type'] ?? '' ) );

			if ( null !== $child_type && UnregisteredFields::usable( $child, true ) ) {
				$texts .= self::error_texts( $child, $child_type, (string) $child['id'] );
			}
		}

		return sprintf(
			'<div class="logicoo-form-field-col logicoo-form-field-col--full" data-logicoo-form-field="%1$s">%2$s</div>',
			esc_attr( $group_id ),
			$field_type->render(
				$field,
				array(
					'rows'     => $rows,
					'template' => $template,
				)
			) . $texts
		);
	}

	/**
	 * VE — catalogo nascosto dei messaggi di un campo (`ErrorTexts`); nessuno per i tipi senza un valore da inserire.
	 *
	 * @param array<string, mixed> $field      Configurazione del campo (per un figlio: quella del sotto-campo).
	 * @param FieldTypeInterface   $field_type Tipo del campo.
	 * @param string               $owner      Id del sotto-campo per il catalogo dei figli di un gruppo.
	 * @return string
	 */
	private static function error_texts( array $field, FieldTypeInterface $field_type, string $owner = '' ): string {
		if ( in_array( $field_type->type(), array( 'section', 'html', 'hidden', 'total', 'total_quantity' ), true ) ) {
			return '';
		}

		return ErrorTexts::to_html( ErrorTexts::for_field( $field, $field_type ), $owner );
	}

	/**
	 * Gruppi pronti per il rendering: tolti se la funzione `repeater` del form è spenta (RP-001), con il minimo e il
	 * massimo effettivi (`_lf_min`/`_lf_max`, tetto del plugin, RP-005).
	 *
	 * @param int                              $form_id Id del form.
	 * @param array<int, array<string, mixed>> $pages   Pagine attive.
	 * @return array<int, array<string, mixed>>
	 */
	private static function prepare_groups( int $form_id, array $pages ): array {
		if ( ! self::has_groups( $pages ) ) {
			return $pages;
		}

		$enabled = FormFeatures::is_enabled( $form_id, RepeaterField::TYPE );

		/** @var SettingsRepository $settings */
		$settings = Plugin::instance()->container()->get( 'settings.repository' );
		$ceiling  = RepeaterField::ceiling( $settings->get( 'logicoo_form_repeater_ceiling' ) );

		foreach ( $pages as $page_index => $page ) {
			$fields = array();

			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				if ( is_array( $field ) && RepeaterField::TYPE === ( $field['type'] ?? '' ) ) {
					if ( ! $enabled ) {
						continue;
					}

					list( $field['_lf_min'], $field['_lf_max'] ) = RepeaterField::bounds( $field, $ceiling );
				}

				$fields[] = $field;
			}

			$pages[ $page_index ]['fields'] = $fields;
		}

		return $pages;
	}

	/**
	 * @param array<int, array<string, mixed>> $pages Pagine attive.
	 * @return bool
	 */
	private static function has_groups( array $pages ): bool {
		foreach ( $pages as $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				if ( is_array( $field ) && RepeaterField::TYPE === ( $field['type'] ?? '' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	private static function col_width_class( array $field ): string {
		// WD-C2 — nessuno spazio nella griglia per un campo Nascosto.
		if ( 'hidden' === ( $field['type'] ?? '' ) ) {
			return 'logicoo-form-field-col--hidden';
		}

		$map = array(
			'1/1' => 'logicoo-form-field-col--full',
			'1/2' => 'logicoo-form-field-col--half',
			'1/3' => 'logicoo-form-field-col--third',
		);

		$width = (string) ( $field['col_width'] ?? '1/1' );

		return $map[ $width ] ?? $map['1/1'];
	}
}
