<?php
/**
 * Generazione del token univoco di ripresa (Salva e Continua).
 *
 * @package LogicooForm
 */

namespace LogicooForm\SaveContinue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unico punto di generazione del token che identifica una bozza salvata
 * (SV-004/SV-013) — 192 bit di entropia (`random_bytes(24)`), stessa tecnica
 * già in uso per i nomi file di `Storage\ProtectedFileStorage::write()`
 * (non enumerabile, non derivato da id/timestamp). Nessun nonce/capability
 * WordPress applicabile a questo token: la sicurezza del link di ripresa è
 * delegata interamente alla sua entropia — stesso modello di minaccia di un
 * link di reset password, dichiarato esplicitamente in `docs/ARCHITECTURE.md`
 * §19.3 e `docs/SECURITY.md`.
 */
final class ResumeTokenGenerator {

	/**
	 * @return string Token esadecimale di 48 caratteri (192 bit).
	 */
	public static function generate(): string {
		return bin2hex( random_bytes( 24 ) );
	}
}
