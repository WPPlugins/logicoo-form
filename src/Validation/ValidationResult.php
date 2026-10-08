<?php
/**
 * Esito di una validazione.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Value object immutabile restituito da `Fields\FieldTypeInterface::validate()`
 * e da `ServerValidationPipeline` per l'intero formulario. Nessuna
 * dipendenza da funzioni WordPress: eseguibile con
 * PHPUnit puro (vedi `docs/ARCHITECTURE.md` §4.20 — le classi di servizio
 * ritornano `ValidationResult`/`WP_Error` invece di lanciare eccezioni verso
 * l'utente finale).
 */
final class ValidationResult {

	/**
	 * @var bool
	 */
	private bool $valid;

	/**
	 * @var string[]
	 */
	private array $errors;

	/**
	 * Errori per campo (M-17): `id campo => messaggi`, per mostrarli accanto al campo senza JavaScript.
	 *
	 * @var array<string, string[]>
	 */
	private array $field_errors;

	/**
	 * @param bool                    $valid        Esito complessivo.
	 * @param string[]                $errors       Messaggi di errore (vuoto se `$valid` è `true`).
	 * @param array<string, string[]> $field_errors Errori per campo.
	 */
	private function __construct( bool $valid, array $errors, array $field_errors = array() ) {
		$this->valid        = $valid;
		$this->errors       = $errors;
		$this->field_errors = $field_errors;
	}

	/**
	 * Costruisce un esito positivo, senza errori.
	 *
	 * @return self
	 */
	public static function success(): self {
		return new self( true, array() );
	}

	/**
	 * Costruisce un esito negativo con uno o più messaggi di errore.
	 *
	 * @param string[]                $errors       Messaggi di errore (almeno uno).
	 * @param array<string, string[]> $field_errors Gli stessi messaggi raggruppati per id di campo, se noti.
	 * @return self
	 */
	public static function failure( array $errors, array $field_errors = array() ): self {
		return new self( false, $errors, $field_errors );
	}

	/**
	 * @return bool
	 */
	public function is_valid(): bool {
		return $this->valid;
	}

	/**
	 * @return string[]
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * @return array<string, string[]>
	 */
	public function field_errors(): array {
		return $this->field_errors;
	}
}
