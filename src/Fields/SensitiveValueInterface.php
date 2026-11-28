<?php
/**
 * Marcatore di un tipo di campo con un valore sensibile (UR-C1, docs/ARCHITECTURE.md §57.4).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Un tipo che implementa questa interfaccia (per esempio una password di un addon) dichiara che il suo valore non va
 * mai conservato: il core lo valida come gli altri campi, ma non lo salva nella risposta, nelle bozze, nell'esito di un
 * invio con errori né nello stato del browser, non lo mostra in email, PDF, riepiloghi e Risposte, e lo rende
 * leggibile solo durante l'invio con `Submission\SensitiveValues::get()`. Non è ammesso nei gruppi ripetibili né come
 * bersaglio di condizioni. **API stabile dal core 1.9.0** (`docs/ecosystem/CONTRATTO-ADDON.md` §1.1). Nessun metodo.
 */
interface SensitiveValueInterface {
}
