<?php
/**
 * Notice admin condivise.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Helper condiviso per notice di successo/errore nelle schermate admin del
 * plugin (docs/ARCHITECTURE.md §4.15) — un solo componente riusato ovunque,
 * invece di markup ripetuto in ogni funzione di rendering.
 *
 * Usi: notifica di rifiuto di un URL di redirect
 * esterno configurato in `Admin\MetaBoxes\FormSettingsMetaBox` —
 * `docs/SPECIFICATION.md` richiede esplicitamente che un URL non same-host
 * **non** venga mai accettato silenziosamente, deve sempre generare un
 * avviso esplicito per l'amministratore. Il codice del filtro viene
 * propagato tramite `redirect_post_location` (pattern nativo WordPress per
 * aggiungere un parametro di query al redirect che il core esegue già dopo
 * il salvataggio di un post — nessun secondo redirect emesso da questo
 * plugin).
 */
final class Notices {

	/**
	 * Nome del parametro di query che veicola il codice della notice.
	 *
	 * @var string
	 */
	private const QUERY_KEY = 'logicoo_form_notice';

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
	}

	/**
	 * Aggiunge il parametro di query di una notice a un URL di redirect —
	 * pensato per essere usato dentro un filtro `redirect_post_location`.
	 *
	 * @param string $location URL di redirect originale.
	 * @param string $code     Codice della notice (vedi `message_for()`).
	 * @return string
	 */
	public static function add_to_redirect( string $location, string $code ): string {
		return add_query_arg( self::QUERY_KEY, $code, $location );
	}

	/**
	 * Stampa la notice corrispondente al parametro di query corrente, se
	 * presente e riconosciuto.
	 *
	 * @return void
	 */
	public static function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura per un banner informativo, nessuna azione di stato innescata.
		if ( ! isset( $_GET[ self::QUERY_KEY ] ) ) {
			return;
		}

		$code    = sanitize_key( wp_unslash( $_GET[ self::QUERY_KEY ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- sola lettura di un codice di notice, confrontato con un elenco chiuso; nessuna scrittura.
		$message = self::message_for( $code );

		if ( '' === $message ) {
			return;
		}

		printf(
			'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
			esc_html( $message )
		);
	}

	/**
	 * @param string $code Codice della notice.
	 * @return string Stringa vuota se il codice non è riconosciuto.
	 */
	private static function message_for( string $code ): string {
		$messages = array(
			'invalid_redirect_url'           => __( 'The configured redirect URL points to an external domain and was not saved: use an address on this same site.', 'logicoo-form' ),
			'invalid_notification_recipient' => __( 'At least one notification recipient is not a valid email address and will not receive any email. Separate several addresses with a comma.', 'logicoo-form' ),
			'repeater_recipient'             => __( 'A notification recipient refers to a repeating group or to one of its fields, which has a value for each item, and will not receive any email. Write {group_id:item:field_id} instead, for example {f111:1:f222}, where f111 is the group ID and f222 the field ID. You can copy it from the field properties.', 'logicoo-form' ),
		);

		return $messages[ $code ] ?? '';
	}
}
