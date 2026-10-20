<?php
/**
 * Contratto opzionale dei tipi di campo che possono stare dentro un gruppo ripetibile.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interfaccia marcatore (RP-019, `docs/ARCHITECTURE.md` §31.8). I tipi del core ammessi in un gruppo sono fissati in
 * `RepeaterField::CORE_CHILD_TYPES`; un tipo di un addon entra in un gruppo solo se implementa questa interfaccia, che
 * dichiara: il campo funziona con un id virtuale `{id}__r{chiave}` per riga (nomi, `data-logicoo-form-field`, extra
 * input e informazione accessoria per riga) e i suoi script si avviano anche su una riga aggiunta dopo il caricamento
 * (eventi `logicoo-form:row-added` / `row-duplicated`, `detail.row`). Un figlio di un tipo che non lo dichiara rende il
 * form non disponibile, come un tipo non registrato (UT-001).
 *
 * @since 1.3.0
 */
interface RepeatableInterface {
}
