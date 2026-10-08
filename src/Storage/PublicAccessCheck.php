<?php
/**
 * Verifica dall'esterno che la cartella privata non sia leggibile dal web.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * P-33 (docs/ARCHITECTURE.md §26.15): `.htaccess` e `web.config` proteggono la
 * cartella privata solo se il server li applica — Nginx li ignora, Apache con
 * `AllowOverride None` ignora il `.htaccess`. Il plugin non può saperlo dal
 * codice PHP: lo prova chiedendo al sito stesso, come farebbe un visitatore, un
 * file di protezione della cartella (`ProtectedFileStorage::probe_url()`).
 *
 * Unica richiesta HTTP del plugin verso il sito stesso (docs/SECURITY.md §10):
 * parte solo dal pulsante "Check protection" della scheda "Stato e Supporto",
 * per un amministratore, senza cookie né dati del sito; nessun'altra
 * destinazione.
 */
final class PublicAccessCheck {

	/**
	 * La cartella non è leggibile dal web.
	 *
	 * @var string
	 */
	public const PROTECTED = 'protected';

	/**
	 * Il file di prova è stato servito: la cartella è leggibile.
	 *
	 * @var string
	 */
	public const EXPOSED = 'exposed';

	/**
	 * La prova non ha dato un esito certo (richiesta fallita, password sul sito, redirect, errore del server).
	 *
	 * @var string
	 */
	public const UNKNOWN = 'unknown';

	/**
	 * Testo che compare solo nel `web.config` scritto dal plugin: distingue il
	 * file servito davvero da una pagina "non trovato" restituita con codice 200.
	 *
	 * @var string
	 */
	private const MARKER = 'allowUnlisted';

	/**
	 * Esegue la prova.
	 *
	 * @return array{status: string, detail: string, url: string}
	 */
	public static function run(): array {
		$url = ProtectedFileStorage::probe_url();

		if ( null === $url ) {
			return array(
				'status' => self::UNKNOWN,
				'detail' => __( 'the private folder could not be created', 'logicoo-form' ),
				'url'    => '',
			);
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 0,
				// Stessa scelta delle prove di loopback di Salute del sito: un certificato locale non valido non è un esito.
				'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro del core WordPress per le richieste del sito verso se stesso, non un hook del plugin.
				'limit_response_size' => 8192,
				'headers'             => array( 'Cache-Control' => 'no-cache' ),
			)
		);

		return self::classify( $response ) + array( 'url' => $url );
	}

	/**
	 * Esito della risposta HTTP, separato da `run()` per i test.
	 *
	 * @param array<string, mixed>|\WP_Error $response Risposta di `wp_remote_get()`.
	 * @return array{status: string, detail: string}
	 */
	public static function classify( $response ): array {
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => self::UNKNOWN,
				'detail' => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 200 === $code && false !== strpos( (string) wp_remote_retrieve_body( $response ), self::MARKER ) ) {
			$status = self::EXPOSED;
		} elseif ( in_array( $code, array( 403, 404, 410 ), true ) ) {
			$status = self::PROTECTED;
		} else {
			$status = self::UNKNOWN;
		}

		return array(
			'status' => $status,
			'detail' => 'HTTP ' . $code,
		);
	}
}
