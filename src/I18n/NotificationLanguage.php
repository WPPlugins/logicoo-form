<?php
/**
 * Lingua di una notifica.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

use LogicooForm\Email\RecipientResolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ML-006 (docs/ARCHITECTURE.md §62.7, M4): una email, una lingua.
 *
 * - `site`: lingua del sito;
 * - `visitor`: lingua della risposta (quella della pagina in cui il visitatore ha compilato il form);
 * - `auto` (predefinita): lingua del visitatore se il campo **To** contiene almeno un campo del form (il destinatario è
 *   chi ha compilato), altrimenti lingua del sito. Cc e Bcc seguono il To.
 *
 * TranslatePress traduce i testi dell'amministratore con il suo dizionario (`trp_translate()`, fase TEST della traccia
 * ML); una versione senza quella funzione non può tradurli e la notifica resta nella lingua del sito, perché l'email non
 * mescoli testi dell'interfaccia tradotti e testi dell'amministratore originali. Senza plugin multilingue la lingua del
 * sito (nessun cambio).
 */
final class NotificationLanguage {

	/**
	 * @param array<string, mixed> $notification Notifica normalizzata.
	 * @param string               $visitor      Lingua della risposta.
	 * @return string
	 */
	public static function resolve( array $notification, string $visitor ): string {
		$site = Locale::site();

		if ( ! Backends::is_multilingual() || ( 'translatepress' === Backends::active()->id() && ! function_exists( 'trp_translate' ) ) ) {
			return $site;
		}

		$visitor = Locale::is_active( $visitor ) ? $visitor : $site;
		$mode    = (string) ( $notification['language'] ?? 'auto' );

		if ( 'site' === $mode ) {
			return $site;
		}

		if ( 'visitor' === $mode ) {
			return $visitor;
		}

		return array() !== RecipientResolver::field_references( (string) ( $notification['to'] ?? '' ) ) ? $visitor : $site;
	}
}
