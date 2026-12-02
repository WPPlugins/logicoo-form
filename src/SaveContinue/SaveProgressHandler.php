<?php
/**
 * Endpoint AJAX pubblico per il salvataggio di una bozza (Salva e Continua).
 *
 * @package LogicooForm
 */

namespace LogicooForm\SaveContinue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\SaveContinueRepository;
use LogicooForm\Fields\FieldTypeRegistry;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Fields\SensitiveFields;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Sanitization\IpSanitizer;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Settings\SettingsSchema;
use LogicooForm\Submission\SafeRedirect;
use LogicooForm\Submission\SubmissionController;
use LogicooForm\Submission\SubmissionRequest;
use LogicooForm\Submission\VisibleFields;
use LogicooForm\Support\Nonces;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Si aggancia a `wp_ajax_logicoo_form_save_progress`/`wp_ajax_nopriv_logicoo_form_save_progress`
 * (endpoint pubblico per natura, stesso pattern di trasporto di
 * `Submission\AjaxSubmissionHandler`, `docs/ARCHITECTURE.md` §19.4). A
 * differenza della submission reale, questa è per costruzione l'unico
 * adattatore di trasporto: nessun fallback POST classico (SV-012, richiede
 * sempre JavaScript).
 *
 * Ordine delle verifiche (§19.4): formulario di destinazione valido → nonce
 * dedicato (`Nonces::save_progress()`, breve durata, distinto dal link di
 * ripresa che non può usarne uno) → limite di frequenza dedicato
 * (`ResumeRateLimiter`, mai il rate limiting della submission reale) → tutte
 * **prima di qualunque scrittura**, stesso principio già seguito da
 * `Submission\SubmissionController::process()`.
 *
 * **Campi inviati da `save-continue.js`** (§19.9):
 * - `SubmissionRequest::FIELD_FORM_ID` — stesso nome già in uso per la
 *   submission reale, nessun nuovo contratto per il form id;
 * - `self::FIELD_NONCE` — nonce dedicato (§19.4), distinto dal nonce di
 *   submission anche se emesso nello stesso markup del form;
 * - `self::FIELD_PAGE_INDEX` — indice della pagina raggiunta al momento del
 *   click, popolato dal JS (`Controller.currentPageIndex`);
 * - `self::FIELD_EMAIL` — indirizzo email del prompt dedicato (SV-003), non
 *   un campo del form stesso.
 *
 * **URL della pagina del form** (per costruire il link di ripresa, §19.4
 * punto 4, M-21): `Submission\SafeRedirect::return_url()`, cioè il campo
 * di ritorno scritto da `Frontend\FormRenderer` se punta a questo sito,
 * altrimenti il Referer same-host, altrimenti la home — un visitatore non
 * può far includere un URL di un altro sito nel corpo di un'email inviata
 * da questo sito.
 */
final class SaveProgressHandler {

	/**
	 * Nome dell'azione AJAX (`$_POST['action']`).
	 *
	 * @var string
	 */
	public const ACTION = 'logicoo_form_save_progress';

	/**
	 * Nome del campo hidden col nonce dedicato di salvataggio.
	 *
	 * @var string
	 */
	public const FIELD_NONCE = 'logicoo_form_save_progress_nonce';

	/**
	 * Nome del campo hidden con l'indice della pagina raggiunta.
	 *
	 * @var string
	 */
	public const FIELD_PAGE_INDEX = 'logicoo_form_page_index';

	/**
	 * Nome del campo con l'indirizzo email del prompt dedicato (SV-003).
	 *
	 * @var string
	 */
	public const FIELD_EMAIL = 'logicoo_form_resume_email';

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Gestisce la richiesta AJAX. Termina sempre l'esecuzione
	 * (`wp_send_json_success()`/`wp_send_json_error()` chiamano `wp_die()`
	 * internamente), stesso comportamento di `AjaxSubmissionHandler::handle()`.
	 *
	 * @return void
	 */
	public static function handle(): void {
		\LogicooForm\I18n\RequestLocale::adopt_from_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- raccolta grezza della richiesta; il nonce dedicato (letto sotto) è verificato subito dopo.
		$raw_post = wp_unslash( $_POST );
		$post     = is_array( $raw_post ) ? $raw_post : array();

		$form_id = isset( $post[ SubmissionRequest::FIELD_FORM_ID ] ) ? absint( $post[ SubmissionRequest::FIELD_FORM_ID ] ) : 0;
		$form    = $form_id > 0 ? get_post( $form_id ) : null;

		if ( null === $form || FormPostType::POST_TYPE !== $form->post_type || 'publish' !== $form->post_status ) {
			wp_send_json_error( array( 'errors' => array( self::generic_error() ) ) );
		}

		/** @var FormSettingsRepository $form_settings */
		$form_settings = Plugin::instance()->container()->get( 'form.settings_repository' );

		// AU-B2 — il salvataggio deve essere ancora attivo per questo formulario (un nonce già emesso vale fino a 24 h).
		if ( '1' !== (string) $form_settings->get( $form_id, 'save_continue_enabled' ) ) {
			wp_send_json_error( array( 'errors' => array( self::generic_error() ) ) );
		}

		$nonce = isset( $post[ self::FIELD_NONCE ] ) ? sanitize_text_field( (string) $post[ self::FIELD_NONCE ] ) : '';

		if ( ! wp_verify_nonce( $nonce, Nonces::save_progress( $form_id ) ) ) {
			wp_send_json_error(
				array(
					'errors' => array( self::generic_error() ),
					'code'   => SubmissionController::CODE_INVALID_NONCE,
				)
			);
		}

		/** @var SettingsRepository $settings */
		$settings = Plugin::instance()->container()->get( 'settings.repository' );

		/** @var ResumeRateLimiter $rate_limiter */
		$rate_limiter = Plugin::instance()->container()->get( 'save_continue.rate_limiter' );

		if ( ! $rate_limiter->check( IpSanitizer::resolve_remote_ip(), $form_id ) ) {
			wp_send_json_error( array( 'errors' => array( self::rate_limited_error() ) ) );
		}

		$email = isset( $post[ self::FIELD_EMAIL ] ) ? sanitize_email( (string) $post[ self::FIELD_EMAIL ] ) : '';

		if ( '' === $email || ! is_email( $email ) ) {
			wp_send_json_error( array( 'errors' => array( self::invalid_email_error() ) ) );
		}

		if ( ! $rate_limiter->check_email( $email, $form_id ) ) {
			wp_send_json_error( array( 'errors' => array( self::rate_limited_error() ) ) );
		}

		/** @var FormRepository $forms */
		$forms        = Plugin::instance()->container()->get( 'form.repository' );
		$structure    = $forms->get_resolved_structure( $form_id );
		$fields_by_id = ServerValidationPipeline::flatten_fields( $structure );

		$request   = SubmissionRequest::from_globals( true );
		$submitted = ServerValidationPipeline::collect_submitted_values( $fields_by_id, $request );
		// ML-006 (M4b) — la lingua della pagina resta con la bozza: form ripreso in quella lingua (`DraftLocale`).
		$entry_data = DraftLocale::with( self::draft_data( $form_id, $fields_by_id, $submitted, (string) $settings->get( 'logicoo_form_repeater_ceiling' ) ) );

		$page_index = isset( $post[ self::FIELD_PAGE_INDEX ] ) ? absint( $post[ self::FIELD_PAGE_INDEX ] ) : 0;
		$token      = ResumeTokenGenerator::generate();

		// `max(1, ...)`: la validità è sempre obbligatoria (SV-007) — lo schema
		// (`min=1`) già lo impedisce da UI, questa è solo la seconda linea di
		// difesa se l'option venisse comunque forzata a un valore fuori schema.
		$retention_days = max( 1, (int) $settings->get( SettingsSchema::SAVE_CONTINUE_RETENTION_DAYS_KEY ) );
		$expires_at     = gmdate( 'Y-m-d H:i:s', time() + $retention_days * DAY_IN_SECONDS );

		/** @var SaveContinueRepository $repository */
		$repository = Plugin::instance()->container()->get( 'save_continue.repository' );
		$repository->insert( $form_id, $token, $page_index, $entry_data, $email, $expires_at );

		// M-21 — pagina del form dal campo di ritorno (same-host), poi dal Referer.
		$resume_url = add_query_arg( ResumeResolver::QUERY_PARAM, $token, SafeRedirect::return_url( $post ) );

		/** @var ResumeMailer $mailer */
		$mailer = Plugin::instance()->container()->get( 'save_continue.mailer' );

		if ( ! $mailer->send( $email, $resume_url, $form_id ) ) {
			wp_send_json_error( array( 'errors' => array( self::mail_failed_error() ) ) );
		}

		/**
		 * Bozza di "Salva e continua" salvata e link spedito (QC-016): per esempio la pausa del timer di un quiz.
		 * Nessun valore dei campi: solo l'hash del token, lo stesso conservato nel database.
		 *
		 * @since 1.4.0
		 *
		 * @param string $token_hash SHA-256 del token di ripresa.
		 * @param int    $form_id    Id del form.
		 */
		do_action( 'logicoo_form_draft_saved', hash( 'sha256', $token ), $form_id );

		wp_send_json_success( array( 'message' => self::success_message() ) );
	}

	/**
	 * Dati della bozza (RP-018): i gruppi passano dalla stessa forma espansa dell'invio (`Form\RepeaterExpander`), così
	 * ogni campo di una riga è sanitizzato come fuori dal gruppo, e tornano nella forma a righe, come in una risposta.
	 * Righe oltre il massimo scartate (una bozza non dà errori); gruppi tolti con la funzione spenta (RP-001).
	 *
	 * @param int                                 $form_id      Id del form.
	 * @param array<string, array<string, mixed>> $fields_by_id Campi di primo livello.
	 * @param array<string, mixed>                $submitted    Valori grezzi inviati.
	 * @param string                              $ceiling      Impostazione del tetto delle righe.
	 * @return array<string, mixed>
	 */
	private static function draft_data( int $form_id, array $fields_by_id, array $submitted, string $ceiling ): array {
		$enabled = FormFeatures::is_enabled( $form_id, RepeaterField::TYPE );
		$ceiling = RepeaterField::ceiling( $ceiling );

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( $enabled && RepeaterField::TYPE === ( $field['type'] ?? '' ) && is_array( $submitted[ $field_id ] ?? null ) ) {
				$submitted[ $field_id ] = array_slice( $submitted[ $field_id ], 0, RepeaterField::bounds( $field, $ceiling )[1], true );
			}
		}

		$expanded = RepeaterExpander::expand(
			$fields_by_id,
			$submitted,
			array(
				'enabled' => $enabled,
				'ceiling' => $ceiling,
			)
		);

		return RepeaterExpander::fold( self::sanitize_entry_data( $expanded['fields_by_id'], $expanded['submitted'] ), $expanded['fields_by_id'] );
	}

	/**
	 * Sanitizza i valori di campo per tipo (riusando gli stessi
	 * `Fields\*::sanitize_value()` già esistenti) — **senza mai chiamare
	 * `validate()`**: un campo vuoto/malformato è sanitizzato comunque,
	 * semplicemente salvato così com'è (SV-010). Esclude i tipi puramente
	 * visivi (`section`/`html`, nessun dato reale), `file` (SV-011: nessun
	 * upload coinvolto in questo salvataggio) e `signature` (A-02: la firma non
	 * si ripristina nel `<canvas>` alla ripresa, e il PNG scritto da
	 * `SignatureField::sanitize_value()` resterebbe su disco senza proprietario). Come per l'invio (M-05), solo i
	 * campi visibili per i valori inviati; un valore di forma non valida
	 * (array non ammesso, troppo lungo) non entra nella bozza.
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi noti, indicizzati per id.
	 * @param array<string, mixed>                $submitted    Valori grezzi inviati, indicizzati per id.
	 * @return array<string, mixed>
	 */
	private static function sanitize_entry_data( array $fields_by_id, array $submitted ): array {
		$data = array();

		foreach ( VisibleFields::resolve( $fields_by_id, $submitted ) as $field_id => $field ) {
			$type = (string) ( $field['type'] ?? '' );

			// UR-C1 — un valore sensibile non entra mai in una bozza.
			if ( in_array( $type, array( 'section', 'html', 'file', 'signature' ), true ) || SensitiveFields::is_type( $type ) ) {
				continue;
			}

			$field_type = FieldTypeRegistry::get( $type );

			if ( null === $field_type || null !== ServerValidationPipeline::shape_error( $field, $field_type, $submitted[ $field_id ] ?? '' ) ) {
				continue;
			}

			$context = array(
				'submitted'    => $submitted,
				'fields_by_id' => $fields_by_id,
			);

			$data[ $field_id ] = $field_type->sanitize_value( $submitted[ $field_id ] ?? '', $field, $context );
		}

		return $data;
	}

	/**
	 * @return string
	 */
	private static function generic_error(): string {
		return __( 'Unable to save progress: invalid form or unsafe request.', 'logicoo-form' );
	}

	/**
	 * @return string
	 */
	private static function rate_limited_error(): string {
		return __( 'You\'ve reached the maximum number of resume emails you can request. Please try again later.', 'logicoo-form' );
	}

	/**
	 * @return string
	 */
	/**
	 * VE — lo stesso testo nel catalogo del form, per il controllo nel browser (`save-continue.js`).
	 *
	 * @return string
	 */
	public static function invalid_email_message(): string {
		return self::invalid_email_error();
	}

	/**
	 * @return string
	 */
	private static function invalid_email_error(): string {
		return __( 'Enter a valid email address to receive the resume link.', 'logicoo-form' );
	}

	/**
	 * @return string
	 */
	private static function mail_failed_error(): string {
		return __( 'Progress saved, but the resume link email could not be sent. Please try again.', 'logicoo-form' );
	}

	/**
	 * @return string
	 */
	private static function success_message(): string {
		return __( 'Progress saved. Check your email for the resume link.', 'logicoo-form' );
	}
}
