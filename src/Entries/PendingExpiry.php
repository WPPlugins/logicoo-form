<?php
/**
 * Scadenza delle risposte in attesa (BK-027).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Jobs\Job;
use LogicooForm\Jobs\JobQueue;
use LogicooForm\Jobs\JobResult;

/**
 * Una risposta che resta "Pending" più di N minuti (impostazione del form `pending_expiry`, 0 = mai) viene annullata
 * e libera i suoi posti (docs/ARCHITECTURE.md §56.5). Quando una risposta entra in attesa si mette in coda un lavoro
 * del core con il ritardo; all'esecuzione annulla (causa `expired`) solo se la risposta è ancora in attesa e il gestore
 * non ha scelto nulla. La coda dei lavori del core porta con sé nuovi tentativi e recupero.
 */
final class PendingExpiry {

	/**
	 * Proprietario dei lavori.
	 *
	 * @var string
	 */
	private const OWNER = 'logicoo-form';

	/**
	 * Gestore dei lavori.
	 *
	 * @var string
	 */
	public const HANDLER = 'logicoo_form_expire_pending';

	/**
	 * Minuti massimi dell'attesa (30 giorni).
	 *
	 * @var int
	 */
	public const MAX_MINUTES = 43200;

	/**
	 * @return void
	 */
	public static function register(): void {
		add_action( 'logicoo_form_entry_status_changed', array( self::class, 'on_status_changed' ), 10, 3 );
		add_filter( 'logicoo_form_job_handlers', array( self::class, 'register_handler' ) );
	}

	/**
	 * @param array<string, callable> $handlers Gestori.
	 * @return array<string, callable>
	 */
	public static function register_handler( $handlers ): array {
		$handlers                  = is_array( $handlers ) ? $handlers : array();
		$handlers[ self::HANDLER ] = array( self::class, 'run' );

		return $handlers;
	}

	/**
	 * Minuti di attesa del form (0 = nessuna scadenza, oppure stati spenti).
	 *
	 * @param int $form_id Id del form.
	 * @return int
	 */
	public static function minutes( int $form_id ): int {
		if ( ! StatusActions::tracking( $form_id ) ) {
			return 0;
		}

		return max( 0, min( self::MAX_MINUTES, (int) ( new FormSettingsRepository() )->get( $form_id, 'pending_expiry' ) ) );
	}

	/**
	 * Risposta entrata in attesa: lavoro di scadenza in coda, uno per ogni ingresso in attesa (chiave con il numero di
	 * voci dello storico).
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param int    $form_id  Id del form.
	 * @param string $state    Stato nuovo.
	 * @return void
	 */
	public static function on_status_changed( $entry_id, $form_id, $state ): void {
		$entry_id = (int) $entry_id;
		$minutes  = EntryStatus::PENDING === $state ? self::minutes( (int) $form_id ) : 0;

		if ( $entry_id <= 0 || $minutes <= 0 ) {
			return;
		}

		JobQueue::enqueue(
			array(
				'owner'        => self::OWNER,
				'handler'      => self::HANDLER,
				'key'          => 'expire:' . $entry_id . ':' . count( EntryStatus::history( $entry_id ) ),
				'entry_id'     => $entry_id,
				'delay'        => $minutes * MINUTE_IN_SECONDS,
				'max_attempts' => 3,
			)
		);
	}

	/**
	 * Esecuzione del lavoro.
	 *
	 * @param Job $job Lavoro.
	 * @return JobResult
	 */
	public static function run( Job $job ): JobResult {
		$entry_id = $job->entry_id;

		if ( EntryStatus::PENDING !== EntryStatus::get( $entry_id ) || null !== EntryStatus::manual( $entry_id ) ) {
			return JobResult::skipped( 'not_pending', 'The entry is no longer pending.' );
		}

		$result = StatusActions::cancel( $entry_id, 0, 'expired' );

		if ( true === $result ) {
			return JobResult::done();
		}

		// Form occupato: si riprova; altri errori (stati spenti, risposta eliminata) chiudono il lavoro.
		return 'logicoo_form_busy' === $result->get_error_code()
			? JobResult::retry( 'busy', $result->get_error_message(), 60 )
			: JobResult::skipped( $result->get_error_code(), $result->get_error_message() );
	}
}
