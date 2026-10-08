<?php
/**
 * Identificativo di sessione anonima per browser/dispositivo.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cookie proprio del plugin (docs/ARCHITECTURE.md §14.7, LI-003) — un
 * token casuale non riconducibile all'utente, usato solo per distinguere
 * "questo browser" da un altro per `Limits\Rules\SessionLimitRule`. Segnale
 * dichiaratamente debole (un visitatore può aggirarlo cancellando i cookie o
 * usando una finestra privata, docs/SPECIFICATION.md §17, LI-003) — mai una
 * garanzia di sicurezza, solo un attrito UX leggero.
 *
 * **Chi chiama cosa**: `resolve()` (legge o, se assente, genera **e imposta**
 * il cookie) è per `Frontend\ShortcodeRenderer::render()`, al momento del
 * rendering di un formulario con almeno una regola `session` attiva, e per
 * `Submission\SubmissionController::process()` nella richiesta di invio dello
 * stesso formulario (M-03: il cookie del rendering non arriva se il tema ha già
 * stampato l'output o se la pagina viene da una cache) — mai da
 * qui, questa classe non decide da sola quando un cookie va impostato
 * (principio di minimizzazione, §14.2/§14.7). `read()` (sola lettura, mai
 * imposta nulla) è per `Submission\SubmissionRequest::session_token()`, al
 * momento della submission: se il cookie non è mai arrivato (bloccato dal
 * browser, o mai impostato perché nessuna regola lo richiedeva quando la
 * pagina è stata caricata), ritorna una stringa vuota — degrado sicuro
 * esplicito, mai un invio legittimo respinto per una scelta del browser del
 * visitatore.
 */
final class AnonymousSessionToken {

	/**
	 * Nome del cookie.
	 *
	 * @var string
	 */
	private const COOKIE_NAME = 'logicoo_form_session';

	/**
	 * Durata del cookie in secondi (1 anno) — rappresenta "questo browser",
	 * non una sessione nel senso HTTP del termine (docs/ARCHITECTURE.md §14.7).
	 *
	 * @var int
	 */
	private const LIFETIME_SECONDS = YEAR_IN_SECONDS;

	/**
	 * Lunghezza esatta di un token valido: 32 byte casuali codificati come
	 * 64 caratteri esadecimali (`bin2hex()`).
	 *
	 * @var int
	 */
	private const TOKEN_LENGTH = 64;

	/**
	 * Legge il token corrente, senza mai impostare/rigenerare il cookie —
	 * usato al momento della submission (`Submission\SubmissionRequest`).
	 *
	 * @return string Il token, o stringa vuota se assente/malformato.
	 */
	public static function read(): string {
		if ( ! isset( $_COOKIE[ self::COOKIE_NAME ] ) ) {
			return '';
		}

		$raw = sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE_NAME ] ) );

		return self::is_valid_format( $raw ) ? $raw : '';
	}

	/**
	 * Legge il token corrente, o ne genera e imposta uno nuovo se assente/
	 * malformato — usato al momento del rendering di un formulario con
	 * almeno una regola `session` attiva (`Frontend\ShortcodeRenderer`).
	 * Nessun effetto se le intestazioni HTTP sono già state inviate (stesso
	 * limite di qualunque `setcookie()`, non specifico di questa classe): in
	 * quel caso ritorna comunque il token generato per l'uso nella richiesta
	 * corrente, anche se il browser non lo riceverà per le richieste
	 * successive.
	 *
	 * @return string
	 */
	public static function resolve(): string {
		$existing = self::read();

		if ( '' !== $existing ) {
			return $existing;
		}

		$token = bin2hex( random_bytes( 32 ) );

		// Visibile a `read()` già in questa richiesta: l'invio che emette il cookie salva lo stesso token.
		$_COOKIE[ self::COOKIE_NAME ] = $token;

		if ( ! headers_sent() ) {
			setcookie(
				self::COOKIE_NAME,
				$token,
				array(
					'expires'  => time() + self::LIFETIME_SECONDS,
					'path'     => '/',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}

		return $token;
	}

	/**
	 * Verifica se una stringa ha la forma attesa di un token valido (64
	 * caratteri esadecimali) — nessuna dipendenza WordPress, testabile in
	 * isolamento come gli altri servizi puri del plugin (`Sanitization\IpSanitizer::is_valid()`).
	 *
	 * @param string $value Valore da verificare.
	 * @return bool
	 */
	public static function is_valid_format( string $value ): bool {
		return self::TOKEN_LENGTH === strlen( $value ) && 1 === preg_match( '/^[0-9a-f]{64}$/', $value );
	}
}
