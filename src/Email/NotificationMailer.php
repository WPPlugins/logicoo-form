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
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'logicoo_form_after_submission', array( self::class, 'maybe_send' ), 10, 4 );
	}

	/**
	 * @param int                  $entry_id   Id della risposta salvata, `0` se l'inserimento non è avvenuto (non usato qui: le notifiche non dipendono dal salvataggio — le email restano attive anche a storage disattivato).
	 * @param int                  $form_id    Id del formulario.
	 * @param array<string, mixed> $entry_data Dati salvati (già sanitizzati, chiave = id campo).
	 * @param string               $reference  Numero di riferimento della submission.
	 * @return void
	 */
	public static function maybe_send( int $entry_id, int $form_id, array $entry_data, string $reference ): void {
		unset( $entry_id );

		/** @var NotificationRepository $notification_repository */
		$notification_repository = Plugin::instance()->container()->get( 'email.notification_repository' );
		$notifications           = $notification_repository->get_notifications( $form_id );

		if ( array() === $notifications ) {
			return;
		}

		/** @var FormRepository $forms */
		$forms        = Plugin::instance()->container()->get( 'form.repository' );
		$structure    = $forms->get_structure( $form_id );
		$fields_by_id = ServerValidationPipeline::flatten_fields( $structure );
		$context      = PlaceholderReplacer::build_context( $fields_by_id, $entry_data, PlaceholderReplacer::resolve_page_titles( $structure ) );
		$values       = self::values_only( $context );

		// RP-012 (d) — un gruppo come bersaglio vale il numero di righe: la condizione legge le righe salvate.
		foreach ( $fields_by_id as $field_id => $field ) {
			if ( RepeaterField::TYPE === ( $field['type'] ?? '' ) ) {
				$values[ $field_id ] = $entry_data[ $field_id ] ?? array();
			}
		}

		$evaluator = new ConditionEvaluator();

		foreach ( $notifications as $notification ) {
			if ( ! self::condition_met( $notification, $fields_by_id, $values, $evaluator ) ) {
				continue;
			}

			$invalid = RecipientResolver::invalid_fixed_count( (string) $notification['to'] );

			if ( $invalid > 0 ) {
				self::log_invalid_recipients( (string) $notification['id'], $form_id, $invalid );
			}

			$to = RecipientResolver::resolve_recipients( (string) $notification['to'], $context );

			if ( array() === $to ) {
				continue;
			}

			self::send( $notification, $to, $context, $reference, $fields_by_id, $entry_data, $form_id );
		}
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
	 * @param array<int, string>                                 $to           Destinatari già risolti e validati.
	 * @param array<string, array{label: string, value: string}> $context      Valori (`PlaceholderReplacer::build_context()`).
	 * @param string                                             $reference    Numero di riferimento.
	 * @param array<string, array<string, mixed>>                $fields_by_id Campi di primo livello noti.
	 * @param array<string, mixed>                               $entry_data   Dati salvati della submission.
	 * @param int                                                $form_id      Id del formulario, solo per il log tecnico in caso di errore (mai dati personali).
	 * @return void
	 */
	private static function send( array $notification, array $to, array $context, string $reference, array $fields_by_id, array $entry_data, int $form_id ): void {
		$replacer = new PlaceholderReplacer();

		$subject = $replacer->replace_subject( (string) $notification['subject'], $context, $reference );
		$body    = nl2br( $replacer->replace( (string) $notification['body'], $context, $reference, true ), false );

		$reply_to = RecipientResolver::resolve_reply_to( (string) $notification['reply_to'], $context );

		$headers   = array( 'Content-Type: text/html; charset=UTF-8' );
		$headers[] = MailFromHeader::header();

		if ( null !== $reply_to ) {
			$headers[] = 'Reply-To: ' . $reply_to;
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

		$sent = wp_mail( $to, $subject, $body, $headers, $attachments );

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

		return null === RecipientResolver::field_reference( (string) ( $notification['to'] ?? '' ) );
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
