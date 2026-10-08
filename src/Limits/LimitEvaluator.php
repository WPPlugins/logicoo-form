<?php
/**
 * Valutazione combinata delle regole di limite di un formulario.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Limits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Logging\Logger;
use LogicooForm\Submission\SubmissionRequest;

/**
 * Scorre le regole attive di un formulario e ritorna il primo messaggio di
 * blocco non nullo, o `null` se tutte passano (LI-007 — AND implicito, ogni
 * regola è un cancello indipendente, nessuna combinazione booleana,
 * docs/ARCHITECTURE.md §14.3). Due metodi distinti, non uno solo, per la
 * collocazione a 2 fasi nella pipeline di submission (docs/ARCHITECTURE.md
 * §14.6): `check_early()` (subito dopo `Submission\RateLimiter::is_blocked()`
 * esistente) per le regole valutabili senza conoscere il contenuto di
 * *questo* invio; `check_late()` (dopo il calcolo del valore di questo
 * invio, prima del salvataggio) per `cumulative_value` (LI-006,
 * docs/ARCHITECTURE.md §14.5/§14.6). Entrambi si rivalutano dentro la
 * sezione serializzata per formulario di `Submission\SubmissionController`
 * (A-04).
 */
final class LimitEvaluator {

	/**
	 * Tipi di regola valutati da `check_early()`.
	 *
	 * @var string[]
	 */
	private const EARLY_TYPES = array( 'ip', 'session', 'account', 'total_count' );

	/**
	 * Tipi di regola valutati da `check_late()`.
	 *
	 * @var string[]
	 */
	private const LATE_TYPES = array( 'cumulative_value' );

	/**
	 * Tipi sconosciuti già registrati in questa richiesta (`form_id|tipo`).
	 *
	 * @var array<string, true>
	 */
	private static array $logged_unknown = array();

	/**
	 * @var EntryLookup
	 */
	private EntryLookup $entries;

	/**
	 * @param EntryLookup $entries Accesso alla tabella delle risposte, condiviso da ogni regola.
	 */
	public function __construct( EntryLookup $entries ) {
		$this->entries = $entries;
	}

	/**
	 * @param array<int, array<string, mixed>> $rules   Regole del formulario (`Form\LimitRuleRepository::get_limits()`).
	 * @param int                              $form_id ID del formulario.
	 * @param SubmissionRequest                $request Richiesta di submission corrente.
	 * @return string|null Messaggio di blocco, o `null` se nessuna regola `early` blocca.
	 */
	public function check_early( array $rules, int $form_id, SubmissionRequest $request ): ?string {
		return $this->check_phase( $rules, self::EARLY_TYPES, $form_id, $request );
	}

	/**
	 * @param array<int, array<string, mixed>> $rules   Regole del formulario (`Form\LimitRuleRepository::get_limits()`).
	 * @param int                              $form_id ID del formulario.
	 * @param SubmissionRequest                $request Richiesta di submission corrente.
	 * @param array<string, mixed>             $context Dati aggiuntivi richiesti dalle regole `late` (es. `entry_value`).
	 * @return string|null Messaggio di blocco, o `null` se nessuna regola `late` blocca.
	 */
	public function check_late( array $rules, int $form_id, SubmissionRequest $request, array $context = array() ): ?string {
		return $this->check_phase( $rules, self::LATE_TYPES, $form_id, $request, $context );
	}

	/**
	 * @param array<int, array<string, mixed>> $rules         Regole del formulario.
	 * @param string[]                         $allowed_types Tipi di regola pertinenti a questa fase.
	 * @param int                              $form_id       ID del formulario.
	 * @param SubmissionRequest                $request       Richiesta di submission corrente.
	 * @param array<string, mixed>             $context       Dati aggiuntivi per le regole di fase `late`.
	 * @return string|null
	 */
	private function check_phase( array $rules, array $allowed_types, int $form_id, SubmissionRequest $request, array $context = array() ): ?string {
		foreach ( $rules as $rule ) {
			if ( empty( $rule['enabled'] ) ) {
				continue;
			}

			$type = (string) ( $rule['type'] ?? '' );

			if ( ! in_array( $type, $allowed_types, true ) ) {
				self::log_unknown_type( $type, $form_id );

				continue;
			}

			$handler = LimitRuleRegistry::get( $type, $this->entries );

			if ( null === $handler ) {
				continue;
			}

			$message = $handler->check( $rule, $form_id, $request, $context );

			if ( null !== $message ) {
				return $message;
			}
		}

		return null;
	}

	/**
	 * P-01 (D-09b): una regola di tipo sconosciuto non blocca mai; una riga nel registro errori per tipo e
	 * form al giorno, non a ogni invio (il registro tiene poche righe: un form molto usato nasconderebbe
	 * gli errori veri).
	 *
	 * @param string $type    Tipo della regola.
	 * @param int    $form_id ID del formulario.
	 * @return void
	 */
	private static function log_unknown_type( string $type, int $form_id ): void {
		if ( in_array( $type, self::EARLY_TYPES, true ) || in_array( $type, self::LATE_TYPES, true ) ) {
			return;
		}

		$key       = $form_id . '|' . $type;
		$transient = 'logicoo_form_unknown_limit_' . md5( $key );

		if ( isset( self::$logged_unknown[ $key ] ) || false !== get_transient( $transient ) ) {
			return;
		}

		self::$logged_unknown[ $key ] = true;
		set_transient( $transient, 1, DAY_IN_SECONDS );
		Logger::warning( sprintf( 'Form #%1$d has a submission limit of unknown type "%2$s": it is ignored.', $form_id, sanitize_key( $type ) ) );
	}
}
