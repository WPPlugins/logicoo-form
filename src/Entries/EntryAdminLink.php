<?php
/**
 * Indirizzo di una risposta nella pagina Risposte (traccia EL).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Admin\Pages\EntriesPage;
use LogicooForm\PostType\FormPostType;

/**
 * Un addon collega un suo evento (registro, email di avviso) a una risposta precisa (docs/ARCHITECTURE.md §55.1).
 *
 * L'indirizzo apre la pagina Risposte con la sola risposta indicata e, con JavaScript, la sua finestra di dettaglio.
 * Nessuna lettura del database e nessun controllo qui: capability ed esistenza le controlla la pagina all'apertura.
 */
final class EntryAdminLink {

	/**
	 * Parametro dell'URL (letto da `Admin\Pages\EntriesListState`). Un addon usa `url()`, non questo nome.
	 */
	public const QUERY_ARG = 'logicoo_form_entry';

	/**
	 * URL assoluto della risposta nella pagina Risposte.
	 *
	 * @since 1.7.0
	 *
	 * @param int $entry_id Id della risposta.
	 * @return string URL non escapato (`esc_url()` nella pagina, così com'è in un'email di testo); `''` se l'id non è positivo.
	 */
	public static function url( int $entry_id ): string {
		if ( $entry_id <= 0 ) {
			return '';
		}

		return add_query_arg(
			array(
				'post_type'     => FormPostType::POST_TYPE,
				'page'          => EntriesPage::MENU_SLUG,
				self::QUERY_ARG => $entry_id,
			),
			admin_url( 'edit.php' )
		);
	}
}
