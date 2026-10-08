<?php
/**
 * Limite di frequenza dedicato alle richieste di email di ripresa (Salva e Continua).
 *
 * @package LogicooForm
 */

namespace LogicooForm\SaveContinue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Sanitization\IpSanitizer;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Settings\SettingsSchema;

/**
 * Stesso meccanismo a transient di `Submission\RateLimiter` (chiave
 * `hash('sha256', ip . '_' . form_id)`, con un IPv6 ridotto alla sua rete /64
 * come in `RateLimiter`), ma **non**
 * un'estensione di quella classe: namespace di chiave
 * (`logicoo_form_scrl_...`, non `logicoo_form_rl_...`) e soglie
 * (`SettingsSchema::SAVE_CONTINUE_RL_MAX_ATTEMPTS_KEY`/
 * `_RL_WINDOW_MINUTES_KEY`) del tutto indipendenti dal rate limiting della
 * submission reale (docs/ARCHITECTURE.md §19.5): condividere il contatore
 * conflaterebbe "salvare i progressi"
 * e "inviare il form", rischiando di bloccare una submission reale per un
 * motivo estraneo.
 */
final class ResumeRateLimiter {

	/**
	 * @var SettingsRepository
	 */
	private SettingsRepository $settings;

	/**
	 * @param SettingsRepository $settings Repository delle impostazioni globali.
	 */
	public function __construct( SettingsRepository $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Registra un tentativo per la coppia (IP, formulario) e indica se era
	 * ancora entro la soglia consentita **prima** di questo tentativo —
	 * finestra fissa (vedi `hit()`): un tentativo oltre la soglia non aumenta il contatore né
	 * allunga il blocco.
	 *
	 * @param string $ip      Indirizzo IP del mittente (stringa vuota = nessun limite applicabile).
	 * @param int    $form_id ID del formulario.
	 * @return bool `true` se il tentativo è consentito.
	 */
	public function check( string $ip, int $form_id ): bool {
		if ( '' === $ip ) {
			return true;
		}

		return $this->hit( self::transient_key( $ip, $form_id ) );
	}

	/**
	 * AU-B2 — stesso limite, ma per indirizzo destinatario (da qualunque IP): impedisce di usare il form per
	 * inondare di email di ripresa la casella di una terza persona ruotando gli IP.
	 *
	 * @param string $email   Indirizzo destinatario.
	 * @param int    $form_id ID del formulario.
	 * @return bool `true` se l'invio a questo indirizzo è consentito.
	 */
	public function check_email( string $email, int $form_id ): bool {
		return $this->hit( 'logicoo_form_scrl_' . hash( 'sha256', 'email_' . strtolower( trim( $email ) ) . '_' . $form_id ) );
	}

	/**
	 * Conta un tentativo su una finestra fissa: il transient conserva il conteggio e l'inizio della finestra, e
	 * la scadenza non viene mai ripartita da capo. Un tentativo oltre la soglia non aumenta il contatore né
	 * allunga il blocco, altrimenti chi insiste lo prolungherebbe all'infinito (anche per un destinatario terzo).
	 *
	 * @param string $key Chiave del transient.
	 * @return bool `true` se il tentativo è consentito.
	 */
	private function hit( string $key ): bool {
		$window = $this->window_seconds();
		$stored = get_transient( $key );
		$now    = time();
		$count  = 0;
		$start  = $now;

		if ( is_array( $stored ) && isset( $stored['count'], $stored['start'] ) && $now - (int) $stored['start'] < $window ) {
			$count = (int) $stored['count'];
			$start = (int) $stored['start'];
		}

		if ( $count >= $this->max_attempts() ) {
			return false;
		}

		set_transient(
			$key,
			array(
				'count' => $count + 1,
				'start' => $start,
			),
			max( 1, $window - ( $now - $start ) )
		);

		return true;
	}

	/**
	 * @return int
	 */
	private function max_attempts(): int {
		return (int) $this->settings->get( SettingsSchema::SAVE_CONTINUE_RL_MAX_ATTEMPTS_KEY );
	}

	/**
	 * @return int
	 */
	private function window_seconds(): int {
		return (int) $this->settings->get( SettingsSchema::SAVE_CONTINUE_RL_WINDOW_MINUTES_KEY ) * MINUTE_IN_SECONDS;
	}

	/**
	 * P-31: un IPv6 conta per la sua rete /64 (`IpSanitizer::rate_limit_subject()`), altrimenti chi controlla una
	 * /64 cambierebbe indirizzo a ogni richiesta e farebbe spedire email di ripresa a indirizzi sempre nuovi.
	 *
	 * @param string $ip      Indirizzo IP del mittente.
	 * @param int    $form_id ID del formulario.
	 * @return string
	 */
	private static function transient_key( string $ip, int $form_id ): string {
		return 'logicoo_form_scrl_' . hash( 'sha256', IpSanitizer::rate_limit_subject( $ip ) . '_' . $form_id );
	}
}
