<?php
/**
 * Orchestratore unico della submission pubblica di un formulario.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Database\SaveContinueRepository;
use LogicooForm\Fields\AccessoryDataInterface;
use LogicooForm\Fields\FieldTypeRegistry;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Fields\RepopulatableInterface;
use LogicooForm\Fields\UnregisteredFields;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Frontend\UnavailableNotice;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Form\LimitRuleRepository;
use LogicooForm\Limits\LimitEvaluator;
use LogicooForm\Logging\Logger;
use LogicooForm\Pdf\PdfGenerator;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Storage\ProtectedFileStorage;
use LogicooForm\Support\AnonymousSessionToken;
use LogicooForm\Support\EntryDataKeys;
use LogicooForm\Support\EntryFiles;
use LogicooForm\Support\Nonces;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * `process( SubmissionRequest ): SubmissionResult` — unico core di logica di
 * submission, richiamato identicamente da entrambi gli adattatori di
 * trasporto (`AjaxSubmissionHandler`/`ClassicSubmissionHandler`), precondizione
 * strutturale di REQ-T-04 (docs/ARCHITECTURE.md §4.11 punto 2). Esegue,
 * nell'ordine, questa sequenza:
 *
 * 1. validazione del formulario di destinazione (esiste, tipo giusto, pubblicato);
 * 2. verifica nonce CSRF;
 * 2bis. chiave di idempotenza già registrata (`IdempotencyStore`, M-08): stesso esito dell'invio riuscito, senza
 *    nuovo insert né notifiche;
 * 3. `RateLimiter::is_blocked()` (pre-controllo non autoritativo, come 3bis) (il contatore principale sale solo a invio riuscito, `record_success()`; un contatore separato e più alto conta i rifiuti costosi, `record_failure()`);
 * 3bis. `Limits\LimitEvaluator::check_early()` (LI-002/LI-003/LI-004/LI-005,
 *    docs/ARCHITECTURE.md §14.6) — regole di limite opzionali configurate
 *    per questo formulario, aggiuntive rispetto al passo 3, mai in sua
 *    sostituzione (docs/ARCHITECTURE.md §14.3);
 * 4. `RecaptchaVerifier::verify()`, solo se `recaptcha_enabled` è
 *    attivo per questo formulario (`Form\FormSettingsRepository`)
 *    **e** `RecaptchaVerifier::is_active()` (una versione è configurata
 *    globalmente, non "Nessuna" — altrimenti nessun token può mai arrivare e
 *    la submission verrebbe rifiutata sempre);
 *    (prima di reCAPTCHA si calcola già la visibilità del passo 5: un campo visibile di un tipo non registrato
 *    fa rifiutare l'invio con `CODE_UNAVAILABLE`, UT-001, senza chiamate remote né contatori);
 * 5. `VisibleFields::resolve()` — visibilità calcolata una volta sola (M-05), poi
 *    `Validation\ServerValidationPipeline::validate_fields()` sui soli campi visibili
 *    (forma e lunghezza del valore, poi `validate()` del tipo);
 * 6. `FileUploadHandler::process()` per i soli campi `file` visibili (un campo
 *    escluso dai dati è validato ma non salvato su disco, A-02);
 * 7. whitelist dei campi noti e visibili + sanitizzazione, derivata da `FormStructure`
 *    tramite `ServerValidationPipeline::flatten_fields()`, non da una lista
 *    separata; `entry_data` oltre `MAX_ENTRY_DATA_BYTES` è rifiutato;
 * 8. `ReferenceNumberGenerator::generate()`, incorporato nell'entry
 *    stessa sotto la chiave sintetica `_reference` (`Admin\Pages\EntriesPage`
 *    lo mostra, e la tabella non ha una colonna dedicata);
 * 9. **sezione serializzata per formulario** (`EntryRepository::acquire_form_lock()`, A-04/M-04/M-08): chiave di
 *    idempotenza ricontrollata, rate limit e tutte le regole di limite rivalutate (`check_early()` e
 *    `check_late()`, quest'ultima con il valore di *questo* invio), salvataggio via `EntryRepository::insert()`
 *    (saltato con `disable_storage`), poi registrazione della chiave e del contatore del rate limit, sempre prima
 *    di rilasciare il blocco. Blocco non ottenuto entro 10 secondi: invio rifiutato (`CODE_BUSY`, D-02);
 * 10. `do_action( 'logicoo_form_after_submission', ... )` — punto di
 *     aggancio per l'invio delle notifiche email (`Email\NotificationMailer`)
 *     e per estensioni esterne (docs/ARCHITECTURE.md §6),
 *     eseguito **sempre**, anche quando il passo 9 è stato saltato; nel suo
 *     `finally` si eliminano il PDF temporaneo (A-01), i file di un invio non
 *     salvato e la bozza di "Salva e continua" da cui l'invio è ripartito (M-21).
 *
 * Se il formulario di destinazione non è valido, il flusso non interrompe
 * con `wp_die()`: un core condiviso da due adattatori richiede che questo
 * caso produca un `SubmissionResult::failure()` come qualunque altro errore
 * (un `wp_die()` nel mezzo di una richiesta AJAX romperebbe la risposta JSON
 * attesa dal client), tradotto in JSON o in redirect dal rispettivo
 * adattatore.
 *
 * Con `disable_storage` attivo (`Form\FormSettingsRepository`, meta box
 * "Configurazione formulario") il passo 9 (salvataggio) viene saltato ma la
 * pipeline procede comunque fino a `do_action( 'logicoo_form_after_submission', ... )`
 * (le notifiche email restano attive); se
 * `recaptcha_enabled` è attivo, il passo 4 verifica il token via
 * `RecaptchaVerifier::verify()` prima della validazione dei campi.
 *
 * Invio notifiche email: nessuna chiamata diretta a
 * `Email\NotificationMailer` — l'azione `logicoo_form_after_submission` è
 * il punto a cui quella classe si aggancia tramite il proprio `register()`,
 * stesso pattern di ogni altra classe del plugin che consuma un hook.
 */
final class SubmissionController {

	/**
	 * Codice macchina restituito al JS quando il nonce è scaduto o non valido: il client
	 * rinnova i nonce (`NonceRefreshHandler`) e ripete l'invio una sola volta.
	 *
	 * @var string
	 */
	public const CODE_INVALID_NONCE = 'invalid_nonce';

	/**
	 * Codice dell'esito quando la risposta non è stata salvata nel database (M-09).
	 *
	 * @var string
	 */
	public const CODE_STORAGE_FAILED = 'storage_failed';

	/**
	 * Codice dell'esito quando la sezione serializzata del form resta occupata oltre `LOCK_TIMEOUT` (D-02).
	 *
	 * @var string
	 */
	public const CODE_BUSY = 'busy';

	/**
	 * Codice dell'esito quando un campo visibile ha un tipo che nessun plugin attivo registra (UT-001).
	 *
	 * @var string
	 */
	public const CODE_UNAVAILABLE = 'unavailable';

	/**
	 * Codice dell'esito quando un addon rifiuta l'invio con `logicoo_form_submission_check` (QC-005).
	 *
	 * @since 1.4.0
	 *
	 * @var string
	 */
	public const CODE_REJECTED = 'rejected';

	/**
	 * Lunghezza massima del messaggio di rifiuto di un addon, in caratteri.
	 */
	private const MAX_REJECTION_CHARS = 500;

	/**
	 * Prefisso del transient che limita a una riga per form ogni ora il registro degli invii rifiutati (UT-SEC-1).
	 *
	 * @var string
	 */
	public const UNREGISTERED_LOG_TRANSIENT_PREFIX = 'logicoo_form_ut_logged_';

	/**
	 * Attesa massima predefinita del blocco per form, in secondi (D-02).
	 *
	 * @var int
	 */
	private const LOCK_TIMEOUT = 10;

	/**
	 * Transient che limita a una al giorno la riga di registro per un database senza `GET_LOCK()`.
	 *
	 * @var string
	 */
	private const LOCK_UNAVAILABLE_TRANSIENT = 'logicoo_form_lock_unavailable';

	/**
	 * Tipi del core ripresentati con il valore inviato dopo un errore senza JavaScript (M-17).
	 *
	 * @var string[]
	 */
	private const REPOPULATED_TYPES = array( 'text', 'email', 'textarea', 'tel', 'url', 'datemanual', 'time', 'select', 'checkbox', 'radio', 'quantity', 'rating', 'text2col' );

	/**
	 * Dimensione massima di `entry_data` codificato in JSON (D-04): oltre, l'invio è rifiutato.
	 *
	 * @var int
	 */
	public const MAX_ENTRY_DATA_BYTES = 524288;

	/**
	 * Lunghezza massima, in caratteri, dell'etichetta e del valore di un'informazione accessoria (AP-002).
	 */
	private const MAX_ACCESSORY_CHARS = 200;

	/**
	 * @var FormRepository
	 */
	private FormRepository $forms;

	/**
	 * @var EntryRepository
	 */
	private EntryRepository $entries;

	/**
	 * @var SettingsRepository
	 */
	private SettingsRepository $settings;

	/**
	 * @var RateLimiter
	 */
	private RateLimiter $rate_limiter;

	/**
	 * @var ServerValidationPipeline
	 */
	private ServerValidationPipeline $validation_pipeline;

	/**
	 * @var FileUploadHandler
	 */
	private FileUploadHandler $file_upload_handler;

	/**
	 * @var FormSettingsRepository
	 */
	private FormSettingsRepository $form_settings;

	/**
	 * @var RecaptchaVerifier
	 */
	private RecaptchaVerifier $recaptcha_verifier;

	/**
	 * @var LimitRuleRepository
	 */
	private LimitRuleRepository $limit_rules;

	/**
	 * @var LimitEvaluator
	 */
	private LimitEvaluator $limit_evaluator;

	/**
	 * @var IdempotencyStore
	 */
	private IdempotencyStore $idempotency;

	/**
	 * @var int
	 */
	private int $lock_timeout;

	/**
	 * @param FormRepository           $forms                Accesso alla struttura dei formulari.
	 * @param EntryRepository          $entries               Accesso alla tabella delle risposte.
	 * @param SettingsRepository       $settings              Accesso alle impostazioni globali (rate limiting, anonimizzazione IP).
	 * @param RateLimiter              $rate_limiter          Limite di frequenza degli invii.
	 * @param ServerValidationPipeline $validation_pipeline   Validazione server dell'intero formulario.
	 * @param FileUploadHandler        $file_upload_handler   Elaborazione sicura degli allegati.
	 * @param FormSettingsRepository   $form_settings         Accesso alle impostazioni per-formulario (disattivazione salvataggio, reCAPTCHA).
	 * @param RecaptchaVerifier        $recaptcha_verifier    Verifica reCAPTCHA v2/v3.
	 * @param LimitRuleRepository      $limit_rules           Accesso alle regole di limite di invio per-formulario (LI-001).
	 * @param LimitEvaluator           $limit_evaluator       Valutazione combinata delle regole di limite (LI-007).
	 * @param IdempotencyStore|null    $idempotency           Esiti degli invii riusciti per chiave di idempotenza (M-08).
	 * @param int                      $lock_timeout          Attesa massima del blocco per form, in secondi (D-02; più breve solo nei test).
	 */
	public function __construct(
		FormRepository $forms,
		EntryRepository $entries,
		SettingsRepository $settings,
		RateLimiter $rate_limiter,
		ServerValidationPipeline $validation_pipeline,
		FileUploadHandler $file_upload_handler,
		FormSettingsRepository $form_settings,
		RecaptchaVerifier $recaptcha_verifier,
		LimitRuleRepository $limit_rules,
		LimitEvaluator $limit_evaluator,
		?IdempotencyStore $idempotency = null,
		int $lock_timeout = self::LOCK_TIMEOUT
	) {
		$this->forms               = $forms;
		$this->entries             = $entries;
		$this->settings            = $settings;
		$this->rate_limiter        = $rate_limiter;
		$this->validation_pipeline = $validation_pipeline;
		$this->file_upload_handler = $file_upload_handler;
		$this->form_settings       = $form_settings;
		$this->recaptcha_verifier  = $recaptcha_verifier;
		$this->limit_rules         = $limit_rules;
		$this->limit_evaluator     = $limit_evaluator;
		$this->idempotency         = $idempotency ?? new IdempotencyStore();
		$this->lock_timeout        = max( 1, $lock_timeout );
	}

	/**
	 * Elabora una richiesta di submission, indipendentemente da come è
	 * arrivata (AJAX o POST classico).
	 *
	 * @param SubmissionRequest $request Richiesta di submission.
	 * @return SubmissionResult
	 */
	public function process( SubmissionRequest $request ): SubmissionResult {
		$form_id = $request->form_id();
		$form    = $form_id > 0 ? get_post( $form_id ) : null;

		if ( null === $form || FormPostType::POST_TYPE !== $form->post_type || 'publish' !== $form->post_status ) {
			return SubmissionResult::failure( array( self::generic_error() ) );
		}

		// P-16 — senza JavaScript una pagina rimasta aperta a lungo (o servita da una cache) arriva con il nonce scaduto:
		// il visitatore ritrova i valori digitati. Con JavaScript il codice fa rinnovare il nonce e ripetere l'invio.
		if ( ! wp_verify_nonce( $request->nonce(), Nonces::submission( $form_id ) ) ) {
			return SubmissionResult::failure_with_input( array( self::expired_error() ), array(), $this->request_values( $form_id, $request ), self::CODE_INVALID_NONCE );
		}

		// M-08 — un nuovo tentativo di un invio già riuscito riceve lo stesso esito, prima di qualunque limite
		// (altrimenti "un invio per IP" rifiuterebbe proprio chi ha già inviato).
		$idempotency_key = $request->idempotency_key();
		$previous        = $this->idempotency->find( $form_id, $idempotency_key );

		if ( null !== $previous ) {
			return $this->replayed_result( $previous, $form_id );
		}

		// Pre-controllo non autoritativo (evita reCAPTCHA e upload quando il limite è già raggiunto): la decisione
		// vale solo dentro la sezione serializzata più sotto.
		if ( $this->rate_limiter->is_blocked( $request->ip(), $form_id ) ) {
			return $this->blocked_result( self::rate_limited_error(), $form_id, $request );
		}

		$limits = $this->limit_rules->get_limits( $form_id );

		// M-03 — il cookie di sessione emesso durante il rendering non arriva se il tema ha già stampato
		// l'output (WordPress < 6.9 con temi classici) o se la pagina viene da una cache: si emette qui,
		// nella richiesta di invio, dove gli header non sono ancora partiti. Il token si salva con la
		// risposta e blocca l'invio successivo dallo stesso browser.
		if ( self::has_enabled_rule( $limits, 'session' ) ) {
			AnonymousSessionToken::resolve();
		}

		$early_stop = $this->limit_evaluator->check_early( $limits, $form_id, $request );

		if ( null !== $early_stop ) {
			return $this->blocked_result( $early_stop, $form_id, $request );
		}

		// RP — i gruppi ripetibili passano alla forma espansa: da qui in poi ogni campo di una riga è un campo normale.
		$state        = $this->submission_state( $form_id, $request );
		$fields_by_id = $state['fields_by_id'];
		$submitted    = $state['submitted'];

		// RP-005 — più righe del massimo del gruppo o del tetto: senza JavaScript non può accadere.
		if ( $state['tampered'] ) {
			$this->rate_limiter->record_failure( $request->ip(), $form_id );

			return SubmissionResult::failure_with_input( array( self::generic_error() ), array(), self::repopulation_values( VisibleFields::resolve( $fields_by_id, $submitted, $request ), $fields_by_id, $submitted ) );
		}

		// M-05 — visibilità calcolata una volta sola: validazione, allegati, firma e dati salvati
		// vedono solo questi campi.
		$visible_fields = VisibleFields::resolve( $fields_by_id, $submitted, $request );

		// UT-001 — un campo visibile senza tipo registrato (addon disattivato) sparirebbe dalla risposta: l'invio si
		// rifiuta prima di reCAPTCHA, upload e limiti, senza contarlo come tentativo fallito del visitatore.
		$unregistered = UnregisteredFields::in( $visible_fields );

		if ( array() !== $unregistered ) {
			self::log_unregistered_fields( $form_id, $unregistered );

			return SubmissionResult::failure_with_input( array( UnavailableNotice::message() ), array(), $this->request_values( $form_id, $request ), self::CODE_UNAVAILABLE );
		}

		// QC-012 — una funzione accesa e necessaria senza il suo addon (o non disponibile) blocca come un campo.
		$missing_features = FormFeatures::missing_required( $form_id );

		if ( array() !== $missing_features ) {
			Logger::warning( sprintf( 'A submission for form #%1$d was refused: a required add-on feature is not available (%2$s).', $form_id, implode( ', ', array_keys( $missing_features ) ) ) );

			return SubmissionResult::failure_with_input( array( UnavailableNotice::message() ), array(), $this->request_values( $form_id, $request ), self::CODE_UNAVAILABLE );
		}

		if ( '1' === (string) $this->form_settings->get( $form_id, 'recaptcha_enabled' )
			&& $this->recaptcha_verifier->is_active()
			&& ! $this->recaptcha_verifier->verify( $request->recaptcha_token(), '1' === (string) $this->settings->get( 'logicoo_form_anonymize_ip' ) ? '' : $request->ip() ) ) {
			$this->rate_limiter->record_failure( $request->ip(), $form_id );

			return SubmissionResult::failure_with_input( array( self::recaptcha_error() ), array(), $this->request_values( $form_id, $request ) );
		}

		// AP-001 — dati in più dei tipi degli addon: solo nel contesto, mai in `submitted` né salvati.
		$extra_inputs = ExtraInputs::collect( $visible_fields, $request );
		$validation   = $this->validation_pipeline->validate_fields( $visible_fields, $fields_by_id, $submitted, $extra_inputs );
		$errors       = $validation->is_valid() ? array() : $validation->errors();
		$field_errors = $validation->is_valid() ? array() : $validation->field_errors();

		$uploaded_files = $this->process_file_fields( $visible_fields, $request, $errors, $field_errors );

		// M-17 — senza JavaScript il form si ripresenta con questi valori e gli errori accanto ai campi.
		$values = self::repopulation_values( $visible_fields, $fields_by_id, $submitted );

		if ( array() !== $errors ) {
			// Un campo file valido non deve restare su disco se un altro campo (o un altro allegato)
			// fa rifiutare l'invio.
			self::discard_uploaded_files( $uploaded_files );
			$this->rate_limiter->record_failure( $request->ip(), $form_id );

			return SubmissionResult::failure_with_input( $errors, $field_errors, $values );
		}

		$reference  = ReferenceNumberGenerator::generate( (string) wp_date( 'Ymd' ) );
		$entry_data = RepeaterExpander::fold( $this->collect_entry_data( $visible_fields, $fields_by_id, $submitted, $uploaded_files, $extra_inputs ), $fields_by_id );
		$entry_data = RepeaterField::add_subtotals( $entry_data, $fields_by_id, $submitted );

		// QC-004 — risultati degli addon, calcolati sui valori già validati e compresi nel limite D-04.
		$results = EntryResults::collect(
			$form_id,
			array(
				'entry_data'   => $entry_data,
				'fields_by_id' => $state['form_fields'],
				'visible_ids'  => array_keys( $visible_fields ),
				'request'      => $request,
			)
		);

		if ( array() !== $results ) {
			$entry_data[ EntryDataKeys::RESULTS ] = $results;
		}

		// D-04 — limite complessivo dei dati di una risposta (le firme sono file, non testo).
		if ( strlen( (string) wp_json_encode( $entry_data ) ) > self::MAX_ENTRY_DATA_BYTES ) {
			EntryFiles::delete( $entry_data );

			$this->rate_limiter->record_failure( $request->ip(), $form_id );

			return SubmissionResult::failure_with_input( array( self::generic_error() ), array(), $values );
		}

		// A-04, M-04, M-08 — sezione serializzata per formulario: chiave di idempotenza, rate limit e tutte le
		// regole di limite si rivalutano qui, e l'insert avviene prima che un'altra richiesta possa contare.
		$form_locked = $this->entries->acquire_form_lock( $form_id, $this->lock_timeout );

		if ( false === $form_locked ) {
			// D-02 — nessun invio senza serializzazione: il visitatore riprova (con JavaScript i dati restano nel form).
			EntryFiles::delete( $entry_data );
			Logger::warning( sprintf( 'Could not obtain the submission lock for form #%1$d within %2$d seconds; the submission was refused.', $form_id, $this->lock_timeout ) );

			return SubmissionResult::failure_with_input( array( self::busy_error() ), array(), $values, self::CODE_BUSY );
		}

		if ( null === $form_locked ) {
			self::log_lock_unavailable();
		}

		$disable_storage = '1' === (string) $this->form_settings->get( $form_id, 'disable_storage' );

		try {
			$previous = $this->idempotency->find( $form_id, $idempotency_key );

			if ( null !== $previous ) {
				// Un tentativo parallelo con la stessa chiave è già stato salvato: i file di questo non servono.
				EntryFiles::delete( $entry_data );

				return $this->replayed_result( $previous, $form_id );
			}

			$stop = $this->rate_limiter->is_blocked( $request->ip(), $form_id ) ? self::rate_limited_error() : null;

			if ( null === $stop ) {
				$stop = $this->limit_evaluator->check_early( $limits, $form_id, $request );
			}

			if ( null === $stop ) {
				$stop = $this->limit_evaluator->check_late(
					$limits,
					$form_id,
					$request,
					array(
						'fields_by_id' => $state['form_fields'],
						'entry_data'   => $entry_data,
					)
				);
			}

			if ( null !== $stop ) {
				// Allegati e firma sono già scritti su disco (la firma durante `collect_entry_data()`):
				// un invio fermato qui non ha alcuna risposta a cui appartenere.
				EntryFiles::delete( $entry_data );

				return $this->blocked_result( $stop, $form_id, $request );
			}

			// QC-005 — controllo di un addon, dentro la sezione serializzata: i tentativi che conta non hanno corse.
			$rejection = self::addon_rejection(
				$form_id,
				array(
					'entry_data'   => $entry_data,
					'fields_by_id' => $state['form_fields'],
					'visible_ids'  => array_keys( $visible_fields ),
					'request'      => $request,
					'results'      => $results,
				)
			);

			if ( null !== $rejection ) {
				EntryFiles::delete( $entry_data );

				return $this->blocked_result( $rejection, $form_id, $request, self::CODE_REJECTED );
			}

			// Chiave sintetica, mai un id di campo reale (il builder genera sempre id nella forma
			// `f{cifre}`, mai iniziati da underscore). Salvato dentro l'entry stessa: la tabella non ha
			// una colonna dedicata.
			$entry_data[ EntryDataKeys::REFERENCE ] = $reference;

			// La stessa impostazione governa sia l'IP sia lo user agent (SG-009, docs/ARCHITECTURE.md
			// §17.4): "non tracciare informazioni identificative del mittente" copre entrambi.
			$anonymize  = '1' === (string) $this->settings->get( 'logicoo_form_anonymize_ip' );
			$ip         = $anonymize ? '' : $request->ip();
			$user_agent = $anonymize ? '' : $request->user_agent();

			list( $identity_user_id, $identity_session_token ) = self::identity_to_persist( $limits, $request );

			$entry_id = $disable_storage ? 0 : $this->entries->insert( $form_id, $entry_data, $ip, $identity_user_id, $identity_session_token, $user_agent );

			if ( $disable_storage || $entry_id > 0 ) {
				// Ancora dentro il lock: la richiesta successiva vede già questo invio.
				$this->idempotency->remember( $form_id, $idempotency_key, $reference, $entry_id );
				$this->rate_limiter->record_success( $request->ip(), $form_id );
			}
		} finally {
			if ( true === $form_locked ) {
				$this->entries->release_form_lock( $form_id );
			}
		}

		// M-09 — con il salvataggio attivo, una risposta non scritta non è un invio riuscito: nessuna
		// notifica, file dell'invio rimossi, bozza di ripresa conservata per riprovare.
		if ( ! $disable_storage && $entry_id <= 0 ) {
			EntryFiles::delete( $entry_data );

			return SubmissionResult::failure_with_input( array( self::storage_error() ), array(), $values, self::CODE_STORAGE_FAILED );
		}

		/**
		 * Dopo una submission riuscita — eseguito **sempre**, anche quando il
		 * salvataggio in tabella è stato saltato (`disable_storage`):
		 * punto di aggancio per l'invio delle notifiche email
		 * (`Email\NotificationMailer::register()`) e per eventuali estensioni
		 * esterne (docs/ARCHITECTURE.md §6).
		 *
		 * @param int                  $entry_id   Id della risposta salvata (0 se il salvataggio è stato saltato con `disable_storage`: un inserimento fallito non arriva qui, M-09).
		 * @param int                  $form_id    Id del formulario.
		 * @param array<string, mixed> $entry_data Dati salvati (già sanitizzati, chiave = id campo, più le chiavi sintetiche `_reference` e, se presente, `_accessory` — `Support\EntryDataKeys`).
		 * @param string               $reference  Numero di riferimento generato per questa submission (stesso valore di `$entry_data['_reference']`).
		 */
		$outcome = null;

		try {
			do_action( 'logicoo_form_after_submission', $entry_id, $form_id, $entry_data, $reference );

			// QC-006 — dopo le notifiche: un addon decide messaggio o indirizzo con i dati della risposta. Un nuovo
			// tentativo con la stessa chiave rivede lo stesso esito.
			$outcome = SubmissionOutcome::resolve( $this->form_settings, $form_id, $entry_id, $entry_data );
			$this->idempotency->remember( $form_id, $idempotency_key, $reference, $entry_id, $outcome );
		} finally {
			// A-01 — il PDF temporaneo di `disable_storage` serve solo alle notifiche appena inviate.
			PdfGenerator::discard_temporary();

			if ( $disable_storage ) {
				// Le notifiche (sincrone, agganciate sopra) hanno già allegato i file: senza una riga
				// nessuna pagina admin né la pulizia automatica potrebbe mai eliminarli.
				EntryFiles::delete( $entry_data );
			}

			// M-21 — la bozza da cui è ripartito questo invio non serve più: il suo link smette di funzionare.
			self::delete_resumed_draft( $request->resume_token(), $form_id );
		}

		return SubmissionResult::success( $reference, $entry_id > 0 ? $entry_id : null, $outcome );
	}

	/**
	 * RP-009 — "Aggiungi" o "Rimuovi" di un gruppo senza JavaScript: nessuna validazione né salvataggio, il form si
	 * ripresenta (`ClassicOutcomeStore`) con i valori inviati e una riga in più o in meno. Le righe vuote restano
	 * (chi aggiunge due righe le vuole vedere entrambe); file e firme si riselezionano, come dopo un errore (M-17).
	 *
	 * @param SubmissionRequest $request  Richiesta col pulsante premuto.
	 * @param string            $group_id Id del gruppo.
	 * @param int|null          $remove   Chiave della riga da togliere, `null` per aggiungerne una.
	 * @return array{result: SubmissionResult, key: int|null}|null `key` = riga aggiunta (o `null`); `null` se il
	 *                                                              form o il gruppo non esistono.
	 */
	public function change_rows( SubmissionRequest $request, string $group_id, ?int $remove ): ?array {
		$form_id = $request->form_id();
		$form    = $form_id > 0 ? get_post( $form_id ) : null;

		if ( null === $form || FormPostType::POST_TYPE !== $form->post_type || 'publish' !== $form->post_status ) {
			return null;
		}

		$state = $this->submission_state( $form_id, $request, false );
		$group = $state['fields_by_id'][ $group_id ] ?? null;

		if ( null === $group || RepeaterField::TYPE !== ( $group['type'] ?? '' ) ) {
			return null;
		}

		$keys  = array_slice( array_map( 'intval', (array) $group[ RepeaterExpander::ROWS ] ), 0, (int) $group[ RepeaterExpander::MAX ] );
		$added = null;

		if ( null === $remove ) {
			if ( count( $keys ) < (int) $group[ RepeaterExpander::MAX ] ) {
				$added  = self::free_row_key( $keys );
				$keys[] = $added;
			}
		} elseif ( count( $keys ) > (int) $group[ RepeaterExpander::MIN ] ) {
			$keys = array_values( array_diff( $keys, array( $remove ) ) );
		}

		$values              = self::repopulation_values( VisibleFields::resolve( $state['fields_by_id'], $state['submitted'], $request ), $state['fields_by_id'], $state['submitted'] );
		$values[ $group_id ] = $keys;

		return array(
			'result' => SubmissionResult::failure_with_input( array(), array(), $values ),
			'key'    => $added,
		);
	}

	/**
	 * Chiave per una riga nuova: la successiva alla più alta, o la prima libera se si è arrivati al limite.
	 *
	 * @param int[] $keys Chiavi in uso.
	 * @return int
	 */
	private static function free_row_key( array $keys ): int {
		$next = array() === $keys ? 0 : max( $keys ) + 1;

		if ( $next <= RepeaterExpander::MAX_ROW_KEY ) {
			return $next;
		}

		$free = array_values( array_diff( range( 0, RepeaterExpander::MAX_ROW_KEY ), $keys ) );

		return $free[0] ?? 0;
	}

	/**
	 * Elimina la bozza di "Salva e continua" indicata dal token di ripresa
	 * inviato col form, se appartiene a questo formulario.
	 *
	 * @param string $token   Token di ripresa in chiaro (vuoto se l'invio non parte da una bozza).
	 * @param int    $form_id ID del formulario.
	 * @return void
	 */
	private static function delete_resumed_draft( string $token, int $form_id ): void {
		if ( '' === $token ) {
			return;
		}

		/** @var SaveContinueRepository $drafts */
		$drafts = Plugin::instance()->container()->get( 'save_continue.repository' );
		$draft  = $drafts->find_by_token( $token );

		if ( null !== $draft && (int) $draft->form_id === $form_id ) {
			$drafts->delete( (int) $draft->id );
		}
	}

	/**
	 * Il database non concede il blocco (`GET_LOCK()` non supportato, come su alcuni cluster): l'invio prosegue
	 * senza serializzazione, altrimenti nessun form funzionerebbe su quel server. Una riga al giorno nel registro.
	 *
	 * @return void
	 */
	private static function log_lock_unavailable(): void {
		if ( false !== get_transient( self::LOCK_UNAVAILABLE_TRANSIENT ) ) {
			return;
		}

		set_transient( self::LOCK_UNAVAILABLE_TRANSIENT, 1, DAY_IN_SECONDS );
		Logger::warning( 'The database does not grant named locks (GET_LOCK); submissions are saved without serialization and the submission limits can be exceeded by concurrent requests.' );
	}

	/**
	 * Risultato di un invio fermato da un limite (frequenza, regole di limite
	 * early/late). Il messaggio passa da un filtro: un addon che ha già
	 * incassato qualcosa prima dell'invio (pagamento) può reagire e avvisare
	 * il visitatore invece di lasciarlo con un rifiuto generico.
	 *
	 * @param string            $message Messaggio di blocco.
	 * @param int               $form_id ID del formulario.
	 * @param SubmissionRequest $request Richiesta di submission fermata.
	 * @param string            $code    Codice dell'esito (`CODE_REJECTED` per il rifiuto di un addon).
	 * @return SubmissionResult
	 */
	private function blocked_result( string $message, int $form_id, SubmissionRequest $request, string $code = '' ): SubmissionResult {
		/**
		 * Filtra il messaggio mostrato quando un limite blocca l'invio. Chi
		 * lo usa per reagire (es. registrare un pagamento rimasto senza
		 * risposta) non deve mai registrare i valori dei campi.
		 *
		 * @param string            $message Messaggio di blocco.
		 * @param int               $form_id ID del formulario.
		 * @param SubmissionRequest $request Richiesta di submission fermata.
		 */
		$message = (string) apply_filters( 'logicoo_form_blocked_submission_message', $message, $form_id, $request );

		// P-16 — un limite può essere temporaneo (rate limit): senza JavaScript i valori digitati restano nel form.
		return SubmissionResult::failure_with_input( array( $message ), array(), $this->request_values( $form_id, $request ), $code );
	}

	/**
	 * M-08 — esito di un nuovo tentativo con una chiave già registrata. QC-006: lo stesso esito mostrato al primo invio;
	 * quello delle impostazioni del form se non è ancora stato calcolato o se è stato registrato prima della 1.4.0.
	 *
	 * @param array{reference: string, entry_id: int, outcome: ?array<string, mixed>} $previous Registrazione trovata.
	 * @param int                                                                     $form_id  Id del form.
	 * @return SubmissionResult
	 */
	private function replayed_result( array $previous, int $form_id ): SubmissionResult {
		$outcome = $previous['outcome'] ?? SubmissionOutcome::defaults( $this->form_settings, $form_id );

		return SubmissionResult::success( $previous['reference'], $previous['entry_id'] > 0 ? $previous['entry_id'] : null, SubmissionOutcome::sanitize( $outcome ) );
	}

	/**
	 * QC-005 — un addon può rifiutare un invio già valido (tentativi esauriti, timer scaduto) restituendo un messaggio.
	 *
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $context Contesto passato al filtro.
	 * @return string|null Messaggio in testo semplice, `null` se nessun addon rifiuta.
	 */
	private static function addon_rejection( int $form_id, array $context ): ?string {
		/**
		 * Controllo finale di un invio valido, dentro la sezione serializzata del form (dopo i limiti). Un messaggio
		 * non vuoto ferma l'invio come un limite: file cancellati, nessun salvataggio, codice `rejected`, nessun
		 * tentativo fallito contato al visitatore.
		 *
		 * @since 1.4.0
		 *
		 * @param string|null          $error   `null`: l'invio prosegue.
		 * @param int                  $form_id Id del form.
		 * @param array<string, mixed> $context `entry_data` (forma a righe), `fields_by_id`, `visible_ids`, `request`, `results` (QC-004).
		 */
		$error = apply_filters( 'logicoo_form_submission_check', null, $form_id, $context );

		if ( ! is_string( $error ) ) {
			return null;
		}

		$error = mb_substr( sanitize_text_field( $error ), 0, self::MAX_REJECTION_CHARS );

		return '' === $error ? null : $error;
	}

	/**
	 * Valori da ripresentare nel form quando l'invio si ferma prima della validazione (nonce, reCAPTCHA, limiti):
	 * gli stessi di un errore di validazione (`repopulation_values()`), calcolati dalla richiesta.
	 *
	 * @param int               $form_id ID del formulario.
	 * @param SubmissionRequest $request Richiesta di submission.
	 * @return array<string, mixed>
	 */
	private function request_values( int $form_id, SubmissionRequest $request ): array {
		$state = $this->submission_state( $form_id, $request );

		return self::repopulation_values( VisibleFields::resolve( $state['fields_by_id'], $state['submitted'], $request ), $state['fields_by_id'], $state['submitted'] );
	}

	/**
	 * Campi e valori dell'invio in forma espansa (`Form\RepeaterExpander`, `ARCHITECTURE.md` §31.3): righe vuote
	 * oltre il minimo scartate (RP-010), gruppi tolti con la funzione spenta (RP-001).
	 *
	 * @param int               $form_id    ID del formulario.
	 * @param SubmissionRequest $request    Richiesta di submission.
	 * @param bool              $drop_empty Se scartare le righe vuote oltre il minimo (no per Aggiungi/Rimuovi, RP-009).
	 * @return array{form_fields: array<string, array<string, mixed>>, fields_by_id: array<string, array<string, mixed>>, submitted: array<string, mixed>, tampered: bool}
	 */
	private function submission_state( int $form_id, SubmissionRequest $request, bool $drop_empty = true ): array {
		$form_fields = ServerValidationPipeline::flatten_fields( $this->forms->get_resolved_structure( $form_id ) );
		$submitted   = ServerValidationPipeline::collect_submitted_values( $form_fields, $request );
		$enabled     = FormFeatures::is_enabled( $form_id, RepeaterField::TYPE );
		$ceiling     = RepeaterField::ceiling( $this->settings->get( 'logicoo_form_repeater_ceiling' ) );
		$tampered    = false;

		$has_files = static function ( array $field ) use ( $request ): bool {
			$errors = (array) ( $request->files_for_field( $field )['error'] ?? array() );

			foreach ( $errors as $error ) {
				if ( UPLOAD_ERR_NO_FILE !== (int) $error ) {
					return true;
				}
			}

			return false;
		};

		foreach ( $form_fields as $field_id => $field ) {
			if ( ! $enabled || RepeaterField::TYPE !== ( $field['type'] ?? '' ) ) {
				continue;
			}

			list( $min, $max ) = RepeaterField::bounds( $field, $ceiling );
			$rows              = is_array( $submitted[ $field_id ] ?? null ) ? $submitted[ $field_id ] : array();

			if ( count( $rows ) > $max ) {
				$tampered = true;
			}

			$submitted[ $field_id ] = $drop_empty ? RepeaterExpander::drop_empty_rows( $field, $rows, $min, $has_files ) : $rows;
		}

		$expanded = RepeaterExpander::expand(
			$form_fields,
			$submitted,
			array(
				'enabled' => $enabled,
				'ceiling' => $ceiling,
			)
		);

		return array(
			'form_fields'  => $form_fields,
			'fields_by_id' => $expanded['fields_by_id'],
			'submitted'    => $expanded['submitted'],
			'tampered'     => $tampered,
		);
	}

	/**
	 * Processa gli allegati dei soli campi `file` visibili (un campo nascosto
	 * non è né obbligatorio né validato, incluso il suo eventuale allegato).
	 * Accumula gli eventuali
	 * errori nell'array passato per riferimento, coerente col resto della
	 * pipeline che raccoglie tutti gli errori in un'unica passata.
	 *
	 * @param array<string, array<string, mixed>> $visible_fields Campi visibili (`VisibleFields::resolve()`), indicizzati per id.
	 * @param SubmissionRequest                   $request        Richiesta di submission.
	 * @param string[]                            $errors         Accumulatore di errori, passato per riferimento.
	 * @param array<string, string[]>             $field_errors   Accumulatore degli errori per campo (M-17), passato per riferimento.
	 * @return array<string, array<int, array<string, string>>> File caricati con successo, indicizzati per id di campo.
	 */
	private function process_file_fields( array $visible_fields, SubmissionRequest $request, array &$errors, array &$field_errors ): array {
		$uploaded = array();

		foreach ( $visible_fields as $field_id => $field ) {
			if ( 'file' !== ( $field['type'] ?? '' ) ) {
				continue;
			}

			// A-02 — un campo escluso dai dati si valida ma non scrive nulla su disco.
			$result = $this->file_upload_handler->process( $field, $request->files_for_field( $field ), empty( $field['exclude_from_data'] ) );

			if ( ! $result['success'] ) {
				$errors                             = array_merge( $errors, $result['errors'] );
				$field_errors[ (string) $field_id ] = array_merge( $field_errors[ (string) $field_id ] ?? array(), $result['errors'] );
				continue;
			}

			$uploaded[ $field_id ] = $result['files'];
		}

		return $uploaded;
	}

	/**
	 * Valori da ripresentare nel form dopo un errore senza JavaScript (M-17): solo i campi visibili dei tipi del
	 * core che mostrano un valore, sanitizzati come per il salvataggio. Mai file (si riselezionano), firma
	 * (`sanitize_value()` scriverebbe il PNG su disco) né totali (ricalcolati), né tipi degli addon (la loro
	 * sanitizzazione potrebbe avere effetti): per loro il campo torna vuoto, salvo che il tipo implementi
	 * `Fields\RepopulatableInterface` (AP-003).
	 *
	 * @param array<string, array<string, mixed>> $visible_fields Campi visibili, indicizzati per id.
	 * @param array<string, array<string, mixed>> $fields_by_id   Tutti i campi noti.
	 * @param array<string, mixed>                $submitted      Valori inviati, indicizzati per id.
	 * @return array<string, mixed>
	 */
	private static function repopulation_values( array $visible_fields, array $fields_by_id, array $submitted ): array {
		$values = array();

		// RP-009 — le righe da ripresentare (chiavi nell'ordine), anche di un gruppo nascosto.
		foreach ( $fields_by_id as $field_id => $field ) {
			if ( RepeaterField::TYPE === ( $field['type'] ?? '' ) && isset( $field[ RepeaterExpander::ROWS ] ) ) {
				$values[ (string) $field_id ] = array_map( 'intval', (array) $field[ RepeaterExpander::ROWS ] );
			}
		}

		foreach ( $visible_fields as $field_id => $field ) {
			$type       = (string) ( $field['type'] ?? '' );
			$field_type = FieldTypeRegistry::get( $type );

			if ( ! array_key_exists( $field_id, $submitted ) ) {
				continue;
			}

			// Un tipo di un addon torna solo se dichiara una sanitizzazione senza effetti (AP-003).
			if ( ! in_array( $type, self::REPOPULATED_TYPES, true ) && ! $field_type instanceof RepopulatableInterface ) {
				continue;
			}

			$raw = $submitted[ $field_id ];

			// Un valore di forma non ammessa (array dove si attende una stringa, troppo lungo) non si ripresenta.
			if ( null === $field_type || null !== ServerValidationPipeline::shape_error( $field, $field_type, $raw ) ) {
				continue;
			}

			$values[ (string) $field_id ] = $field_type->sanitize_value(
				$raw,
				$field,
				array(
					'submitted'    => $submitted,
					'fields_by_id' => $fields_by_id,
				)
			);
		}

		return $values;
	}

	/**
	 * Elimina dallo storage privato i file già salvati per un invio che poi è stato rifiutato.
	 *
	 * @param array<string, array<int, array<string, string>>> $uploaded_files File caricati con successo, indicizzati per id di campo.
	 * @return void
	 */
	private static function discard_uploaded_files( array $uploaded_files ): void {
		foreach ( $uploaded_files as $files ) {
			foreach ( $files as $file ) {
				ProtectedFileStorage::delete( (string) ( $file['path'] ?? '' ) );
			}
		}
	}

	/**
	 * Raccoglie i dati da salvare per l'entry: solo i campi noti (whitelist da
	 * `FormStructure`) **e visibili** per i valori inviati (M-05: un campo
	 * nascosto dalla logica condizionale è assente dai dati, quindi anche da
	 * email, PDF, CSV e riepiloghi; la sua firma non viene scritta su disco),
	 * esclusi i tipi puramente visivi (`section`/`html`, nessun dato reale) e
	 * i campi marcati `exclude_from_data` dall'admin.
	 *
	 * @param array<string, array<string, mixed>>              $visible_fields Campi visibili (`VisibleFields::resolve()`), indicizzati per id.
	 * @param array<string, array<string, mixed>>              $fields_by_id   Tutti i campi noti (contesto di `TotalField`).
	 * @param array<string, mixed>                             $submitted      Valori inviati, indicizzati per id.
	 * @param array<string, array<int, array<string, string>>> $uploaded_files File caricati con successo per i campi `file`, indicizzati per id.
	 * @param array<string, array<string, string>>             $extra_inputs   Dati in più per id (AP-001).
	 * @return array<string, mixed> Valori per id, più `EntryDataKeys::ACCESSORY` se un tipo restituisce un'informazione accessoria (AP-002).
	 */
	private function collect_entry_data( array $visible_fields, array $fields_by_id, array $submitted, array $uploaded_files, array $extra_inputs = array() ): array {
		$data      = array();
		$accessory = array();

		foreach ( $visible_fields as $field_id => $field ) {
			$type = (string) ( $field['type'] ?? '' );

			if ( in_array( $type, array( 'section', 'html' ), true ) ) {
				continue;
			}

			if ( ! empty( $field['exclude_from_data'] ) ) {
				continue;
			}

			if ( 'file' === $type ) {
				$data[ $field_id ] = $uploaded_files[ $field_id ] ?? array();
				continue;
			}

			$field_type = FieldTypeRegistry::get( $type );

			if ( null === $field_type ) {
				continue;
			}

			// `$context` serve ai tipi calcolati come `TotalField` (LF-003), che ricalcolano il totale
			// server-side ignorando `$raw_value`; gli altri tipi lo ignorano
			// (`FieldTypeInterface::sanitize_value()`).
			$context = array(
				'submitted'    => $submitted,
				'fields_by_id' => $fields_by_id,
			);

			if ( isset( $extra_inputs[ $field_id ] ) ) {
				$context['extra_inputs'] = $extra_inputs[ $field_id ];
			}

			$data[ $field_id ] = $field_type->sanitize_value( $submitted[ $field_id ] ?? '', $field, $context );

			if ( $field_type instanceof AccessoryDataInterface ) {
				$item = self::normalize_accessory( $field_type->accessory_data( $data[ $field_id ], $field, $context ) );

				if ( null !== $item ) {
					$accessory[ (string) $field_id ] = $item;
				}
			}
		}

		if ( array() !== $accessory ) {
			$data[ EntryDataKeys::ACCESSORY ] = $accessory;
		}

		return $data;
	}

	/**
	 * Informazione accessoria ripulita (AP-002): due stringhe di testo semplice, non vuote, al massimo 200 caratteri.
	 *
	 * @param mixed $item Valore restituito da `AccessoryDataInterface::accessory_data()`.
	 * @return array{label: string, value: string}|null
	 */
	private static function normalize_accessory( $item ): ?array {
		if ( ! is_array( $item ) || ! isset( $item['label'], $item['value'] ) || ! is_string( $item['label'] ) || ! is_string( $item['value'] ) ) {
			return null;
		}

		$label = mb_substr( sanitize_text_field( $item['label'] ), 0, self::MAX_ACCESSORY_CHARS );
		$value = mb_substr( sanitize_text_field( $item['value'] ), 0, self::MAX_ACCESSORY_CHARS );

		return '' === $label || '' === $value ? null : array(
			'label' => $label,
			'value' => $value,
		);
	}

	/**
	 * Decide se scrivere `user_id`/`session_token` insieme a questa entry —
	 * **solo** se il formulario ha almeno una regola `account`/`session`
	 * attiva rispettivamente, mai sempre (minimizzazione dati, REQ-T-07,
	 * docs/ARCHITECTURE.md §14.2) — stesso principio già applicato a
	 * `logicoo_form_anonymize_ip` per `user_ip`.
	 *
	 * @param array<int, array<string, mixed>> $limits  Regole di limite del formulario.
	 * @param SubmissionRequest                $request Richiesta di submission corrente.
	 * @return array{0: int, 1: string} `[user_id, session_token]`, entrambi "vuoti" (`0`/`''`) se nessuna regola pertinente è attiva.
	 */
	private static function identity_to_persist( array $limits, SubmissionRequest $request ): array {
		return array(
			self::has_enabled_rule( $limits, 'account' ) ? $request->user_id() : 0,
			self::has_enabled_rule( $limits, 'session' ) ? $request->session_token() : '',
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $limits Regole di limite del formulario.
	 * @param string                           $type   Tipo di regola.
	 * @return bool
	 */
	private static function has_enabled_rule( array $limits, string $type ): bool {
		foreach ( $limits as $limit ) {
			if ( ! empty( $limit['enabled'] ) && ( $limit['type'] ?? '' ) === $type ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return string
	 */
	private static function generic_error(): string {
		return __( 'Unable to complete the submission: invalid form or unsafe request.', 'logicoo-form' );
	}

	/**
	 * @return string
	 */
	private static function expired_error(): string {
		return __( 'The form has expired. Please check your details and submit it again.', 'logicoo-form' );
	}

	/**
	 * @return string
	 */
	private static function storage_error(): string {
		return __( 'Your submission could not be saved. Please try again in a few minutes.', 'logicoo-form' );
	}

	/**
	 * @return string
	 */
	private static function busy_error(): string {
		return __( 'Too many submissions are being processed at this moment. Please try again in a few seconds.', 'logicoo-form' );
	}

	/**
	 * @return string
	 */
	private static function rate_limited_error(): string {
		return __( 'You have reached the maximum number of submissions allowed. Please try again later.', 'logicoo-form' );
	}

	/**
	 * UT-005 — al massimo una riga per form ogni ora, con i soli dati della struttura del form. Senza il limite ogni
	 * richiesta anonima scriverebbe nel database e svuoterebbe il registro degli errori veri (UT-SEC-1).
	 *
	 * @param int                                 $form_id      ID del formulario.
	 * @param array<string, array<string, mixed>> $unregistered Campi visibili senza tipo registrato.
	 * @return void
	 */
	private static function log_unregistered_fields( int $form_id, array $unregistered ): void {
		$throttle_key = self::UNREGISTERED_LOG_TRANSIENT_PREFIX . $form_id;

		if ( false !== get_transient( $throttle_key ) ) {
			return;
		}

		set_transient( $throttle_key, 1, HOUR_IN_SECONDS );

		$parts = array();

		foreach ( $unregistered as $field_id => $field ) {
			$parts[] = sprintf( '%1$s ("%2$s")', self::log_safe( (string) $field_id ), self::log_safe( (string) ( $field['type'] ?? '' ) ) );
		}

		Logger::warning( sprintf( 'Submission to form #%1$d refused: field %2$s has a type that no active plugin registers, or that cannot be used inside a repeatable group.', $form_id, implode( ', ', $parts ) ) );
	}

	/**
	 * Id e tipi validi restano identici; ogni altro carattere (a capo compresi) diventa "?", così la struttura del
	 * form non può aggiungere righe al log di debug (UT-SEC-2).
	 *
	 * @param string $value Id o tipo del campo.
	 * @return string
	 */
	private static function log_safe( string $value ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_\-]/', '?', $value );
	}

	/**
	 * @return string
	 */
	private static function recaptcha_error(): string {
		return __( 'Anti-spam verification failed. Reload the page and try again.', 'logicoo-form' );
	}
}
