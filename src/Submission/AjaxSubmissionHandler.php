<?php
/**
 * Adattatore di trasporto: submission via AJAX.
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
 * Adattatore sottile attorno a `SubmissionController::process()` (docs/ARCHITECTURE.md
 * §4.11 punto 3): si aggancia a `wp_ajax_logicoo_form_submit`/
 * `wp_ajax_nopriv_logicoo_form_submit` (endpoint pubblico per natura,
 * nessuna capability richiesta — la sicurezza della richiesta è il nonce di
 * submission, verificato dentro `SubmissionController::process()`),
 * costruisce la stessa `SubmissionRequest` che userebbe il fallback POST
 * classico, e traduce il `SubmissionResult` in JSON. Nessuna logica di
 * business qui: è compito esclusivo del controller condiviso.
 */
final class AjaxSubmissionHandler {

	/**
	 * Nome dell'azione AJAX (`$_POST['action']`).
	 *
	 * @var string
	 */
	public const ACTION = 'logicoo_form_submit';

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
	 * Gestisce la richiesta AJAX: costruisce la richiesta, la passa al
	 * controller condiviso, risponde in JSON. Termina sempre l'esecuzione
	 * (`wp_send_json_success()`/`wp_send_json_error()` chiamano `wp_die()`
	 * internamente, comportamento standard di WordPress per `admin-ajax.php`).
	 *
	 * @return void
	 */
	public static function handle(): void {
		$request = SubmissionRequest::from_globals( true );

		/** @var SubmissionController $controller */
		$controller = Plugin::instance()->container()->get( 'submission.controller' );
		$result     = $controller->process( $request );

		if ( ! $result->is_success() ) {
			wp_send_json_error(
				array(
					'errors'       => $result->errors(),
					'code'         => $result->code(),
					// M-17 — gli stessi messaggi per id di campo, per chi volesse mostrarli accanto ai campi.
					'field_errors' => (object) $result->field_errors(),
				)
			);
		}

		wp_send_json_success(
			array_merge(
				array( 'reference' => $result->reference() ),
				self::after_send_payload( $request->form_id() )
			)
		);
	}

	/**
	 * Traduce il comportamento "dopo l'invio" configurato per il formulario
	 * (`Form\FormSettingsRepository`) in un frammento della risposta
	 * JSON che `assets/frontend/js/form-core.js` sa interpretare: un
	 * `redirectUrl` (il client naviga lì, invece di mostrare la notice
	 * inline) oppure un `message` HTML personalizzato (già filtrato con
	 * `wp_kses_post()` al salvataggio) al posto del messaggio generico di
	 * default — stesso comportamento del percorso POST classico
	 * (`ClassicSubmissionHandler::maybe_redirect_to_configured_url()`), qui
	 * risolto autonomamente da questo adattatore invece che dal controller
	 * condiviso (concern di presentazione specifico del trasporto, non di
	 * business logic).
	 *
	 * @param int $form_id ID del formulario.
	 * @return array<string, string>
	 */
	private static function after_send_payload( int $form_id ): array {
		/** @var FormSettingsRepository $form_settings */
		$form_settings = Plugin::instance()->container()->get( 'form.settings_repository' );

		if ( 'redirect' === $form_settings->get( $form_id, 'after_send' ) ) {
			$url = (string) $form_settings->get( $form_id, 'after_url' );

			if ( '' !== $url ) {
				return array( 'redirectUrl' => $url );
			}
		}

		$message = (string) $form_settings->get( $form_id, 'after_message' );

		return '' !== $message ? array( 'message' => $message ) : array();
	}
}
