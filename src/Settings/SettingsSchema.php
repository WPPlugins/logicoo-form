<?php
/**
 * Fonte unica di verità per le impostazioni globali del plugin.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Sanitization\AlignSanitizer;
use LogicooForm\Sanitization\ColorSanitizer;
use LogicooForm\Sanitization\FontWeightSanitizer;
use LogicooForm\Sanitization\IpSanitizer;
use LogicooForm\Sanitization\RangeSanitizer;
use LogicooForm\Support\PerLocaleCache;

/**
 * Dichiara, per ciascuna delle impostazioni globali (chiave option, gruppo
 * di appartenenza per il rendering a card, etichetta, tipo di controllo UI,
 * default, sanitizzatore), un'unica fonte di verità da cui `SettingsPage`
 * genera il form e `SettingsRepository` legge/scrive le option — elimina
 * strutturalmente la possibilità di whitelist duplicate e disallineate
 * (vedi docs/ARCHITECTURE.md §4.5, principio 3).
 *
 * Gruppi: reCAPTCHA, stile globale (con le sotto-categorie di
 * `style_subgroups()`), privacy, limite di frequenza, generale, Autoclean,
 * Salva e Continua. Le impostazioni di stile hanno default uguali
 * all'aspetto fisso di `assets/frontend/css/base.css`: un sito che non le
 * tocca non cambia aspetto. I colori dei pulsanti sono per formulario
 * (`Form\FormMetaSchema`, gruppo `buttons`); qui resta la tipografia,
 * condivisa da tutti i form.
 *
 * Convenzioni: per Autoclean `0` significa "disattivato"; per la validità
 * del link di Salva e Continua il minimo è `1`, perché la scadenza del
 * link è sempre obbligatoria (SV-007, `docs/ARCHITECTURE.md` §19.2).
 * Il numero di impostazioni è asserito da
 * `tests/Unit/Settings/SettingsSchemaTest.php`, non ripetuto qui.
 */
final class SettingsSchema {

	/**
	 * Chiave dell'option "conserva i dati alla disinstallazione" — costante
	 * pubblica perché letta anche da `Uninstall\UninstallCleaner`, che deve
	 * verificarla prima ancora che l'utente abbia mai aperto la schermata
	 * Impostazioni (default: non conservare).
	 *
	 * @var string
	 */
	public const PRESERVE_DATA_ON_UNINSTALL_KEY = 'logicoo_form_preserve_data_on_uninstall';

	/**
	 * Chiave dell'option "giorni di conservazione" di Autoclean (AC-001) —
	 * costante pubblica perché letta anche da `Autoclean\AutocleanRunner`,
	 * che ne ha bisogno per decidere la soglia di cancellazione.
	 *
	 * @var string
	 */
	public const AUTOCLEAN_RETENTION_DAYS_KEY = 'logicoo_form_autoclean_retention_days';

	/**
	 * Chiave dell'option "validità del link di ripresa" di Salva e Continua
	 * (SV-007) — costante pubblica perché letta anche da
	 * `SaveContinue\SaveProgressHandler` (calcolo di `expires_at` al
	 * salvataggio) e `SaveContinue\SaveContinueCleaner`.
	 *
	 * @var string
	 */
	public const SAVE_CONTINUE_RETENTION_DAYS_KEY = 'logicoo_form_save_continue_retention_days';

	/**
	 * Chiave dell'option "numero massimo di email di ripresa richiedibili"
	 * di Salva e Continua (SV-009) — costante pubblica perché letta anche
	 * da `SaveContinue\ResumeRateLimiter`.
	 *
	 * @var string
	 */
	public const SAVE_CONTINUE_RL_MAX_ATTEMPTS_KEY = 'logicoo_form_save_continue_rl_max_attempts';

	/**
	 * Chiave dell'option "finestra temporale" del rate limiting dedicato di
	 * Salva e Continua (SV-009) — costante pubblica per lo stesso motivo di
	 * `SAVE_CONTINUE_RL_MAX_ATTEMPTS_KEY`.
	 *
	 * @var string
	 */
	public const SAVE_CONTINUE_RL_WINDOW_MINUTES_KEY = 'logicoo_form_save_continue_rl_window_minutes';

	/**
	 * Etichette dei gruppi, nell'ordine in cui le card vengono mostrate
	 * nella schermata Impostazioni.
	 *
	 * @return array<string, string>
	 */
	public static function groups(): array {
		return array(
			'style'          => __( 'Global form style', 'logicoo-form' ),
			'recaptcha'      => __( 'reCAPTCHA', 'logicoo-form' ),
			'privacy'        => __( 'Privacy', 'logicoo-form' ),
			'rate_limiting'  => __( 'Submission rate limit', 'logicoo-form' ),
			'general'        => __( 'General', 'logicoo-form' ),
			'autoclean'      => __( 'Autoclean', 'logicoo-form' ),
			'save_continue'  => __( 'Save and Continue', 'logicoo-form' ),
			'status_support' => __( 'Status & Support', 'logicoo-form' ),
		);
	}

	/**
	 * Sotto-categorie della scheda "Stile globale dei form", in ordine di
	 * visualizzazione: l'elenco piatto delle impostazioni di stile è troppo
	 * lungo per trovare una voce a colpo d'occhio. Mappa esterna alle
	 * definizioni dei campi (stesso principio di
	 * `Frontend\Assets::style_variables()`): i costruttori `int_field()`/
	 * `color_field()`/ecc. restano condivisi con gli altri gruppi, che non
	 * hanno sotto-categorie.
	 *
	 * `Admin\Pages\SettingsPage::render_group()` stampa una
	 * `<table class="form-table">` per sotto-categoria. Che questa mappa e
	 * `keys_by_group('style')` contengano le stesse chiavi (nessuna mancante,
	 * duplicata o estranea) lo verifica `tests/Unit/Settings/SettingsSchemaTest.php`.
	 *
	 * @return array<string, string[]>
	 */
	public static function style_subgroups(): array {
		return array(
			__( 'Layout and spacing', 'logicoo-form' ) => array(
				'logicoo_form_field_spacing',
				'logicoo_form_label_input_gap',
			),
			__( 'Field labels', 'logicoo-form' )       => array(
				'logicoo_form_label_font_size',
				'logicoo_form_label_font_weight',
				'logicoo_form_label_font_family',
				'logicoo_form_label_color',
				'logicoo_form_label_text_align',
				'logicoo_form_required_mark_color',
			),
			__( 'Field descriptions', 'logicoo-form' ) => array(
				'logicoo_form_desc_font_size',
				'logicoo_form_desc_font_weight',
				'logicoo_form_desc_font_family',
				'logicoo_form_desc_color',
				'logicoo_form_desc_margin_bottom',
			),
			__( 'Input fields', 'logicoo-form' )       => array(
				'logicoo_form_input_text_color',
				'logicoo_form_input_font_size',
				'logicoo_form_input_text_align',
				'logicoo_form_input_border_width',
				'logicoo_form_input_border_color',
				'logicoo_form_input_bg_color',
				'logicoo_form_checkbox_option_font_size',
				'logicoo_form_choice_input_size',
			),
			__( 'Total field', 'logicoo-form' )        => array(
				'logicoo_form_total_font_size',
				'logicoo_form_total_font_weight',
				'logicoo_form_total_font_family',
				'logicoo_form_total_color',
			),
			__( 'Rating field', 'logicoo-form' )       => array(
				'logicoo_form_rating_star_color',
				'logicoo_form_rating_star_size',
				'logicoo_form_rating_star_align',
				'logicoo_form_rating_star_gap',
				'logicoo_form_rating_slider_track_color',
				'logicoo_form_rating_slider_thumb_color',
				'logicoo_form_rating_slider_thumb_size',
				'logicoo_form_rating_slider_value_font_size',
				'logicoo_form_rating_slider_value_font_weight',
			),
			__( 'Digital signature field', 'logicoo-form' ) => array(
				'logicoo_form_signature_pen_color',
				'logicoo_form_signature_pen_width',
				'logicoo_form_signature_bg_color',
				'logicoo_form_signature_height',
				'logicoo_form_signature_clear_font_size',
				'logicoo_form_signature_clear_font_weight',
				'logicoo_form_signature_clear_font_family',
				'logicoo_form_signature_clear_align',
				'logicoo_form_signature_clear_padding_v',
				'logicoo_form_signature_clear_padding_h',
			),
			__( '"Save and Continue" button', 'logicoo-form' ) => array(
				'logicoo_form_save_continue_font_size',
				'logicoo_form_save_continue_font_weight',
				'logicoo_form_save_continue_font_family',
				'logicoo_form_save_continue_padding_v',
				'logicoo_form_save_continue_padding_h',
			),
			__( 'Form title and description', 'logicoo-form' ) => array(
				'logicoo_form_form_title_font_size',
				'logicoo_form_form_title_font_weight',
				'logicoo_form_form_title_font_family',
				'logicoo_form_form_title_color',
				'logicoo_form_form_title_desc_gap',
				'logicoo_form_form_subtitle_font_size',
				'logicoo_form_form_subtitle_font_weight',
				'logicoo_form_form_subtitle_font_family',
				'logicoo_form_form_subtitle_color',
			),
			__( 'Live summary and review page', 'logicoo-form' ) => array(
				'logicoo_form_summary_bg_color',
				'logicoo_form_summary_border_color',
				'logicoo_form_summary_title_font_size',
				'logicoo_form_summary_title_font_weight',
				'logicoo_form_summary_title_font_family',
				'logicoo_form_summary_title_color',
				'logicoo_form_summary_label_font_size',
				'logicoo_form_summary_label_font_weight',
				'logicoo_form_summary_label_font_family',
				'logicoo_form_summary_label_color',
				'logicoo_form_summary_value_font_size',
				'logicoo_form_summary_value_font_weight',
				'logicoo_form_summary_value_font_family',
				'logicoo_form_summary_value_color',
			),
			__( 'Page title (multi-page forms)', 'logicoo-form' ) => array(
				'logicoo_form_page_title_font_size',
				'logicoo_form_page_title_font_weight',
				'logicoo_form_page_title_font_family',
				'logicoo_form_page_title_color',
			),
			__( 'Navigation buttons', 'logicoo-form' ) => array(
				'logicoo_form_submit_font_size',
				'logicoo_form_submit_font_weight',
				'logicoo_form_next_font_size',
				'logicoo_form_next_font_weight',
				'logicoo_form_prev_font_size',
				'logicoo_form_prev_font_weight',
				'logicoo_form_nav_btn_font_family',
				'logicoo_form_submit_align',
				'logicoo_form_btn_margin_v',
				'logicoo_form_btn_margin_h',
				'logicoo_form_next_submit_margin_v',
				'logicoo_form_next_submit_margin_h',
				'logicoo_form_nav_btns_gap',
				'logicoo_form_nav_btns_margin_top',
			),
		);
	}

	/**
	 * Elenco ordinato delle chiavi di impostazione appartenenti a un gruppo.
	 *
	 * @param string $group Identificativo del gruppo (vedi `groups()`).
	 * @return string[]
	 */
	public static function keys_by_group( string $group ): array {
		return array_keys(
			array_filter(
				self::all(),
				static function ( array $definition ) use ( $group ): bool {
					return $group === $definition['group'];
				}
			)
		);
	}

	/**
	 * Valore di default dichiarato per un'impostazione.
	 *
	 * @param string $key Chiave dell'option.
	 * @return mixed
	 */
	public static function default( string $key ) {
		return self::all()[ $key ]['default'] ?? null;
	}

	/**
	 * Applica il sanitizzatore dichiarato per un'impostazione a un valore
	 * grezzo.
	 *
	 * @param string $key Chiave dell'option.
	 * @param mixed  $raw Valore grezzo da sanitizzare.
	 * @return mixed
	 *
	 * @throws \InvalidArgumentException Se `$key` non è un'impostazione nota.
	 */
	public static function sanitize( string $key, $raw ) {
		$definitions = self::all();

		if ( ! isset( $definitions[ $key ] ) ) {
			throw new \InvalidArgumentException(
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio di eccezione interno (mai renderizzato come HTML), non output.
				sprintf( 'Unknown setting: "%s".', $key )
			);
		}

		return ( $definitions[ $key ]['sanitize'] )( $raw );
	}

	/**
	 * Schema completo delle impostazioni globali, costruito una volta per richiesta e per lingua
	 * (`Support\PerLocaleCache`).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		return PerLocaleCache::remember(
			__METHOD__,
			static function (): array {
				return self::build();
			}
		);
	}

	/**
	 * Costruisce lo schema completo delle impostazioni globali.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function build(): array {
		return array(
			// ---- reCAPTCHA ------------------------------------------------
			'logicoo_form_recaptcha_version'               => self::select_field(
				'recaptcha',
				__( 'reCAPTCHA version', 'logicoo-form' ),
				array(
					'none' => __( 'None', 'logicoo-form' ),
					'v2'   => __( 'reCAPTCHA v2 ("I\'m not a robot" checkbox)', 'logicoo-form' ),
					'v3'   => __( 'reCAPTCHA v3 (invisible)', 'logicoo-form' ),
				),
				'none'
			),
			'logicoo_form_recaptcha_site_key'              => self::text_field( 'recaptcha', __( 'Site key (v2)', 'logicoo-form' ) ),
			'logicoo_form_recaptcha_secret_key'            => self::text_field( 'recaptcha', __( 'Secret key (v2)', 'logicoo-form' ), 'password' ),
			'logicoo_form_recaptcha_v3_site_key'           => self::text_field( 'recaptcha', __( 'Site key (v3)', 'logicoo-form' ) ),
			'logicoo_form_recaptcha_v3_secret_key'         => self::text_field( 'recaptcha', __( 'Secret key (v3)', 'logicoo-form' ), 'password' ),
			'logicoo_form_recaptcha_v3_threshold'          => self::float_field( 'recaptcha', __( 'Minimum score threshold (v3)', 'logicoo-form' ), 0.0, 1.0, 0.05, 0.5 ),

			// ---- Stile globale dei formulari -------------------------------
			// "Pulsante 'Invia' a larghezza piena" è per formulario:
			// `Form\FormMetaSchema`, gruppo `buttons`, chiave `submit_full_width`.
			'logicoo_form_field_spacing'                   => self::int_field( 'style', __( 'Spacing between fields (px)', 'logicoo-form' ), 0, 100, 18 ),
			'logicoo_form_label_input_gap'                 => self::int_field( 'style', __( 'Label → field distance (px)', 'logicoo-form' ), 0, 60, 8 ),
			'logicoo_form_label_font_size'                 => self::int_field( 'style', __( 'Labels — text size (px)', 'logicoo-form' ), 8, 60, 17 ),
			'logicoo_form_label_font_weight'               => self::font_weight_field( 'style', __( 'Labels — text weight', 'logicoo-form' ), 200 ),
			'logicoo_form_desc_font_size'                  => self::int_field( 'style', __( 'Descriptions — text size (px)', 'logicoo-form' ), 8, 40, 12 ),
			'logicoo_form_desc_font_weight'                => self::font_weight_field( 'style', __( 'Descriptions — text weight', 'logicoo-form' ), 400 ),
			'logicoo_form_submit_font_size'                => self::int_field( 'style', __( '"Submit" button — text size (px)', 'logicoo-form' ), 8, 40, 14 ),
			'logicoo_form_submit_font_weight'              => self::font_weight_field( 'style', __( '"Submit" button — text weight', 'logicoo-form' ), 700 ),
			'logicoo_form_next_font_size'                  => self::int_field( 'style', __( '"Next" button — text size (px)', 'logicoo-form' ), 8, 40, 14 ),
			'logicoo_form_next_font_weight'                => self::font_weight_field( 'style', __( '"Next" button — text weight', 'logicoo-form' ), 700 ),
			'logicoo_form_prev_font_size'                  => self::int_field( 'style', __( '"Back" button — text size (px)', 'logicoo-form' ), 8, 40, 14 ),
			'logicoo_form_prev_font_weight'                => self::font_weight_field( 'style', __( '"Back" button — text weight', 'logicoo-form' ), 400 ),
			'logicoo_form_btn_margin_v'                    => self::int_field( 'style', __( 'Buttons — vertical inner margin (px)', 'logicoo-form' ), 0, 60, 12 ),
			'logicoo_form_btn_margin_h'                    => self::int_field( 'style', __( 'Buttons — horizontal inner margin (px)', 'logicoo-form' ), 0, 100, 24 ),
			'logicoo_form_next_submit_margin_v'            => self::int_field( 'style', __( '"Next"/"Submit" buttons side by side — vertical margin (px)', 'logicoo-form' ), 0, 60, 12 ),
			'logicoo_form_next_submit_margin_h'            => self::int_field( 'style', __( '"Next"/"Submit" buttons side by side — horizontal margin (px)', 'logicoo-form' ), 0, 100, 24 ),
			'logicoo_form_nav_btns_gap'                    => self::int_field( 'style', __( 'Distance between the "Next" and "Submit" buttons (px)', 'logicoo-form' ), 0, 100, 10 ),
			'logicoo_form_nav_btns_margin_top'             => self::int_field( 'style', __( 'Margin above the Nav buttons/reCAPTCHA (px)', 'logicoo-form' ), 0, 100, 25 ),
			'logicoo_form_label_text_align'                => self::align_field( 'style', __( 'Label alignment', 'logicoo-form' ) ),
			'logicoo_form_input_text_align'                => self::align_field( 'style', __( 'Field text alignment', 'logicoo-form' ) ),
			'logicoo_form_submit_align'                    => self::align_field( 'style', __( '"Submit" button alignment', 'logicoo-form' ) ),
			'logicoo_form_label_color'                     => self::color_field( 'style', __( 'Label color', 'logicoo-form' ), '#464646' ),
			'logicoo_form_required_mark_color'             => self::color_field( 'style', __( 'Required field asterisk color', 'logicoo-form' ), '#b7410e' ),
			'logicoo_form_input_text_color'                => self::color_field( 'style', __( 'Field text color', 'logicoo-form' ), '#464646' ),
			// Dimensione esplicita per input/textarea/select: con `1em`
			// erediterebbero il font del tema e, su un tema con un font > 14px,
			// apparirebbero più grandi degli altri testi del form, che hanno
			// tutti una dimensione propria.
			'logicoo_form_input_font_size'                 => self::int_field( 'style', __( 'Fields — text size (px)', 'logicoo-form' ), 8, 40, 14 ),
			'logicoo_form_desc_color'                      => self::color_field( 'style', __( 'Description color', 'logicoo-form' ), '#464646' ),
			'logicoo_form_desc_margin_bottom'              => self::int_field( 'style', __( 'Descriptions — bottom margin (px)', 'logicoo-form' ), 0, 60, 0 ),
			'logicoo_form_checkbox_option_font_size'       => self::int_field( 'style', __( 'Checkbox/radio options — text size (px)', 'logicoo-form' ), 8, 40, 16 ),
			'logicoo_form_input_border_width'              => self::int_field( 'style', __( 'Fields — border thickness (px)', 'logicoo-form' ), 0, 10, 1 ),
			'logicoo_form_input_border_color'              => self::color_field( 'style', __( 'Fields — border color', 'logicoo-form' ), '#c3c4c7' ),
			'logicoo_form_input_bg_color'                  => self::color_field( 'style', __( 'Fields — background color', 'logicoo-form' ), '#ffffff' ),
			// Default 13px: la dimensione nativa del controllo nel browser.
			'logicoo_form_choice_input_size'               => self::int_field( 'style', __( 'Checkbox/radio — box/circle size (px)', 'logicoo-form' ), 10, 48, 13 ),

			// ---- Campo Totale ----------------------------------------------
			// Default uguali al testo ereditato dal contesto.
			'logicoo_form_total_font_size'                 => self::int_field( 'style', __( 'Total — text size (px)', 'logicoo-form' ), 8, 60, 14 ),
			'logicoo_form_total_font_weight'               => self::font_weight_field( 'style', __( 'Total — text weight', 'logicoo-form' ), 400 ),
			'logicoo_form_total_color'                     => self::color_field( 'style', __( 'Total — color', 'logicoo-form' ), '#595959' ),

			// ---- Campo Valutazione (RT-XXX) --------------------------------
			// Default delle stelle uguali ai valori di
			// `assets/frontend/css/base.css`.
			'logicoo_form_rating_star_color'               => self::color_field( 'style', __( 'Rating — selected stars color', 'logicoo-form' ), '#f5a623' ),
			'logicoo_form_rating_star_size'                => self::int_field( 'style', __( 'Rating — star size (px)', 'logicoo-form' ), 10, 60, 25 ),
			// `align_field()` (`left`/`center`/`right`), la stessa whitelist di
			// ogni altro allineamento della scheda.
			'logicoo_form_rating_star_align'               => self::align_field( 'style', __( 'Rating — star alignment', 'logicoo-form' ), 'left' ),
			// Default 4px, circa `0.15em` della stella di default (25px). Valore
			// fisso in px: la spaziatura non scala con
			// `logicoo_form_rating_star_size`, è un controllo indipendente.
			'logicoo_form_rating_star_gap'                 => self::int_field( 'style', __( 'Rating — distance between stars (px)', 'logicoo-form' ), 0, 40, 4 ),
			'logicoo_form_rating_slider_track_color'       => self::color_field( 'style', __( 'Rating — slider track color', 'logicoo-form' ), '#c3c4c7' ),
			'logicoo_form_rating_slider_thumb_color'       => self::color_field( 'style', __( 'Rating — slider thumb color', 'logicoo-form' ), '#2271b1' ),
			'logicoo_form_rating_slider_thumb_size'        => self::int_field( 'style', __( 'Rating — slider thumb size (px)', 'logicoo-form' ), 10, 40, 20 ),
			// Default 24px/600.
			'logicoo_form_rating_slider_value_font_size'   => self::int_field( 'style', __( 'Rating — slider number text size (px)', 'logicoo-form' ), 8, 60, 24 ),
			'logicoo_form_rating_slider_value_font_weight' => self::font_weight_field( 'style', __( 'Rating — slider number text weight', 'logicoo-form' ), 600 ),

			// ---- Campo Firma digitale (SG-XXX) -----------------------------
			// Colore/spessore del tratto e sfondo/altezza del canvas, letti da
			// `assets/frontend/js/signature-field.js` e
			// `assets/frontend/css/base.css` (docs/ARCHITECTURE.md §17.2.2).
			'logicoo_form_signature_pen_color'             => self::color_field( 'style', __( 'Digital signature — stroke color', 'logicoo-form' ), '#000000' ),
			'logicoo_form_signature_pen_width'             => self::int_field( 'style', __( 'Digital signature — stroke width (px)', 'logicoo-form' ), 1, 10, 2 ),
			'logicoo_form_signature_bg_color'              => self::color_field( 'style', __( 'Digital signature — background color', 'logicoo-form' ), '#ffffff' ),
			'logicoo_form_signature_height'                => self::int_field( 'style', __( 'Digital signature — signing area height (px)', 'logicoo-form' ), 80, 400, 150 ),
			// Pulsante "Cancella" del campo "Firma digitale": stesso schema dei
			// pulsanti di navigazione (dimensione/peso/font/allineamento/margine
			// interno) ma con controlli propri, perché deve restare più piccolo di
			// Avanti/Indietro/Invia.
			'logicoo_form_signature_clear_font_size'       => self::int_field( 'style', __( '"Clear" button (signature) — text size (px)', 'logicoo-form' ), 8, 40, 12 ),
			'logicoo_form_signature_clear_font_weight'     => self::font_weight_field( 'style', __( '"Clear" button (signature) — font weight', 'logicoo-form' ), 400 ),
			'logicoo_form_signature_clear_align'           => self::align_field( 'style', __( 'Alignment of the "Clear" button (signature)', 'logicoo-form' ) ),
			// Font indipendente, non condiviso con `logicoo_form_nav_btn_font_family` (Avanti/Indietro/Invia).
			'logicoo_form_signature_clear_font_family'     => self::font_family_field( __( '"Clear" button (signature) — font', 'logicoo-form' ) ),
			'logicoo_form_signature_clear_padding_v'       => self::int_field( 'style', __( '"Clear" button (signature) — vertical inner margin (px)', 'logicoo-form' ), 0, 40, 6 ),
			'logicoo_form_signature_clear_padding_h'       => self::int_field( 'style', __( '"Clear" button (signature) — horizontal inner margin (px)', 'logicoo-form' ), 0, 80, 14 ),

			// ---- Pulsante "Salva e continua più tardi" (SV-XXX) -----------
			// Stesso schema del pulsante "Cancella" sopra, senza allineamento: il
			// pulsante sta nell'area di navigazione.
			'logicoo_form_save_continue_font_size'         => self::int_field( 'style', __( '"Save and continue" button — text size (px)', 'logicoo-form' ), 8, 40, 13 ),
			'logicoo_form_save_continue_font_weight'       => self::font_weight_field( 'style', __( '"Save and continue" button — text weight', 'logicoo-form' ), 400 ),
			'logicoo_form_save_continue_font_family'       => self::font_family_field( __( '"Save and continue" button — font', 'logicoo-form' ) ),
			'logicoo_form_save_continue_padding_v'         => self::int_field( 'style', __( '"Save and continue" button — vertical inner margin (px)', 'logicoo-form' ), 0, 40, 10 ),
			'logicoo_form_save_continue_padding_h'         => self::int_field( 'style', __( '"Save and continue" button — horizontal inner margin (px)', 'logicoo-form' ), 0, 80, 16 ),

			// ---- Titolo/descrizione del modulo e titolo di pagina -------
			// `.logicoo-form-title`, `.logicoo-form-subtitle`,
			// `.logicoo-form-page-title`.
			'logicoo_form_form_title_desc_gap'             => self::int_field( 'style', __( 'Form title/description — distance (px)', 'logicoo-form' ), 0, 60, 0 ),
			'logicoo_form_form_title_color'                => self::color_field( 'style', __( 'Form title — color', 'logicoo-form' ), '#464646' ),
			'logicoo_form_form_title_font_weight'          => self::font_weight_field( 'style', __( 'Form title — text weight', 'logicoo-form' ), 700 ),
			'logicoo_form_form_subtitle_color'             => self::color_field( 'style', __( 'Form description — color', 'logicoo-form' ), '#595959' ),
			'logicoo_form_form_subtitle_font_weight'       => self::font_weight_field( 'style', __( 'Form description — text weight', 'logicoo-form' ), 400 ),
			'logicoo_form_page_title_font_size'            => self::int_field( 'style', __( 'Page title — text size (px)', 'logicoo-form' ), 8, 40, 16 ),
			'logicoo_form_page_title_font_weight'          => self::font_weight_field( 'style', __( 'Page title — text weight', 'logicoo-form' ), 700 ),
			'logicoo_form_page_title_color'                => self::color_field( 'style', __( 'Page title — color', 'logicoo-form' ), '#595959' ),
			'logicoo_form_form_title_font_size'            => self::int_field( 'style', __( 'Form title — text size (px)', 'logicoo-form' ), 8, 60, 22 ),
			'logicoo_form_form_subtitle_font_size'         => self::int_field( 'style', __( 'Form description — text size (px)', 'logicoo-form' ), 8, 40, 16 ),

			// ---- Riepilogo dal vivo e pagina di revisione -----------------
			// Dimensione 0 e colore vuoto significano "come il tema" (default).
			'logicoo_form_summary_bg_color'                => self::color_field( 'style', __( 'Summary box — background color', 'logicoo-form' ), '#f6f7f7' ),
			'logicoo_form_summary_border_color'            => self::color_field( 'style', __( 'Summary box — border and separator color', 'logicoo-form' ), '#c3c4c7' ),
			'logicoo_form_summary_title_font_size'         => self::int_field( 'style', __( 'Summary title — text size (px, 0 = same as theme)', 'logicoo-form' ), 0, 60, 0 ),
			'logicoo_form_summary_title_font_weight'       => self::font_weight_field( 'style', __( 'Summary title — text weight', 'logicoo-form' ), 700 ),
			'logicoo_form_summary_title_font_family'       => self::font_family_field( __( 'Summary title — font', 'logicoo-form' ) ),
			'logicoo_form_summary_title_color'             => self::optional_color_field( 'style', __( 'Summary title — color (empty = same as theme)', 'logicoo-form' ) ),
			'logicoo_form_summary_label_font_size'         => self::int_field( 'style', __( 'Summary labels — text size (px, 0 = same as theme)', 'logicoo-form' ), 0, 40, 0 ),
			'logicoo_form_summary_label_font_weight'       => self::font_weight_field( 'style', __( 'Summary labels — text weight', 'logicoo-form' ), 600 ),
			'logicoo_form_summary_label_font_family'       => self::font_family_field( __( 'Summary labels — font', 'logicoo-form' ) ),
			'logicoo_form_summary_label_color'             => self::optional_color_field( 'style', __( 'Summary labels — color (empty = same as theme)', 'logicoo-form' ) ),
			'logicoo_form_summary_value_font_size'         => self::int_field( 'style', __( 'Summary values — text size (px, 0 = same as theme)', 'logicoo-form' ), 0, 40, 0 ),
			'logicoo_form_summary_value_font_weight'       => self::font_weight_field( 'style', __( 'Summary values — text weight', 'logicoo-form' ), 400 ),
			'logicoo_form_summary_value_font_family'       => self::font_family_field( __( 'Summary values — font', 'logicoo-form' ) ),
			'logicoo_form_summary_value_color'             => self::optional_color_field( 'style', __( 'Summary values — color (empty = same as theme)', 'logicoo-form' ) ),

			// ---- Font --------------------------------------------------------
			// Un solo font per i tre pulsanti di navigazione
			// (Avanti/Indietro/Invia); etichette, descrizioni, titolo e
			// descrizione del modulo e titolo di pagina hanno invece un font
			// ciascuno, come la loro dimensione e il loro peso.
			'logicoo_form_nav_btn_font_family'             => self::font_family_field( __( '"Next"/"Back"/"Submit" buttons — font', 'logicoo-form' ) ),
			'logicoo_form_label_font_family'               => self::font_family_field( __( 'Labels — font', 'logicoo-form' ) ),
			'logicoo_form_desc_font_family'                => self::font_family_field( __( 'Descriptions — font', 'logicoo-form' ) ),
			'logicoo_form_form_title_font_family'          => self::font_family_field( __( 'Form title — font', 'logicoo-form' ) ),
			'logicoo_form_form_subtitle_font_family'       => self::font_family_field( __( 'Form description — font', 'logicoo-form' ) ),
			'logicoo_form_page_title_font_family'          => self::font_family_field( __( 'Page title — font', 'logicoo-form' ) ),
			'logicoo_form_total_font_family'               => self::font_family_field( __( 'Total — font', 'logicoo-form' ) ),

			// ---- Privacy (REQ-T-03/REQ-T-07) ----------------------------
			'logicoo_form_anonymize_ip'                    => self::checkbox_field( 'privacy', __( 'Don\'t record the sender\'s IP address', 'logicoo-form' ) ),
			self::PRESERVE_DATA_ON_UNINSTALL_KEY           => self::checkbox_field( 'privacy', __( 'Keep the plugin\'s data on uninstall', 'logicoo-form' ) ),

			// ---- Rate limiting (REQ-T-06) --------------------------------
			// D-14: 10 invii riusciti per ora, perché dietro un NAT più visitatori condividono l'IP; un valore già salvato non cambia.
			'logicoo_form_rate_limit_max_attempts'         => self::int_field( 'rate_limiting', __( 'Maximum number of submissions allowed', 'logicoo-form' ), 1, 100, 10 ),
			'logicoo_form_rate_limit_window_minutes'       => self::int_field( 'rate_limiting', __( 'Time window (minutes)', 'logicoo-form' ), 1, 1440, 60 ),
			// M-04: l'intestazione si legge solo se la richiesta arriva da uno di questi proxy.
			IpSanitizer::TRUSTED_PROXIES_KEY               => array(
				'group'    => 'rate_limiting',
				'label'    => __( 'Trusted proxies (IP addresses or CIDR ranges, comma-separated; empty = none)', 'logicoo-form' ),
				'control'  => 'text',
				'default'  => '',
				'sanitize' => static function ( $raw ): string {
					return implode( ', ', IpSanitizer::parse_list( is_string( $raw ) ? $raw : '' ) );
				},
			),
			IpSanitizer::CLIENT_IP_HEADER_KEY              => array(
				'group'    => 'rate_limiting',
				'label'    => __( 'Header with the visitor\'s IP address (read only from a trusted proxy)', 'logicoo-form' ),
				'control'  => 'text',
				'default'  => 'X-Forwarded-For',
				'sanitize' => static function ( $raw ): string {
					$header = IpSanitizer::sanitize_header_name( is_string( $raw ) ? $raw : '' );

					return '' !== $header ? $header : 'X-Forwarded-For';
				},
			),

			// ---- Generale ---------------------------------------------------
			'logicoo_form_date_format'                     => self::select_field(
				'general',
				__( 'Date format', 'logicoo-form' ),
				array(
					'd/m/Y' => __( 'DD/MM/YYYY', 'logicoo-form' ),
					'm/d/Y' => __( 'MM/DD/YYYY', 'logicoo-form' ),
					'Y-m-d' => __( 'YYYY-MM-DD', 'logicoo-form' ),
				),
				'd/m/Y'
			),
			// Unica impostazione booleana disattivata di default: la pagina
			// "Statistiche" compare solo a chi la attiva.
			'logicoo_form_enable_statistics_page'          => self::checkbox_field( 'general', __( 'Enable the "Statistics" page', 'logicoo-form' ), false ),
			// FC-001 — categorie dei form, spente di default: spente non lasciano traccia in nessuna schermata.
			'logicoo_form_enable_form_categories'          => self::checkbox_field( 'general', __( 'Enable form categories', 'logicoo-form' ), false ),
			// RP-005 — tetto delle righe di un gruppo ripetibile, in ogni form; il massimo del gruppo non lo supera mai.
			'logicoo_form_repeater_ceiling'                => self::select_field(
				'general',
				__( 'Maximum number of items in a repeatable group', 'logicoo-form' ),
				array(
					'20'  => '20',
					'50'  => '50',
					'100' => '100',
				),
				'20'
			),

			// Mittente delle email del plugin (AU-M4): vuoto = indirizzo amministratore / nome del sito.
			'logicoo_form_mail_from_email'                 => array(
				'group'    => 'general',
				'label'    => __( 'Sender email address (empty = site administrator email)', 'logicoo-form' ),
				'control'  => 'text',
				'default'  => '',
				'sanitize' => static function ( $raw ): string {
					$email = sanitize_email( (string) $raw );

					return is_email( $email ) ? $email : '';
				},
			),
			'logicoo_form_mail_from_name'                  => self::text_field( 'general', __( 'Sender name (empty = site name)', 'logicoo-form' ) ),

			// Titolo del riepilogo dal vivo, uno per lingua del plugin: vuoto = titolo predefinito tradotto.
			'logicoo_form_summary_title_en'                => self::text_field( 'general', __( 'Summary title — English', 'logicoo-form' ) ),
			'logicoo_form_summary_title_it'                => self::text_field( 'general', __( 'Summary title — Italian', 'logicoo-form' ) ),
			'logicoo_form_summary_title_es'                => self::text_field( 'general', __( 'Summary title — Spanish', 'logicoo-form' ) ),
			'logicoo_form_summary_title_fr'                => self::text_field( 'general', __( 'Summary title — French', 'logicoo-form' ) ),
			'logicoo_form_summary_title_de'                => self::text_field( 'general', __( 'Summary title — German', 'logicoo-form' ) ),

			// ---- Autoclean (AC-001) -----------------------------------------
			// `0` = disattivato (default), stessa convenzione già in uso altrove nel progetto (es.
			// Validation\Rules\LengthRule, "0 = nessun limite") — nessuna casella "Attiva Autoclean"
			// separata necessaria, vedi docs/ARCHITECTURE.md §18.1.
			self::AUTOCLEAN_RETENTION_DAYS_KEY             => self::int_field( 'autoclean', __( 'Retention days (0 = disabled)', 'logicoo-form' ), 0, 3650, 0 ),

			// ---- Salva e Continua (SV-XXX) ----------------------------------
			// `min` è 1, non 0: la scadenza del link è sempre obbligatoria (SV-007), a differenza della
			// convenzione "0 = disattivato" di Autoclean appena sopra — vedi il docblock della classe e
			// docs/ARCHITECTURE.md §19.2. Rate limiting indipendente da
			// logicoo_form_rate_limit_max_attempts/_window_minutes già esistenti (§19.5): condividere il
			// contatore con la submission reale conflaterebbe due azioni diverse.
			self::SAVE_CONTINUE_RETENTION_DAYS_KEY         => self::int_field( 'save_continue', __( 'Resume link validity (days)', 'logicoo-form' ), 1, 90, 30 ),
			self::SAVE_CONTINUE_RL_MAX_ATTEMPTS_KEY        => self::int_field( 'save_continue', __( 'Maximum number of resume emails that can be requested', 'logicoo-form' ), 1, 50, 5 ),
			self::SAVE_CONTINUE_RL_WINDOW_MINUTES_KEY      => self::int_field( 'save_continue', __( 'Time window (minutes)', 'logicoo-form' ), 1, 1440, 60 ),
		);
	}

	/**
	 * Definizione di un campo numerico intero, sanitizzato via
	 * `RangeSanitizer::clamp_int()`.
	 *
	 * @param string $group   Gruppo di appartenenza.
	 * @param string $label   Etichetta visibile.
	 * @param int    $min     Limite minimo.
	 * @param int    $max     Limite massimo.
	 * @param int    $default Valore di default.
	 * @return array<string, mixed>
	 */
	private static function int_field( string $group, string $label, int $min, int $max, int $default ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'number',
			'min'      => $min,
			'max'      => $max,
			'step'     => 1,
			'default'  => $default,
			'sanitize' => static function ( $raw ) use ( $min, $max, $default ): int {
				return RangeSanitizer::clamp_int( $raw, $min, $max, $default );
			},
		);
	}

	/**
	 * Definizione di un campo numerico in virgola mobile, sanitizzato via
	 * `RangeSanitizer::clamp_float()` — usato solo dalla soglia reCAPTCHA v3.
	 *
	 * @param string $group   Gruppo di appartenenza.
	 * @param string $label   Etichetta visibile.
	 * @param float  $min     Limite minimo.
	 * @param float  $max     Limite massimo.
	 * @param float  $step    Passo mostrato nel controllo numerico.
	 * @param float  $default Valore di default.
	 * @return array<string, mixed>
	 */
	private static function float_field( string $group, string $label, float $min, float $max, float $step, float $default ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'number',
			'min'      => $min,
			'max'      => $max,
			'step'     => $step,
			'default'  => $default,
			'sanitize' => static function ( $raw ) use ( $min, $max, $default ): float {
				return RangeSanitizer::clamp_float( $raw, $min, $max, $default );
			},
		);
	}

	/**
	 * Definizione di un campo "peso font", sanitizzato via
	 * `FontWeightSanitizer::sanitize()`.
	 *
	 * @param string $group   Gruppo di appartenenza.
	 * @param string $label   Etichetta visibile.
	 * @param int    $default Valore di default.
	 * @return array<string, mixed>
	 */
	private static function font_weight_field( string $group, string $label, int $default ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'font_weight',
			'default'  => $default,
			'sanitize' => static function ( $raw ) use ( $default ): int {
				return FontWeightSanitizer::sanitize( $raw, $default );
			},
		);
	}

	/**
	 * Definizione di un campo di allineamento, sanitizzato via
	 * `AlignSanitizer::sanitize()`.
	 *
	 * @param string $group   Gruppo di appartenenza.
	 * @param string $label   Etichetta visibile.
	 * @param string $default Valore di default.
	 * @return array<string, mixed>
	 */
	private static function align_field( string $group, string $label, string $default = 'left' ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'select',
			'options'  => array(
				'left'   => __( 'Left', 'logicoo-form' ),
				'center' => __( 'Center', 'logicoo-form' ),
				'right'  => __( 'Right', 'logicoo-form' ),
			),
			'default'  => $default,
			'sanitize' => static function ( $raw ) use ( $default ): string {
				return AlignSanitizer::sanitize( $raw, $default );
			},
		);
	}

	/**
	 * Definizione di un campo colore, sanitizzato via
	 * `ColorSanitizer::sanitize()`.
	 *
	 * @param string $group   Gruppo di appartenenza.
	 * @param string $label   Etichetta visibile.
	 * @param string $default Valore di default (colore esadecimale).
	 * @return array<string, mixed>
	 */
	private static function color_field( string $group, string $label, string $default ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'color',
			'default'  => $default,
			'sanitize' => static function ( $raw ) use ( $default ): string {
				return ColorSanitizer::sanitize( $raw, $default );
			},
		);
	}

	/**
	 * Colore facoltativo: un valore vuoto è valido e significa "eredita dal
	 * tema" (nessuna dichiarazione CSS emessa da `Frontend\Assets`).
	 *
	 * @param string $group Gruppo di appartenenza.
	 * @param string $label Etichetta visibile.
	 * @return array<string, mixed>
	 */
	private static function optional_color_field( string $group, string $label ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'color',
			'default'  => '',
			'sanitize' => static function ( $raw ): string {
				$sanitized = sanitize_hex_color( is_string( $raw ) ? $raw : '' );

				return null !== $sanitized ? $sanitized : '';
			},
		);
	}

	/**
	 * Definizione di un campo checkbox. Il valore grezzo atteso è già stato
	 * ridotto a `'1'`/`'0'` da `SettingsRepository::save_from_request()` in
	 * base alla presenza della chiave in `$_POST` (una checkbox non spuntata
	 * non compare affatto nel POST).
	 *
	 * @param string $group   Gruppo di appartenenza.
	 * @param string $label   Etichetta visibile.
	 * @param bool   $default Stato di default.
	 * @return array<string, mixed>
	 */
	private static function checkbox_field( string $group, string $label, bool $default = false ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'checkbox',
			'default'  => $default ? '1' : '0',
			'sanitize' => static function ( $raw ): string {
				return '1' === $raw ? '1' : '0';
			},
		);
	}

	/**
	 * Definizione di un campo testuale libero, sanitizzato con
	 * `sanitize_text_field()` (nucleo WordPress) — usato per le chiavi
	 * reCAPTCHA, che non hanno un formato verificabile a priori.
	 *
	 * @param string $group   Gruppo di appartenenza.
	 * @param string $label   Etichetta visibile.
	 * @param string $control Tipo di controllo (`text` o `password`).
	 * @return array<string, mixed>
	 */
	private static function text_field( string $group, string $label, string $control = 'text' ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => $control,
			'default'  => '',
			'sanitize' => static function ( $raw ): string {
				return sanitize_text_field( (string) $raw );
			},
		);
	}

	/**
	 * Definizione di un campo a scelta singola tra opzioni predefinite.
	 *
	 * @param string               $group   Gruppo di appartenenza.
	 * @param string               $label   Etichetta visibile.
	 * @param array<string,string> $options Opzioni ammesse (valore => etichetta).
	 * @param string               $default Valore di default (deve essere una chiave di `$options`).
	 * @return array<string, mixed>
	 */
	private static function select_field( string $group, string $label, array $options, string $default ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'select',
			'options'  => $options,
			'default'  => $default,
			'sanitize' => static function ( $raw ) use ( $options, $default ): string {
				$value = is_string( $raw ) ? $raw : '';

				return array_key_exists( $value, $options ) ? $value : $default;
			},
		);
	}

	/**
	 * Definizione di un campo "scelta del font", stessa lista di font
	 * web-safe (più "Predefinito", che eredita dal tema) condivisa da tutte
	 * le impostazioni di font di questo gruppo — un'unica fonte di verità
	 * per l'elenco, non ripetuta ad ogni chiamata.
	 *
	 * @param string $label Etichetta visibile.
	 * @return array<string, mixed>
	 */
	private static function font_family_field( string $label ): array {
		return self::select_field( 'style', $label, self::font_family_options(), 'inherit' );
	}

	/**
	 * Elenco di font web-safe comune a tutte le impostazioni "font" —
	 * i nomi dei font (secondo elemento di ogni coppia) sono valori CSS
	 * `font-family`, non stringhe visibili da tradurre.
	 *
	 * @return array<string, string>
	 */
	private static function font_family_options(): array {
		return array(
			'inherit'                           => __( 'Default (inherits from theme)', 'logicoo-form' ),
			'Arial, Helvetica, sans-serif'      => 'Arial',
			'Verdana, Geneva, sans-serif'       => 'Verdana',
			'Tahoma, Geneva, sans-serif'        => 'Tahoma',
			"'Trebuchet MS', sans-serif"        => 'Trebuchet MS',
			"'Segoe UI', sans-serif"            => 'Segoe UI',
			"Georgia, 'Times New Roman', serif" => 'Georgia',
			"'Times New Roman', Times, serif"   => 'Times New Roman',
			"'Courier New', Courier, monospace" => 'Courier New',
		);
	}
}
