<?php
/**
 * Regola di limite: invii per sessione anonima (per browser/dispositivo).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Limits\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Limits\EntryLookup;
use LogicooForm\Limits\LimitRuleInterface;
use LogicooForm\Submission\SubmissionRequest;

/**
 * LI-003 (docs/SPECIFICATION.md §17, docs/ARCHITECTURE.md §14.4/§14.7) —
 * segnale dichiaratamente debole (un token di sessione anonima è legato a un
 * cookie, aggirabile cancellando i cookie o con una finestra privata): se il
 * token è assente (cookie mai arrivato, bloccato dal browser, o mai
 * impostato perché nessuna regola lo richiedeva al momento del rendering),
 * questa regola **non blocca mai** — degrado sicuro esplicito, mai un invio
 * legittimo respinto per una scelta del browser del visitatore.
 */
final class SessionLimitRule implements LimitRuleInterface {

	/**
	 * @var EntryLookup
	 */
	private EntryLookup $entries;

	/**
	 * @param EntryLookup $entries Accesso alla tabella delle risposte.
	 */
	public function __construct( EntryLookup $entries ) {
		$this->entries = $entries;
	}

	/**
	 * {@inheritDoc}
	 */
	public function check( array $rule, int $form_id, SubmissionRequest $request, array $context = array() ): ?string {
		unset( $context );

		$token = $request->session_token();
		$max   = (int) ( $rule['max_total'] ?? 0 );

		if ( '' === $token || $max <= 0 ) {
			return null;
		}

		if ( $this->entries->count_by_session( $form_id, $token ) < $max ) {
			return null;
		}

		$message = trim( (string) ( $rule['message'] ?? '' ) );

		return '' !== $message ? $message : __( 'You have already reached the maximum number of submissions allowed from this browser for this form.', 'logicoo-form' );
	}
}
