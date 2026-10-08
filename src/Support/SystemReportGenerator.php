<?php
/**
 * Generatore del "System Report" testuale per la scheda "Stato e Supporto".
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Testo semplice (non HTML/Markdown), pensato per essere incollato in una
 * richiesta di supporto — stesso principio di qualunque "System Status"
 * di un plugin WordPress noto (WooCommerce, Contact Form 7): solo dati
 * diagnostici sull'ambiente, **mai** valori di opzioni del plugin (chiavi
 * reCAPTCHA, credenziali, o altro contenuto potenzialmente sensibile) —
 * l'elenco dei campi qui sotto è tassativo, non un giro generico sulle
 * option del plugin.
 */
final class SystemReportGenerator {

	/**
	 * Costruisce il report completo.
	 *
	 * @return string
	 */
	public static function generate(): string {
		$lines = array(
			'Logicoo Form — System Report',
			/* translators: %s: data e ora di generazione del report. */
			sprintf( __( 'Generated on: %s', 'logicoo-form' ), current_time( 'Y-m-d H:i:s' ) ),
			'',
			'--- ' . __( 'Plugin', 'logicoo-form' ) . ' ---',
			sprintf( 'Logicoo Form: %s', LOGICOO_FORM_VERSION ),
			'',
			'--- ' . __( 'Environment', 'logicoo-form' ) . ' ---',
		);

		array_push( $lines, ...self::environment_lines() );

		$lines[] = '';
		$lines[] = '--- ' . __( 'Active theme', 'logicoo-form' ) . ' ---';
		array_push( $lines, ...self::theme_lines() );

		$plugins = self::active_plugins();

		$lines[] = '';
		/* translators: %d: numero di plugin attivi. */
		$lines[] = '--- ' . sprintf( __( 'Active plugins (%d)', 'logicoo-form' ), count( $plugins ) ) . ' ---';
		array_push( $lines, ...$plugins );

		return implode( "\n", $lines );
	}

	/**
	 * @return array<int, string>
	 */
	private static function environment_lines(): array {
		return array(
			// translators: %s: versione di WordPress installata.
			sprintf( __( 'WordPress version: %s', 'logicoo-form' ), get_bloginfo( 'version' ) ),
			// translators: %s: versione di PHP in esecuzione.
			sprintf( __( 'PHP version: %s', 'logicoo-form' ), PHP_VERSION ),
			// translators: %s: valore di ini_get( 'memory_limit' ), es. "512M".
			sprintf( __( 'PHP memory limit (memory_limit): %s', 'logicoo-form' ), ini_get( 'memory_limit' ) ),
			sprintf( 'WP_MEMORY_LIMIT: %s', defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '—' ),
			sprintf( 'WP_MAX_MEMORY_LIMIT: %s', defined( 'WP_MAX_MEMORY_LIMIT' ) ? WP_MAX_MEMORY_LIMIT : '—' ),
			// translators: %s: stringa identificativa del software del server (es. "Apache/2.4.58").
			sprintf( __( 'Server software: %s', 'logicoo-form' ), self::server_software() ),
		);
	}

	/**
	 * Solo `SERVER_SOFTWARE` — nessun altro dato da `$_SERVER` (indirizzo IP,
	 * header HTTP, percorsi assoluti) finisce nel report, deliberatamente:
	 * non richiesto e potenzialmente sensibile.
	 *
	 * @return string
	 */
	private static function server_software(): string {
		if ( empty( $_SERVER['SERVER_SOFTWARE'] ) ) {
			return __( 'Not available', 'logicoo-form' );
		}

		return sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) );
	}

	/**
	 * Tema attivo (nome + versione) — se è un tema figlio, anche il tema
	 * padre: senza questa riga il dato "tema attivo" sarebbe incompleto per
	 * uno scenario comune.
	 *
	 * @return array<int, string>
	 */
	private static function theme_lines(): array {
		$theme = wp_get_theme();
		$lines = array( sprintf( '%s %s', $theme->get( 'Name' ), $theme->get( 'Version' ) ) );

		$parent = $theme->parent();
		if ( $parent instanceof \WP_Theme ) {
			/* translators: 1: nome del tema padre, 2: versione del tema padre. */
			$lines[] = sprintf( __( 'Parent theme: %1$s %2$s', 'logicoo-form' ), $parent->get( 'Name' ), $parent->get( 'Version' ) );
		}

		return $lines;
	}

	/**
	 * Elenco "Nome versione" dei plugin attivi — sul sito singolo
	 * (`active_plugins`) e, se in multisite, anche quelli attivati a livello
	 * di rete (`active_sitewide_plugins`): su un multisite omettere questi
	 * ultimi renderebbe il report inesatto.
	 * Nessun dato oltre nome/versione (niente autore, URI, descrizione).
	 *
	 * @return array<int, string>
	 */
	private static function active_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$all_plugins = get_plugins();
		$active      = get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$network_active = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
			$active         = array_unique( array_merge( $active, $network_active ) );
		}

		$lines = array();

		foreach ( $active as $plugin_file ) {
			if ( ! isset( $all_plugins[ $plugin_file ] ) ) {
				continue;
			}

			$lines[] = sprintf( '%s %s', $all_plugins[ $plugin_file ]['Name'], $all_plugins[ $plugin_file ]['Version'] );
		}

		sort( $lines, SORT_NATURAL | SORT_FLAG_CASE );

		return $lines;
	}
}
