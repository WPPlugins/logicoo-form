<?php
/**
 * Orchestratore della Generazione PDF dopo una submission.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Pdf;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Email\NotificationRepository;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\I18n\ChoiceValues;
use LogicooForm\I18n\FormTexts;
use LogicooForm\I18n\Locale;
use LogicooForm\I18n\TextInventory;
use LogicooForm\Logging\Logger;
use LogicooForm\Plugin;
use LogicooForm\Storage\ProtectedFileStorage;
use LogicooForm\Submission\EntryResults;

/**
 * Si aggancia alla stessa azione già usata da `Email\NotificationMailer`
 * (`logicoo_form_after_submission`), ma a **priorità 9** — prima di
 * `NotificationMailer` (priorità 10 di default) — perché una notifica che
 * allega il PDF (PD-007) deve trovarlo già generato quando gira, e dopo gli
 * addon che mettono in attesa (5) o scrivono risultati (6–8, UR-C9)
 * (docs/ARCHITECTURE.md §17.3/§17.6).
 *
 * **Disaccoppiamento da `NotificationMailer` tramite un filtro**
 * (`logicoo_form_entry_pdf_path`), non un riferimento diretto tra le due
 * classi: `NotificationMailer` non deve sapere nulla della Generazione PDF,
 * coerente con l'architettura ad hook già in uso per l'intero plugin (stesso
 * principio del disaccoppiamento di `logicoo_form_after_submission`
 * stesso).
 *
 * **`disable_storage`** (A-01): quando `$entry_id` è `0` (nessuna riga
 * salvata) il PDF si genera solo se almeno una notifica del form lo allega
 * (`attach_pdf`), in un file temporaneo di sistema con prefisso
 * `logicoo-form-pdf-`, mai nello storage protetto. Il file vive solo per le
 * notifiche di *questa* richiesta: `Submission\SubmissionController` chiama
 * `discard_temporary()` in un `finally` dopo l'azione, anche se una notifica o
 * un addon lancia un'eccezione.
 */
final class PdfGenerator {

	/**
	 * Path assoluto del PDF generato in **questa** richiesta, o `null` se
	 * nessuna generazione è avvenuta/riuscita — stato per la sola durata
	 * della richiesta corrente, mai persistito tra richieste diverse.
	 *
	 * @var string|null
	 */
	private static ?string $generated_absolute_path = null;

	/**
	 * Id del form a cui `$generated_absolute_path` si riferisce — un solo
	 * slot è sufficiente perché al massimo una submission (quindi un form)
	 * viene elaborata per richiesta HTTP.
	 *
	 * @var int
	 */
	private static int $generated_for_form_id = 0;

	/**
	 * Se `$generated_absolute_path` è un file temporaneo di sistema (`disable_storage`).
	 *
	 * @var bool
	 */
	private static bool $generated_is_temporary = false;

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		// UR-C9: dopo gli addon che mettono in attesa (5) e scrivono risultati (6–8), prima delle notifiche (10).
		add_action( 'logicoo_form_after_submission', array( self::class, 'maybe_generate' ), 9, 4 );
		add_filter( 'logicoo_form_entry_pdf_path', array( self::class, 'filter_pdf_path' ), 10, 2 );
	}

	/**
	 * @param int                  $entry_id   Id della risposta salvata, `0` se il salvataggio è stato saltato (`disable_storage`) o l'inserimento è fallito.
	 * @param int                  $form_id    Id del formulario.
	 * @param array<string, mixed> $entry_data Dati salvati (già sanitizzati, chiave = id campo, più la chiave sintetica `_reference`).
	 * @param string               $reference  Numero di riferimento generato per questa submission.
	 * @return void
	 */
	public static function maybe_generate( int $entry_id, int $form_id, array $entry_data, string $reference ): void {
		self::discard_temporary();

		// PD-009: questo metodo gira dentro `Submission\SubmissionController::process()`, dopo il
		// salvataggio della risposta e prima che l'esito sia restituito al visitatore. Un'eccezione
		// qui non deve far fallire l'invio: l'intero corpo è coperto (anche un servizio del container
		// irraggiungibile o un'impostazione malformata) e l'unico effetto è un PDF assente. Un errore
		// fatale di PHP (per esempio memoria esaurita in dompdf) non si può catturare: la richiesta
		// del visitatore fallisce dopo il salvataggio, e un nuovo tentativo con la stessa chiave di
		// idempotenza riceve l'esito positivo già registrato (M-08).
		try {
			/** @var FormSettingsRepository $form_settings */
			$form_settings = Plugin::instance()->container()->get( 'form.settings_repository' );

			if ( '1' !== (string) $form_settings->get( $form_id, 'pdf_enabled' ) ) {
				return;
			}

			// A-01 — senza una riga a cui associarlo, un PDF che nessuna notifica allega non serve a nessuno.
			if ( $entry_id <= 0 && ! self::any_notification_attaches_pdf( $form_id ) ) {
				return;
			}

			// ML-006 (M4) — il PDF salvato con la risposta (e quello delle notifiche nella lingua del sito) è nella lingua
			// del sito, come le Risposte; una notifica in un'altra lingua allega una copia temporanea (`temporary_for()`).
			$bytes = Locale::run_in(
				Locale::site(),
				static function () use ( $form_id, $entry_data, $reference, $form_settings, $entry_id ): ?string {
					return self::render_pdf( $form_id, EntryResults::with_saved( $entry_id, $entry_data ), $reference, $form_settings, $entry_id );
				}
			);

			if ( null === $bytes ) {
				return;
			}

			if ( $entry_id > 0 ) {
				self::persist( $entry_id, $form_id, $bytes );
			} else {
				self::keep_temporarily( $form_id, $bytes );
			}
		} catch ( \Throwable $e ) {
			// Nessun dato personale nel messaggio di log (solo id numerici e il riferimento, mai valori
			// dei campi — docs/ARCHITECTURE.md §4.20).
			Logger::error(
				sprintf(
					'PDF generation failed for form #%1$d (submission %2$s): %3$s',
					$form_id,
					$reference,
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * Elimina il PDF temporaneo generato in questa richiesta (solo con
	 * `disable_storage`: un PDF persistito appartiene alla sua risposta) e
	 * azzera lo stato. Chiamata dal `finally` di
	 * `Submission\SubmissionController::process()` dopo le notifiche.
	 *
	 * @return void
	 */
	public static function discard_temporary(): void {
		if ( self::$generated_is_temporary && null !== self::$generated_absolute_path ) {
			wp_delete_file( self::$generated_absolute_path );
		}

		self::$generated_absolute_path = null;
		self::$generated_for_form_id   = 0;
		self::$generated_is_temporary  = false;
	}

	/**
	 * @param int $form_id Id del formulario.
	 * @return bool Se almeno una notifica del form ha `attach_pdf`.
	 */
	private static function any_notification_attaches_pdf( int $form_id ): bool {
		/** @var NotificationRepository $notifications */
		$notifications = Plugin::instance()->container()->get( 'email.notification_repository' );

		foreach ( $notifications->get_notifications( $form_id ) as $notification ) {
			if ( ! empty( $notification['attach_pdf'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Espone il path assoluto del PDF generato in questa richiesta a
	 * qualunque chiamante lo richieda tramite il filtro (PD-007, usato da
	 * `Email\NotificationMailer`).
	 *
	 * @param mixed $fallback Valore di ricaduta del filtro (tipicamente `null`), restituito se questa classe non ha generato nulla per `$form_id` in questa richiesta.
	 * @param int   $form_id  Id del formulario per cui si richiede il path.
	 * @return mixed
	 */
	public static function filter_pdf_path( $fallback, int $form_id ) {
		if ( null !== self::$generated_absolute_path && $form_id === self::$generated_for_form_id ) {
			return self::$generated_absolute_path;
		}

		return $fallback;
	}

	/**
	 * @param int                    $form_id       Id del formulario.
	 * @param array<string, mixed>   $entry_data    Dati salvati della submission.
	 * @param string                 $reference     Numero di riferimento.
	 * @param FormSettingsRepository $form_settings Accesso alle impostazioni per-formulario già risolto dal chiamante.
	 * @param int                    $entry_id      Id della risposta (`{entry_status}`), 0 se non salvata.
	 * @return string|null
	 */
	private static function render_pdf( int $form_id, array $entry_data, string $reference, FormSettingsRepository $form_settings, int $entry_id = 0 ): ?string {
		/** @var FormRepository $forms */
		$forms = Plugin::instance()->container()->get( 'form.repository' );
		// ML-006 (M4) — dentro `Locale::run_in()` di una notifica: etichette, scelte e testi dell'intestazione tradotti.
		$locale    = Locale::composing();
		$structure = FormTexts::structure( $forms->get_resolved_structure( $form_id ), $form_id, $locale );

		if ( FormTexts::needed( $locale ) ) {
			$entry_data = ChoiceValues::to_display( \LogicooForm\Validation\ServerValidationPipeline::flatten_fields( $structure ), $entry_data );
		}

		$html = EntryPdfBuilder::build_html(
			$structure,
			$entry_data,
			get_the_title( $form_id ),
			$reference,
			FormTexts::setting( $form_id, 'pdf_header_text', (string) $form_settings->get( $form_id, 'pdf_header_text' ), $locale, TextInventory::AREA ),
			FormTexts::setting( $form_id, 'pdf_footer_text', (string) $form_settings->get( $form_id, 'pdf_footer_text' ), $locale, TextInventory::AREA ),
			(int) $form_settings->get( $form_id, 'pdf_logo_id' ),
			$form_id,
			$entry_id
		);

		return PdfRenderer::render( $html );
	}

	/**
	 * ML-006 (M4) — PDF dell'invio in corso nella lingua di una notifica (chiamato dentro `Locale::run_in()`), in un file
	 * temporaneo di sistema che il chiamante cancella dopo l'invio. Il PDF salvato con la risposta non cambia.
	 *
	 * @param int                  $form_id    Id del form.
	 * @param array<string, mixed> $entry_data Dati salvati.
	 * @param string               $reference  Riferimento.
	 * @param int                  $entry_id   Id della risposta, 0 se non salvata.
	 * @return string|null Percorso del file temporaneo, `null` se la Generazione PDF è spenta o non riesce.
	 */
	public static function temporary_for( int $form_id, array $entry_data, string $reference, int $entry_id = 0 ): ?string {
		try {
			/** @var FormSettingsRepository $form_settings */
			$form_settings = Plugin::instance()->container()->get( 'form.settings_repository' );

			if ( '1' !== (string) $form_settings->get( $form_id, 'pdf_enabled' ) ) {
				return null;
			}

			$bytes = self::render_pdf( $form_id, EntryResults::with_saved( $entry_id, $entry_data ), $reference, $form_settings, $entry_id );

			return null === $bytes ? null : self::write_temporary( $bytes );
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'PDF generation failed for form #%1$d (submission %2$s): %3$s', $form_id, $reference, $e->getMessage() ) );

			return null;
		}
	}

	/**
	 * BK-034 — PDF di una risposta già salvata per una notifica successiva (conferma, annullamento): rigenerato con i
	 * dati salvati e lo stato di adesso, in un file temporaneo di sistema che il chiamante cancella dopo l'invio. Il PDF
	 * salvato con la risposta non cambia.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return string|null Percorso del file temporaneo, `null` se la Generazione PDF è spenta o non riesce.
	 */
	public static function for_entry( int $entry_id ): ?string {
		try {
			$entry = \LogicooForm\Entries\EntryReader::get( $entry_id );

			if ( null === $entry ) {
				return null;
			}

			/** @var FormSettingsRepository $form_settings */
			$form_settings = Plugin::instance()->container()->get( 'form.settings_repository' );

			if ( '1' !== (string) $form_settings->get( $entry['form_id'], 'pdf_enabled' ) ) {
				return null;
			}

			$reference = (string) ( $entry['entry_data'][ \LogicooForm\Support\EntryDataKeys::REFERENCE ] ?? '' );
			$bytes     = self::render_pdf( $entry['form_id'], $entry['entry_data'], $reference, $form_settings, $entry_id );

			return null === $bytes ? null : self::write_temporary( $bytes );
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'PDF generation failed for entry #%1$d: %2$s', $entry_id, $e->getMessage() ) );

			return null;
		}
	}

	/**
	 * Scrive il PDF nello storage protetto e lo associa alla riga esistente
	 * (PD-005) — solo quando la submission è stata realmente salvata.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param int    $form_id  Id del formulario.
	 * @param string $bytes    Bytes del PDF generato.
	 * @return void
	 */
	private static function persist( int $entry_id, int $form_id, string $bytes ): void {
		$relative_path = ProtectedFileStorage::write( $bytes, 'pdf' );

		if ( null === $relative_path ) {
			return;
		}

		/** @var EntryRepository $entries */
		$entries = Plugin::instance()->container()->get( 'entries.repository' );
		$entries->update_pdf_path( $entry_id, $relative_path );

		self::$generated_absolute_path = ProtectedFileStorage::absolute_path( $relative_path );
		self::$generated_for_form_id   = $form_id;
	}

	/**
	 * `disable_storage` attivo: nessuna riga a cui associare il PDF — scritto
	 * solo in un file temporaneo di sistema, mai nello storage protetto,
	 * disponibile esclusivamente per l'eventuale allegato email di questa
	 * stessa richiesta tramite `filter_pdf_path()`.
	 *
	 * @param int    $form_id Id del formulario.
	 * @param string $bytes   Bytes del PDF generato.
	 * @return void
	 */
	private static function keep_temporarily( int $form_id, string $bytes ): void {
		$tmp_path = self::write_temporary( $bytes );

		if ( null === $tmp_path ) {
			return;
		}

		self::$generated_absolute_path = $tmp_path;
		self::$generated_for_form_id   = $form_id;
		self::$generated_is_temporary  = true;
	}

	/**
	 * Scrive i byte di un PDF in un file temporaneo di sistema con estensione `.pdf`.
	 *
	 * @param string $bytes Bytes del PDF.
	 * @return string|null Percorso, `null` se il file non si crea o non si scrive (nessun file parziale lasciato).
	 */
	private static function write_temporary( string $bytes ): ?string {
		// `wp_tempnam()` vive in `wp-admin/includes/file.php`, caricato da `admin-ajax.php` ma non
		// da un invio classico dal frontend: senza questo il PDF mancherebbe in silenzio.
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		// `wp_tempnam()` aggiunge `-` e un suffisso casuale (`logicoo-form-pdf-xxxxxx.tmp`) e crea il file vuoto.
		$tmp_path = wp_tempnam( 'logicoo-form-pdf' );

		if ( '' === $tmp_path ) {
			return null;
		}

		// Il nome del file è anche il nome dell'allegato: `.pdf`, non `.tmp` (un client di posta non lo aprirebbe).
		$pdf_path = (string) preg_replace( '/\.tmp$/', '.pdf', $tmp_path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- file temporaneo appena creato da wp_tempnam(), nessun percorso fornito dall'utente.
		if ( $pdf_path !== $tmp_path && ! file_exists( $pdf_path ) && rename( $tmp_path, $pdf_path ) ) {
			$tmp_path = $pdf_path;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- scrittura in un file temporaneo di sistema (wp_tempnam()), mai un percorso fornito dall'utente: WP_Filesystem non si applica.
		if ( false === file_put_contents( $tmp_path, $bytes ) ) {
			wp_delete_file( $tmp_path );

			return null;
		}

		return $tmp_path;
	}
}
