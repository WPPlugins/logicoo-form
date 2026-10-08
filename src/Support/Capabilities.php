<?php
/**
 * Fonte unica di verità per la capability di gestione dei formulari.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ogni controllo di accesso del plugin (CPT, menu, meta box, azioni AJAX,
 * export) legge la capability richiesta da qui — mai una stringa
 * `'manage_options'` ripetuta letteralmente in più file — vedi
 * docs/ARCHITECTURE.md §4.4.
 */
final class Capabilities {

	/**
	 * Capability richiesta di default per gestire i formulari.
	 *
	 * @var string
	 */
	private const DEFAULT_CAPABILITY = 'manage_options';

	/**
	 * Restituisce la capability richiesta per gestire i formulari,
	 * personalizzabile via filtro per un'eventuale granularità futura
	 * (non usato di default — vedi docs/ARCHITECTURE.md §4.4).
	 *
	 * @return string
	 */
	public static function required(): string {
		return (string) apply_filters( 'logicoo_form_manage_capability', self::DEFAULT_CAPABILITY );
	}

	/**
	 * Indica se l'utente corrente ha la capability richiesta.
	 *
	 * @return bool
	 */
	public static function current_user_can_manage(): bool {
		return current_user_can( self::required() );
	}

	/**
	 * Interrompe l'esecuzione con un rifiuto chiaro se l'utente corrente non
	 * ha la capability richiesta, usato come doppio controllo esplicito
	 * dentro ogni callback di pagina/azione — la capability dichiarata in
	 * `add_submenu_page()`/CPT resta la prima linea di difesa, questa è la
	 * seconda (vedi docs/ARCHITECTURE.md §5).
	 *
	 * @return void
	 */
	public static function require_or_die(): void {
		if ( self::current_user_can_manage() ) {
			return;
		}

		wp_die(
			esc_html__( 'Insufficient permissions to access this page.', 'logicoo-form' ),
			esc_html__( 'Access denied', 'logicoo-form' ),
			array( 'response' => 403 )
		);
	}
}
