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
		$from = self::from();

		return sprintf( 'From: %1$s <%2$s>', $from['name'], $from['email'] );
	}

	/**
	 * Mittente come lo vedrà chi riceve: quello del plugin dopo i filtri `wp_mail_from` e `wp_mail_from_name` che
	 * `wp_mail()` applica (per esempio un plugin SMTP che impone il proprio indirizzo). Serve all'organizzatore
	 * dell'invito `.ics` (BK-042), che un calendario confronta con il mittente reale dell'email.
	 *
	 * @internal Per `Email\NotificationMailer`: fuori dal contratto con gli addon (deciso dall'utente il 2026-11-16).
	 *
	 * @return array{email: string, name: string}
	 */
	public static function effective(): array {
		$from = self::from();

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro di WordPress, applicato come fa wp_mail().
		$email = (string) apply_filters( 'wp_mail_from', $from['email'] );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro di WordPress, applicato come fa wp_mail().
		$name = (string) apply_filters( 'wp_mail_from_name', $from['name'] );

		return array(
			'email' => is_email( $email ) ? $email : $from['email'],
			'name'  => str_replace( array( "\r", "\n" ), '', wp_strip_all_tags( $name ) ),
		);
	}

	/**
	 * Mittente del plugin (impostazioni e filtro `logicoo_form_mail_from`).
	 *
	 * @return array{email: string, name: string}
	 */
	public static function from(): array {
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

		return array(
			'email' => $email,
			'name'  => str_replace( array( "\r", "\n" ), '', wp_strip_all_tags( $name ) ),
		);
	}
}
