<?php
/**
 * Fonte unica di verità per le chiavi di post meta per-formulario.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Sanitization\AlignSanitizer;
use LogicooForm\Sanitization\ColorSanitizer;
use LogicooForm\Sanitization\RangeSanitizer;
use LogicooForm\Submission\SafeRedirect;
use LogicooForm\Support\PerLocaleCache;

/**
 * Equivalente concettuale di `Settings\SettingsSchema` ma per i post meta
 * di un singolo formulario (prefisso `_logicoo_form_`).
 *
 * `config_keys()` è lo schema delle impostazioni scalari della meta box
 * "Configurazione formulario" (`Admin\MetaBoxes\FormSettingsMetaBox`),
 * divise nei gruppi di `groups()`.
 *
 * Restano gestite a parte, con le proprie chiavi dirette (`STRUCTURE_KEY`/`NOTIFICATIONS_KEY`),
 * la struttura pagine/campi e la lista notifiche — entrambe JSON, non
 * scalari, quindi non modellabili con lo stesso schema dichiarativo
 * (controllo/default/sanitizzatore per singolo valore) usato qui.
 *
 * Ogni chiave scalare è identificata da un **nome breve** (es. `title`,
 * `next_bg`), mai dalla chiave di post meta completa: `meta_key()` calcola
 * quest'ultima una sola volta, così `Form\FormSettingsRepository` (unico
 * consumatore diretto di questa classe) e i suoi chiamanti (`Frontend\FormRenderer`,
 * `Submission\SubmissionController`, `Submission\ClassicSubmissionHandler`,
 * `Admin\MetaBoxes\FormSettingsMetaBox`) non ripetono mai `_logicoo_form_*`
 * letteralmente — stesso principio "fonte unica" già applicato altrove nel
 * progetto (`Settings\SettingsSchema`, `Support\Nonces`).
 */
final class FormMetaSchema {

	/**
	 * Chiave del post meta che contiene la struttura (pagine/campi) del
	 * formulario, in formato JSON (stringa, non un array PHP
	 * serializzato).
	 *
	 * @var string
	 */
	public const STRUCTURE_KEY = '_logicoo_form_structure';

	/**
	 * Chiave del post meta che contiene la lista delle notifiche email del
	 * formulario, in formato JSON, stesso formato di storage (stringa JSON) di
	 * `STRUCTURE_KEY`.
	 *
	 * @var string
	 */
	public const NOTIFICATIONS_KEY = '_logicoo_form_notifications';

	/**
	 * Chiave del post meta che contiene la lista delle regole di limite di
	 * invio del formulario, in formato JSON — stesso formato di storage di
	 * `NOTIFICATIONS_KEY` (docs/ARCHITECTURE.md §14.1, LI-001/LI-009), gestita
	 * a parte da `Form\LimitRuleRepository`, non tramite `config_keys()`
	 * (lista di regole ripetibili, non un'impostazione scalare).
	 *
	 * @var string
	 */
	public const LIMITS_KEY = '_logicoo_form_limits';

	/**
	 * Prefisso comune a tutte le chiavi di post meta del plugin.
	 *
	 * @var string
	 */
	private const PREFIX = '_logicoo_form_';

	/**
	 * Calcola la chiave di post meta completa a partire dal nome breve di
	 * un'impostazione dichiarata in `config_keys()`.
	 *
	 * @param string $short_key Nome breve (es. `title`).
	 * @return string
	 */
	public static function meta_key( string $short_key ): string {
		return self::PREFIX . $short_key;
	}

	/**
	 * Tutte le chiavi di post meta dichiarate (JSON + scalari), utile solo
	 * come riferimento generale — nessun consumatore attuale ne ha bisogno
	 * in blocco (`Uninstall\UninstallCleaner` non ne ha bisogno: `wp_delete_post( $id, true )`
	 * elimina già tutto il post meta associato indipendentemente dalle
	 * chiavi).
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		return array_merge(
			array( self::STRUCTURE_KEY, self::NOTIFICATIONS_KEY, self::LIMITS_KEY ),
			array_map( array( self::class, 'meta_key' ), array_keys( self::config_keys() ) )
		);
	}

	/**
	 * Etichette dei gruppi, nell'ordine in cui le sezioni vengono mostrate
	 * nella meta box "Configurazione" (`Admin\MetaBoxes\FormSettingsMetaBox`).
	 *
	 * @return array<string, string>
	 */
	public static function groups(): array {
		return array(
			'general'       => __( 'General', 'logicoo-form' ),
			'recaptcha'     => __( 'reCAPTCHA', 'logicoo-form' ),
			'progress'      => __( 'Progress bar', 'logicoo-form' ),
			'summary'       => __( 'Summary', 'logicoo-form' ),
			'buttons'       => __( 'Buttons', 'logicoo-form' ),
			'after_send'    => __( 'After submission', 'logicoo-form' ),
			'pdf'           => __( 'PDF Generation', 'logicoo-form' ),
			'save_continue' => __( 'Save and Continue', 'logicoo-form' ),
		);
	}

	/**
	 * Elenco ordinato dei nomi brevi appartenenti a un gruppo.
	 *
	 * @param string $group Identificativo del gruppo (vedi `groups()`).
	 * @return string[]
	 */
	public static function keys_by_group( string $group ): array {
		return array_keys(
			array_filter(
				self::config_keys(),
				static function ( array $definition ) use ( $group ): bool {
					return $group === $definition['group'];
				}
			)
		);
	}

	/**
	 * Applica il sanitizzatore dichiarato per un'impostazione a un valore
	 * grezzo.
	 *
	 * @param string $short_key Nome breve dell'impostazione.
	 * @param mixed  $raw       Valore grezzo da sanitizzare.
	 * @return mixed
	 *
	 * @throws \InvalidArgumentException Se `$short_key` non è un'impostazione nota.
	 */
	public static function sanitize( string $short_key, $raw ) {
		$definitions = self::config_keys();

		if ( ! isset( $definitions[ $short_key ] ) ) {
			throw new \InvalidArgumentException(
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio di eccezione interno (mai renderizzato come HTML), non output.
				sprintf( 'Unknown form setting: "%s".', $short_key )
			);
		}

		return ( $definitions[ $short_key ]['sanitize'] )( $raw );
	}

	/**
	 * Valore di default dichiarato per un'impostazione.
	 *
	 * @param string $short_key Nome breve dell'impostazione.
	 * @return mixed
	 */
	public static function default( string $short_key ) {
		return self::config_keys()[ $short_key ]['default'] ?? null;
	}

	/**
	 * Schema completo delle impostazioni scalari della meta box
	 * "Configurazione formulario": generale, reCAPTCHA, barra di
	 * avanzamento, riepilogo dinamico, pulsanti, comportamento dopo l'invio
	 * (messaggio HTML o redirect same-host validato), PDF, Salva e Continua.
	 * Costruito una volta per richiesta e per lingua (`Support\PerLocaleCache`).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function config_keys(): array {
		return PerLocaleCache::remember(
			__METHOD__,
			static function (): array {
				return self::build_config_keys();
			}
		);
	}

	/**
	 * Costruisce lo schema delle impostazioni scalari.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function build_config_keys(): array {
		return array(
			// ---- Generale -------------------------------------------------
			'title'                    => self::text_field( 'general', __( 'Internal form title', 'logicoo-form' ) ),
			'subtitle'                 => self::textarea_field( 'general', __( 'Subtitle', 'logicoo-form' ) ),
			'disable_storage'          => self::checkbox_field( 'general', __( 'Don\'t save entries (email notifications remain active)', 'logicoo-form' ) ),
			// BK-031 — stati Pending/Confirmed/Cancelled in Risposte; acceso dal builder quando si accendono i posti.
			'track_status'             => self::checkbox_field( 'general', __( 'Track the status of entries (pending, confirmed, cancelled)', 'logicoo-form' ) ),
			// BK-027 — scadenza delle risposte in attesa, in minuti (0 = mai); vale solo con gli stati accesi.
			'pending_expiry'           => array(
				'group'    => 'general',
				'label'    => __( 'Cancel entries still pending after (minutes, 0 = never; needs the status of entries)', 'logicoo-form' ),
				'control'  => 'number',
				'min'      => 0,
				'max'      => \LogicooForm\Entries\PendingExpiry::MAX_MINUTES,
				'step'     => 1,
				'default'  => 0,
				'sanitize' => static function ( $raw ): int {
					return RangeSanitizer::clamp_int( $raw, 0, \LogicooForm\Entries\PendingExpiry::MAX_MINUTES, 0 );
				},
			),
			// M-15/D-10 — una risposta "appartiene" a chi compare in questo campo: gli strumenti privacy la
			// cancellano per intero solo per quella persona; per le altre anonimizzano i soli valori che corrispondono.
			'privacy_email_field'      => array(
				'group'    => 'general',
				'label'    => __( 'Email field of the person the entry belongs to (privacy tools)', 'logicoo-form' ),
				'control'  => 'email_field',
				'default'  => '',
				'sanitize' => static function ( $raw ): string {
					$value = is_string( $raw ) ? trim( $raw ) : '';

					return 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $value ) ? $value : '';
				},
			),

			// ---- reCAPTCHA per formulario -----------------------------------
			'recaptcha_enabled'        => self::checkbox_field( 'recaptcha', __( 'Enable reCAPTCHA for this form', 'logicoo-form' ) ),
			'recaptcha_align'          => self::select_field(
				'recaptcha',
				__( 'reCAPTCHA block alignment', 'logicoo-form' ),
				array(
					'left'   => __( 'Left', 'logicoo-form' ),
					'center' => __( 'Center', 'logicoo-form' ),
				),
				'left',
				static function ( $raw ): string {
					return AlignSanitizer::sanitize( $raw, 'left' );
				}
			),

			// ---- Barra di avanzamento ---------------------------------------
			'progress_enabled'         => self::checkbox_field( 'progress', __( 'Enable the progress bar', 'logicoo-form' ) ),
			'progress_type'            => self::select_field(
				'progress',
				__( 'Type', 'logicoo-form' ),
				array(
					'percent' => __( 'Percentage', 'logicoo-form' ),
					'steps'   => __( 'Step (e.g. "Page 2 of 4")', 'logicoo-form' ),
				),
				'percent'
			),
			'progress_color'           => self::color_field( 'progress', __( 'Bar color (percentage type only)', 'logicoo-form' ), '#21759b' ),
			// Default 'none'. Un valore fuori elenco ricade su 'none' tramite
			// la whitelist di `select_field()`.
			'page_transition'          => self::select_field(
				'progress',
				__( 'Page transition animation (multi-page forms only)', 'logicoo-form' ),
				array(
					'none' => __( 'None', 'logicoo-form' ),
					'fade' => __( 'Fade', 'logicoo-form' ),
				),
				'none'
			),
			// La durata della dissolvenza è fissa (150ms) in `base.css`
			// (`.logicoo-form-page--transition-out`/`--in`): a durate più
			// lunghe l'effetto risulta brusco.

			// ---- Riepilogo dinamico (RD-001/RD-002) --
			'summary_enabled'          => self::checkbox_field( 'summary', __( 'Show a live summary of the filled-in fields', 'logicoo-form' ) ),
			'summary_position'         => self::select_field(
				'summary',
				__( 'Summary position', 'logicoo-form' ),
				array(
					'inline'    => __( 'Inline (above the buttons)', 'logicoo-form' ),
					'sidebar'   => __( 'Sidebar column', 'logicoo-form' ),
					'shortcode' => __( 'With shortcode: [logicoo_form_summary]', 'logicoo-form' ),
				),
				'inline'
			),
			// Nascondono singole righe lette da `readRows()` in `summary.js`, sia nel box RD-001 sia nella pagina di revisione RD-002 (stessa funzione di lettura).
			'summary_hide_quantity'    => self::checkbox_field( 'summary', __( 'Hide "Quantity" fields from the summary', 'logicoo-form' ) ),
			'summary_hide_total'       => self::checkbox_field( 'summary', __( 'Hide the "Total" field from the summary', 'logicoo-form' ) ),
			// Effettiva solo sui formulari con più di una pagina (verificato lato
			// client, non qui: un formulario a pagina singola è già interamente
			// visibile prima dell'invio, `docs/ARCHITECTURE.md` §12.5) — nessuno
			// show/hide dinamico nella UI in base al numero di pagine, stessa
			// semplificazione già accettata per l'intera meta box "Configurazione
			// form" (vedi il docblock di `Admin\MetaBoxes\FormSettingsMetaBox`).
			'review_enabled'           => self::checkbox_field( 'summary', __( 'Add a review step before submitting (multi-page forms only)', 'logicoo-form' ) ),

			// ---- Pulsanti ---------------------------------------------------
			'next_text'                => self::text_field( 'buttons', __( '"Next" button text', 'logicoo-form' ), __( 'Next', 'logicoo-form' ) ),
			'next_full_width'          => self::checkbox_field( 'buttons', __( 'Full-width "Next" button', 'logicoo-form' ) ),
			'next_bg'                  => self::color_field( 'buttons', __( '"Next" — background', 'logicoo-form' ), '#21759b' ),
			'next_text_color'          => self::color_field( 'buttons', __( '"Next" — text', 'logicoo-form' ), '#ffffff' ),
			'next_bg_hover'            => self::color_field( 'buttons', __( '"Next" — background on hover', 'logicoo-form' ), '#21759b' ),
			'next_text_hover'          => self::color_field( 'buttons', __( '"Next" — text on hover', 'logicoo-form' ), '#ffffff' ),
			'prev_text'                => self::text_field( 'buttons', __( '"Back" button text', 'logicoo-form' ), __( 'Back', 'logicoo-form' ) ),
			'prev_bg'                  => self::color_field( 'buttons', __( '"Back" — background', 'logicoo-form' ), '#ffffff' ),
			'prev_text_color'          => self::color_field( 'buttons', __( '"Back" — text', 'logicoo-form' ), '#464646' ),
			'prev_bg_hover'            => self::color_field( 'buttons', __( '"Back" — background on hover', 'logicoo-form' ), '#f6f7f7' ),
			'prev_text_hover'          => self::color_field( 'buttons', __( '"Back" — text on hover', 'logicoo-form' ), '#464646' ),
			'submit_text'              => self::text_field( 'buttons', __( '"Submit" button text', 'logicoo-form' ), __( 'Submit', 'logicoo-form' ) ),
			'submit_full_width'        => self::checkbox_field( 'buttons', __( 'Full-width "Submit" button', 'logicoo-form' ) ),
			'submit_bg'                => self::color_field( 'buttons', __( '"Submit" — background', 'logicoo-form' ), '#21759b' ),
			'submit_text_color'        => self::color_field( 'buttons', __( '"Submit" — text', 'logicoo-form' ), '#ffffff' ),
			'submit_bg_hover'          => self::color_field( 'buttons', __( '"Submit" — background on hover', 'logicoo-form' ), '#21759b' ),
			'submit_text_hover'        => self::color_field( 'buttons', __( '"Submit" — text on hover', 'logicoo-form' ), '#ffffff' ),
			// Pulsante "Cancella" del campo "Firma digitale": stessi 4 colori di
			// Avanti/Indietro/Invia, default uguali a "Indietro" (stesso ruolo
			// visivo: azione secondaria).
			'clear_bg'                 => self::color_field( 'buttons', __( '"Clear" (signature) — background', 'logicoo-form' ), '#ffffff' ),
			'clear_text_color'         => self::color_field( 'buttons', __( '"Clear" (signature) — text', 'logicoo-form' ), '#464646' ),
			'clear_bg_hover'           => self::color_field( 'buttons', __( '"Clear" (signature) — background on hover', 'logicoo-form' ), '#f6f7f7' ),
			'clear_text_hover'         => self::color_field( 'buttons', __( '"Clear" (signature) — text on hover', 'logicoo-form' ), '#464646' ),
			// Pulsante "Salva e continua più tardi" (SV-XXX): stessi 4 colori e
			// stessi default del pulsante "Cancella" sopra (azione secondaria).
			'save_continue_bg'         => self::color_field( 'buttons', __( '"Save and continue" — background', 'logicoo-form' ), '#ffffff' ),
			'save_continue_text_color' => self::color_field( 'buttons', __( '"Save and continue" — text', 'logicoo-form' ), '#464646' ),
			'save_continue_bg_hover'   => self::color_field( 'buttons', __( '"Save and continue" — background on hover', 'logicoo-form' ), '#f6f7f7' ),
			'save_continue_text_hover' => self::color_field( 'buttons', __( '"Save and continue" — text on hover', 'logicoo-form' ), '#464646' ),
			'button_radius'            => array(
				'group'    => 'buttons',
				'label'    => __( 'Button corner radius (px)', 'logicoo-form' ),
				'control'  => 'number',
				'min'      => 0,
				'max'      => 100,
				'step'     => 1,
				'default'  => 6,
				'sanitize' => static function ( $raw ): int {
					return RangeSanitizer::clamp_int( $raw, 0, 100, 6 );
				},
			),

			// ---- Dopo l'invio -------------------------------------------------
			'after_send'               => self::select_field(
				'after_send',
				__( 'Behavior after submission', 'logicoo-form' ),
				array(
					'message'  => __( 'Show a confirmation message', 'logicoo-form' ),
					'redirect' => __( 'Redirect to a URL', 'logicoo-form' ),
				),
				'message'
			),
			'after_url'                => array(
				'group'    => 'after_send',
				'label'    => __( 'Redirect URL', 'logicoo-form' ),
				'control'  => 'text',
				'default'  => '',
				'sanitize' => static function ( $raw ): string {
					return self::sanitize_redirect_url( $raw );
				},
			),
			'after_message'            => array(
				'group'    => 'after_send',
				'label'    => __( 'Confirmation message', 'logicoo-form' ),
				'control'  => 'html_textarea',
				'default'  => '',
				'sanitize' => static function ( $raw ): string {
					return wp_kses_post( (string) $raw );
				},
			),

			// ---- Generazione PDF (PD-001/PD-003/PD-004) ---------------------
			// Default disattivata (PD-008, docs/ARCHITECTURE.md §17.3 punto 1).
			'pdf_enabled'              => self::checkbox_field( 'pdf', __( 'Generate a PDF when the form is completed', 'logicoo-form' ) ),
			// Unico consumatore del controllo `media`.
			'pdf_logo_id'              => self::media_field( 'pdf', __( 'Logo (shown at the top of the PDF)', 'logicoo-form' ) ),
			'pdf_header_text'          => self::textarea_field( 'pdf', __( 'Custom header text (optional)', 'logicoo-form' ) ),
			'pdf_footer_text'          => self::textarea_field( 'pdf', __( 'Custom footer text (optional)', 'logicoo-form' ) ),

			// ---- Salva e Continua (SV-001) ----------------------------------
			// Default disattivata, come `pdf_enabled`.
			'save_continue_enabled'    => self::checkbox_field( 'save_continue', __( 'Enable "Save and continue later"', 'logicoo-form' ) ),
		);
	}

	/**
	 * Sanitizza un URL di redirect: accettato solo se punta allo stesso host
	 * di questo sito, altrimenti scartato (stringa vuota) — **mai accettato
	 * silenziosamente** come valore diverso da quanto digitato:
	 * `Admin\MetaBoxes\FormSettingsMetaBox::save()` confronta il valore
	 * grezzo con l'esito di questa funzione per decidere se mostrare la
	 * notice esplicita di rifiuto (`Admin\Notices`), invece di un fallimento
	 * silenzioso ("il meta semplicemente non viene aggiornato").
	 *
	 * @param mixed $raw Valore grezzo.
	 * @return string
	 */
	private static function sanitize_redirect_url( $raw ): string {
		$url = esc_url_raw( trim( (string) $raw ) );

		if ( '' === $url ) {
			return '';
		}

		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		return SafeRedirect::is_same_host( $url, $site_host ) ? $url : '';
	}

	/**
	 * @param string $group   Gruppo di appartenenza.
	 * @param string $label   Etichetta visibile.
	 * @param string $default Valore di default.
	 * @return array<string, mixed>
	 */
	private static function text_field( string $group, string $label, string $default = '' ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'text',
			'default'  => $default,
			'sanitize' => static function ( $raw ): string {
				return sanitize_text_field( (string) $raw );
			},
		);
	}

	/**
	 * @param string $group Gruppo di appartenenza.
	 * @param string $label Etichetta visibile.
	 * @return array<string, mixed>
	 */
	private static function textarea_field( string $group, string $label ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'textarea',
			'default'  => '',
			'sanitize' => static function ( $raw ): string {
				return sanitize_textarea_field( (string) $raw );
			},
		);
	}

	/**
	 * @param string $group Gruppo di appartenenza.
	 * @param string $label Etichetta visibile.
	 * @return array<string, mixed>
	 */
	private static function checkbox_field( string $group, string $label ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'checkbox',
			'default'  => '0',
			'sanitize' => static function ( $raw ): string {
				return '1' === $raw ? '1' : '0';
			},
		);
	}

	/**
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
	 * Controllo `media` (id allegato Libreria media di WordPress) — unico
	 * consumatore attuale: `pdf_logo_id` (PD-003/PD-004,
	 * `docs/ARCHITECTURE.md` §17.8). `0` significa sempre "nessuna immagine
	 * scelta", mai un id di allegato reale (WordPress non assegna mai l'id
	 * `0` a un post).
	 *
	 * **Ri-validato ad ogni lettura/scrittura** (`wp_attachment_is_image()`),
	 * non solo al momento della scelta nel picker — coerente con "impossibile
	 * leggere o salvare un valore fuori schema" già dichiarato nel docblock
	 * della classe: un id che punta a un allegato eliminato nel frattempo o
	 * mai stato un'immagine (richiesta costruita a mano, bypass del picker)
	 * ricade silenziosamente su `0`, mai propagato a `Pdf\EntryPdfBuilder`.
	 *
	 * @param string $group Gruppo di appartenenza.
	 * @param string $label Etichetta visibile.
	 * @return array<string, mixed>
	 */
	private static function media_field( string $group, string $label ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'media',
			'default'  => 0,
			'sanitize' => static function ( $raw ): int {
				$id = absint( $raw );

				return 0 !== $id && wp_attachment_is_image( $id ) ? $id : 0;
			},
		);
	}

	/**
	 * @param string                        $group    Gruppo di appartenenza.
	 * @param string                        $label    Etichetta visibile.
	 * @param array<string,string>          $options  Opzioni ammesse (valore => etichetta).
	 * @param string                        $default  Valore di default (deve essere una chiave di `$options`).
	 * @param (callable(mixed):string)|null $sanitizer Sanitizzatore custom (default: whitelist su `$options`).
	 * @return array<string, mixed>
	 */
	private static function select_field( string $group, string $label, array $options, string $default, ?callable $sanitizer = null ): array {
		return array(
			'group'    => $group,
			'label'    => $label,
			'control'  => 'select',
			'options'  => $options,
			'default'  => $default,
			'sanitize' => $sanitizer ?? static function ( $raw ) use ( $options, $default ): string {
				$value = is_string( $raw ) ? $raw : '';

				return array_key_exists( $value, $options ) ? $value : $default;
			},
		);
	}
}
