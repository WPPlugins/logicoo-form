<?php
/**
 * Shortcode di incorporamento di un formulario.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\ViewsRepository;
use LogicooForm\Fields\UnregisteredFields;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\LimitRuleRepository;
use LogicooForm\PostType\FormPostType;
use LogicooForm\SaveContinue\ResumeResolver;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Support\AnonymousSessionToken;

/**
 * Gestisce `[logicoo_form id="X"]`: fail-safe silenzioso — nessun
 * errore visibile, nessuna interruzione del layout della pagina ospitante —
 * se il formulario non esiste, non è pubblicato, non è del tipo corretto, o
 * non ha nessuna pagina attiva (`FormStructure::active_pages()`, stesso
 * filtro usato ovunque).
 *
 * **ST-002**: unico punto di rilevazione delle viste aggregate (una per
 * `form_id`+giorno, mai per singola visita) — registrata solo qui, dopo aver
 * confermato che lo shortcode produce davvero un formulario reale, mai per
 * uno shortcode che risulterebbe comunque in una stringa vuota. Mantiene
 * `FormRenderer::render()` puro (solo markup, nessun effetto collaterale),
 * vedi docs/ARCHITECTURE.md §13.3.
 *
 * **Salva e Continua (SV-XXX)**: risolve un eventuale link di
 * ripresa (`SaveContinue\ResumeResolver::resolve()`) prima di chiamare `FormRenderer::render()`, per ogni
 * formulario indiscriminatamente (la risoluzione stessa verifica che il token appartenga a *questo*
 * `form_id`, `docs/ARCHITECTURE.md` §19.7) — non solo per i formulari con `save_continue_enabled` attivo,
 * coerente col fatto che un link scaduto/di un altro form deve comunque produrre l'avviso corretto (SV-006)
 * invece di un rendering silenziosamente diverso a seconda dell'impostazione corrente.
 */
final class ShortcodeRenderer {

	/**
	 * Registra lo shortcode.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_shortcode( FormPostType::SHORTCODE_TAG, array( self::class, 'render' ) );
	}

	/**
	 * @param array<string, mixed>|string $atts Attributi grezzi dello shortcode.
	 * @return string
	 */
	public static function render( $atts ): string {
		$atts = shortcode_atts(
			array( 'id' => 0 ),
			is_array( $atts ) ? $atts : array(),
			FormPostType::SHORTCODE_TAG
		);

		$form_id = absint( $atts['id'] );
		$form    = $form_id > 0 ? get_post( $form_id ) : null;

		if ( null === $form || FormPostType::POST_TYPE !== $form->post_type || 'publish' !== $form->post_status ) {
			return '';
		}

		$pages = ( new FormRepository() )->get_resolved_active_pages( $form_id );

		if ( array() === $pages ) {
			return '';
		}

		// UT-003 — un campo sempre visibile di un addon non attivo farebbe rifiutare ogni invio (UT-001): al posto del
		// form, solo l'avviso. Nessuna vista nelle statistiche e nessun aggancio per gli addon, perché il form non c'è.
		$always_visible = UnregisteredFields::always_visible( UnregisteredFields::from_pages( $pages ) );

		if ( array() !== $always_visible ) {
			Assets::ensure_enqueued();

			return UnavailableNotice::form( $always_visible );
		}

		// QC-012 — stessa cosa per una funzione accesa e necessaria il cui addon manca o non può servirla.
		$missing_features = FormFeatures::missing_required( $form_id );

		if ( array() !== $missing_features ) {
			Assets::ensure_enqueued();

			return UnavailableNotice::features( $missing_features );
		}

		self::maybe_record_view( $form_id );
		self::maybe_issue_session_token( $form_id );

		/*
		 * Rete di sicurezza per CSS/JS: `Assets::maybe_enqueue()` (agganciata
		 * a `wp_enqueue_scripts`) copre già il caso comune leggendo
		 * `post_content`, ma non vede uno shortcode il cui testo letterale non
		 * vi compare — es. l'elemento "Codice HTML" di WPBakery Page Builder,
		 * che lo memorizza codificato e lo decodifica solo qui, a runtime
		 * (vedi il commento in cima a `Frontend\Assets`). Richiamato
		 * incondizionatamente qui, dove lo shortcode ha appena confermato di
		 * produrre davvero un formulario reale (mai per uno che risulterebbe
		 * comunque in una stringa vuota) — idempotente, nessun costo se il
		 * pre-scan aveva già fatto il proprio lavoro.
		 */
		Assets::ensure_enqueued();

		$resume = ResumeResolver::resolve( $form_id );

		if ( $resume->is_valid() && '' !== $resume->token() ) {
			/**
			 * Form aperto da un link di ripresa valido (DR-001): per esempio il timer di un quiz che riprende da dove
			 * era la bozza. Prima del markup, così l'addon può usarlo nei propri filtri della pagina.
			 *
			 * @since 1.5.0
			 *
			 * @param string $token_hash SHA-256 del token di ripresa, lo stesso di `logicoo_form_draft_saved`.
			 * @param int    $form_id    Id del form.
			 */
			do_action( 'logicoo_form_draft_resumed', hash( 'sha256', $resume->token() ), $form_id );
		}

		/**
		 * Un form sta per essere renderizzato, ovunque si trovi lo shortcode
		 * (contenuto, widget, blocco, template): un addon accoda qui i propri
		 * script e stili, senza dover leggere `post_content`.
		 *
		 * @param int                              $form_id Id del form.
		 * @param array<int, array<string, mixed>> $pages   Pagine attive del form.
		 */
		do_action( 'logicoo_form_form_rendered', $form_id, $pages );

		$render = static function () use ( $form_id, $pages, $resume ): string {
			return ( new FormRenderer() )->render( $form_id, $pages, $resume );
		};

		/*
		 * ML-006 (M4b) — un form ripreso da un link di "Salva e continua" si mostra nella lingua della pagina da cui la
		 * bozza è stata salvata, anche se il link apre una pagina in un'altra lingua (ritorno sulla home, widget): testi,
		 * catalogo del JavaScript e campo `logicoo_form_locale`, quindi anche invio, email e risposta. Lingua non più
		 * attiva o uguale a quella della pagina: rendering normale.
		 */
		$locale = $resume->is_valid() ? $resume->locale() : '';

		if ( '' !== $locale && \LogicooForm\I18n\RequestLocale::current() !== $locale && \LogicooForm\I18n\Locale::is_active( $locale ) ) {
			return (string) \LogicooForm\I18n\Locale::run_in( $locale, $render );
		}

		return $render();
	}

	/**
	 * Registra una vista per il formulario, solo con la pagina "Statistiche" attiva (unica a leggere le viste:
	 * con le Statistiche spente nessuna scrittura per ogni visita, M-14) e a meno che l'utente corrente possa
	 * modificarlo — un amministratore/editor che apre la propria pagina di test per verificare il formulario non
	 * deve gonfiare il conteggio delle visite reali (docs/ARCHITECTURE.md §13.3).
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @return void
	 */
	private static function maybe_record_view( int $form_id ): void {
		if ( '1' !== ( new SettingsRepository() )->get( 'logicoo_form_enable_statistics_page' ) ) {
			return;
		}

		if ( current_user_can( 'edit_post', $form_id ) ) {
			return;
		}

		( new ViewsRepository() )->record_view( $form_id );
	}

	/**
	 * Emette (o rinnova, se già presente) il cookie di sessione anonima
	 * **solo** se il formulario ha almeno una regola `session` attiva (LI-003,
	 * docs/ARCHITECTURE.md §14.7) — principio di minimizzazione già applicato
	 * altrove nel progetto (nessun cookie impostato su un formulario che non
	 * ne ha bisogno). `AnonymousSessionToken::resolve()` non fa nulla se un
	 * token valido è già presente (nessuna riemissione inutile).
	 *
	 * @param int $form_id Identificativo del formulario.
	 * @return void
	 */
	private static function maybe_issue_session_token( int $form_id ): void {
		$limits = ( new LimitRuleRepository() )->get_limits( $form_id );

		foreach ( $limits as $limit ) {
			if ( ! empty( $limit['enabled'] ) && 'session' === ( $limit['type'] ?? '' ) ) {
				AnonymousSessionToken::resolve();
				return;
			}
		}
	}
}
