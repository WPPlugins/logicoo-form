<?php
/**
 * Accesso alla lista di notifiche email di un formulario.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Email;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Form\FormMetaSchema;

/**
 * CRUD della lista di notifiche per formulario (docs/ARCHITECTURE.md §4.13):
 * N notifiche indipendenti, ciascuna con destinatario statico/dinamico,
 * Reply-To dinamico opzionale, oggetto/corpo con segnaposto, invio
 * condizionale.
 *
 * La condizione di invio (`docs/SPECIFICATION.md` §13 punto 5, deciso in
 * `docs/ARCHITECTURE.md` §4.8) riusa la stessa struttura dati
 * `cond_logic`/`conditions[]` (e lo stesso `Conditions\ConditionEvaluator`)
 * già usata per la logica condizionale dei campi, a costo architetturale
 * nullo, poiché il motore di condizioni è già un servizio condiviso.
 *
 * Ogni notifica viene ri-sanitizzata qui, indipendentemente da cosa arriva
 * dal browser (`sanitize_notifications()`), come difesa in profondità.
 */
final class NotificationRepository {

	/**
	 * Lunghezza massima di oggetto/destinatario/Reply-To, stessa scala
	 * ragionevole di `sanitize_text_field()` (un tetto previene payload
	 * abnormi salvati in post meta).
	 *
	 * @var int
	 */
	private const MAX_SHORT_FIELD_LENGTH = 255;

	/**
	 * Valori ammessi per `attach_files` (M-10, D-05).
	 *
	 * @var string[]
	 */
	public const ATTACH_FILES_MODES = array( 'auto', 'yes', 'no' );

	/**
	 * Carica le notifiche di un formulario, già normalizzate/sanitizzate.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_notifications( int $form_id ): array {
		$raw     = get_post_meta( $form_id, FormMetaSchema::NOTIFICATIONS_KEY, true );
		$decoded = is_string( $raw ) && '' !== trim( $raw ) ? json_decode( $raw, true ) : null;

		return self::sanitize_notifications( is_array( $decoded ) ? $decoded : array() );
	}

	/**
	 * Salva le notifiche di un formulario, sempre ri-normalizzate prima del
	 * salvataggio (nessuna fiducia nel JSON grezzo inviato dal browser).
	 *
	 * @param int                              $form_id      ID del post formulario.
	 * @param array<int, array<string, mixed>> $notifications Notifiche grezze (tipicamente decodificate dal client).
	 * @return void
	 */
	public function save_notifications( int $form_id, array $notifications ): void {
		// wp_slash() — stesso motivo di Form\FormRepository::save_structure():
		// `update_post_meta()` chiama sempre `wp_unslash()` internamente, che
		// altrimenti eroderebbe i backslash legittimi di `wp_json_encode()`
		// (accenti, "a capo" negli oggetto/corpo delle notifiche).
		update_post_meta( $form_id, FormMetaSchema::NOTIFICATIONS_KEY, wp_slash( (string) wp_json_encode( self::sanitize_notifications( $notifications ) ) ) );
	}

	/**
	 * @param array<int, mixed> $raw Lista grezza di notifiche.
	 * @return array<int, array<string, mixed>>
	 */
	public static function sanitize_notifications( array $raw ): array {
		$notifications = array();

		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$notifications[] = self::normalize_notification( $item );
		}

		return $notifications;
	}

	/**
	 * @param array<string, mixed> $item Notifica grezza.
	 * @return array<string, mixed>
	 */
	private static function normalize_notification( array $item ): array {
		return array(
			'id'           => self::normalize_id( $item['id'] ?? '' ),
			'to'           => self::recipient_list( $item['to'] ?? '' ),
			// PF-012: stessa sintassi e stessa sanitizzazione del destinatario; assenti nelle notifiche salvate prima.
			'cc'           => self::recipient_list( $item['cc'] ?? '' ),
			'bcc'          => self::recipient_list( $item['bcc'] ?? '' ),
			'reply_to'     => self::normalize_reply_to( $item['reply_to'] ?? '' ),
			'subject'      => self::truncate( sanitize_text_field( (string) ( $item['subject'] ?? '' ) ) ),
			'body'         => wp_kses_post( (string) ( $item['body'] ?? '' ) ),
			'cond_logic'   => 'or' === ( $item['cond_logic'] ?? 'and' ) ? 'or' : 'and',
			'conditions'   => self::normalize_conditions( (array) ( $item['conditions'] ?? array() ) ),
			// PD-007: allegato PDF opt-in per singola notifica — `bool`, non `'1'`/`'0'`
			// come le impostazioni scalari di `FormMetaSchema` (questo repository salva/legge un array
			// PHP nativo via JSON, mai passato attraverso `$_POST`/`checked()`, nessun bisogno di quella
			// convenzione stringa). Se assente/malformato: `false`, mai un allegato non richiesto.
			'attach_pdf'   => ! empty( $item['attach_pdf'] ),
			// M-10/D-05: allegati del visitatore. `auto` (default, anche per una notifica senza
			// questa chiave) = allega solo se il destinatario è un indirizzo fisso.
			'attach_files' => in_array( $item['attach_files'] ?? '', self::ATTACH_FILES_MODES, true ) ? $item['attach_files'] : 'auto',
		);
	}

	/**
	 * @param array<int, mixed> $raw Condizioni grezze.
	 * @return array<int, array<string, string>>
	 */
	private static function normalize_conditions( array $raw ): array {
		$operators  = array( 'any', 'specific', 'not', 'greater', 'gte', 'less' );
		$conditions = array();

		foreach ( $raw as $condition ) {
			if ( ! is_array( $condition ) ) {
				continue;
			}

			$target = self::normalize_condition_target( $condition['target'] ?? '' );

			if ( '' === $target ) {
				continue;
			}

			$type = (string) ( $condition['type'] ?? 'any' );

			$conditions[] = array(
				'target' => $target,
				'type'   => in_array( $type, $operators, true ) ? $type : 'any',
				'val'    => self::truncate( sanitize_text_field( (string) ( $condition['val'] ?? '' ) ) ),
			);
		}

		return $conditions;
	}

	/**
	 * Sanitizza un riferimento a un id di campo (`reply_to`, `conditions[].target`)
	 * **senza** alterarne il maiuscolo/minuscolo: a differenza di `sanitize_key()`
	 * (che minuscolizza), qui serve preservare esattamente lo stesso id con cui
	 * il campo è indicizzato in `Validation\ServerValidationPipeline::flatten_fields()`
	 * al momento dell'invio — un id lowercased non troverebbe mai corrispondenza
	 * per un campo il cui id contiene lettere maiuscole (stessa invarianza già
	 * applicata dalle condizioni dei campi nel builder, mai passate da
	 * `sanitize_key()`). Stesso charset di `Form\FormStructure::is_valid_field_id()`.
	 *
	 * @param mixed $raw Valore grezzo.
	 * @return string Stringa vuota se non valido.
	 */
	private static function normalize_field_reference( $raw ): string {
		$value = sanitize_text_field( (string) $raw );

		return 1 === preg_match( '/^[a-zA-Z0-9_\-]{1,64}$/', $value ) ? $value : '';
	}

	/**
	 * Reply-To (RA-002): l'id di un campo come `normalize_field_reference()`, oppure un campo di un gruppo ripetibile
	 * `gruppo:N:campo` (riga da 1 a 999, come i destinatari PF-018) o `gruppo:*:campo` (tutte le righe).
	 *
	 * @param mixed $raw Valore grezzo.
	 * @return string Stringa vuota se non valido.
	 */
	private static function normalize_reply_to( $raw ): string {
		$value = sanitize_text_field( (string) $raw );

		return 1 === preg_match( '/^[a-zA-Z0-9_\-]{1,64}(?::(?:[1-9][0-9]{0,2}|\*):[a-zA-Z0-9_\-]{1,64})?$/', $value ) ? $value : '';
	}

	/**
	 * Bersaglio di una condizione: l'id di un campo oppure, dal 1.4.0, un risultato di un addon `addon:{slug}:{chiave}`
	 * (QC-004, `Email\PlaceholderReplacer::result_id()`).
	 *
	 * @param mixed $raw Valore grezzo.
	 * @return string
	 */
	private static function normalize_condition_target( $raw ): string {
		$value = sanitize_text_field( (string) $raw );

		if ( 1 === preg_match( '/^addon:[a-z0-9-]{1,64}:[a-z0-9_]{1,32}$/', $value ) ) {
			return $value;
		}

		return self::normalize_field_reference( $value );
	}

	/**
	 * Identificativo stabile di una notifica (solo per la gestione lato UI —
	 * riordino/eliminazione di una riga del repeater — mai usato per la
	 * logica di invio). Rigenerato se assente/malformato.
	 *
	 * @param mixed $raw Id grezzo.
	 * @return string
	 */
	private static function normalize_id( $raw ): string {
		$id = sanitize_key( (string) $raw );

		return '' !== $id ? $id : 'notif_' . wp_generate_password( 8, false, false );
	}

	/**
	 * Elenco di destinatari (To, Cc, Bcc): solo testo, una sola riga; un valore non scalare (es. un array in un
	 * JSON di importazione) diventa vuoto.
	 *
	 * @param mixed $raw Valore grezzo.
	 * @return string
	 */
	private static function recipient_list( $raw ): string {
		return is_scalar( $raw ) ? self::truncate( sanitize_text_field( (string) $raw ) ) : '';
	}

	/**
	 * @param string $value Valore da troncare.
	 * @return string
	 */
	private static function truncate( string $value ): string {
		return mb_substr( $value, 0, self::MAX_SHORT_FIELD_LENGTH );
	}
}
