<?php
/**
 * Invio di un'email composta dal core.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ML-006, ML-011 (fase TEST) — un'email del core è già composta nella lingua giusta, con i testi dell'amministratore
 * tradotti e i dati del visitatore inseriti: un plugin di traduzione non deve ritradurla. TranslatePress traduce ogni
 * email inviata da una richiesta del frontend e salva nel suo dizionario le righe che non conosce (dati personali, link
 * con token) e, con la traduzione automatica accesa, le invia a un servizio esterno: durante `send()` il motore lo
 * impedisce (`Backend\TranslatePressBackend::register_hooks()`). Gli addon passano da `Translations::send_mail()`.
 */
final class OwnMail {

	/**
	 * Invii in corso (annidati).
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Esegue l'invio (`wp_mail()` dentro `$send`).
	 *
	 * @param callable $send Invio.
	 * @return mixed Risultato di `$send`.
	 */
	public static function send( callable $send ) {
		++self::$depth;

		try {
			return $send();
		} finally {
			--self::$depth;
		}
	}

	/**
	 * Un'email del core è in invio.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return self::$depth > 0;
	}
}
