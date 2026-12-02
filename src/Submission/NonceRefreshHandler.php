<?php
/**
 * Rinnovo dei nonce pubblici di un formulario, via AJAX.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\SaveContinue\SaveProgressHandler;
use LogicooForm\Support\Nonces;

/**
 * Su una pagina servita da una cache di pagina (o rimasta aperta a lungo) i
 * nonce stampati nell'HTML scadono (12–24 h) e ogni invio verrebbe rifiutato.
 * Questo endpoint pubblico restituisce nonce freschi per il formulario
 * indicato: il JS lo chiama una sola volta quando il server segnala un nonce
 * non valido (`SubmissionController::CODE_INVALID_NONCE`) e ripete l'invio.
 *
 * Non richiede a sua volta un nonce (sarebbe scaduto anche lui) né una
 * capability: il nonce restituito è legato all'utente/sessione di chi chiama
 * (cookie), quindi non è utilizzabile da un altro visitatore, e la risposta
 * non è leggibile da un altro dominio (nessun header CORS). Espone solo nonce
 * di un formulario pubblicato.
 */
final class NonceRefreshHandler {

	/**
	 * Nome dell'azione AJAX (`$_POST['action']`).
	 *
	 * @var string
	 */
	public const ACTION = 'logicoo_form_refresh_nonce';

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
	 * @return void
	 */
	public static function handle(): void {
		\LogicooForm\I18n\RequestLocale::adopt_from_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- endpoint di rinnovo: per definizione non può richiedere un nonce (quello del client è scaduto); restituisce solo nonce legati alla sessione del chiamante.
		$form_id = isset( $_POST[ SubmissionRequest::FIELD_FORM_ID ] ) ? absint( wp_unslash( $_POST[ SubmissionRequest::FIELD_FORM_ID ] ) ) : 0;
		$form    = $form_id > 0 ? get_post( $form_id ) : null;

		if ( null === $form || FormPostType::POST_TYPE !== $form->post_type || 'publish' !== $form->post_status ) {
			wp_send_json_error();
		}

		/** @var FormSettingsRepository $form_settings */
		$form_settings = Plugin::instance()->container()->get( 'form.settings_repository' );

		$nonces = array(
			SubmissionRequest::FIELD_NONCE => wp_create_nonce( Nonces::submission( $form_id ) ),
		);

		if ( '1' === (string) $form_settings->get( $form_id, 'save_continue_enabled' ) ) {
			$nonces[ SaveProgressHandler::FIELD_NONCE ] = wp_create_nonce( Nonces::save_progress( $form_id ) );
		}

		/**
		 * Consente a un addon di aggiungere i propri nonce (nome del campo hidden => valore).
		 *
		 * @param array<string, string> $nonces  Nonce da restituire.
		 * @param int                   $form_id ID del formulario.
		 */
		$nonces = apply_filters( 'logicoo_form_refreshed_nonces', $nonces, $form_id );

		wp_send_json_success( array( 'nonces' => $nonces ) );
	}
}
