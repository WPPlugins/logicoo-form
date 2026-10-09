<?php
/**
 * Contratto opzionale dei tipi di campo il cui valore può tornare nel form dopo un errore.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interfaccia marcatore (AP-003, `docs/ARCHITECTURE.md` §29.3). Dopo un invio senza JavaScript che torna con un
 * errore, il core ripresenta i valori dei propri tipi; quello di un tipo di un addon torna solo se il tipo implementa
 * questa interfaccia, che dichiara: `sanitize_value()` non ha effetti collaterali (nessun file scritto, nessuna
 * chiamata remota) e non ha bisogno di dati in più per restituire il valore da mostrare.
 *
 * @since 1.1.0
 */
interface RepopulatableInterface {
}
