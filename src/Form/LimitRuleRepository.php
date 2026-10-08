<?php
/**
 * Accesso alla lista di regole di limite di invio di un formulario.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Sanitization\NumericValueSanitizer;

/**
 * CRUD della lista di regole di limite per formulario (docs/ARCHITECTURE.md
 * §14.1, LI-001/LI-009), mirror diretto di `Email\NotificationRepository`
 * (stessa forma "N blocchi indipendenti", stessa difesa in profondità: ogni
 * regola viene ri-sanitizzata qui, indipendentemente da cosa arriva dal
 * client).
 *
 * Consumata dalla meta box "Limiti di invio" (`assets/admin/js/limits.js`)
 * e da `Submission\SubmissionController`, che passa le regole a
 * `Limits\LimitEvaluator` (§14.3).
 */
final class LimitRuleRepository {

	/**
	 * Tipi di regola ammessi (LI-009), incluso `cumulative_value` (LI-006,
	 * valutato da `LimitEvaluator::check_late()`, docs/ARCHITECTURE.md §14.5).
	 *
	 * @var string[]
	 */
	private const ALLOWED_TYPES = array( 'ip', 'session', 'account', 'total_count', 'cumulative_value' );

	/**
	 * Lunghezza massima del messaggio di blocco personalizzato (LI-008) —
	 * stessa scala ragionevole già usata per i campi brevi di
	 * `NotificationRepository::MAX_SHORT_FIELD_LENGTH`, qui più ampia perché
	 * un messaggio utente è tipicamente più lungo di un destinatario/oggetto.
	 *
	 * @var int
	 */
	private const MAX_MESSAGE_LENGTH = 500;

	/**
	 * Carica le regole di limite di un formulario, già normalizzate/sanitizzate.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_limits( int $form_id ): array {
		$raw     = get_post_meta( $form_id, FormMetaSchema::LIMITS_KEY, true );
		$decoded = is_string( $raw ) && '' !== trim( $raw ) ? json_decode( $raw, true ) : null;

		return self::sanitize_limits( is_array( $decoded ) ? $decoded : array() );
	}

	/**
	 * Salva le regole di limite di un formulario, sempre ri-normalizzate
	 * prima del salvataggio (nessuna fiducia nel JSON grezzo inviato dal
	 * browser).
	 *
	 * @param int                              $form_id ID del post formulario.
	 * @param array<int, array<string, mixed>> $limits  Regole grezze (tipicamente decodificate dal client).
	 * @return void
	 */
	public function save_limits( int $form_id, array $limits ): void {
		// wp_slash() — stesso motivo di Form\FormRepository::save_structure():
		// `update_post_meta()` chiama sempre `wp_unslash()` internamente, che
		// altrimenti eroderebbe i backslash legittimi di `wp_json_encode()` (es.
		// accenti/apostrofi nel messaggio personalizzato di una regola, LI-008).
		update_post_meta( $form_id, FormMetaSchema::LIMITS_KEY, wp_slash( (string) wp_json_encode( self::sanitize_limits( $limits ) ) ) );
	}

	/**
	 * @param array<int, mixed> $raw Lista grezza di regole.
	 * @return array<int, array<string, mixed>>
	 */
	public static function sanitize_limits( array $raw ): array {
		$limits = array();

		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$limits[] = self::normalize_rule( $item );
		}

		return $limits;
	}

	/**
	 * @param array<string, mixed> $item Regola grezza.
	 * @return array<string, mixed>
	 */
	private static function normalize_rule( array $item ): array {
		return array(
			'id'              => self::normalize_id( $item['id'] ?? '' ),
			'type'            => self::normalize_type( $item['type'] ?? '' ),
			'enabled'         => ! empty( $item['enabled'] ),
			'max_total'       => self::normalize_max_total( $item['max_total'] ?? null ),
			'source_field_id' => self::normalize_field_reference( $item['source_field_id'] ?? '' ),
			'threshold'       => NumericValueSanitizer::sanitize_optional( $item['threshold'] ?? '' ),
			'message'         => mb_substr( sanitize_textarea_field( (string) ( $item['message'] ?? '' ) ), 0, self::MAX_MESSAGE_LENGTH ),
		);
	}

	/**
	 * P-01 (D-09b): i tipi di regola sono chiusi, ma un tipo sconosciuto (per esempio salvato da una
	 * versione futura o da un'estensione rimossa) si conserva così com'è: `Limits\LimitEvaluator` lo
	 * ignora e il pannello lo mostra come regola non riconosciuta. Mai convertito in `ip`, che
	 * cambierebbe in silenzio il significato della regola. Solo una regola senza tipo diventa `ip`.
	 *
	 * @param mixed $raw Tipo grezzo.
	 * @return string
	 */
	private static function normalize_type( $raw ): string {
		$type = is_string( $raw ) ? $raw : '';

		if ( in_array( $type, self::ALLOWED_TYPES, true ) ) {
			return $type;
		}

		$type = substr( sanitize_key( $type ), 0, 64 );

		return '' === $type ? self::ALLOWED_TYPES[0] : $type;
	}

	/**
	 * @param mixed $raw Valore grezzo di `max_total`.
	 * @return int|null `null` se assente/non numerico/non positivo — una regola con `max_total` non valido è tollerata (mai bloccante al salvataggio) ma non blocca mai un invio (stessa guardia già applicata da ogni `Limits\Rules\*`).
	 */
	private static function normalize_max_total( $raw ): ?int {
		if ( ! is_numeric( $raw ) ) {
			return null;
		}

		$value = (int) $raw;

		return $value > 0 ? $value : null;
	}

	/**
	 * Sanitizza un riferimento a un id di campo (`source_field_id`) senza
	 * alterarne il maiuscolo/minuscolo — stesso principio e stessa espressione
	 * regolare di `Email\NotificationRepository::normalize_field_reference()`.
	 *
	 * @param mixed $raw Valore grezzo.
	 * @return string Stringa vuota se non valido.
	 */
	private static function normalize_field_reference( $raw ): string {
		$value = sanitize_text_field( (string) $raw );

		return 1 === preg_match( '/^[a-zA-Z0-9_\-]{1,64}$/', $value ) ? $value : '';
	}

	/**
	 * Identificativo stabile di una regola (solo per la gestione lato UI —
	 * riordino/eliminazione di una riga del repeater — mai usato dal motore
	 * di valutazione). Rigenerato se assente/malformato.
	 *
	 * @param mixed $raw Id grezzo.
	 * @return string
	 */
	private static function normalize_id( $raw ): string {
		$id = sanitize_key( (string) $raw );

		return '' !== $id ? $id : 'limit_' . wp_generate_password( 8, false, false );
	}
}
