<?php
/**
 * Contratto opzionale dei tipi di campo che ricevono un array.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Un tipo che non implementa questa interfaccia (anche di un addon) riceve
 * solo stringhe: un array inviato per quel campo (`field_x[]` manomesso) è
 * un errore di validazione, mai un valore salvato. Un array ammesso contiene
 * solo valori scalari.
 */
interface AcceptsArrayValue {

	/**
	 * Se il campo, con la sua configurazione, riceve un array.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return bool
	 */
	public function accepts_array( array $field ): bool;
}
