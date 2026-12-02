<?php
/**
 * Risoluzione del token di ripresa dall'URL corrente (Salva e Continua).
 *
 * @package LogicooForm
 */

namespace LogicooForm\SaveContinue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\SaveContinueRepository;
use LogicooForm\Plugin;

/**
 * Chiamata da `Frontend\ShortcodeRenderer::render()` prima che
 * `Frontend\FormRenderer::render()` costruisca il markup (`docs/ARCHITECTURE.md`
 * §19.7). La riga **non viene mai consumata/cancellata** da questa lettura
 * (a differenza di un token "usa e getta"): lo stesso link può essere
 * visitato più volte prima della submission finale reale o della sua
 * scadenza naturale, coerente con "riprendere da qualsiasi dispositivo"
 * (SV-005).
 */
final class ResumeResolver {

	/**
	 * Nome del parametro di query che porta il token — stessa chiave usata
	 * da `SaveProgressHandler::handle()` per costruire il link di ripresa.
	 *
	 * @var string
	 */
	public const QUERY_PARAM = 'logicoo_form_resume';

	/**
	 * @param int $form_id ID del formulario che sta per essere renderizzato.
	 * @return ResumeResolution
	 */
	public static function resolve( int $form_id ): ResumeResolution {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- sola lettura per risolvere una bozza già salvata, nessuna azione di stato innescata da questa richiesta.
		if ( ! isset( $_GET[ self::QUERY_PARAM ] ) ) {
			return ResumeResolution::none();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- il token del link di ripresa è la credenziale stessa (nessun nonce possibile in un link inviato per email); sola lettura.
		$token = sanitize_text_field( wp_unslash( (string) $_GET[ self::QUERY_PARAM ] ) );

		if ( '' === $token ) {
			return ResumeResolution::invalid();
		}

		/** @var SaveContinueRepository $repository */
		$repository = Plugin::instance()->container()->get( 'save_continue.repository' );
		$row        = $repository->find_by_token( $token );

		if ( null === $row || (int) $row->form_id !== $form_id ) {
			return ResumeResolution::invalid();
		}

		if ( $row->expires_at < gmdate( 'Y-m-d H:i:s' ) ) {
			return ResumeResolution::invalid();
		}

		$entry_data = json_decode( (string) $row->entry_data, true );
		$draft      = DraftLocale::split( is_array( $entry_data ) ? $entry_data : array() );

		return ResumeResolution::found( $draft['values'], (int) $row->page_index, $token, $draft['locale'] );
	}
}
