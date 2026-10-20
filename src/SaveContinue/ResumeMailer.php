<?php
/**
 * Invio dell'email col link di ripresa (Salva e Continua).
 *
 * @package LogicooForm
 */

namespace LogicooForm\SaveContinue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Logging\Logger;
use LogicooForm\Support\MailFromHeader;

/**
 * Riusa `wp_mail()` con lo stesso header anti-spoofing di
 * `Email\NotificationMailer` (`Support\MailFromHeader`). Corpo dell'email in
 * testo semplice col link di ripresa — nessun HTML/template
 * personalizzabile, a differenza delle notifiche configurabili di
 * `Email\NotificationRepository` (`docs/ARCHITECTURE.md` §19.8).
 */
final class ResumeMailer {

	/**
	 * @param string $to          Indirizzo email fornito dal prompt dedicato.
	 * @param string $resume_url  Link di ripresa completo (pagina del form + `?logicoo_form_resume={token}`).
	 * @param int    $form_id     Id del formulario, solo per il messaggio di log in caso di fallimento (mai dati personali).
	 * @return bool `true` se `wp_mail()` ha restituito `true`.
	 */
	public function send( string $to, string $resume_url, int $form_id ): bool {
		$subject = __( 'Continue filling in your form', 'logicoo-form' );

		$body = sprintf(
			/* translators: %s: link to resume filling in the form. */
			__( 'You can continue filling in the form from where you left off using this link: %s', 'logicoo-form' ),
			$resume_url
		);

		$headers = array( MailFromHeader::header() );

		$sent = wp_mail( $to, $subject, $body, $headers );

		if ( ! $sent ) {
			Logger::error( sprintf( 'wp_mail() returned false for the resume email of form #%d.', $form_id ) );
		}

		return $sent;
	}
}
