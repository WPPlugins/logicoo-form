<?php
/**
 * Esiti degli invii riusciti, per chiave di idempotenza.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Support\FreshTransient;

/**
 * M-08 (D-11): `form-core.js` genera una chiave casuale di 128 bit al caricamento del form e la rimanda
 * uguale a ogni nuovo tentativo, finché un invio non riesce. Il server registra l'esito di un invio riuscito
 * sotto `hash( form_id, chiave )` per un'ora; una richiesta con una chiave già registrata riceve lo stesso esito
 * senza un nuovo insert né nuove notifiche (un visitatore che riprova dopo un errore di rete o un timeout, o un
 * doppio invio partito prima della risposta).
 *
 * La chiave non viene mai dal markup del server: con una cache di pagina due visitatori avrebbero la stessa.
 * Il percorso senza JavaScript non ha chiave (il redirect dopo il POST lo protegge già dal ricaricamento).
 * `remember()` si chiama dentro la sezione serializzata per form, subito dopo l'insert: un secondo tentativo
 * arrivato mentre il primo spedisce ancora le notifiche trova già la chiave.
 */
final class IdempotencyStore {

	/**
	 * Prefisso dei transient (eliminati anche alla disinstallazione).
	 *
	 * @var string
	 */
	public const TRANSIENT_PREFIX = 'logicoo_form_idem_';

	/**
	 * Durata della registrazione.
	 *
	 * @var int
	 */
	private const TTL = HOUR_IN_SECONDS;

	/**
	 * Esito già registrato per questa chiave, se c'è.
	 *
	 * @param int    $form_id Id del formulario.
	 * @param string $key     Chiave di idempotenza (già validata da `SubmissionRequest::idempotency_key()`).
	 * @return array{reference: string, entry_id: int, outcome: ?array<string, mixed>}|null
	 */
	public function find( int $form_id, string $key ): ?array {
		if ( '' === $key ) {
			return null;
		}

		$stored = FreshTransient::get( self::transient_name( $form_id, $key ) );

		if ( ! is_array( $stored ) || ! isset( $stored['reference'] ) || ! is_string( $stored['reference'] ) || '' === $stored['reference'] ) {
			return null;
		}

		return array(
			'reference' => $stored['reference'],
			'entry_id'  => (int) ( $stored['entry_id'] ?? 0 ),
			// QC-006 — assente finché l'invio originale non ha calcolato l'esito, o se registrato prima della 1.4.0.
			'outcome'   => isset( $stored['outcome'] ) && is_array( $stored['outcome'] ) ? $stored['outcome'] : null,
		);
	}

	/**
	 * Registra l'esito di un invio riuscito.
	 *
	 * @param int                       $form_id   Id del formulario.
	 * @param string                    $key       Chiave di idempotenza.
	 * @param string                    $reference Numero di riferimento dell'invio.
	 * @param int                       $entry_id  Id della risposta (0 con `disable_storage`).
	 * @param array<string, mixed>|null $outcome Esito mostrato (QC-006), registrato dopo il filtro.
	 * @return void
	 */
	public function remember( int $form_id, string $key, string $reference, int $entry_id, ?array $outcome = null ): void {
		if ( '' === $key ) {
			return;
		}

		set_transient(
			self::transient_name( $form_id, $key ),
			array(
				'reference' => $reference,
				'entry_id'  => $entry_id,
				'outcome'   => $outcome,
			),
			self::TTL
		);
	}

	/**
	 * @param int    $form_id Id del formulario.
	 * @param string $key     Chiave di idempotenza.
	 * @return string
	 */
	private static function transient_name( int $form_id, string $key ): string {
		return self::TRANSIENT_PREFIX . hash( 'sha256', $form_id . '|' . $key );
	}
}
