<?php
/**
 * Verifica reCAPTCHA v2/v3.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Logging\Logger;
use LogicooForm\Settings\SettingsRepository;

/**
 * Verifica il token reCAPTCHA con `wp_remote_post()`
 * verso l'endpoint Google `siteverify`, secret key letta dalle impostazioni
 * globali (mai esposta lato client — solo le *site key*, pubbliche per
 * natura, finiscono nel markup del frontend). Per
 * v3: controlla anche `action` (deve combaciare con l'azione dichiarata dal
 * frontend, `self::V3_ACTION`) e `score >= soglia configurata`. Per entrambe
 * le versioni l'host della risposta deve essere quello del sito (B-11).
 * Invocata da `SubmissionController` per i form con reCAPTCHA attivo.
 */
final class RecaptchaVerifier {

	/**
	 * Endpoint di verifica Google.
	 *
	 * @var string
	 */
	private const VERIFY_ENDPOINT = 'https://www.google.com/recaptcha/api/siteverify';

	/**
	 * Valore `action` atteso in risposta per reCAPTCHA v3 — combacia con
	 * l'azione dichiarata da `grecaptcha.execute()` in
	 * `assets/frontend/js/recaptcha.js`.
	 *
	 * @var string
	 */
	public const V3_ACTION = 'logicoo_form_submit';

	/**
	 * @var SettingsRepository
	 */
	private SettingsRepository $settings;

	/**
	 * @param SettingsRepository $settings Repository delle impostazioni globali.
	 */
	public function __construct( SettingsRepository $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Se una versione reCAPTCHA è effettivamente configurata a livello
	 * globale — `false` quando `logicoo_form_recaptcha_version` è "Nessuna"
	 * (default). Usato da `Submission\SubmissionController` per non chiamare
	 * mai `verify()` in quel caso: senza questo controllo, un formulario con
	 * `recaptcha_enabled` attivo ma nessuna versione globale configurata
	 * rifiuterebbe ogni submission con l'errore anti-spam (nessun token può
	 * mai arrivare, dato che `Frontend\FormRenderer::render_recaptcha()` non
	 * emette alcun markup quando la versione è "Nessuna").
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return 'none' !== (string) $this->settings->get( 'logicoo_form_recaptcha_version' );
	}

	/**
	 * Verifica un token reCAPTCHA secondo la versione configurata
	 * globalmente (`logicoo_form_recaptcha_version`).
	 *
	 * @param string $token     Token inviato dal client (`g-recaptcha-response` per v2, token v3).
	 * @param string $remote_ip Indirizzo IP del mittente (facoltativo per Google): stringa vuota = non inviato (anonimizzazione dell'IP attiva).
	 * @return bool
	 */
	public function verify( string $token, string $remote_ip ): bool {
		if ( '' === $token ) {
			return false;
		}

		$version = (string) $this->settings->get( 'logicoo_form_recaptcha_version' );
		$secret  = 'v3' === $version
			? (string) $this->settings->get( 'logicoo_form_recaptcha_v3_secret_key' )
			: (string) $this->settings->get( 'logicoo_form_recaptcha_secret_key' );

		if ( '' === $secret ) {
			return false;
		}

		$body_params = array(
			'secret'   => $secret,
			'response' => $token,
		);

		if ( '' !== $remote_ip ) {
			$body_params['remoteip'] = $remote_ip;
		}

		$response = wp_remote_post(
			self::VERIFY_ENDPOINT,
			array(
				'timeout' => 10,
				'body'    => $body_params,
			)
		);

		if ( is_wp_error( $response ) ) {
			Logger::warning( sprintf( 'reCAPTCHA verification request failed: %s', $response->get_error_message() ) );
			return false;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) || empty( $body['success'] ) ) {
			return false;
		}

		$hostname = strtolower( (string) ( $body['hostname'] ?? '' ) );
		if ( ! in_array( $hostname, self::allowed_hostnames(), true ) ) {
			Logger::warning( sprintf( 'reCAPTCHA token rejected: solved on host "%s", not on this site.', sanitize_text_field( $hostname ) ) );
			return false;
		}

		if ( 'v3' !== $version ) {
			return true;
		}

		$action    = (string) ( $body['action'] ?? '' );
		$score     = is_numeric( $body['score'] ?? null ) ? (float) $body['score'] : 0.0;
		$threshold = (float) $this->settings->get( 'logicoo_form_recaptcha_v3_threshold' );

		return self::V3_ACTION === $action && $score >= $threshold;
	}

	/**
	 * Host su cui un token è valido (B-11): l'host di `home_url()` e di
	 * `site_url()`, in minuscolo. Un token risolto su un altro sito che usa
	 * la stessa chiave viene rifiutato. Il filtro
	 * `logicoo_form_recaptcha_allowed_hostnames` aggiunge host per i siti
	 * con più domini.
	 *
	 * @return string[]
	 */
	private static function allowed_hostnames(): array {
		$hosts = array(
			(string) wp_parse_url( home_url(), PHP_URL_HOST ),
			(string) wp_parse_url( site_url(), PHP_URL_HOST ),
		);

		/**
		 * Filtra gli host accettati nella risposta di reCAPTCHA.
		 *
		 * @param string[] $hosts Host del sito (home e site URL).
		 */
		$hosts = apply_filters( 'logicoo_form_recaptcha_allowed_hostnames', $hosts );

		$normalized = array();
		foreach ( (array) $hosts as $host ) {
			if ( is_string( $host ) && '' !== $host ) {
				$normalized[] = strtolower( $host );
			}
		}

		return array_values( array_unique( $normalized ) );
	}
}
