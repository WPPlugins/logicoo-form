<?php
/**
 * Intestazione "From" condivisa per le email inviate dal plugin.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Settings\SettingsRepository;

/**
 * Condivisa da `Email\NotificationMailer` e `SaveContinue\ResumeMailer`
 * (SV-XXX): una sola regola per il mittente di ogni email del plugin.
 */
final class MailFromHeader {

	/**
	 * Header `From`: mai controllabile da chi ha compilato il form (anti-spoofing). Per
	 * impostazione predefinita nome sito + indirizzo amministratore; l'amministratore può
	 * sostituirli in "Impostazioni" (`logicoo_form_mail_from_email`/`_name`), tipicamente con un
	 * indirizzo del dominio del sito, altrimenti SPF/DMARC di un mittente di un altro dominio
	 * possono far scartare le email. Il filtro `logicoo_form_mail_from` ha l'ultima parola; un
	 * indirizzo non valido torna a quello dell'amministratore. Il nome è ripulito da tag e ritorni
	 * a capo (difesa contro header injection).
	 *
	 * @return string
	 */
	public static function header(): string {
		$settings = new SettingsRepository();

		$email = (string) $settings->get( 'logicoo_form_mail_from_email' );
		$name  = (string) $settings->get( 'logicoo_form_mail_from_name' );

		if ( '' === $email ) {
			$email = (string) get_option( 'admin_email' );
		}

		if ( '' === $name ) {
			$name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ); // get_bloginfo() restituisce HTML ("&amp;"), qui serve testo.
		}

		/**
		 * Consente di sostituire mittente e nome delle email del plugin.
		 *
		 * @param array{email: string, name: string} $from Indirizzo e nome mittente.
		 */
		$from = apply_filters(
			'logicoo_form_mail_from',
			array(
				'email' => $email,
				'name'  => $name,
			)
		);

		$email = is_array( $from ) && isset( $from['email'] ) ? sanitize_email( (string) $from['email'] ) : $email;
		$name  = is_array( $from ) && isset( $from['name'] ) ? (string) $from['name'] : $name;

		if ( ! is_email( $email ) ) {
			$email = (string) get_option( 'admin_email' );
		}

		$name = str_replace( array( "\r", "\n" ), '', wp_strip_all_tags( $name ) );

		return sprintf( 'From: %1$s <%2$s>', $name, $email );
	}
}
