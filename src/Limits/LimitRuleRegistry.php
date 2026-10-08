<?php
/**
 * Registro dei tipi di regola di limite disponibili.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Limits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Limits\OptionCumulativeTotalStore;
use LogicooForm\Limits\Rules\AccountLimitRule;
use LogicooForm\Limits\Rules\CumulativeValueLimitRule;
use LogicooForm\Limits\Rules\IpLimitRule;
use LogicooForm\Limits\Rules\SessionLimitRule;
use LogicooForm\Limits\Rules\TotalCountLimitRule;

/**
 * Mappa `type_key => LimitRuleInterface`. L'elenco è chiuso (P-01, D-09b): nessun filtro per
 * aggiungere tipi; un tipo sconosciuto salvato in un form è conservato e ignorato
 * (`Form\LimitRuleRepository`, `LimitEvaluator`). Contiene le 4 regole di fase `early`
 * (docs/ARCHITECTURE.md §14.3/§14.4) e `cumulative_value` (fase `late`, §14.5/§14.6).
 */
final class LimitRuleRegistry {

	/**
	 * Tutti i tipi registrati.
	 *
	 * @param EntryLookup $entries Accesso alla tabella delle risposte, condiviso da ogni regola.
	 * @return array<string, LimitRuleInterface>
	 */
	public static function all( EntryLookup $entries ): array {
		return array(
			'ip'               => new IpLimitRule( $entries ),
			'session'          => new SessionLimitRule( $entries ),
			'account'          => new AccountLimitRule( $entries ),
			'total_count'      => new TotalCountLimitRule( $entries ),
			'cumulative_value' => new CumulativeValueLimitRule( $entries, new OptionCumulativeTotalStore() ),
		);
	}

	/**
	 * Il tipo registrato per una chiave, o `null` se non esiste.
	 *
	 * @param string      $type    Chiave del tipo (es. `ip`).
	 * @param EntryLookup $entries Accesso alla tabella delle risposte.
	 * @return LimitRuleInterface|null
	 */
	public static function get( string $type, EntryLookup $entries ): ?LimitRuleInterface {
		$rules = self::all( $entries );

		return $rules[ $type ] ?? null;
	}
}
