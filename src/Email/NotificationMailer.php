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

use LogicooForm\Calendar\IcsAttachment;
use LogicooForm\Calendar\IcsBuilder;
use LogicooForm\Calendar\IcsEvent;
use LogicooForm\Conditions\ConditionEvaluator;
use LogicooForm\Conditions\EntryConditions;
use LogicooForm\Entries\DateRanges;
use LogicooForm\Entries\EntryMeta;
use LogicooForm\Entries\EntryReader;
use LogicooForm\Entries\EntryStatus;
use LogicooForm\Pdf\PdfGenerator;
use LogicooForm\Support\EntryDataKeys;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\I18n\ChoiceValues;
use LogicooForm\I18n\EntryLocale;
use LogicooForm\I18n\FormTexts;
use LogicooForm\I18n\Locale;
use LogicooForm\I18n\NotificationLanguage;
use LogicooForm\I18n\RequestLocale;
use LogicooForm\Logging\Logger;
use LogicooForm\Plugin;
use LogicooForm\Submission\EntryResults;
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
 * `logicoo_form_entry_pdf_path` (`Pdf\PdfGenerator`, priorità 9, sempre
 * eseguito prima di questa classe per costruzione — mai un accoppiamento
 * diretto a quella classe, vedi `docs/ARCHITECTURE.md` §17.6).
 *
 * **Momento d'invio** (BK-034, `send_on`, docs/ARCHITECTURE.md §56.6): `saved` (default) parte a
 * `logicoo_form_after_submission` come sempre; `confirmed` parte al salvataggio dopo gli addon (priorità 20) se la
 * risposta è già confermata, altrimenti quando lo diventa (`logicoo_form_entry_status_changed`), una sola volta;
 * `cancelled` parte a ogni annullamento (gestore o scadenza). Una risposta salvata registra gli invii fatti nelle
 * righe `EntryMeta` `_sent:…`. Le notifiche successive rileggono i dati salvati e rigenerano il PDF con lo stato di
 * quel momento (`PdfGenerator::for_entry()`, file temporaneo cancellato dopo l'invio).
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
		// BK-034 — dopo gli addon (Payments & Shop mette in attesa a priorità 5): conferma al salvataggio.
		add_action( 'logicoo_form_after_submission', array( self::class, 'send_confirmed_on_save' ), 20, 4 );
		add_action( 'logicoo_form_entry_status_changed', array( self::class, 'on_status_changed' ), 20, 4 );
	}

	/**
	 * Notifiche "When the entry is confirmed" al salvataggio, se la risposta è già confermata (nessun addon la tiene in
	 * attesa). Senza una risposta salvata (`disable_storage`) partono sempre: nessuno stato può cambiare dopo.
	 *
	 * @param int                  $entry_id   Id della risposta, `0` se non salvata.
	 * @param int                  $form_id    Id del formulario.
	 * @param array<string, mixed> $entry_data Dati salvati.
	 * @param string               $reference  Numero di riferimento.
	 * @return void
	 */
	public static function send_confirmed_on_save( int $entry_id, int $form_id, array $entry_data, string $reference ): void {
		if ( $entry_id > 0 && EntryStatus::CONFIRMED !== EntryStatus::get( $entry_id ) ) {
			return;
		}

		self::dispatch( $entry_id, $form_id, EntryResults::with_saved( $entry_id, $entry_data ), $reference, 'confirmed', false );
	}

	/**
	 * Notifiche "confirmed" e "cancelled" a un cambio di stato, con i dati salvati della risposta.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param int    $form_id  Id del form.
	 * @param string $state    Stato nuovo.
	 * @param string $old      Stato precedente.
	 * @return void
	 */
	public static function on_status_changed( $entry_id, $form_id, $state, $old ): void {
		unset( $old );

		if ( ! in_array( $state, array( EntryStatus::CONFIRMED, EntryStatus::CANCELLED ), true ) ) {
			return;
		}

		$entry = EntryReader::get( (int) $entry_id );

		if ( null === $entry || (int) $form_id !== $entry['form_id'] ) {
			return;
		}

		$reference = (string) ( $entry['entry_data'][ EntryDataKeys::REFERENCE ] ?? '' );

		self::dispatch( $entry['id'], $entry['form_id'], $entry['entry_data'], $reference, $state, true );
	}

	/**
	 * @param int                  $entry_id   Id della risposta salvata, `0` se l'inserimento non è avvenuto (le notifiche partono comunque, anche a storage disattivato; l'id serve solo agli allegati degli addon, QC-008).
	 * @param int                  $form_id    Id del formulario.
	 * @param array<string, mixed> $entry_data Dati salvati (già sanitizzati, chiave = id campo).
	 * @param string               $reference  Numero di riferimento della submission.
	 * @return void
	 */
	public static function maybe_send( int $entry_id, int $form_id, array $entry_data, string $reference ): void {
		self::dispatch( $entry_id, $form_id, EntryResults::with_saved( $entry_id, $entry_data ), $reference, 'saved', false );
	}

	/**
	 * Invia le notifiche del form con un momento d'invio.
	 *
	 * @param int                  $entry_id   Id della risposta, `0` se non salvata.
	 * @param int                  $form_id    Id del formulario.
	 * @param array<string, mixed> $entry_data Dati salvati.
	 * @param string               $reference  Numero di riferimento.
	 * @param string               $event      `saved`, `confirmed` o `cancelled`.
	 * @param bool                 $later      Fuori dall'invio del visitatore (PDF rigenerato per la risposta).
	 * @return void
	 */
	private static function dispatch( int $entry_id, int $form_id, array $entry_data, string $reference, string $event, bool $later ): void {
		/** @var NotificationRepository $notification_repository */
		$notification_repository = Plugin::instance()->container()->get( 'email.notification_repository' );
		$notifications           = array_values(
			array_filter(
				$notification_repository->get_notifications( $form_id ),
				static function ( array $notification ) use ( $event ): bool {
					return ( $notification['send_on'] ?? 'saved' ) === $event;
				}
			)
		);

		if ( array() === $notifications ) {
			return;
		}

		$sequence = 'cancelled' === $event && $entry_id > 0 ? self::cancellations( $entry_id ) : 1;

		/** @var FormRepository $forms */
		$forms        = Plugin::instance()->container()->get( 'form.repository' );
		$structure    = $forms->get_resolved_structure( $form_id );
		$fields_by_id = ServerValidationPipeline::flatten_fields( $structure );
		$context      = PlaceholderReplacer::build_context( $fields_by_id, $entry_data, PlaceholderReplacer::resolve_page_titles( $structure ), DateRanges::for_entry( $entry_id ) );

		// QC-025 — stessa preparazione delle condizioni su una risposta salvata usata dagli addon.
		list( $condition_fields, $values ) = EntryConditions::prepare( $fields_by_id, $context, $entry_data );

		$evaluator = new ConditionEvaluator();

		// ML-006 (M4) — lingua del visitatore: quella salvata con la risposta, altrimenti quella della richiesta (invio in
		// corso, o risposta non salvata); fuori dalla richiesta del visitatore è quella del sito.
		$stored  = $entry_id > 0 ? EntryLocale::stored( $entry_id ) : '';
		$visitor = '' !== $stored ? $stored : RequestLocale::current();

		foreach ( $notifications as $notification ) {
			if ( ! self::condition_met( $notification, $condition_fields, $values, $evaluator ) ) {
				continue;
			}

			// BK-034 — "confirmed" una volta per risposta, "cancelled" una volta per annullamento.
			if ( 'saved' !== $event && $entry_id > 0 && ! self::claim( $entry_id, (string) $notification['id'], $event, $sequence ) ) {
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

			// NB-005 — condizioni dei blocchi del corpo: stesso motore e stessi valori della notifica.
			$block_condition = static function ( array $block ) use ( $condition_fields, $values, $evaluator ): bool {
				return EntryConditions::evaluate( $condition_fields, $values, (string) ( $block['cond_logic'] ?? 'and' ), (array) ( $block['conditions'] ?? array() ), $evaluator );
			};

			// ML-006 (M4) — condizioni e destinatari sui valori originali (sopra); testi, etichette, scelte, PDF e testi
			// dell'interfaccia nella lingua della notifica.
			$locale = NotificationLanguage::resolve( $notification, $visitor );

			Locale::run_in(
				$locale,
				static function () use ( $notification, $recipients, $context, $reference, $structure, $fields_by_id, $entry_data, $form_id, $entry_id, $later, $block_condition, $locale ): void {
					if ( FormTexts::needed( $locale ) ) {
						// ML-006 (1.11.0) — etichette dei risultati degli addon nella lingua della notifica.
						$entry_data      = EntryResults::shown_in( $entry_data, $form_id );
						$shown_structure = FormTexts::structure( $structure, $form_id, $locale );
						$fields_by_id    = ServerValidationPipeline::flatten_fields( $shown_structure );
						$context         = PlaceholderReplacer::build_context( $fields_by_id, ChoiceValues::to_display( $fields_by_id, $entry_data ), PlaceholderReplacer::resolve_page_titles( $shown_structure ), DateRanges::for_entry( $entry_id ) );
						$notification    = FormTexts::notification( $notification, $form_id, $locale );
					}

					self::send( $notification, $recipients, $context, $reference, $fields_by_id, $entry_data, $form_id, $entry_id, $later, $block_condition );
				}
			);
		}
	}

	/**
	 * Annullamenti della risposta finora (numero d'ordine dell'annullamento in corso).
	 *
	 * @param int $entry_id Id della risposta.
	 * @return int
	 */
	private static function cancellations( int $entry_id ): int {
		return count(
			array_filter(
				EntryStatus::history( $entry_id ),
				static function ( array $item ): bool {
					return EntryStatus::CANCELLED === $item['to'];
				}
			)
		);
	}

	/**
	 * Segna l'invio di una notifica per un evento della risposta; falso se era già segnato.
	 *
	 * @param int    $entry_id        Id della risposta.
	 * @param string $notification_id Id della notifica.
	 * @param string $event           `confirmed` o `cancelled`.
	 * @param int    $sequence        Numero d'ordine dell'evento.
	 * @return bool
	 */
	private static function claim( int $entry_id, string $notification_id, string $event, int $sequence ): bool {
		// Chiave entro i 64 caratteri di `EntryMeta`, qualunque sia la lunghezza dell'id della notifica.
		$key = '_sent:' . substr( md5( $notification_id ), 0, 12 ) . ':' . $event . ':' . max( 1, $sequence );

		if ( null !== EntryMeta::get( $entry_id, 'logicoo-form', $key ) ) {
			return false;
		}

		return EntryMeta::add( $entry_id, 'logicoo-form', $key, gmdate( 'Y-m-d H:i:s' ) );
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
		return EntryConditions::evaluate( $fields_by_id, $values, (string) ( $notification['cond_logic'] ?? 'and' ), (array) ( $notification['conditions'] ?? array() ), $evaluator );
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
	 * @param bool                                               $later        Notifica successiva all'invio (BK-034): PDF rigenerato per la risposta.
	 * @param callable|null                                      $block_condition Condizioni dei blocchi del corpo (NB-005); `null` = nessun blocco vero.
	 * @return void
	 */
	private static function send( array $notification, array $recipients, array $context, string $reference, array $fields_by_id, array $entry_data, int $form_id, int $entry_id = 0, bool $later = false, ?callable $block_condition = null ): void {
		$replacer = new PlaceholderReplacer();

		// QC-007 — segnaposto degli addon (escapati per l'oggetto e per il corpo).
		$field_ids = array_keys( $fields_by_id );
		$subject   = $replacer->replace_subject( (string) $notification['subject'], $context, $reference, PlaceholderReplacer::addon_replacements( $form_id, $entry_data, 'email_subject', $field_ids, $entry_id ) );
		// NB-006, NB-007 — documento HTML con paragrafi senza righe vuote in più, e versione di solo testo.
		$rendered = NotificationBody::render(
			$notification,
			$subject,
			$context,
			$reference,
			PlaceholderReplacer::addon_replacements( $form_id, $entry_data, 'email_body', $field_ids, $entry_id ),
			$block_condition ?? static function (): bool {
				return false;
			}
		);
		$body     = $rendered['html'];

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

		$temporary_pdf = null;

		if ( ! empty( $notification['attach_pdf'] ) ) {
			// ML-006 (M4) — notifica in una lingua diversa da quella del sito: PDF temporaneo in quella lingua (quello
			// salvato con la risposta è nella lingua del sito).
			$own_language = FormTexts::needed( Locale::composing() );

			if ( $later && $entry_id > 0 ) {
				// BK-034 — notifica successiva: PDF della risposta con lo stato di adesso, cancellato dopo l'invio.
				$pdf_path = PdfGenerator::for_entry( $entry_id );
			} elseif ( $own_language ) {
				$pdf_path = PdfGenerator::temporary_for( $form_id, $entry_data, $reference, $entry_id );
			} else {
				$pdf_path = self::pdf_attachment_path( $form_id, $entry_data, $reference );
			}

			if ( null !== $pdf_path ) {
				$attachments[] = $pdf_path;
				$temporary_pdf = $later || $own_language ? $pdf_path : null;
			}
		}

		$attachments = array_merge( $attachments, self::addon_attachments( $notification, $form_id, $entry_id, $entry_data ) );

		// BK-040 — evento di calendario, file temporaneo tolto dopo l'invio.
		$temporary_ics = self::ics_attachment( $notification, $context, $reference, $fields_by_id, $entry_data, $form_id, $entry_id, array_merge( $recipients['to'], $recipients['cc'] ) );

		if ( null !== $temporary_ics ) {
			$attachments[] = $temporary_ics;
		}

		// NB-007 — parte di solo testo (`multipart/alternative`) solo per questo invio: `wp_mail()` azzera `AltBody`
		// a ogni email, e l'azione si toglie subito dopo.
		$alt_body = static function ( $phpmailer ) use ( $rendered ): void {
			// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- proprietà di PHPMailer.
			if ( is_object( $phpmailer ) && property_exists( $phpmailer, 'AltBody' ) && '' === (string) $phpmailer->AltBody && '' !== $rendered['text'] ) {
				$phpmailer->AltBody = $rendered['text'];
			}
			// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		};

		add_action( 'phpmailer_init', $alt_body );

		try {
			// ML-011 — email già composta: nessun plugin di traduzione la ritraduce (`I18n\OwnMail`).
			$sent = \LogicooForm\I18n\OwnMail::send(
				static function () use ( $recipients, $subject, $body, $headers, $attachments ): bool {
					return wp_mail( $recipients['to'], $subject, $body, $headers, $attachments );
				}
			);
		} finally {
			remove_action( 'phpmailer_init', $alt_body );

			if ( null !== $temporary_pdf ) {
				wp_delete_file( $temporary_pdf );
			}

			if ( null !== $temporary_ics ) {
				IcsAttachment::discard( $temporary_ics );
			}
		}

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
	 * File `.ics` della notifica (BK-040…BK-044): un invito (`METHOD:REQUEST`, organizzatore il mittente, partecipanti i
	 * destinatari visibili); `METHOD:CANCEL` per una notifica "When the entry is cancelled", così il calendario del
	 * destinatario toglie l'evento aggiunto prima (stesso `UID`, `SEQUENCE` più alta).
	 *
	 * @param array<string, mixed>                $notification Notifica normalizzata.
	 * @param array<string, mixed>                $context      Valori per i segnaposto.
	 * @param string                              $reference    Riferimento.
	 * @param array<string, array<string, mixed>> $fields_by_id Campi del form.
	 * @param array<string, mixed>                $entry_data   Dati salvati.
	 * @param int                                 $form_id      Id del form.
	 * @param int                                 $entry_id     Id della risposta, `0` se non salvata.
	 * @param string[]                            $attendees    Destinatari visibili (To e Cc, mai Bcc: il file è letto da tutti).
	 * @return string|null Percorso del file temporaneo, `null` senza evento.
	 */
	private static function ics_attachment( array $notification, array $context, string $reference, array $fields_by_id, array $entry_data, int $form_id, int $entry_id, array $attendees ): ?string {
		if ( empty( $notification['ics_enabled'] ) ) {
			return null;
		}

		$event = IcsEvent::for_notification(
			$notification,
			array(
				'form_id'      => $form_id,
				'entry_id'     => $entry_id,
				'entry_data'   => $entry_data,
				'fields_by_id' => $fields_by_id,
				'context'      => $context,
				'reference'    => $reference,
				'cancelled'    => 'cancelled' === ( $notification['send_on'] ?? 'saved' ),
				'addon'        => PlaceholderReplacer::addon_replacements( $form_id, $entry_data, 'email_subject', array_keys( $fields_by_id ), $entry_id ),
				// BK-042 — invito: il calendario lo collega al mittente reale dell'email, che ne è l'organizzatore.
				'organizer'    => MailFromHeader::effective(),
				'attendees'    => $attendees,
			)
		);
		$ics   = null === $event ? '' : IcsBuilder::build( $event );

		if ( '' === $ics ) {
			Logger::warning( sprintf( 'Notification "%1$s" of form #%2$d was sent without its calendar event: the entry has no valid date.', (string) $notification['id'], $form_id ) );

			return null;
		}

		return IcsAttachment::write( $ics, (string) $event['summary'] );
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
