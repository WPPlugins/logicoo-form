<?php
/**
 * Redirect sicuro post-submission (fallback POST classico).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\SaveContinue\ResumeResolver;

/**
 * Calcola dove rimandare l'utente dopo una submission classica (pattern
 * PRG), rifiutando qualunque URL che non punti allo stesso host —
 * protezione anti open-redirect.
 *
 * `return_url()` serve `ClassicSubmissionHandler` e
 * `SaveContinue\SaveProgressHandler`; `is_same_host()` valida anche l'URL
 * di redirect configurato dall'admin per formulario
 * (`Form\FormMetaSchema::sanitize_redirect_url()`).
 */
final class SafeRedirect {

	/**
	 * Campo hidden con l'URL della pagina che mostra il form (docs/ARCHITECTURE.md
	 * §26.6), scritto da `Frontend\FormRenderer`. Accettato solo se same-host.
	 *
	 * @var string
	 */
	public const FIELD_RETURN = '_logicoo_form_return';

	/**
	 * Parametri di query del plugin, mai conservati nell'URL di ritorno. Compresi
	 * `logicoo_form_sent`, `logicoo_form_error` e `logicoo_form_ref`, che il
	 * plugin non legge (B-08) ma che possono comparire in link salvati da una
	 * versione 1.0.0.
	 *
	 * @var string[]
	 */
	private const PLUGIN_QUERY_ARGS = array(
		ClassicOutcomeStore::QUERY_PARAM,
		'logicoo_form_sent',
		'logicoo_form_error',
		'logicoo_form_ref',
		ResumeResolver::QUERY_PARAM,
	);

	/**
	 * URL assoluto della pagina corrente senza i parametri del plugin: l'origine
	 * viene da `home_url()`, non dall'intestazione `Host`.
	 *
	 * @return string
	 */
	public static function current_page_url(): string {
		$home   = wp_parse_url( home_url() );
		$origin = ( $home['scheme'] ?? 'http' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );

		return $origin . self::current_page_path();
	}

	/**
	 * Percorso della pagina corrente (dalla radice del dominio, con la query) senza i parametri del plugin.
	 * Relativo, come `action` del form: il browser lo risolve sull'origine della pagina caricata. Una sola barra
	 * iniziale: `//host/…` sarebbe un indirizzo di un altro dominio (`esc_url_raw()` toglie già le `\`).
	 *
	 * @return string
	 */
	public static function current_page_path(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ripulito da esc_url_raw().

		return self::without_plugin_args( 0 === strpos( $uri, '/' ) ? '/' . ltrim( $uri, '/' ) : '/' );
	}

	/**
	 * URL della pagina del form per un'azione arrivata via POST: il campo di
	 * ritorno se punta a questo sito, altrimenti il Referer same-host,
	 * altrimenti la home — sempre senza i parametri del plugin.
	 *
	 * @param array<string, mixed> $post Dati POST, già senza slash.
	 * @return string
	 */
	public static function return_url( array $post ): string {
		$candidate = isset( $post[ self::FIELD_RETURN ] ) && is_string( $post[ self::FIELD_RETURN ] ) ? esc_url_raw( $post[ self::FIELD_RETURN ] ) : '';
		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		if ( '' !== $candidate && self::is_same_host( $candidate, $site_host ) ) {
			return self::without_plugin_args( $candidate );
		}

		return self::without_plugin_args( self::safe_referer() );
	}

	/**
	 * @param string $url URL da ripulire.
	 * @return string L'URL senza i parametri di query del plugin.
	 */
	public static function without_plugin_args( string $url ): string {
		return remove_query_arg( self::PLUGIN_QUERY_ARGS, $url );
	}

	/**
	 * URL sicuro a cui rimandare l'utente dopo una submission classica:
	 * il referer della richiesta, se punta allo stesso host di questo sito;
	 * altrimenti la home del sito.
	 *
	 * @return string
	 */
	public static function safe_referer(): string {
		// P-04 — non `wp_get_referer()`: restituisce `false` quando il Referer coincide con l'URL della
		// richiesta, che è proprio il caso di un form che invia alla propria pagina.
		$referer = wp_get_raw_referer();
		$referer = is_string( $referer ) ? $referer : '';

		if ( '' === $referer ) {
			return home_url( '/' );
		}

		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		return self::is_same_host( $referer, $site_host ) ? $referer : home_url( '/' );
	}

	/**
	 * Indica se un URL punta allo stesso host indicato — nessuna dipendenza
	 * da funzioni WordPress (`parse_url()` nativo), eseguibile con PHPUnit
	 * puro, usata anche per gli URL di redirect configurati dall'admin.
	 *
	 * @param string $url       URL da verificare.
	 * @param string $site_host Host di riferimento (es. l'host del sito corrente).
	 * @return bool
	 */
	public static function is_same_host( string $url, string $site_host ): bool {
		if ( '' === $site_host ) {
			return false;
		}

		$host = parse_url( $url, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- volutamente il parser nativo PHP, per restare privo di dipendenze WordPress e testabile con PHPUnit puro (vedi docblock della classe).

		return is_string( $host ) && '' !== $host && 0 === strcasecmp( $host, $site_host );
	}
}
