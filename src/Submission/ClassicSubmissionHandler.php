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

		\LogicooForm\I18n\RequestLocale::adopt_from_request();

		$request = SubmissionRequest::from_globals( false );

		/** @var SubmissionController $controller */
		$controller = Plugin::instance()->container()->get( 'submission.controller' );

		if ( self::maybe_change_rows( $controller, $request ) ) {
			return;
		}

		$result = $controller->process( $request );

		if ( $result->is_success() ) {
			self::maybe_redirect_to_outcome( $result->outcome() );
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
	 * RP-009 — pulsanti "Aggiungi" (`lf_repeat_add` = id del gruppo) e "Rimuovi" (`lf_repeat_remove` = `id:chiave`)
	 * di un gruppo ripetibile: il form torna con una riga in più o in meno, senza invio. L'ancora porta alla riga
	 * aggiunta o al gruppo.
	 *
	 * @param SubmissionController $controller Controller dell'invio.
	 * @param SubmissionRequest    $request    Richiesta classica.
	 * @return bool `true` se la richiesta era un cambio di righe (e lo script è terminato).
	 */
	private static function maybe_change_rows( SubmissionController $controller, SubmissionRequest $request ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nessun dato salvato: il form si ripresenta con i valori del visitatore (stesso dato di un errore di validazione, ClassicOutcomeStore).
		$add    = isset( $_POST['lf_repeat_add'] ) && is_string( $_POST['lf_repeat_add'] ) ? sanitize_text_field( wp_unslash( $_POST['lf_repeat_add'] ) ) : '';
		$remove = isset( $_POST['lf_repeat_remove'] ) && is_string( $_POST['lf_repeat_remove'] ) ? sanitize_text_field( wp_unslash( $_POST['lf_repeat_remove'] ) ) : '';
		$post   = wp_unslash( $_POST );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' !== $add ) {
			$change = $controller->change_rows( $request, $add, null );
			$group  = $add;
		} elseif ( 1 === preg_match( '/^([A-Za-z0-9_-]{1,64}):(\d{1,3})$/', $remove, $parts ) ) {
			$change = $controller->change_rows( $request, $parts[1], (int) $parts[2] );
			$group  = $parts[1];
		} else {
			return false;
		}

		if ( null === $change ) {
			return false;
		}

		$token  = ClassicOutcomeStore::save( $request->form_id(), $change['result'] );
		$anchor = 'logicoo-form-field-' . sanitize_html_class( $group ) . '-' . $request->form_id() . '-1';

		$anchor .= null !== $change['key'] ? '-row-' . $change['key'] : '-label';

		wp_safe_redirect( add_query_arg( ClassicOutcomeStore::QUERY_PARAM, $token, SafeRedirect::return_url( is_array( $post ) ? $post : array() ) ) . '#' . $anchor );
		exit;
	}

	/**
	 * Dopo un invio riuscito con un indirizzo nell'esito (QC-006, `SubmissionOutcome`: "Dopo l'invio" del form o un
	 * addon) il visitatore va lì invece che alla pagina del form. Un indirizzo esterno è già stato ammesso solo se
	 * `https` e chiesto esplicitamente (`external`): per quello `wp_redirect()`, per gli altri `wp_safe_redirect()`.
	 *
	 * @param array{message: ?string, redirect: ?string, external: bool}|null $outcome Esito dell'invio.
	 * @return void Termina lo script se reindirizza.
	 */
	private static function maybe_redirect_to_outcome( ?array $outcome ): void {
		$url = $outcome['redirect'] ?? null;

		if ( null === $url ) {
			return;
		}

		if ( true === ( $outcome['external'] ?? false ) ) {
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- indirizzo esterno https già validato da SubmissionOutcome::sanitize(), chiesto esplicitamente da un addon.
			wp_redirect( $url );
		} else {
			wp_safe_redirect( $url );
		}

		exit;
	}
}
