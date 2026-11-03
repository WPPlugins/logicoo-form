<?php
/**
 * Invio delle notifiche email dopo una submission.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Email;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Conditions\ConditionEvaluator;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Logging\Logger;
use LogicooForm\Plugin;
use LogicooForm\Support\EntryAttachmentResolver;
use LogicooForm\Support\MailFromHeader;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Si aggancia all'azione `logicoo_form_after_submission` di
 * `Submission\SubmissionController::process()`: il controller non conosce
 * le notifiche (docs/ARCHITECTURE.md §4.13). Per ciascuna notifica
 * configurata per il formulario: valuta la
 * condizione di invio (stesso motore AND/OR di `Conditions\ConditionEvaluator`
 * già usato per i campi — decisione di Architettura §4.8), risolve il
 * destinatario, sostituisce i segnaposto, invia via `wp_mail()`.
 *
 * Gli allegati sono i file dei campi `file` e `signature` **non esclusi**
 * (`exclude_from_data`) dalla submission corrente, per le notifiche che li
 * allegano (`attach_files`, M-10/D-05: vedi `attaches_files()`).
 * Il PDF generato (PD-007) è invece un allegato
 * **opt-in per singola notifica** (`$notification['attach_pdf']`), un
 * meccanismo distinto — risolto tramite il filtro
 * `logicoo_form_entry_pdf_path` (`Pdf\PdfGenerator`, priorità 5, sempre
 * eseguito prima di questa classe per costruzione — mai un accoppiamento
 * diretto a quella classe, vedi `docs/ARCHITECTURE.md` §17.6).
 */
final class NotificationMailer {

	/**
	 * Allegati in più di un addon per notifica (QC-008).
	 */
	private const MAX_ADDON_ATTACHMENTS = 5;

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'logicoo_form_after_submission', array( self::class, 'maybe_send' ), 10, 4 );
	}

	/**
	 * @param int                  $entry_id   Id della risposta salvata, `0` se l'inserimento non è avvenuto (le notifiche partono comunque, anche a storage disattivato; l'id serve solo agli allegati degli addon, QC-008).
	 * @param int                  $form_id    Id del formulario.
	 * @param array<string, mixed> $entry_data Dati salvati (già sanitizzati, chiave = id campo).
	 * @param string               $reference  Numero di riferimento della submission.
	 * @return void
	 */
	public static function maybe_send( int $entry_id, int $form_id, array $entry_data, string $reference ): void {
		/** @var NotificationRepository $notification_repository */
		$notification_repository = Plugin::instance()->container()->get( 'email.notification_repository' );
		$notifications           = $notification_repository->get_notifications( $form_id );

		if ( array() === $notifications ) {
			return;
		}

		/** @var FormRepository $forms */
		$forms        = Plugin::instance()->container()->get( 'form.repository' );
		$structure    = $forms->get_resolved_structure( $form_id );
		$fields_by_id = ServerValidationPipeline::flatten_fields( $structure );
		$context      = PlaceholderReplacer::build_context( $fields_by_id, $entry_data, PlaceholderReplacer::resolve_page_titles( $structure ) );
		$values       = self::values_only( $context );

		// RP-012 (d) — un gruppo come bersaglio vale il numero di righe: la condizione legge le righe salvate.
		foreach ( $fields_by_id as $field_id => $field ) {
			if ( RepeaterField::TYPE === ( $field['type'] ?? '' ) ) {
				$values[ $field_id ] = $entry_data[ $field_id ] ?? array();
			}
		}

		// QC-004 — un risultato di un addon è un bersaglio delle condizioni come un campo sempre visibile.
		$condition_fields = $fields_by_id;

		foreach ( $context as $id => $entry ) {
			if ( ! empty( $entry['result'] ) ) {
				$condition_fields[ $id ] = array(
					'id'   => $id,
					'type' => 'result',
				);
			}
		}

		$evaluator = new ConditionEvaluator();

		foreach ( $notifications as $notification ) {
			if ( ! self::condition_met( $notification, $condition_fields, $values, $evaluator ) ) {
				continue;
			}

			$invalid = self::invalid_fixed_count( $notification );

			if ( $invalid > 0 ) {
				self::log_invalid_recipients( (string) $notification['id'], $form_id, $invalid );
			}

			$recipients = self::recipients( $notification, $context );

			// PF-012: senza un destinatario valido in "To" non si invia nulla, anche con Cc/Bcc.
			if ( array() === $recipients['to'] ) {
				continue;
			}

			self::send( $notification, $recipients, $context, $reference, $fields_by_id, $entry_data, $form_id, $entry_id );
		}
	}

	/**
	 * Destinatari risolti di una notifica (PF-011, PF-012): un indirizzo già in "To" non si ripete in Cc o
	 * Bcc, uno di Cc non si ripete in Bcc.
	 *
	 * @param array<string, mixed>                               $notification Notifica normalizzata.
	 * @param array<string, array{label: string, value: string}> $context      Valori dei campi.
	 * @return array{to: array<int, string>, cc: array<int, string>, bcc: array<int, string>}
	 */
	public static function recipients( array $notification, array $context ): array {
		$to  = RecipientResolver::resolve_recipients( (string) ( $notification['to'] ?? '' ), $context );
		$cc  = array_values( array_diff( RecipientResolver::resolve_recipients( (string) ( $notification['cc'] ?? '' ), $context ), $to ) );
		$bcc = array_values( array_diff( RecipientResolver::resolve_recipients( (string) ( $notification['bcc'] ?? '' ), $context ), $to, $cc ) );

		return array(
			'to'  => $to,
			'cc'  => $cc,
			'bcc' => $bcc,
		);
	}

	/**
	 * Indirizzi fissi non validi in To, Cc e Bcc insieme (B-04, PF-014).
	 *
	 * @param array<string, mixed> $notification Notifica normalizzata.
	 * @return int
	 */
	public static function invalid_fixed_count( array $notification ): int {
		$invalid = 0;

		foreach ( array( 'to', 'cc', 'bcc' ) as $key ) {
			$invalid += RecipientResolver::invalid_fixed_count( (string) ( $notification[ $key ] ?? '' ) );
		}

		return $invalid;
	}

	/**
	 * Voci di To, Cc e Bcc che citano da soli un gruppo ripetibile (`{G}`) o un suo campo (`{C}`): non danno
	 * destinatari, perché il campo ha un valore per riga; si usa `{G:N:C}` (PF-020).
	 *
	 * @param array<string, mixed>                $notification Notifica normalizzata.
	 * @param array<string, array<string, mixed>> $fields_by_id Campi di primo livello (`ServerValidationPipeline::flatten_fields()`).
	 * @return int
	 */
	public static function group_field_references( array $notification, array $fields_by_id ): int {
		$group_ids = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( RepeaterField::TYPE !== ( $field['type'] ?? '' ) ) {
				continue;
			}

			$group_ids[] = (string) $field_id;

			foreach ( RepeaterExpander::children( $field ) as $child ) {
				$group_ids[] = (string) $child['id'];
			}
		}

		$count = 0;

		foreach ( array( 'to', 'cc', 'bcc' ) as $key ) {
			$refs   = RecipientResolver::field_references( (string) ( $notification[ $key ] ?? '' ) );
			$count += count( array_intersect( $refs, $group_ids ) );
		}

		return $count;
	}

	/**
	 * B-04: una riga nel registro errori per notifica al giorno, non a ogni invio (il registro tiene poche
	 * righe: un form molto usato nasconderebbe gli errori veri). La notice al salvataggio resta immediata.
	 *
	 * @param string $notification_id Id della notifica.
	 * @param int    $form_id         Id del formulario.
	 * @param int    $invalid         Numero di indirizzi non validi.
	 * @return void
	 */
	private static function log_invalid_recipients( string $notification_id, int $form_id, int $invalid ): void {
		$transient = 'logicoo_form_bad_recipient_' . md5( $form_id . '|' . $notification_id );

		if ( false !== get_transient( $transient ) ) {
			return;
		}

		set_transient( $transient, 1, DAY_IN_SECONDS );
		Logger::warning( sprintf( 'Notification "%1$s" of form #%2$d: %3$d recipient address(es) are not valid email addresses and were skipped.', $notification_id, $form_id, $invalid ) );
	}

	/**
	 * @param array<string, array{label: string, value: string}> $context Valori (`PlaceholderReplacer::build_context()`).
	 * @return array<string, string>
	 */
	private static function values_only( array $context ): array {
		$values = array();

		foreach ( $context as $field_id => $entry ) {
			$values[ $field_id ] = $entry['value'];
		}

		return $values;
	}

	/**
	 * Valuta `cond_logic`/`conditions` di una notifica riusando
	 * `ConditionEvaluator::is_field_visible()` con un "campo" fittizio senza
	 * id proprio (`id: ''`) — la stessa ricorsione anti-manipolazione già
	 * garantita per la visibilità dei campi si applica quindi anche qui: una
	 * notifica condizionata da un campo a sua volta nascosto non può mai
	 * attivarsi.
	 *
	 * @param array<string, mixed>                $notification Notifica normalizzata.
	 * @param array<string, array<string, mixed>> $fields_by_id Campi di primo livello noti.
	 * @param array<string, string>               $values       Valori correnti, indicizzati per id di campo.
	 * @param ConditionEvaluator                  $evaluator    Istanza condivisa del motore di condizioni.
	 * @return bool
	 */
	private static function condition_met( array $notification, array $fields_by_id, array $values, ConditionEvaluator $evaluator ): bool {
		$pseudo_field = array(
			'id'         => '',
			'cond_logic' => $notification['cond_logic'] ?? 'and',
			'conditions' => $notification['conditions'] ?? array(),
		);

		return $evaluator->is_field_visible( $pseudo_field, $fields_by_id, $values );
	}

	/**
	 * @param array<string, mixed>                               $notification Notifica normalizzata.
	 * @param array<string, array<int, string>>                  $recipients   Destinatari `to`/`cc`/`bcc` già risolti e validati (`recipients()`).
	 * @param array<string, array{label: string, value: string}> $context      Valori (`PlaceholderReplacer::build_context()`).
	 * @param string                                             $reference    Numero di riferimento.
	 * @param array<string, array<string, mixed>>                $fields_by_id Campi di primo livello noti.
	 * @param array<string, mixed>                               $entry_data   Dati salvati della submission.
	 * @param int                                                $form_id      Id del formulario (log tecnico, mai dati personali; punti di estensione degli addon).
	 * @param int                                                $entry_id     Id della risposta, `0` se non salvata.
	 * @return void
	 */
	private static function send( array $notification, array $recipients, array $context, string $reference, array $fields_by_id, array $entry_data, int $form_id, int $entry_id = 0 ): void {
		$replacer = new PlaceholderReplacer();

		// QC-007 — segnaposto degli addon (escapati per l'oggetto e per il corpo).
		$field_ids = array_keys( $fields_by_id );
		$subject   = $replacer->replace_subject( (string) $notification['subject'], $context, $reference, PlaceholderReplacer::addon_replacements( $form_id, $entry_data, 'email_subject', $field_ids ) );
		$body      = nl2br( $replacer->replace( (string) $notification['body'], $context, $reference, true, PlaceholderReplacer::addon_replacements( $form_id, $entry_data, 'email_body', $field_ids ) ), false );

		$reply_to = RecipientResolver::resolve_reply_to( (string) $notification['reply_to'], $context );

		$headers   = array( 'Content-Type: text/html; charset=UTF-8' );
		$headers[] = MailFromHeader::header();

		if ( null !== $reply_to ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		// PF-012: un'intestazione per indirizzo, già validato con is_email() da RecipientResolver.
		foreach ( $recipients['cc'] as $address ) {
			$headers[] = 'Cc: ' . $address;
		}

		foreach ( $recipients['bcc'] as $address ) {
			$headers[] = 'Bcc: ' . $address;
		}

		$attachments = self::attaches_files( $notification )
			? EntryAttachmentResolver::resolve( $fields_by_id, $entry_data )
			: array();

		if ( ! empty( $notification['attach_pdf'] ) ) {
			$pdf_path = self::pdf_attachment_path( $form_id, $entry_data, $reference );

			if ( null !== $pdf_path ) {
				$attachments[] = $pdf_path;
			}
		}

		$attachments = array_merge( $attachments, self::addon_attachments( $notification, $form_id, $entry_id, $entry_data ) );

		$sent = wp_mail( $recipients['to'], $subject, $body, $headers, $attachments );

		if ( ! $sent ) {
			Logger::error(
				sprintf(
					'wp_mail() returned false for notification "%1$s" of form #%2$d (submission %3$s).',
					(string) $notification['id'],
					$form_id,
					$reference
				)
			);
		}
	}

	/**
	 * QC-008 — allegati in più di un addon (per esempio un attestato): solo file esistenti nella cartella dei caricamenti
	 * del sito, al massimo cinque per notifica. Il file resta dell'addon, che lo crea e lo cancella.
	 *
	 * @param array<string, mixed> $notification Notifica normalizzata.
	 * @param int                  $form_id      Id del form.
	 * @param int                  $entry_id     Id della risposta, `0` se non salvata.
	 * @param array<string, mixed> $entry_data   Dati salvati.
	 * @return string[] Percorsi assoluti ammessi.
	 */
	private static function addon_attachments( array $notification, int $form_id, int $entry_id, array $entry_data ): array {
		/**
		 * Allegati in più di una notifica (QC-008).
		 *
		 * @since 1.4.0
		 *
		 * @param string[]             $paths        Percorsi assoluti (vuoto).
		 * @param array<string, mixed> $notification Notifica (id, destinatari, oggetto…).
		 * @param int                  $form_id      Id del form.
		 * @param int                  $entry_id     Id della risposta, `0` se non salvata.
		 * @param array<string, mixed> $entry_data   Dati salvati, risultati compresi.
		 */
		$paths = apply_filters( 'logicoo_form_notification_attachments', array(), $notification, $form_id, $entry_id, $entry_data );

		if ( ! is_array( $paths ) || array() === $paths ) {
			return array();
		}

		$base = realpath( (string) wp_upload_dir( null, false )['basedir'] );

		if ( false === $base ) {
			return array();
		}

		$base    = trailingslashit( wp_normalize_path( $base ) );
		$allowed = array();

		foreach ( $paths as $path ) {
			$real = is_string( $path ) && '' !== $path ? realpath( $path ) : false;

			if ( false === $real || ! is_file( $real ) || 0 !== strpos( wp_normalize_path( $real ), $base ) ) {
				continue;
			}

			$allowed[ $real ] = $real;

			if ( count( $allowed ) >= self::MAX_ADDON_ATTACHMENTS ) {
				break;
			}
		}

		return array_values( $allowed );
	}

	/**
	 * Se la notifica allega i file caricati dal visitatore (M-10, D-05).
	 * `auto`: sì verso un indirizzo fisso, no verso un indirizzo preso da un
	 * campo, che il visitatore sceglie (altrimenti chiunque potrebbe farsi
	 * spedire file attraverso il server del sito). Il PDF segue solo
	 * `attach_pdf`: è generato dal sito, non contiene file del visitatore.
	 *
	 * @param array<string, mixed> $notification Notifica normalizzata.
	 * @return bool
	 */
	public static function attaches_files( array $notification ): bool {
		$mode = (string) ( $notification['attach_files'] ?? 'auto' );

		if ( 'yes' === $mode || 'no' === $mode ) {
			return 'yes' === $mode;
		}

		// PF-013: in "auto" basta un indirizzo scelto dal visitatore in To, Cc o Bcc per non allegare.
		foreach ( array( 'to', 'cc', 'bcc' ) as $key ) {
			if ( array() !== RecipientResolver::field_references( (string) ( $notification[ $key ] ?? '' ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Risolve il path assoluto del PDF generato per **questa** submission
	 * (PD-007) tramite il filtro `logicoo_form_entry_pdf_path` —
	 * disaccoppiamento deliberato da `Pdf\PdfGenerator`, mai un riferimento
	 * diretto a quella classe (stesso principio già seguito per
	 * `logicoo_form_after_submission` stesso, `docs/ARCHITECTURE.md` §17.6).
	 * `null` in ogni caso "nessun allegato", mai un'eccezione: Generazione PDF
	 * disattivata per questo form, generazione fallita (PD-009), o il file
	 * nel frattempo non più presente su disco.
	 *
	 * @param int                  $form_id    Id del formulario.
	 * @param array<string, mixed> $entry_data Dati salvati della submission.
	 * @param string               $reference  Numero di riferimento.
	 * @return string|null
	 */
	private static function pdf_attachment_path( int $form_id, array $entry_data, string $reference ): ?string {
		$path = apply_filters( 'logicoo_form_entry_pdf_path', null, $form_id, $entry_data, $reference );

		return is_string( $path ) && '' !== $path && file_exists( $path ) ? $path : null;
	}
}
