<?php
/**
 * Regola di limite: tetto rigido di invii per indirizzo IP.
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
 * LI-002 (docs/SPECIFICATION.md §17, docs/ARCHITECTURE.md §14.4) —
 * complementare a `Submission\RateLimiter` (finestra scorrevole
 * sempre attiva), non equivalente: questo è un tetto totale, configurabile
 * per formulario. Come il limite di frequenza, conta lo stesso IPv4 o la
 * stessa rete /64 di un IPv6 (P-32, `EntryRepository::count_by_ip()`).
 * **Interazione nota con `logicoo_form_anonymize_ip`**:
 * se l'anonimizzazione IP globale è attiva, `$request->ip()` per il
 * mittente reale non cambia (l'anonimizzazione agisce solo su cosa viene
 * *salvato* in `EntryRepository::insert()`, non sull'IP della richiesta
 * corrente), ma ogni entry già salvata ha `user_ip=''`: `count_by_ip()`
 * non può quindi mai trovare corrispondenze storiche in quello stato — la
 * regola resta strutturalmente incapace di bloccare, mai un falso positivo
 * né un errore.
 */
final class IpLimitRule implements LimitRuleInterface {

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

		$ip  = $request->ip();
		$max = (int) ( $rule['max_total'] ?? 0 );

		if ( '' === $ip || $max <= 0 ) {
			return null;
		}

		if ( $this->entries->count_by_ip( $form_id, $ip ) < $max ) {
			return null;
		}

		$message = trim( (string) ( $rule['message'] ?? '' ) );

		return '' !== $message ? $message : __( 'You have reached the maximum number of submissions allowed from this address for this form.', 'logicoo-form' );
	}
}
