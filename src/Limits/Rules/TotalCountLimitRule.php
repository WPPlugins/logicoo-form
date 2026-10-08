<?php
/**
 * Regola di limite: numero totale di invii ricevuti dal formulario.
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
 * LI-005 (docs/SPECIFICATION.md §17, docs/ARCHITECTURE.md §14.4) — tetto
 * indipendente da chi invia. Un formulario con `disable_storage`
 * attivo non ha mai righe in `entries`: `count_by_form()` restituisce
 * sempre `0`, quindi questa regola non blocca mai in quello stato: è
 * un'incoerenza di configurazione, non un errore della regola.
 */
final class TotalCountLimitRule implements LimitRuleInterface {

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
		unset( $request, $context );

		$max = (int) ( $rule['max_total'] ?? 0 );

		if ( $max <= 0 ) {
			return null;
		}

		if ( $this->entries->count_by_form( $form_id ) < $max ) {
			return null;
		}

		$message = trim( (string) ( $rule['message'] ?? '' ) );

		return '' !== $message ? $message : __( 'This form has reached the maximum number of submissions allowed.', 'logicoo-form' );
	}
}
