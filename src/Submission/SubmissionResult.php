<?php
/**
 * Esito di una submission.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Value object immutabile restituito da `SubmissionController::process()` —
 * stesso principio di `Validation\ValidationResult`: nessuna dipendenza da
 * funzioni WordPress, eseguibile con PHPUnit puro. I due adattatori di
 * trasporto (`AjaxSubmissionHandler`/`ClassicSubmissionHandler`) traducono
 * questo stesso oggetto in una risposta JSON o in un redirect PRG, ciascuno
 * col proprio formato — la logica di cosa è successo resta unica qui.
 */
final class SubmissionResult {

	/**
	 * @var bool
	 */
	private bool $success;

	/**
	 * @var string[]
	 */
	private array $errors;

	/**
	 * @var string|null
	 */
	private ?string $reference;

	/**
	 * @var int|null
	 */
	private ?int $entry_id;

	/**
	 * @var string
	 */
	private string $code;

	/**
	 * Errori per campo (M-17): `id campo => messaggi`.
	 *
	 * @var array<string, string[]>
	 */
	private array $field_errors = array();

	/**
	 * Valori inviati, già sanitizzati, per ripopolare il form dopo un errore senza JavaScript (M-17):
	 * solo i campi visibili che si possono ripopolare (mai file, firma o totali calcolati).
	 *
	 * @var array<string, mixed>
	 */
	private array $values = array();

	/**
	 * Esito da mostrare dopo un invio riuscito (QC-006, `SubmissionOutcome`); `null` se non riuscito.
	 *
	 * @var array{message: ?string, redirect: ?string, external: bool}|null
	 */
	private ?array $outcome = null;

	/**
	 * @param bool        $success   Esito complessivo.
	 * @param string[]    $errors    Messaggi di errore (vuoto se riuscita).
	 * @param string|null $reference Numero di riferimento generato (solo se riuscita).
	 * @param int|null    $entry_id  Id della risposta salvata (solo se riuscita e il salvataggio ha prodotto una riga).
	 * @param string      $code      Codice macchina dell'errore (vuoto se generico), letto dal JS per reagire (es. rinnovo del nonce).
	 */
	private function __construct( bool $success, array $errors, ?string $reference, ?int $entry_id, string $code = '' ) {
		$this->success   = $success;
		$this->errors    = $errors;
		$this->reference = $reference;
		$this->entry_id  = $entry_id;
		$this->code      = $code;
	}

	/**
	 * @param string                                                          $reference Numero di riferimento generato per questa submission.
	 * @param int|null                                                        $entry_id  Id della risposta salvata, o `null` se il salvataggio non ha prodotto una riga (`disable_storage`).
	 * @param array{message: ?string, redirect: ?string, external: bool}|null $outcome Esito da mostrare (QC-006), già ripulito da `SubmissionOutcome`.
	 * @return self
	 */
	public static function success( string $reference, ?int $entry_id, ?array $outcome = null ): self {
		$result          = new self( true, array(), $reference, $entry_id );
		$result->outcome = $outcome;

		return $result;
	}

	/**
	 * @param string[] $errors Messaggi di errore (almeno uno).
	 * @param string   $code   Codice macchina opzionale dell'errore.
	 * @return self
	 */
	public static function failure( array $errors, string $code = '' ): self {
		return new self( false, $errors, null, null, $code );
	}

	/**
	 * Esito negativo con gli errori per campo e i valori da ripopolare (M-17).
	 *
	 * @param string[]                $errors       Messaggi di errore (almeno uno).
	 * @param array<string, string[]> $field_errors Errori per id di campo.
	 * @param array<string, mixed>    $values       Valori sanitizzati per id di campo.
	 * @param string                  $code         Codice macchina opzionale dell'errore.
	 * @return self
	 */
	public static function failure_with_input( array $errors, array $field_errors, array $values, string $code = '' ): self {
		$result               = new self( false, $errors, null, null, $code );
		$result->field_errors = $field_errors;
		$result->values       = $values;

		return $result;
	}

	/**
	 * @return bool
	 */
	public function is_success(): bool {
		return $this->success;
	}

	/**
	 * @return string[]
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * @return string|null
	 */
	public function reference(): ?string {
		return $this->reference;
	}

	/**
	 * @return int|null
	 */
	public function entry_id(): ?int {
		return $this->entry_id;
	}

	/**
	 * @return string
	 */
	public function code(): string {
		return $this->code;
	}

	/**
	 * @return array<string, string[]>
	 */
	public function field_errors(): array {
		return $this->field_errors;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function values(): array {
		return $this->values;
	}

	/**
	 * Esito da mostrare dopo un invio riuscito (QC-006).
	 *
	 * @since 1.4.0
	 *
	 * @return array{message: ?string, redirect: ?string, external: bool}|null
	 */
	public function outcome(): ?array {
		return $this->outcome;
	}
}
