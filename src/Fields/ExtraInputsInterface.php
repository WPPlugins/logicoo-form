<?php
/**
 * Contratto opzionale dei tipi di campo che ricevono dati in più all'invio.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AP-001 (`docs/ARCHITECTURE.md` §29.1). Il tipo stampa controlli in più con
 * `name="logicoo_form_extra[{id}][{chiave}]"` e qui ne dichiara le chiavi (`/^[a-z0-9_]{1,32}$/`, al massimo 8; le
 * altre si ignorano). All'invio il core li legge nel percorso già protetto dal nonce e li passa a `validate()` e
 * `sanitize_value()` in `$context['extra_inputs']` (`chiave => stringa`, solo le chiavi arrivate come stringhe UTF-8
 * valide entro 1.024 byte). Non si salvano mai. Bozze di "Salva e continua" e ripopolamento non passano
 * `extra_inputs`: il tipo tratta l'assenza come "nessun dato in più".
 *
 * @since 1.1.0
 */
interface ExtraInputsInterface {

	/**
	 * Chiavi dei controlli in più di questo campo.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string[]
	 */
	public function extra_input_keys( array $field ): array;
}
