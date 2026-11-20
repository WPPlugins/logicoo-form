<?php
/**
 * Esito di un invio senza JavaScript, conservato per la pagina di ritorno.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Calendar\IcsLink;

/**
 * Dopo un invio classico il visitatore torna alla pagina del form con un solo parametro,
 * `logicoo_form_outcome`, che porta un token casuale di 128 bit (docs/ARCHITECTURE.md §26.6):
 *
 * - l'esito (inviato o no, riferimento, messaggi, errori per campo e, dopo un errore, i valori da
 *   ripresentare) vive in un transient di 15 minuti, **letto una volta sola** e poi cancellato;
 * - il form lo mostra solo se il token appartiene al suo id (B-08: un URL scritto a mano non basta più
 *   a far comparire "inviato" con un testo a scelta).
 *
 * I valori sono dati personali: restano al massimo 15 minuti nella tabella delle option (dichiarato
 * nell'informativa del plugin, `Privacy\PrivacyIntegration`).
 */
final class ClassicOutcomeStore {

	/**
	 * Parametro di query col token.
	 *
	 * @var string
	 */
	public const QUERY_PARAM = 'logicoo_form_outcome';

	/**
	 * Prefisso del transient (eliminato anche alla disinstallazione).
	 *
	 * @var string
	 */
	public const TRANSIENT_PREFIX = 'logicoo_form_outcome_';

	/**
	 * Durata massima dell'esito.
	 *
	 * @var int
	 */
	private const TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Esiti già letti in questa richiesta, per token: una seconda istanza dello stesso form nella stessa
	 * pagina non lo mostra di nuovo.
	 *
	 * @var array<string, true>
	 */
	private static array $taken = array();

	/**
	 * Conserva l'esito e restituisce il token da mettere nell'URL di ritorno.
	 *
	 * @param int              $form_id Id del formulario.
	 * @param SubmissionResult $result  Esito dell'invio.
	 * @return string
	 */
	public static function save( int $form_id, SubmissionResult $result ): string {
		$token = bin2hex( random_bytes( 16 ) );

		set_transient(
			self::TRANSIENT_PREFIX . $token,
			array(
				'form_id'      => $form_id,
				'success'      => $result->is_success(),
				'reference'    => (string) $result->reference(),
				'errors'       => $result->errors(),
				'field_errors' => $result->field_errors(),
				'values'       => $result->is_success() ? array() : $result->values(),
				// QC-006 — messaggio dell'esito ('' = messaggio generico).
				'message'      => (string) ( $result->outcome()['message'] ?? '' ),
				// BK-043 — link "Add to calendar" ('' = nessuno).
				'calendar'     => (string) ( $result->outcome()['calendar'] ?? '' ),
			),
			self::TTL
		);

		return $token;
	}

	/**
	 * L'esito destinato a questo formulario, se l'URL ne porta il token; cancellato alla lettura.
	 *
	 * @param int $form_id Id del formulario che si sta mostrando.
	 * @return array{form_id: int, success: bool, reference: string, errors: string[], field_errors: array<string, string[]>, values: array<string, mixed>, message: ?string, calendar: ?string}|null
	 */
	public static function take( int $form_id ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- il token stesso è il segreto; solo lettura.
		$token = isset( $_GET[ self::QUERY_PARAM ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::QUERY_PARAM ] ) ) : '';

		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $token ) || isset( self::$taken[ $token ] ) ) {
			return null;
		}

		$outcome = get_transient( self::TRANSIENT_PREFIX . $token );

		// Un token di un altro form della stessa pagina resta per quel form.
		if ( ! is_array( $outcome ) || (int) ( $outcome['form_id'] ?? 0 ) !== $form_id ) {
			return null;
		}

		self::$taken[ $token ] = true;
		delete_transient( self::TRANSIENT_PREFIX . $token );

		return array(
			'form_id'      => $form_id,
			'success'      => ! empty( $outcome['success'] ),
			'reference'    => (string) ( $outcome['reference'] ?? '' ),
			'errors'       => array_map( 'strval', (array) ( $outcome['errors'] ?? array() ) ),
			'field_errors' => (array) ( $outcome['field_errors'] ?? array() ),
			'values'       => (array) ( $outcome['values'] ?? array() ),
			// `null` per un esito salvato prima della 1.4.0: vale ancora il testo del form.
			'message'      => isset( $outcome['message'] ) ? (string) $outcome['message'] : null,
			'calendar'     => isset( $outcome['calendar'] ) && is_string( $outcome['calendar'] ) && IcsLink::verify_url( $outcome['calendar'] ) > 0 ? $outcome['calendar'] : null,
		);
	}
}
