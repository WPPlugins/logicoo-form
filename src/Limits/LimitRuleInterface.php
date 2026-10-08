<?php
/**
 * Contratto di una singola regola di limite di invio.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Limits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Submission\SubmissionRequest;

/**
 * Ogni regola verifica un solo criterio (identità o soglia) indipendente
 * dalle altre — combinazione AND implicita tra le regole attive di un
 * formulario, nessun motore booleano (LI-007, docs/ARCHITECTURE.md §14.3).
 * Stesso pattern di ritorno di `Validation\Rules\RuleInterface::check()`:
 * `null` = non blocca, stringa = messaggio di blocco da mostrare.
 */
interface LimitRuleInterface {

	/**
	 * Verifica se questa regola blocca l'invio corrente.
	 *
	 * @param array<string, mixed> $rule    Configurazione della regola (`Form\LimitRuleRepository::get_limits()`).
	 * @param int                  $form_id ID del formulario.
	 * @param SubmissionRequest    $request Richiesta di submission corrente.
	 * @param array<string, mixed> $context Dati aggiuntivi, usati solo dalle regole di fase `late` (es. `entry_value` per `cumulative_value`, docs/ARCHITECTURE.md §14.5/§14.6) — ignorato dalle regole di fase `early`.
	 * @return string|null Messaggio di blocco, oppure `null` se la regola non blocca.
	 */
	public function check( array $rule, int $form_id, SubmissionRequest $request, array $context = array() ): ?string;
}
