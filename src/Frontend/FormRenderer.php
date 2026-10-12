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
use LogicooForm\Fields\FieldTypeRegistry;
use LogicooForm\Fields\QuantityField;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Plugin;
use LogicooForm\SaveContinue\ResumeResolution;
use LogicooForm\SaveContinue\SaveProgressHandler;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Submission\ClassicOutcomeStore;
use LogicooForm\Submission\ClassicSubmissionHandler;
use LogicooForm\Submission\SafeRedirect;
use LogicooForm\Submission\SubmissionRequest;
use LogicooForm\Support\Nonces;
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
	 * @param int                              $form_id ID del formulario.
	 * @param array<int, array<string, mixed>> $pages   Pagine attive (`Form\FormRepository::get_active_pages()`).
	 * @param ResumeResolution|null            $resume  Esito della risoluzione di un eventuale link di ripresa (SV-XXX, `null` = nessuna funzionalità Salva e Continua coinvolta in questo rendering).
	 * @return string
	 */
	public function render( int $form_id, array $pages, ?ResumeResolution $resume = null ): string {
		$instance = $form_id . '-' . ( ++self::$render_count );

		/** @var FormSettingsRepository $form_settings */
		$form_settings = Plugin::instance()->container()->get( 'form.settings_repository' );
		$values        = $form_settings->get_all( $form_id );

		// B-08, M-17 — l'esito di un invio senza JavaScript arriva dal server (token monouso), non dall'URL.
		$outcome = ClassicOutcomeStore::take( $form_id );
		$sent    = null !== $outcome && $outcome['success'];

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
			. $this->resume_config_attribute( $resume );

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

		$html .= $this->render_notice( $values, $outcome );
		$html .= $this->render_resume_notice( $resume );
		// L'esito AJAX (`.logicoo-form-ajax-notice`, popolato da
		// `form-core.js`) sta fuori da `.logicoo-form-form`: l'`opacity`
		// applicata al form inviato (`.logicoo-form--sent .logicoo-form-form`)
		// non si può annullare su un discendente, e dentro il form il messaggio
		// di successo apparirebbe sbiadito.
		$html .= '<div class="logicoo-form-ajax-notice" role="alert" aria-live="assertive" data-logicoo-form-ajax-notice hidden></div>';

		// M-18 — dopo un invio riuscito senza JavaScript il form resta visibile ma non è più operabile, né da
		// tastiera né per le tecnologie assistive (`form-core.js` fa lo stesso dopo un invio AJAX).
		$html .= sprintf(
			'<form class="logicoo-form-form" method="post" enctype="multipart/form-data" action="%1$s" novalidate%2$s>',
			esc_url( $action ),
			$sent ? ' inert' : ''
		);

		$html .= $this->render_hidden_fields( $form_id );
		$html .= $this->render_return_fields( $resume );
		$html .= $this->render_save_continue_nonce_field( $form_id, $values );
		$html .= $this->render_header( $values );
		$html .= '<div class="logicoo-form-progress" data-logicoo-form-progress hidden><div class="logicoo-form-progress-bar" data-logicoo-form-progress-bar></div><p class="logicoo-form-progress-text" data-logicoo-form-progress-text></p></div>';
		$html .= '<div class="logicoo-form-pages">' . $pages_html . '</div>';
		$html .= $this->render_recaptcha( $values );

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
	 * @param array<int, array<string, mixed>> $pages Pagine attive.
	 * @return array<int, array<string, mixed>>
	 */
	public static function client_field_config( array $pages ): array {
		$flat_fields = array();

		foreach ( $pages as $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				if ( is_array( $field ) && '' !== (string) ( $field['id'] ?? '' ) ) {
					$flat_fields[] = $field;
				}
			}
		}

		$source_field_ids = self::fields_referenced_as_total_source( $flat_fields );
		$fields           = array();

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

		if ( $sum_all ) {
			foreach ( $flat_fields as $field ) {
				if ( in_array( $field['type'] ?? '', array( 'radio', 'checkbox', 'select' ), true ) ) {
					$ids[ (string) ( $field['id'] ?? '' ) ] = true;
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
	 * @param array<string, mixed>|null $outcome Esito letto da `ClassicOutcomeStore::take()`, `null` se assente.
	 * @return string
	 */
	private function render_notice( array $values, ?array $outcome ): string {
		if ( null === $outcome ) {
			return '';
		}

		if ( $outcome['success'] ) {
			$reference = (string) $outcome['reference'];

			$reference_html = '' !== $reference
				? sprintf( '<p class="logicoo-form-notice-reference">%1$s %2$s</p>', esc_html__( 'Reference number:', 'logicoo-form' ), esc_html( $reference ) )
				: '';

			$custom_message = trim( (string) $values['after_message'] );
			$message_html   = '' !== $custom_message
				? wp_kses_post( $custom_message )
				: esc_html__( 'Thank you, your message has been sent successfully.', 'logicoo-form' );

			return sprintf(
				'<div class="logicoo-form-notice logicoo-form-notice--success" role="status">%1$s%2$s</div>',
				$message_html,
				$reference_html
			);
		}

		$items = '';

		foreach ( $outcome['errors'] as $error ) {
			$items .= '<li>' . esc_html( (string) $error ) . '</li>';
		}

		return sprintf(
			'<div class="logicoo-form-notice logicoo-form-notice--error" role="alert"><p>%1$s</p>%2$s</div>',
			esc_html__( 'Unable to submit the form. Please check your details and try again.', 'logicoo-form' ),
			'' !== $items ? '<ul class="logicoo-form-notice-errors">' . $items . '</ul>' : ''
		);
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

		return sprintf(
			'<section class="logicoo-form-page" data-logicoo-form-page="%1$d">%2$s<div class="logicoo-form-fields">%3$s</div></section>',
			$index,
			$title_html,
			$fields_html
		);
	}

	/**
	 * @param array<string, mixed>      $field    Configurazione del campo.
	 * @param string                    $instance Identificativo univoco di questa istanza di formulario nella pagina (vedi `$render_count`).
	 * @param array<string, mixed>|null $outcome Esito di un invio senza JavaScript, `null` se assente.
	 * @return string
	 */
	private function render_field( array $field, string $instance, ?array $outcome = null ): string {
		$field_type = FieldTypeRegistry::get( (string) ( $field['type'] ?? '' ) );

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
		}

		return sprintf(
			'<div class="logicoo-form-field-col %1$s" data-logicoo-form-field="%2$s">%3$s</div>',
			esc_attr( self::col_width_class( $field ) ),
			esc_attr( (string) ( $field['id'] ?? '' ) ),
			$field_type->render( $field, $context )
		);
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	private static function col_width_class( array $field ): string {
		$map = array(
			'1/1' => 'logicoo-form-field-col--full',
			'1/2' => 'logicoo-form-field-col--half',
			'1/3' => 'logicoo-form-field-col--third',
		);

		$width = (string) ( $field['col_width'] ?? '1/1' );

		return $map[ $width ] ?? $map['1/1'];
	}
}
