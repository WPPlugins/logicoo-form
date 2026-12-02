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
		// ML-006 — composta e inviata nella lingua della pagina da cui si salva (anche per il plugin di traduzione).
		return (bool) \LogicooForm\I18n\Locale::run_in(
			\LogicooForm\I18n\RequestLocale::current(),
			function () use ( $to, $resume_url, $form_id ): bool {
				return $this->compose_and_send( $to, $resume_url, $form_id );
			}
		);
	}

	/**
	 * Composizione e invio.
	 *
	 * @param string $to         Indirizzo.
	 * @param string $resume_url Link di ripresa.
	 * @param int    $form_id    Id del form.
	 * @return bool
	 */
	private function compose_and_send( string $to, string $resume_url, int $form_id ): bool {
		$subject = __( 'Continue filling in your form', 'logicoo-form' );

		$body = sprintf(
			/* translators: %s: link to resume filling in the form. */
			__( 'You can continue filling in the form from where you left off using this link: %s', 'logicoo-form' ),
			$resume_url
		);

		$headers = array( MailFromHeader::header() );

		// ML-011 — il link contiene il token di ripresa: nessun plugin di traduzione lo legge o lo salva (`I18n\OwnMail`).
		$sent = \LogicooForm\I18n\OwnMail::send(
			static function () use ( $to, $subject, $body, $headers ): bool {
				return wp_mail( $to, $subject, $body, $headers );
			}
		);

		if ( ! $sent ) {
			Logger::error( sprintf( 'wp_mail() returned false for the resume email of form #%d.', $form_id ) );
		}

		return $sent;
	}
}
