<?php
/**
 * Adattatore di trasporto: submission via POST classico (fallback no-JS).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Plugin;

/**
 * Adattatore sottile attorno a `SubmissionController::process()`, garanzia
 * strutturale di REQ-T-04 (docs/ARCHITECTURE.md §4.11 punto 4): si aggancia
 * a `template_redirect`, attivo solo
 * se il marcatore `logicoo_form_submit` è presente nel POST — quando il JS
 * di enhancement intercetta l'invio e lo instrada via AJAX (`preventDefault()`
 * sul submit nativo, `assets/frontend/js/form-core.js`), questo
 * hook non riceve mai quella richiesta e resta inerte: nessuna doppia
 * elaborazione della stessa submission.
 *
 * Traduce il `SubmissionResult` condiviso in un redirect PRG (Post/Redirect/Get):
 * verso l'URL configurato per il formulario se `after_send===redirect`
 * (`maybe_redirect_to_configured_url()`), altrimenti verso la
 * pagina del form (P-04: campo `_logicoo_form_return`, poi Referer same-host,
 * poi home — `SafeRedirect::return_url()`) con il solo token dell'esito
 * (`ClassicOutcomeStore`, B-08) e l'ancora del form.
 */
final class ClassicSubmissionHandler {

	/**
	 * Nome del campo hidden marcatore di una submission classica (assente
	 * quando il JS ha intercettato l'invio e lo ha instradato via AJAX).
	 *
	 * @var string
	 */
	public const SUBMIT_MARKER = 'logicoo_form_submit';

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_handle' ) );
	}

	/**
	 * Gestisce la richiesta se e solo se porta il marcatore di submission
	 * classica; altrimenti non fa nulla (rete di sicurezza, mai il percorso
	 * primario quando JS è disponibile).
	 *
	 * @return void
	 */
	public static function maybe_handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo marcatore di presenza; il nonce reale è verificato da SubmissionController::process() tramite SubmissionRequest::from_globals().
		if ( ! isset( $_POST[ self::SUBMIT_MARKER ] ) ) {
			return;
		}

		$request = SubmissionRequest::from_globals( false );

		/** @var SubmissionController $controller */
		$controller = Plugin::instance()->container()->get( 'submission.controller' );
		$result     = $controller->process( $request );

		if ( $result->is_success() && self::maybe_redirect_to_configured_url( $request->form_id() ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato da SubmissionController::process(); qui si legge solo l'URL di ritorno, accettato solo se punta a questo sito.
		$post     = wp_unslash( $_POST );
		$token    = ClassicOutcomeStore::save( $request->form_id(), $result );
		$redirect = add_query_arg( ClassicOutcomeStore::QUERY_PARAM, $token, SafeRedirect::return_url( is_array( $post ) ? $post : array() ) );

		// M-21 — la bozza di ripresa è stata cancellata: il suo token non torna nella pagina (return_url lo toglie).
		wp_safe_redirect( $redirect . '#logicoo-form-' . $request->form_id() );
		exit;
	}

	/**
	 * Se il formulario è configurato per reindirizzare a un URL dopo l'invio
	 * riuscito (`Form\FormSettingsRepository`), redirige direttamente
	 * lì invece che alla pagina del form, quando
	 * `after_send===redirect` e l'URL configurato è same-host.
	 * L'URL è già garantito same-host da `Form\FormMetaSchema::sanitize_redirect_url()`
	 * al momento del salvataggio (mai un valore esterno arrivato fin qui).
	 *
	 * @param int $form_id ID del formulario.
	 * @return bool `true` se il redirect è stato eseguito (e lo script è terminato).
	 */
	private static function maybe_redirect_to_configured_url( int $form_id ): bool {
		/** @var FormSettingsRepository $form_settings */
		$form_settings = Plugin::instance()->container()->get( 'form.settings_repository' );

		if ( 'redirect' !== $form_settings->get( $form_id, 'after_send' ) ) {
			return false;
		}

		$url = (string) $form_settings->get( $form_id, 'after_url' );

		if ( '' === $url ) {
			return false;
		}

		wp_safe_redirect( $url );
		exit;
	}
}
