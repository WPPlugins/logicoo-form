<?php
/**
 * Versione di cache-busting per singolo asset CSS/JS.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `LOGICOO_FORM_VERSION` (letta dall'header del plugin) cambia solo
 * quando cambia l'header, non quando cambia un singolo file CSS/JS: con
 * quella sola versione il parametro `?ver=` di `wp_enqueue_style()`/
 * `wp_enqueue_script()` resterebbe identico dopo la modifica di un file, e
 * un browser potrebbe continuare a servire dalla cache la copia vecchia.
 *
 * `filemtime()` del singolo file: la versione di un asset cambia quando
 * cambia *quel* file, senza dipendere da un numero di versione condiviso.
 */
final class AssetVersion {

	/**
	 * @param string $absolute_path Percorso assoluto del file (tipicamente `LOGICOO_FORM_PLUGIN_DIR . '...'`).
	 * @return string La data di ultima modifica del file come stringa, o `LOGICOO_FORM_VERSION` se il file non è leggibile.
	 */
	public static function for_file( string $absolute_path ): string {
		$mtime = @filemtime( $absolute_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- fallback esplicito subito sotto se il file non è leggibile, nessun errore da nascondere all'utente finale.

		return false !== $mtime ? (string) $mtime : LOGICOO_FORM_VERSION;
	}
}
