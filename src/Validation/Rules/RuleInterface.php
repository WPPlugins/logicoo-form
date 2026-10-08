<?php
/**
 * Contratto di una singola regola di validazione riusabile.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ogni regola verifica un solo aspetto del valore di un campo (obbligatorietà,
 * formato email, pattern per tipo di input, lunghezza) e viene composta dal
 * tipo di campo che la usa (vedi `Fields\AbstractField::validate_text_value()`)
 * — nessuna duplicazione della stessa regola tra i tipi di campo che la
 * condividono (es. `PatternRule`/`LengthRule` usate sia da `TextField` sia da
 * `TextareaField`), vedi docs/ARCHITECTURE.md §4.9.
 */
interface RuleInterface {

	/**
	 * Verifica il valore. Assume che il chiamante abbia già gestito il caso
	 * "campo vuoto e non obbligatorio" (le regole qui non vengono interpellate
	 * in quel caso).
	 *
	 * @param string               $value Valore già stringa e trim-ato, non vuoto.
	 * @param array<string, mixed> $field Configurazione del campo (per leggere label/proprietà specifiche).
	 * @return string|null Messaggio di errore, oppure `null` se il valore è valido.
	 */
	public function check( string $value, array $field ): ?string;
}
