<?php
/**
 * Richiesta di submission, indipendente dal trasporto.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Sanitization\IpSanitizer;
use LogicooForm\Support\AnonymousSessionToken;

/**
 * Value object costruito a partire da `$_POST`/`$_FILES` — **stesso identico
 * oggetto indipendentemente dal trasporto** (AJAX o POST classico, vedi
 * docs/ARCHITECTURE.md §4.11 punto 1): entrambi gli adattatori
 * (`AjaxSubmissionHandler`/`ClassicSubmissionHandler`) leggono dagli stessi
 * superglobali (l'AJAX arriva comunque come POST a `admin-ajax.php`), quindi
 * un solo costruttore (`from_globals()`) serve entrambi — il resto della
 * pipeline (`SubmissionController`, `Validation\ServerValidationPipeline`)
 * non sa mai da dove è arrivata la richiesta.
 *
 * **Contratto dei campi hidden**, emessi da `Frontend\FormRenderer`:
 * - `logicoo_form_form_id` — id del post formulario (intero);
 * - `logicoo_form_nonce` — nonce generato per l'azione `Support\Nonces::submission( $form_id )`;
 * - `logicoo_form_submit` — marcatore di presenza (valore `1`), usato solo
 *   da `ClassicSubmissionHandler` per riconoscere una submission classica
 *   (assente quando il JS intercetta l'invio e lo instrada via AJAX);
 * - ogni campo dati con nome `field_{id}` (o `field_{id}[]` per i tipi a
 *   scelta multipla/allegati, stessa convenzione di `Fields\AbstractField::field_name()`).
 */
final class SubmissionRequest {

	/**
	 * Nome del campo hidden con l'id del formulario.
	 *
	 * @var string
	 */
	public const FIELD_FORM_ID = 'logicoo_form_form_id';

	/**
	 * Nome del campo hidden con il nonce di submission.
	 *
	 * @var string
	 */
	public const FIELD_NONCE = 'logicoo_form_nonce';

	/**
	 * Nome del campo hidden/textarea con il token reCAPTCHA — la stessa
	 * chiave per v2 e v3: v2 la popola automaticamente
	 * (`g-recaptcha-response` è il nome che il widget ufficiale di Google usa
	 * per la propria `<textarea>` generata), v3 la popola via JS
	 * (`assets/frontend/js/recaptcha.js`) con un `<input type="hidden">` dallo
	 * stesso nome, prima dell'invio — un solo punto di lettura server-side
	 * indipendentemente dalla versione attiva.
	 *
	 * @var string
	 */
	public const FIELD_RECAPTCHA_TOKEN = 'g-recaptcha-response';

	/**
	 * Nome del campo hidden con il token di ripresa di "Salva e continua",
	 * scritto da `Frontend\FormRenderer` solo quando il form è stato riaperto
	 * da un link di ripresa valido (M-21): all'invio riuscito la bozza si cancella.
	 *
	 * @var string
	 */
	public const FIELD_RESUME_TOKEN = 'logicoo_form_resume_token';

	/**
	 * Nome del campo hidden con la chiave di idempotenza (M-08), creato da `form-core.js` al caricamento del form,
	 * mai scritto dal server nel markup (`IdempotencyStore`).
	 *
	 * @var string
	 */
	public const FIELD_IDEMPOTENCY_KEY = 'logicoo_form_idempotency_key';

	/**
	 * Spazio di nomi dei dati in più dei tipi degli addon: `logicoo_form_extra[{id}][{chiave}]` (AP-001).
	 *
	 * @since 1.1.0
	 */
	public const FIELD_EXTRA = 'logicoo_form_extra';

	/**
	 * Spazio di nomi dei dati di un addon legati al form e non a un campo: `logicoo_form_addon[{slug}][{chiave}]`
	 * (QC-005, `docs/ARCHITECTURE.md` §34.3), per esempio il gettone del timer di un quiz.
	 *
	 * @since 1.4.0
	 */
	public const FIELD_ADDON = 'logicoo_form_addon';

	/**
	 * Lunghezza massima di un dato in più, in byte.
	 */
	private const MAX_EXTRA_INPUT_BYTES = 1024;

	/**
	 * Chiavi lette per ogni addon in `logicoo_form_addon`: le altre si ignorano.
	 */
	private const MAX_ADDON_INPUTS = 8;

	/**
	 * @var int
	 */
	private int $form_id;

	/**
	 * @var string
	 */
	private string $nonce;

	/**
	 * @var array<string, mixed>
	 */
	private array $post;

	/**
	 * @var array<string, mixed>
	 */
	private array $files;

	/**
	 * @var string
	 */
	private string $ip;

	/**
	 * @var string
	 */
	private string $user_agent;

	/**
	 * @var bool
	 */
	private bool $via_ajax;

	/**
	 * @var int
	 */
	private int $user_id;

	/**
	 * @param int                  $form_id  ID del formulario di destinazione (0 se assente/non numerico).
	 * @param string               $nonce    Nonce inviato dal client.
	 * @param array<string, mixed> $post     Dati POST, già "unslashed".
	 * @param array<string, mixed> $files    `$_FILES`, non normalizzato (la normalizzazione per campo è compito di `Submission\FileUploadHandler`).
	 * @param string               $ip         Indirizzo IP del mittente, già validato (stringa vuota se non risolvibile).
	 * @param string               $user_agent Intestazione `User-Agent` del mittente, già sanitizzata/troncata (stringa vuota se assente — SG-009, docs/ARCHITECTURE.md §17.4).
	 * @param bool                 $via_ajax   Se la richiesta è arrivata via `admin-ajax.php`.
	 * @param int                  $user_id    ID dell'utente WordPress mittente, `0` se anonimo (LI-004, docs/ARCHITECTURE.md §14.4).
	 */
	private function __construct( int $form_id, string $nonce, array $post, array $files, string $ip, string $user_agent, bool $via_ajax, int $user_id ) {
		$this->form_id    = $form_id;
		$this->nonce      = $nonce;
		$this->post       = $post;
		$this->files      = $files;
		$this->ip         = $ip;
		$this->user_agent = $user_agent;
		$this->via_ajax   = $via_ajax;
		$this->user_id    = $user_id;
	}

	/**
	 * Costruisce la richiesta a partire dai superglobali della richiesta HTTP
	 * corrente. Nessuna verifica di nonce/capability qui: è compito di
	 * `SubmissionController::process()`, l'unico punto della pipeline
	 * autorizzato a decidere se la richiesta è legittima.
	 *
	 * @param bool $via_ajax Se il chiamante è `AjaxSubmissionHandler` (`true`) o `ClassicSubmissionHandler` (`false`).
	 * @return self
	 */
	public static function from_globals( bool $via_ajax ): self {
		// M-01 — gli slash di `wp_magic_quotes()` si tolgono qui, una volta sola: nessun tipo di
		// campo li toglie di nuovo (contratto di `Fields\FieldTypeInterface::sanitize_value()`).
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- raccolta grezza della richiesta; il nonce (letto sotto) è verificato da SubmissionController::process(), non qui.
		$raw_post = wp_unslash( $_POST );

		return self::from_array(
			is_array( $raw_post ) ? $raw_post : array(),
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- struttura $_FILES letta e normalizzata per campo solo da FileUploadHandler::process(), mai usata direttamente qui.
			$_FILES,
			$via_ajax,
			IpSanitizer::resolve_remote_ip(),
			isset( $_SERVER['HTTP_USER_AGENT'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '',
			get_current_user_id()
		);
	}

	/**
	 * Costruisce la richiesta da dati già senza slash — usato da `from_globals()`
	 * e dai test, che così non devono passare dai superglobali.
	 *
	 * @param array<string, mixed> $post       Dati POST, già "unslashed".
	 * @param array<string, mixed> $files      Struttura `$_FILES`.
	 * @param bool                 $via_ajax   Se la richiesta è arrivata via `admin-ajax.php`.
	 * @param string               $ip         Indirizzo IP del mittente, già validato.
	 * @param string               $user_agent `User-Agent` già sanitizzato e troncato.
	 * @param int                  $user_id    ID dell'utente WordPress, `0` se anonimo.
	 * @return self
	 */
	public static function from_array( array $post, array $files = array(), bool $via_ajax = true, string $ip = '', string $user_agent = '', int $user_id = 0 ): self {
		return new self(
			isset( $post[ self::FIELD_FORM_ID ] ) && is_scalar( $post[ self::FIELD_FORM_ID ] ) ? absint( $post[ self::FIELD_FORM_ID ] ) : 0,
			isset( $post[ self::FIELD_NONCE ] ) && is_scalar( $post[ self::FIELD_NONCE ] ) ? sanitize_text_field( (string) $post[ self::FIELD_NONCE ] ) : '',
			$post,
			$files,
			$ip,
			$user_agent,
			$via_ajax,
			$user_id
		);
	}

	/**
	 * @return int
	 */
	public function form_id(): int {
		return $this->form_id;
	}

	/**
	 * @return string
	 */
	public function nonce(): string {
		return $this->nonce;
	}

	/**
	 * @return string
	 */
	public function ip(): string {
		return $this->ip;
	}

	/**
	 * Intestazione `User-Agent` del mittente, già sanitizzata/troncata a 255
	 * caratteri (lunghezza della colonna `user_agent`) — stringa vuota se
	 * assente. Raccolta per ogni submission, indipendentemente dalla presenza
	 * di un campo firma nel form (SG-009, docs/ARCHITECTURE.md §17.4).
	 *
	 * @return string
	 */
	public function user_agent(): string {
		return $this->user_agent;
	}

	/**
	 * ID dell'utente WordPress mittente, `0` se anonimo (LI-004,
	 * docs/ARCHITECTURE.md §14.4) — calcolato una sola volta in
	 * `from_globals()` (`get_current_user_id()`), non ricalcolato ad ogni
	 * chiamata.
	 *
	 * @return int
	 */
	public function user_id(): int {
		return $this->user_id;
	}

	/**
	 * Token di sessione anonima del mittente (LI-003, docs/ARCHITECTURE.md
	 * §14.4/§14.7) — sola lettura del cookie eventualmente già impostato da
	 * `Frontend\ShortcodeRenderer` al momento del rendering; non ne imposta
	 * mai uno nuovo (quello è compito esclusivo del rendering, non della
	 * submission, per non impostare un cookie durante una richiesta AJAX che
	 * potrebbe già aver inviato intestazioni). Stringa vuota se il cookie non
	 * è mai arrivato (bloccato dal browser, o mai impostato perché nessuna
	 * regola lo richiedeva al momento del rendering).
	 *
	 * @return string
	 */
	public function session_token(): string {
		return AnonymousSessionToken::read();
	}

	/**
	 * @return bool
	 */
	public function is_via_ajax(): bool {
		return $this->via_ajax;
	}

	/**
	 * @return string Token di ripresa inviato col form, vuoto se assente.
	 */
	public function resume_token(): string {
		return isset( $this->post[ self::FIELD_RESUME_TOKEN ] ) && is_string( $this->post[ self::FIELD_RESUME_TOKEN ] ) ? sanitize_text_field( $this->post[ self::FIELD_RESUME_TOKEN ] ) : '';
	}

	/**
	 * @return string Chiave di idempotenza (32 cifre esadecimali), vuota se assente o di forma diversa.
	 */
	public function idempotency_key(): string {
		$key = $this->post[ self::FIELD_IDEMPOTENCY_KEY ] ?? '';

		return is_string( $key ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $key ) ? $key : '';
	}

	/**
	 * @return string
	 */
	public function recaptcha_token(): string {
		return isset( $this->post[ self::FIELD_RECAPTCHA_TOKEN ] ) ? sanitize_text_field( (string) $this->post[ self::FIELD_RECAPTCHA_TOKEN ] ) : '';
	}

	/**
	 * Dati in più di un campo (AP-001, `docs/ARCHITECTURE.md` §29.1): `logicoo_form_extra[{id}][{chiave}]`, solo per
	 * le chiavi dichiarate dal tipo (`Fields\ExtraInputsInterface`). Dati già senza slash, letti solo nel percorso
	 * d'invio dopo la verifica del nonce, come i valori dei campi.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @param string[]             $keys  Chiavi dichiarate dal tipo, già valide.
	 * @return array<string, string>
	 */
	public function extra_inputs_for_field( array $field, array $keys ): array {
		$all   = $this->post[ self::FIELD_EXTRA ] ?? null;
		$id    = (string) ( $field['id'] ?? '' );
		$given = is_array( $all ) && '' !== $id && isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? $all[ $id ] : array();
		$extra = array();

		foreach ( $keys as $key ) {
			$value = $given[ $key ] ?? null;

			// Solo stringhe: un array (nome manomesso) o un valore troppo lungo o non UTF-8 vale come assente.
			if ( ! is_string( $value ) || strlen( $value ) > self::MAX_EXTRA_INPUT_BYTES || ( '' !== $value && '' === wp_check_invalid_utf8( $value ) ) ) {
				continue;
			}

			$extra[ $key ] = $value;
		}

		return $extra;
	}

	/**
	 * Dato di un addon inviato con il form (QC-005): `logicoo_form_addon[{slug}][{chiave}]`. Contano solo le prime
	 * otto chiavi dell'addon; un valore che non è una stringa, supera 1.024 byte o non è UTF-8 vale come assente.
	 * L'addon lo verifica da sé (firma, scadenza): il core lo consegna soltanto, mai da `$_POST` diretto.
	 *
	 * @since 1.4.0
	 *
	 * @param string $slug Identificativo della funzione dell'addon (come in `Form\FormFeatures`).
	 * @param string $key  Chiave, `[a-z0-9_]{1,32}`.
	 * @return string|null
	 */
	public function addon_input( string $slug, string $key ): ?string {
		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug ) || 1 !== preg_match( EntryResults::KEY_PATTERN, $key ) ) {
			return null;
		}

		$all   = $this->post[ self::FIELD_ADDON ] ?? null;
		$given = is_array( $all ) && isset( $all[ $slug ] ) && is_array( $all[ $slug ] ) ? $all[ $slug ] : array();

		// Chiavi come stringhe: PHP converte in intero una chiave di sole cifre.
		if ( ! in_array( $key, array_map( 'strval', array_slice( array_keys( $given ), 0, self::MAX_ADDON_INPUTS ) ), true ) ) {
			return null;
		}

		$value = $given[ $key ];

		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_EXTRA_INPUT_BYTES || ( '' !== $value && '' === wp_check_invalid_utf8( $value ) ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * Valore grezzo inviato per un campo, nella stessa forma attesa da
	 * `Fields\FieldTypeInterface::sanitize_value()`/`validate()`: una
	 * stringa o un array (la forma dipende dal nome HTML usato in
	 * `render()` — `field_{id}` vs `field_{id}[]` — mai decisa qui) per i
	 * tipi a valore singolo/scelta, un array associativo `sub_id => valore`
	 * per `text2col` (`Fields\TextTwoColField`, unico tipo con sotto-campi
	 * indipendenti, ciascuno con la propria chiave `field_{sub.id}`).
	 *
	 * **`tel` con `prefix_enabled`** (LF-014): 2 controlli HTML
	 * distinti (`field_{id}_prefix` + `field_{id}`, vedi
	 * `Fields\TelField::render()`) ma combinati qui in un'unica stringa
	 * `"{prefisso} {numero}"` — a differenza di `text2col`, il risultato
	 * resta una stringa singola (non un array), così `Fields\TelField`
	 * continua a comportarsi come ogni altro campo a valore testuale
	 * semplice per riepilogo/notifiche/CSV/tabella "Risposte ricevute",
	 * nessuna di quelle superfici richiede modifiche.
	 *
	 * **`time`** (LF-015): stesso principio, 2-3 controlli
	 * (`field_{id}_hour`/`_minute`/`_period`, vedi `Fields\TimeField::render()`)
	 * combinati in `"HH:MM"`/`"HH:MM AM/PM"`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return mixed
	 */
	public function value_for_field( array $field ) {
		if ( RepeaterField::TYPE === ( $field['type'] ?? '' ) ) {
			return $this->rows_for_group( $field );
		}

		if ( 'text2col' === ( $field['type'] ?? '' ) ) {
			$values = array();

			foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
				$sub_id = (string) ( $sub['id'] ?? '' );

				if ( '' === $sub_id ) {
					continue;
				}

				$values[ $sub_id ] = $this->post[ 'field_' . sanitize_key( $sub_id ) ] ?? '';
			}

			return $values;
		}

		$key = 'field_' . sanitize_key( (string) ( $field['id'] ?? '' ) );

		// Tel con prefisso e Ora combinano più controlli in una stringa: un controllo arrivato come
		// array (nome manomesso) si passa così com'è, e la pipeline lo rifiuta come valore non
		// valido invece di convertirlo in "Array".
		if ( in_array( $field['type'] ?? '', array( 'tel', 'time' ), true ) ) {
			foreach ( array( '', '_prefix', '_hour', '_minute', '_period' ) as $suffix ) {
				if ( isset( $this->post[ $key . $suffix ] ) && is_array( $this->post[ $key . $suffix ] ) ) {
					return $this->post[ $key . $suffix ];
				}
			}
		}

		if ( 'tel' === ( $field['type'] ?? '' ) && ! empty( $field['prefix_enabled'] ) ) {
			$number = (string) ( $this->post[ $key ] ?? '' );

			// Il numero (mai il prefisso da solo) decide se il campo è
			// "compilato": un `<select>` del prefisso invia sempre un
			// valore di default anche se l'utente non l'ha mai toccato —
			// senza questo controllo, un campo facoltativo lasciato vuoto
			// risulterebbe comunque "riempito" col solo prefisso predefinito.
			if ( '' === trim( $number ) ) {
				return '';
			}

			$prefix = (string) ( $this->post[ $key . '_prefix' ] ?? '' );

			return trim( $prefix . ' ' . $number );
		}

		if ( 'time' === ( $field['type'] ?? '' ) ) {
			// L'ora (mai i minuti da soli) decide se il campo è "compilato" —
			// stesso principio di `tel` sopra. In modalità `select` l'ora
			// invia sempre un valore (un `<select>` non può mai essere
			// "vuoto"): un campo facoltativo in quella modalità risulta
			// quindi sempre valorizzato al proprio default (limite accettato:
			// nessuna opzione segnaposto "nessun orario scelto"). In modalità `text` (`<input
			// type="number">`) un'ora mai digitata resta invece genuinamente
			// vuota.
			$hour = (string) ( $this->post[ $key . '_hour' ] ?? '' );

			if ( '' === trim( $hour ) ) {
				return '';
			}

			$hour_padded   = sprintf( '%02d', (int) $hour );
			$minute_padded = sprintf( '%02d', (int) ( $this->post[ $key . '_minute' ] ?? 0 ) );

			if ( '12' !== (string) ( $field['time_format'] ?? '24' ) ) {
				return $hour_padded . ':' . $minute_padded;
			}

			// Il periodo non viene normalizzato/corretto qui: un valore
			// manomesso (diverso da AM/PM) resta tale nel valore combinato,
			// così `Validation\Rules\TimeValueRule` lo rifiuta esplicitamente
			// invece di essere silenziosamente "corretto" a un default.
			$period = (string) ( $this->post[ $key . '_period' ] ?? '' );

			return $hour_padded . ':' . $minute_padded . ' ' . $period;
		}

		return $this->post[ $key ] ?? '';
	}

	/**
	 * Righe di un gruppo ripetibile nella forma a righe (`Form\RepeaterExpander`): chiavi dell'array = chiavi delle
	 * righe di `lf_rows_{id}` nell'ordine ricevuto, ogni riga `{ id_figlio: valore grezzo }` letto come per un campo
	 * di primo livello con l'id della riga (`C__r{k}`); per le Due colonne i sotto-campi tornano con gli id reali.
	 *
	 * @param array<string, mixed> $group Configurazione del gruppo.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows_for_group( array $group ): array {
		$keys     = RepeaterExpander::parse_row_keys( $this->post[ RepeaterExpander::ROWS_INPUT_PREFIX . sanitize_key( (string) ( $group['id'] ?? '' ) ) ] ?? '' );
		$children = RepeaterExpander::children( $group );
		$rows     = array();

		foreach ( $keys as $key ) {
			$row = array();

			foreach ( $children as $child ) {
				$value = $this->value_for_field( RepeaterExpander::virtual_child( $child, $key ) );

				if ( 'text2col' === ( $child['type'] ?? '' ) && is_array( $value ) ) {
					$real = array();

					foreach ( (array) ( $child['sub'] ?? array() ) as $sub ) {
						$sub_id = (string) ( $sub['id'] ?? '' );

						if ( '' !== $sub_id ) {
							$real[ $sub_id ] = $value[ RepeaterExpander::virtual_id( $sub_id, $key ) ] ?? '';
						}
					}

					$value = $real;
				}

				$row[ (string) $child['id'] ] = $value;
			}

			$rows[ $key ] = $row;
		}

		return $rows;
	}

	/**
	 * Voce di `$_FILES` per un campo `file`, sempre in forma "array"
	 * (`name[]`/`type[]`/`tmp_name[]`/`error[]`/`size[]`) — coerente con
	 * `Fields\FileField::render()`, che usa sempre `name="field_{id}[]"`
	 * indipendentemente da `file_max_count`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, mixed>
	 */
	public function files_for_field( array $field ): array {
		$key = 'field_' . sanitize_key( (string) ( $field['id'] ?? '' ) );

		return isset( $this->files[ $key ] ) && is_array( $this->files[ $key ] ) ? $this->files[ $key ] : array();
	}
}
