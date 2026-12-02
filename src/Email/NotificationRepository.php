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

use LogicooForm\Calendar\IcsEvent;
use LogicooForm\Conditions\EntryConditions;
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
	 * Momenti d'invio di una notifica (BK-034).
	 *
	 * @var string[]
	 */
	public const SEND_ON = array( 'saved', 'confirmed', 'cancelled' );

	/**
	 * ML-006 (M4) — lingua della notifica: `auto` (predefinita: quella del visitatore se il destinatario è un campo del
	 * form, altrimenti quella del sito), `site`, `visitor` (`I18n\NotificationLanguage`).
	 */
	public const LANGUAGES = array( 'auto', 'site', 'visitor' );

	/**
	 * Lunghezza massima di oggetto/destinatario/Reply-To, stessa scala
	 * ragionevole di `sanitize_text_field()` (un tetto previene payload
	 * abnormi salvati in post meta).
	 *
	 * @var int
	 */
	private const MAX_SHORT_FIELD_LENGTH = 255;

	/**
	 * Lunghezza massima della descrizione dell'evento `.ics` (come `Calendar\IcsBuilder`).
	 *
	 * @var int
	 */
	private const MAX_ICS_DESCRIPTION = 5000;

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
			'conditions'   => EntryConditions::normalize_conditions( (array) ( $item['conditions'] ?? array() ) ),
			// PD-007: allegato PDF opt-in per singola notifica — `bool`, non `'1'`/`'0'`
			// come le impostazioni scalari di `FormMetaSchema` (questo repository salva/legge un array
			// PHP nativo via JSON, mai passato attraverso `$_POST`/`checked()`, nessun bisogno di quella
			// convenzione stringa). Se assente/malformato: `false`, mai un allegato non richiesto.
			'attach_pdf'   => ! empty( $item['attach_pdf'] ),
			// M-10/D-05: allegati del visitatore. `auto` (default, anche per una notifica senza
			// questa chiave) = allega solo se il destinatario è un indirizzo fisso.
			'attach_files' => in_array( $item['attach_files'] ?? '', self::ATTACH_FILES_MODES, true ) ? $item['attach_files'] : 'auto',
			// BK-034 — quando inviare: al salvataggio (default, anche per le notifiche salvate prima), alla conferma o
			// all'annullamento della risposta (solo per i form con gli stati).
			'send_on'      => in_array( $item['send_on'] ?? '', self::SEND_ON, true ) ? $item['send_on'] : 'saved',
			// ML-006 (M4) — lingua dell'email; assente nelle notifiche salvate prima: `auto`.
			'language'     => in_array( $item['language'] ?? '', self::LANGUAGES, true ) ? $item['language'] : 'auto',
			// NB-005 — blocchi condizionali del corpo (`{if:nome}`); assenti nelle notifiche salvate prima.
			'blocks'       => self::normalize_blocks( $item['blocks'] ?? array() ),
		) + self::normalize_ics( $item );
	}

	/**
	 * Blocchi condizionali (NB-005, NB-009, docs/ARCHITECTURE.md §61.3): nome `[a-z0-9_-]{1,40}` unico nella notifica
	 * (un doppione o un nome vuoto è scartato), condizioni con le regole della notifica, contenuto e testo "altrimenti"
	 * ripuliti come il corpo; al massimo `NotificationBody::MAX_BLOCKS`.
	 *
	 * @param mixed $raw Blocchi grezzi.
	 * @return array<int, array{name: string, cond_logic: string, conditions: array<int, array<string, string>>, body: string, else: string}>
	 */
	private static function normalize_blocks( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$blocks = array();

		foreach ( $raw as $block ) {
			if ( ! is_array( $block ) || ! is_scalar( $block['name'] ?? null ) ) {
				continue;
			}

			$name = substr( sanitize_key( (string) $block['name'] ), 0, 40 );

			if ( '' === $name || isset( $blocks[ $name ] ) ) {
				continue;
			}

			$blocks[ $name ] = array(
				'name'       => $name,
				'cond_logic' => 'or' === ( $block['cond_logic'] ?? 'and' ) ? 'or' : 'and',
				'conditions' => EntryConditions::normalize_conditions( is_array( $block['conditions'] ?? null ) ? $block['conditions'] : array() ),
				'body'       => is_scalar( $block['body'] ?? null ) ? wp_kses_post( (string) $block['body'] ) : '',
				'else'       => is_scalar( $block['else'] ?? null ) ? wp_kses_post( (string) $block['else'] ) : '',
			);

			if ( count( $blocks ) >= NotificationBody::MAX_BLOCKS ) {
				break;
			}
		}

		return array_values( $blocks );
	}

	/**
	 * Impostazioni del file `.ics` (BK-040, docs/ARCHITECTURE.md §56.7): spento se assenti (notifiche salvate prima).
	 * I campi sono solo id: se non sono più un campo Data o Ora del form, all'invio l'evento non si crea o resta senza
	 * ora (`Calendar\IcsEvent`).
	 *
	 * @param array<string, mixed> $item Notifica grezza.
	 * @return array<string, mixed>
	 */
	private static function normalize_ics( array $item ): array {
		$duration = isset( $item['ics_duration'] ) && is_numeric( $item['ics_duration'] ) ? (int) $item['ics_duration'] : IcsEvent::DEFAULT_DURATION;

		return array(
			'ics_enabled'     => ! empty( $item['ics_enabled'] ),
			// BK-043 — link "Add to calendar" nella pagina di conferma.
			'ics_link'        => ! empty( $item['ics_link'] ),
			'ics_date_field'  => self::field_id( $item['ics_date_field'] ?? '' ),
			'ics_time_field'  => self::field_id( $item['ics_time_field'] ?? '' ),
			'ics_end_field'   => self::field_id( $item['ics_end_field'] ?? '' ),
			'ics_duration'    => $duration >= 1 && $duration <= IcsEvent::MAX_DURATION ? $duration : IcsEvent::DEFAULT_DURATION,
			'ics_title'       => is_scalar( $item['ics_title'] ?? null ) ? self::truncate( sanitize_text_field( (string) $item['ics_title'] ) ) : '',
			'ics_location'    => is_scalar( $item['ics_location'] ?? null ) ? self::truncate( sanitize_text_field( (string) $item['ics_location'] ) ) : '',
			'ics_description' => is_scalar( $item['ics_description'] ?? null ) ? mb_substr( sanitize_textarea_field( (string) $item['ics_description'] ), 0, self::MAX_ICS_DESCRIPTION ) : '',
		);
	}

	/**
	 * Id di un campo (stesso formato degli id del builder), vuoto se non valido.
	 *
	 * @param mixed $raw Valore grezzo.
	 * @return string
	 */
	private static function field_id( $raw ): string {
		$value = is_scalar( $raw ) ? (string) $raw : '';

		return 1 === preg_match( '/^[a-zA-Z0-9_\-]{1,64}$/', $value ) ? $value : '';
	}

	/**
	 * Reply-To (RA-002): l'id di un campo come `Conditions\EntryConditions::normalize_target()`, oppure un campo di un gruppo ripetibile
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
