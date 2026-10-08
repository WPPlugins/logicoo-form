<?php
/**
 * Contratto comune a ogni tipo di campo.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\ValidationResult;

/**
 * Ogni tipo di campo implementa questo contratto. `FieldTypeRegistry`
 * mappa `type_key => FieldTypeInterface` (i tipi del core più quelli
 * aggiunti con il filtro `logicoo_form_field_types`), così frontend,
 * submission e builder delegano a un solo posto per tipo invece di uno
 * `switch` ripetuto in più punti — vedi docs/ARCHITECTURE.md §4.7.
 *
 * Il pannello proprietà del builder non è un metodo di questa interfaccia:
 * lo genera il JavaScript del builder da `default_properties()`, e un
 * addon aggiunge le proprie righe con l'API del
 * builder, `LFB.Fields.registerTypeRows()` (docs/ARCHITECTURE.md §20).
 */
interface FieldTypeInterface {

	/**
	 * Chiave del tipo (es. `text`), usata come indice in `FieldTypeRegistry`
	 * e come valore della proprietà `type` di ogni campo nella struttura.
	 *
	 * @return string
	 */
	public function type(): string;

	/**
	 * Etichetta visibile nella palette del builder.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Proprietà di default per un nuovo campo di questo tipo (comuni +
	 * specifiche del tipo), usate dal builder al momento della creazione.
	 *
	 * @return array<string, mixed>
	 */
	public function default_properties(): array;

	/**
	 * Sanitizza un valore inviato dall'utente finale prima di salvarlo/usarlo
	 * (entry salvata, placeholder email) — passo separato dalla validazione,
	 * eseguito comunque anche su un campo che non ha superato la validazione
	 * (mai la sola linea di difesa: la validazione ha già rifiutato la
	 * submission a monte in quel caso).
	 *
	 * **Contratto sugli slash**: `$raw_value` arriva già senza gli slash di
	 * `wp_magic_quotes()`, tolti una volta sola da
	 * `Submission\SubmissionRequest`. Un'implementazione non chiama mai
	 * `wp_unslash()`/`stripslashes()`: toglierebbe i backslash scritti dal
	 * visitatore (`C:\Documenti` diventerebbe `C:Documenti`).
	 *
	 * **Contratto sulla forma**: un tipo riceve un array solo se implementa
	 * `AcceptsArrayValue` e lo accetta per quel campo; altrimenti riceve
	 * sempre una stringa (la pipeline rifiuta prima un array non ammesso).
	 * Viene chiamato solo per i campi visibili secondo la logica condizionale.
	 *
	 * @param mixed                $raw_value Valore grezzo, già senza slash.
	 * @param array<string, mixed> $field     Configurazione del campo.
	 * @param array<string, mixed> $context   Contesto della submission (`submitted`, `fields_by_id`): lo usano i tipi calcolati come `Fields\TotalField` (LF-003), che ignorano `$raw_value` e ricalcolano dal server; gli altri tipi lo ignorano.
	 * @return mixed
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() );

	/**
	 * Valida un valore inviato dall'utente finale contro la configurazione
	 * del campo (obbligatorietà, formato, ecc.).
	 *
	 * @param mixed                $value   Valore grezzo (tipicamente da `$_POST`).
	 * @param array<string, mixed> $field   Configurazione del campo.
	 * @param array<string, mixed> $context Contesto della submission (`submitted`, `fields_by_id`), per i tipi che dipendono da altri valori inviati.
	 * @return ValidationResult
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult;

	/**
	 * Markup HTML del campo lato frontend pubblico.
	 *
	 * @param array<string, mixed> $field   Configurazione del campo.
	 * @param array<string, mixed> $context Contesto di rendering (`value` per ripopolare il campo dopo un errore di un invio senza JavaScript, M-17).
	 * @return string
	 */
	public function render( array $field, array $context = array() ): string;
}
