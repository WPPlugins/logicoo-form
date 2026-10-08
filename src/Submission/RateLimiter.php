<?php
/**
 * Limite di frequenza degli invii per coppia (IP, formulario).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Sanitization\IpSanitizer;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Support\FreshTransient;

/**
 * Meccanismo a transient: chiave
 * `hash('sha256', ip . '_' . form_id)`, con un IPv6 ridotto alla sua rete /64
 * (`IpSanitizer::rate_limit_subject()`, M-04), finestra scorrevole. Soglia e
 * finestra sono impostazioni amministrative (REQ-T-06,
 * `logicoo_form_rate_limit_max_attempts`/
 * `logicoo_form_rate_limit_window_minutes`, dichiarate in
 * `Settings\SettingsSchema`).
 *
 * Il contatore conta solo gli **invii riusciti** (`record_success()`, chiamato
 * a invio concluso): `is_blocked()` è una sola lettura, prima di reCAPTCHA e
 * validazione. Un invio rifiutato (campo obbligatorio mancante, nonce scaduto,
 * allegato non valido) non consuma il limite, così più visitatori legittimi
 * dietro lo stesso IP (NAT, CDN) non si bloccano a vicenda con i loro errori.
 * Un contatore **separato e più alto** (`record_failure()`, soglia `failure_ceiling()`) conta i rifiuti che
 * costano lavoro al server (verifica reCAPTCHA, validazione con allegati): chi li ripete in massa viene fermato,
 * ma pochi errori di un visitatore dietro un IP condiviso non contano nulla sul limite principale.
 * Controllo e scrittura del contatore degli invii riusciti avvengono dentro la sezione serializzata per form
 * di `SubmissionController::process()` (M-04): due invii concorrenti non superano la soglia. Le letture passano
 * da `Support\FreshTransient`, che ignora la copia già letta nella stessa richiesta (il pre-controllo prima del
 * lock ne lascia una).
 */
final class RateLimiter {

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
	 * Indica se la coppia (IP, formulario) ha già raggiunto la soglia di invii
	 * riusciti nella finestra. Non modifica il contatore.
	 *
	 * @param string $ip      Indirizzo IP del mittente (stringa vuota = nessun limite applicabile, non essendoci un identificativo su cui basarlo).
	 * @param int    $form_id ID del formulario.
	 * @return bool `true` se l'invio deve essere rifiutato.
	 */
	public function is_blocked( string $ip, int $form_id ): bool {
		if ( '' === $ip ) {
			return false;
		}

		return $this->current_count( $ip, $form_id ) >= $this->max_attempts() || $this->current_failures( $ip, $form_id ) >= $this->failure_ceiling();
	}

	/**
	 * Registra un invio riuscito per la coppia (IP, formulario).
	 *
	 * @param string $ip      Indirizzo IP del mittente.
	 * @param int    $form_id ID del formulario.
	 * @return void
	 */
	public function record_success( string $ip, int $form_id ): void {
		if ( '' === $ip ) {
			return;
		}

		set_transient( self::transient_key( $ip, $form_id ), $this->current_count( $ip, $form_id ) + 1, $this->window_seconds() );
	}

	/**
	 * Registra un rifiuto costoso (reCAPTCHA non superato, validazione o allegati non validi) per la coppia
	 * (IP, formulario). Finestra fissa: il contatore non allunga mai il proprio blocco.
	 *
	 * @param string $ip      Indirizzo IP del mittente.
	 * @param int    $form_id ID del formulario.
	 * @return void
	 */
	public function record_failure( string $ip, int $form_id ): void {
		if ( '' === $ip ) {
			return;
		}

		$window = $this->window_seconds();
		$key    = self::failure_key( $ip, $form_id );
		$stored = FreshTransient::get( $key );
		$now    = time();
		$count  = 0;
		$start  = $now;

		if ( is_array( $stored ) && isset( $stored['count'], $stored['start'] ) && $now - (int) $stored['start'] < $window ) {
			$count = (int) $stored['count'];
			$start = (int) $stored['start'];
		}

		set_transient(
			$key,
			array(
				'count' => $count + 1,
				'start' => $start,
			),
			max( 1, $window - ( $now - $start ) )
		);
	}

	/**
	 * @param string $ip      Indirizzo IP del mittente.
	 * @param int    $form_id ID del formulario.
	 * @return int
	 */
	private function current_failures( string $ip, int $form_id ): int {
		$stored = FreshTransient::get( self::failure_key( $ip, $form_id ) );

		if ( ! is_array( $stored ) || ! isset( $stored['count'], $stored['start'] ) || time() - (int) $stored['start'] >= $this->window_seconds() ) {
			return 0;
		}

		return (int) $stored['count'];
	}

	/**
	 * Soglia dei rifiuti costosi nella finestra: molto più alta di quella degli invii riusciti (almeno 20, o 4 volte il
	 * limite principale), così gli errori normali di più visitatori dietro lo stesso IP non la raggiungono.
	 *
	 * @return int
	 */
	private function failure_ceiling(): int {
		return max( 20, 4 * $this->max_attempts() );
	}

	/**
	 * @param string $ip      Indirizzo IP del mittente.
	 * @param int    $form_id ID del formulario.
	 * @return string
	 */
	private static function failure_key( string $ip, int $form_id ): string {
		return 'logicoo_form_rlf_' . hash( 'sha256', IpSanitizer::rate_limit_subject( $ip ) . '_' . $form_id );
	}

	/**
	 * @param string $ip      Indirizzo IP del mittente.
	 * @param int    $form_id ID del formulario.
	 * @return int
	 */
	private function current_count( string $ip, int $form_id ): int {
		$count = FreshTransient::get( self::transient_key( $ip, $form_id ) );

		return is_numeric( $count ) ? (int) $count : 0;
	}

	/**
	 * @return int
	 */
	private function max_attempts(): int {
		return (int) $this->settings->get( 'logicoo_form_rate_limit_max_attempts' );
	}

	/**
	 * @return int
	 */
	private function window_seconds(): int {
		return (int) $this->settings->get( 'logicoo_form_rate_limit_window_minutes' ) * MINUTE_IN_SECONDS;
	}

	/**
	 * @param string $ip      Indirizzo IP del mittente.
	 * @param int    $form_id ID del formulario.
	 * @return string
	 */
	private static function transient_key( string $ip, int $form_id ): string {
		return 'logicoo_form_rl_' . hash( 'sha256', IpSanitizer::rate_limit_subject( $ip ) . '_' . $form_id );
	}
}
