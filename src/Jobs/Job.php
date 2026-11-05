<?php
/**
 * Lavoro della coda passato al gestore dell'addon (QC-015).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Valore di sola lettura (docs/ARCHITECTURE.md §48.1). `attempt` è il numero del tentativo in corso, da 1.
 */
final class Job {

	/** @var int */
	public int $id;

	/** @var string */
	public string $owner;

	/** @var string */
	public string $handler;

	/** @var string */
	public string $channel;

	/** @var int */
	public int $entry_id;

	/**
	 * Dati del lavoro, come passati a `JobQueue::enqueue()`.
	 *
	 * @var array<string, mixed>
	 */
	public array $payload;

	/** @var int */
	public int $attempt;

	/** @var int */
	public int $max_attempts;

	/**
	 * Data di creazione, UTC (`Y-m-d H:i:s`).
	 *
	 * @var string
	 */
	public string $created_at;

	/**
	 * @param array<string, mixed> $row Riga della tabella `logicoo_form_jobs`.
	 */
	public function __construct( array $row ) {
		$payload = json_decode( (string) ( $row['payload'] ?? '' ), true );

		$this->id           = (int) ( $row['id'] ?? 0 );
		$this->owner        = (string) ( $row['owner'] ?? '' );
		$this->handler      = (string) ( $row['handler'] ?? '' );
		$this->channel      = (string) ( $row['channel'] ?? '' );
		$this->entry_id     = (int) ( $row['entry_id'] ?? 0 );
		$this->payload      = is_array( $payload ) ? $payload : array();
		$this->attempt      = (int) ( $row['attempts'] ?? 0 );
		$this->max_attempts = (int) ( $row['max_attempts'] ?? 0 );
		$this->created_at   = (string) ( $row['created_at'] ?? '' );
	}
}
