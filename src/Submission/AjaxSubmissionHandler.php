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
		\LogicooForm\I18n\RequestLocale::adopt_from_request();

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

		wp_send_json_success( array_merge( array( 'reference' => $result->reference() ), self::outcome_payload( $result->outcome() ) ) );
	}

	/**
	 * Esito dopo l'invio (QC-006, `SubmissionOutcome`, calcolato dal controller) nella forma che
	 * `assets/frontend/js/form-core.js` interpreta: `redirectUrl` (il client naviga lì invece di mostrare l'avviso)
	 * oppure `message` HTML (già passato da `wp_kses_post()`) al posto del messaggio generico. Stesso esito del percorso
	 * classico (`ClassicSubmissionHandler`).
	 *
	 * @param array{message: ?string, redirect: ?string, external: bool, calendar?: ?string}|null $outcome Esito dell'invio.
	 * @return array<string, string>
	 */
	private static function outcome_payload( ?array $outcome ): array {
		if ( null !== ( $outcome['redirect'] ?? null ) ) {
			return array( 'redirectUrl' => $outcome['redirect'] );
		}

		$payload = null !== ( $outcome['message'] ?? null ) ? array( 'message' => $outcome['message'] ) : array();

		// BK-043 — link firmato "Add to calendar".
		if ( null !== ( $outcome['calendar'] ?? null ) ) {
			$payload['calendarUrl'] = $outcome['calendar'];
		}

		return $payload;
	}
}
