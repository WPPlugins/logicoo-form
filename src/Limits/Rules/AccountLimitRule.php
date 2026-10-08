<?php
/**
 * Regola di limite: invii per account WordPress autenticato.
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
 * LI-004 (docs/SPECIFICATION.md §17, docs/ARCHITECTURE.md §14.4) — identità
 * più solida delle altre due (stabile tra dispositivi/sessioni), ma si
 * applica **solo** agli invii di utenti autenticati: per un visitatore
 * anonimo (`$request->user_id() === 0`) questa regola non blocca mai, per
 * costruzione — nessun fallback automatico su IP/sessione (decisione
 * esplicita di docs/SPECIFICATION.md LI-004: se l'admin vuole coprire anche
 * gli anonimi deve attivare esplicitamente anche una regola `ip`/`session`).
 */
final class AccountLimitRule implements LimitRuleInterface {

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

		$user_id = $request->user_id();
		$max     = (int) ( $rule['max_total'] ?? 0 );

		if ( $user_id <= 0 || $max <= 0 ) {
			return null;
		}

		if ( $this->entries->count_by_user( $form_id, $user_id ) < $max ) {
			return null;
		}

		$message = trim( (string) ( $rule['message'] ?? '' ) );

		return '' !== $message ? $message : __( 'You have already reached the maximum number of submissions allowed with your account for this form.', 'logicoo-form' );
	}
}
