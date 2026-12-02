<?php
/**
 * Integrazione con gli strumenti nativi di Privacy di WordPress.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryDataFormatter;
use LogicooForm\Database\EntryRepository;
use LogicooForm\Database\SaveContinueRepository;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Plugin;
use LogicooForm\Support\EntryDataKeys;
use LogicooForm\Support\EntryFileCleaner;
use LogicooForm\Support\EntryFiles;

/**
 * Registra un esportatore e un cancellatore di dati personali
 * (`wp_privacy_personal_data_exporters`/`erasers`) per le risposte salvate
 * nella tabella entries, richiesta esplicitamente da docs/SPECIFICATION.md
 * REQ-T-07.
 *
 * Ricerca per corrispondenza esatta (case-insensitive) dell'indirizzo email
 * richiesto tra **tutti** i valori salvati di una risposta, non solo nei
 * campi di tipo `email`: una risposta può contenere l'indirizzo in un campo
 * testo libero (es. un `text2col` "Nome e email"), e la richiesta di un
 * utente riguarda i *dati* raccolti, non la loro tipizzazione nel builder.
 *
 * **LI-004** (docs/ARCHITECTURE.md §14.9, REQ-T-07): se una regola di limite
 * "per account" ha richiesto la persistenza di `user_id` su un'entry
 * (`Database\EntriesTable`, colonna nullable), quell'entry va trovata anche
 * quando l'indirizzo richiesto corrisponde a un utente WordPress registrato,
 * non solo quando compare come testo libero in `entry_data` — un utente può
 * benissimo non aver mai scritto la propria email nei campi del form (es. un
 * form anonimo per contenuto, ma con un limite per account attivo).
 *
 * **Cancellazione (M-15, D-10)**: una risposta "appartiene" a chi compare nel
 * campo email scelto nelle impostazioni del form (`privacy_email_field`,
 * vuoto = primo campo Email), o all'utente registrato che l'ha inviata. Solo
 * allora si elimina per intero, con i suoi file; altrimenti si anonimizzano
 * con `wp_privacy_anonymize_data( 'email' )` i soli valori uguali
 * all'indirizzo richiesto e la risposta resta (è di un'altra persona).
 *
 * **Paginazione**: `PAGE_SIZE` risposte per chiamata, `done` solo all'ultima.
 * L'esportatore usa `OFFSET` (non modifica nulla); il cancellatore, che
 * elimina o modifica le righe già viste, usa un cursore sull'id salvato in un
 * transient (chiave con l'hash dell'indirizzo, nessun dato in chiaro).
 */
final class PrivacyIntegration {

	/**
	 * Id condiviso da esportatore e cancellatore nell'elenco nativo.
	 *
	 * @var string
	 */
	private const ID = 'logicoo-form-entries';

	/**
	 * Id di esportatore e cancellatore delle bozze di "Salva e continua" (email di ripresa + risposte parziali).
	 *
	 * @var string
	 */
	private const ID_DRAFTS = 'logicoo-form-saved-progress';

	/**
	 * Risposte esaminate per chiamata di esportatore e cancellatore.
	 *
	 * @var int
	 */
	public const PAGE_SIZE = 50;

	/**
	 * Righe aggiunte dagli addon, al massimo, per ogni risposta esportata (QC-028).
	 *
	 * @var int
	 */
	public const MAX_ADDON_ROWS = 100;

	/**
	 * Prefisso del transient con il cursore del cancellatore (seguito dall'hash dell'indirizzo).
	 *
	 * @var string
	 */
	public const CURSOR_TRANSIENT_PREFIX = 'logicoo_form_privacy_cursor_';

	/**
	 * Registra i filtri/azioni di integrazione con gli strumenti di Privacy.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_eraser' ) );
		add_action( 'admin_init', array( self::class, 'register_privacy_policy_content' ) );
	}

	/**
	 * Aggiunge l'esportatore all'elenco nativo (Utenti → Esporta dati personali).
	 *
	 * @param array<string, array<string, mixed>> $exporters Esportatori già registrati.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Form entries — Logicoo Form', 'logicoo-form' ),
			'callback'               => array( self::class, 'export' ),
		);

		$exporters[ self::ID_DRAFTS ] = array(
			'exporter_friendly_name' => __( 'Saved drafts — Logicoo Form', 'logicoo-form' ),
			'callback'               => array( self::class, 'export_drafts' ),
		);

		return $exporters;
	}

	/**
	 * Aggiunge il cancellatore all'elenco nativo (Utenti → Rimuovi dati personali).
	 *
	 * @param array<string, array<string, mixed>> $erasers Cancellatori già registrati.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Form entries — Logicoo Form', 'logicoo-form' ),
			'callback'             => array( self::class, 'erase' ),
		);

		$erasers[ self::ID_DRAFTS ] = array(
			'eraser_friendly_name' => __( 'Saved drafts — Logicoo Form', 'logicoo-form' ),
			'callback'             => array( self::class, 'erase_drafts' ),
		);

		return $erasers;
	}

	/**
	 * Esportatore: una voce per ogni risposta che contiene l'indirizzo email richiesto.
	 * Etichette/valori risolti con la stessa `EntryDataFormatter` già usata dalla
	 * schermata "Risposte ricevute" e dall'export CSV.
	 *
	 * @param string $email_address Indirizzo email oggetto della richiesta.
	 * @param int    $page          Numero di pagina (da 1), `PAGE_SIZE` risposte esaminate per pagina.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email_address, int $page = 1 ): array {
		$forms      = new FormRepository();
		$field_meta = array();
		$data       = array();

		$batch = self::find_matching_entries( $email_address, 0, ( max( 1, $page ) - 1 ) * self::PAGE_SIZE );

		foreach ( $batch['matches'] as $entry ) {
			$form_id = (int) $entry->form_id;

			if ( ! isset( $field_meta[ $form_id ] ) ) {
				$field_meta[ $form_id ] = EntryDataFormatter::build_field_meta_map( $form_id, $forms );
			}

			$entry_data = json_decode( (string) $entry->entry_data, true );
			$parts      = EntryDataKeys::split( is_array( $entry_data ) ? $entry_data : array() );

			$form_title = get_the_title( $form_id );
			/* translators: %d: form ID. */
			$form_label = '' !== $form_title ? $form_title : sprintf( __( 'Form #%d', 'logicoo-form' ), $form_id );

			$export_fields = array(
				array(
					'name'  => __( 'Form', 'logicoo-form' ),
					'value' => $form_label,
				),
				array(
					'name'  => __( 'Date', 'logicoo-form' ),
					// M-02: `created_at` è UTC, mostrato nel fuso del sito.
					'value' => get_date_from_gmt( (string) $entry->created_at ),
				),
				array(
					'name'  => __( 'IP address', 'logicoo-form' ),
					'value' => (string) $entry->user_ip,
				),
			);

			// LI-004: presente solo se una regola "per account" ha richiesto la persistenza di user_id su questa entry (docs/ARCHITECTURE.md §14.9).
			if ( ! empty( $entry->user_id ) ) {
				$submitter = get_userdata( (int) $entry->user_id );

				$export_fields[] = array(
					'name'  => __( 'User ID', 'logicoo-form' ),
					'value' => $submitter instanceof \WP_User ? $submitter->user_login : (string) $entry->user_id,
				);
			}

			// BK-036 — stato della prenotazione e storico dei cambi, solo per i form che tengono gli stati. Lo storico
			// senza i nomi del personale del sito (BK-M4e): data, passaggio e causa sono dati della prenotazione della
			// persona, chi l'ha fatto no. Una riga per cambio: l'HTML dell'esportazione non conserva gli a capo.
			if ( \LogicooForm\Entries\StatusActions::tracking( $form_id ) ) {
				$export_fields[] = array(
					'name'  => __( 'Status', 'logicoo-form' ),
					'value' => \LogicooForm\Entries\EntryStatus::label( \LogicooForm\Entries\EntryStatus::get( (int) $entry->id ) ),
				);

				foreach ( \LogicooForm\Admin\Pages\EntriesStatus::history_lines( (int) $entry->id, false ) as $line ) {
					$export_fields[] = array(
						'name'  => __( 'Status change', 'logicoo-form' ),
						'value' => $line,
					);
				}
			}

			foreach ( array_merge( EntryDataFormatter::build_detail_rows( $parts['values'], $field_meta[ $form_id ], $parts['accessory'] ), EntryDataFormatter::result_rows( $parts['results'] ) ) as $row ) {
				$export_fields[] = array(
					'name'  => '' !== $row['label'] ? $row['label'] : $row['id'],
					'value' => $row['value'],
				);
			}

			$export_fields = array_merge( $export_fields, self::addon_export_rows( (int) $entry->id, $form_id ) );

			$data[] = array(
				'group_id'          => self::ID,
				'group_label'       => __( 'Form entries', 'logicoo-form' ),
				'group_description' => __( 'Entries submitted through Logicoo Form forms that contain this email address.', 'logicoo-form' ),
				'item_id'           => self::ID . '-' . (int) $entry->id,
				'data'              => $export_fields,
			);
		}

		return array(
			'data' => $data,
			'done' => $batch['scanned'] < self::PAGE_SIZE,
		);
	}

	/**
	 * Righe aggiunte dagli addon alla voce di una risposta (QC-028, docs/ARCHITECTURE.md §48.7): solo coppie
	 * nome/valore in testo semplice, al massimo `MAX_ADDON_ROWS`.
	 *
	 * @param int $entry_id Id della risposta.
	 * @param int $form_id  Id del form.
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function addon_export_rows( int $entry_id, int $form_id ): array {
		/**
		 * Righe in più per una risposta nell'esportazione dei dati personali.
		 *
		 * Ogni riga è `array( 'name' => string, 'value' => string )` in testo semplice. Il filtro parte con un array
		 * vuoto: un addon aggiunge le proprie righe e non vede né toglie quelle del core.
		 *
		 * @since 1.6.0
		 *
		 * @param array<int, array{name: string, value: string}> $items    Righe aggiunte finora.
		 * @param int                                            $entry_id Id della risposta.
		 * @param int                                            $form_id  Id del form.
		 */
		$items = apply_filters( 'logicoo_form_privacy_entry_export', array(), $entry_id, $form_id );
		$rows  = array();

		if ( ! is_array( $items ) ) {
			return $rows;
		}

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['name'], $item['value'] ) || ! is_scalar( $item['name'] ) || ! is_scalar( $item['value'] ) ) {
				continue;
			}

			$name = sanitize_text_field( (string) $item['name'] );

			if ( '' === $name ) {
				continue;
			}

			$rows[] = array(
				'name'  => $name,
				'value' => sanitize_textarea_field( (string) $item['value'] ),
			);

			if ( count( $rows ) >= self::MAX_ADDON_ROWS ) {
				break;
			}
		}

		return $rows;
	}

	/**
	 * Cancellatore (D-10): elimina, con i suoi file, ogni risposta che appartiene
	 * al richiedente; nelle risposte di altre persone che lo nominano anonimizza
	 * solo i valori uguali al suo indirizzo.
	 *
	 * @param string $email_address Indirizzo email oggetto della richiesta.
	 * @param int    $page          Numero di pagina (da 1): la pagina 1 riparte dall'inizio, le successive dal cursore salvato.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email_address, int $page = 1 ): array {
		$email_address = trim( $email_address );
		$cursor_key    = self::CURSOR_TRANSIENT_PREFIX . md5( strtolower( $email_address ) );
		$after_id      = $page > 1 ? (int) get_transient( $cursor_key ) : 0;

		$batch       = self::find_matching_entries( $email_address, $after_id, 0 );
		$repository  = new EntryRepository();
		$user        = '' !== $email_address ? get_user_by( 'email', $email_address ) : false;
		$user_id     = $user instanceof \WP_User ? $user->ID : 0;
		$owner_field = array();
		$removed     = 0;
		$anonymized  = 0;

		foreach ( $batch['matches'] as $entry ) {
			$form_id = (int) $entry->form_id;

			if ( ! isset( $owner_field[ $form_id ] ) ) {
				$owner_field[ $form_id ] = self::owner_email_field( $form_id );
			}

			$entry_data = json_decode( (string) $entry->entry_data, true );
			$entry_data = is_array( $entry_data ) ? $entry_data : array();

			if ( self::belongs_to( $entry, $entry_data, $email_address, $user_id, $owner_field[ $form_id ] ) ) {
				// I file (allegati, firma, PDF) contengono dati personali quanto la riga: vanno
				// rimossi prima della riga, che ne conserva i nomi.
				EntryFileCleaner::delete_files_for_entry( $entry );

				if ( $repository->delete( (int) $entry->id ) ) {
					++$removed;
				}

				continue;
			}

			if ( $repository->update_entry_data( (int) $entry->id, self::anonymize_email_values( $entry_data, $email_address ) ) ) {
				++$anonymized;
			}
		}

		$done = $batch['scanned'] < self::PAGE_SIZE;

		if ( $done ) {
			delete_transient( $cursor_key );
		} else {
			set_transient( $cursor_key, $batch['last_id'], HOUR_IN_SECONDS );
		}

		$messages = array();

		if ( $anonymized > 0 ) {
			$messages[] = sprintf(
				/* translators: %d: number of entries. */
				_n(
					'%d form entry belongs to another person: only the values matching this email address were anonymized.',
					'%d form entries belong to other people: only the values matching this email address were anonymized.',
					$anonymized,
					'logicoo-form'
				),
				$anonymized
			);
		}

		return array(
			'items_removed'  => $removed > 0 || $anonymized > 0,
			'items_retained' => $anonymized > 0,
			'messages'       => $messages,
			'done'           => $done,
		);
	}

	/**
	 * Campo email che identifica l'interessato di una risposta (D-10):
	 * l'impostazione del form, o il primo campo Email di qualunque pagina.
	 *
	 * @param int $form_id ID del formulario.
	 * @return string Id del campo, vuoto se il form non ne ha.
	 */
	private static function owner_email_field( int $form_id ): string {
		/** @var FormSettingsRepository $form_settings */
		$form_settings = Plugin::instance()->container()->get( 'form.settings_repository' );
		$chosen        = (string) $form_settings->get( $form_id, 'privacy_email_field' );

		if ( '' !== $chosen ) {
			return $chosen;
		}

		foreach ( ( new FormRepository() )->get_resolved_structure( $form_id )->pages() as $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				if ( 'email' === ( $field['type'] ?? '' ) && '' !== (string) ( $field['id'] ?? '' ) ) {
					return (string) $field['id'];
				}
			}
		}

		return '';
	}

	/**
	 * @param object               $entry         Riga della risposta.
	 * @param array<string, mixed> $entry_data    Dati decodificati.
	 * @param string               $email_address Indirizzo richiesto.
	 * @param int                  $user_id       Utente WordPress con quell'indirizzo, `0` se nessuno.
	 * @param string               $owner_field   Campo email dell'interessato (vuoto se nessuno).
	 * @return bool Se la risposta appartiene al richiedente.
	 */
	private static function belongs_to( object $entry, array $entry_data, string $email_address, int $user_id, string $owner_field ): bool {
		if ( $user_id > 0 && (int) ( $entry->user_id ?? 0 ) === $user_id ) {
			return true;
		}

		if ( '' === $owner_field || ! isset( $entry_data[ $owner_field ] ) || ! is_scalar( $entry_data[ $owner_field ] ) ) {
			return false;
		}

		return 0 === strcasecmp( trim( (string) $entry_data[ $owner_field ] ), $email_address );
	}

	/**
	 * Sostituisce ogni valore uguale all'indirizzo richiesto (a qualunque livello) con il
	 * segnaposto di WordPress per un'email anonimizzata.
	 *
	 * @param array<mixed> $data          Dati (o sotto-dati) della risposta.
	 * @param string       $email_address Indirizzo richiesto.
	 * @return array<mixed>
	 */
	public static function anonymize_email_values( array $data, string $email_address ): array {
		foreach ( $data as $key => $value ) {
			if ( EntryDataKeys::REFERENCE === $key ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$data[ $key ] = self::anonymize_email_values( $value, $email_address );
			} elseif ( is_scalar( $value ) && 0 === strcasecmp( trim( (string) $value ), $email_address ) ) {
				$data[ $key ] = wp_privacy_anonymize_data( 'email', (string) $value );
			}
		}

		return $data;
	}

	/**
	 * Esportatore delle bozze di "Salva e continua" (SV-XXX): una voce per ogni bozza ancora
	 * presente il cui indirizzo di ripresa, o un valore parziale, coincide con l'email richiesta.
	 *
	 * @param string $email_address Indirizzo email oggetto della richiesta.
	 * @param int    $page          Numero di pagina (non usato: esportazione in un'unica passata).
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export_drafts( string $email_address, int $page = 1 ): array {
		unset( $page );

		$forms      = new FormRepository();
		$field_meta = array();
		$data       = array();

		foreach ( self::find_matching_drafts( $email_address ) as $draft ) {
			$form_id = (int) $draft->form_id;

			if ( ! isset( $field_meta[ $form_id ] ) ) {
				$field_meta[ $form_id ] = EntryDataFormatter::build_field_meta_map( $form_id, $forms );
			}

			$draft_data = json_decode( (string) $draft->entry_data, true );
			$draft_data = \LogicooForm\SaveContinue\DraftLocale::split( is_array( $draft_data ) ? $draft_data : array() )['values'];

			$form_title = get_the_title( $form_id );
			/* translators: %d: form ID. */
			$form_label = '' !== $form_title ? $form_title : sprintf( __( 'Form #%d', 'logicoo-form' ), $form_id );

			$export_fields = array(
				array(
					'name'  => __( 'Form', 'logicoo-form' ),
					'value' => $form_label,
				),
				array(
					'name'  => __( 'Resume email address', 'logicoo-form' ),
					'value' => (string) $draft->email,
				),
				array(
					'name'  => __( 'Date', 'logicoo-form' ),
					'value' => (string) $draft->created_at,
				),
				array(
					'name'  => __( 'Expires', 'logicoo-form' ),
					'value' => (string) $draft->expires_at,
				),
			);

			foreach ( EntryDataFormatter::build_detail_rows( $draft_data, $field_meta[ $form_id ] ) as $row ) {
				$export_fields[] = array(
					'name'  => '' !== $row['label'] ? $row['label'] : $row['id'],
					'value' => $row['value'],
				);
			}

			$data[] = array(
				'group_id'          => self::ID_DRAFTS,
				'group_label'       => __( 'Saved drafts', 'logicoo-form' ),
				'group_description' => __( 'Partially completed forms saved with "Save and Continue" for this email address.', 'logicoo-form' ),
				'item_id'           => self::ID_DRAFTS . '-' . (int) $draft->id,
				'data'              => $export_fields,
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Cancellatore delle bozze di "Salva e continua": elimina ogni bozza che corrisponde all'email richiesta.
	 *
	 * @param string $email_address Indirizzo email oggetto della richiesta.
	 * @param int    $page          Numero di pagina (non usato: cancellazione in un'unica passata).
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase_drafts( string $email_address, int $page = 1 ): array {
		unset( $page );

		$repository = new SaveContinueRepository();
		$removed    = 0;

		foreach ( self::find_matching_drafts( $email_address ) as $draft ) {
			$draft_data = json_decode( (string) $draft->entry_data, true );
			EntryFiles::delete( is_array( $draft_data ) ? $draft_data : array() );

			if ( $repository->delete( (int) $draft->id ) ) {
				++$removed;
			}
		}

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Bozze il cui indirizzo di ripresa coincide (case-insensitive) con l'email richiesta, o che
	 * contengono l'indirizzo in uno dei valori parziali salvati.
	 *
	 * @param string $email_address Indirizzo email da cercare.
	 * @return object[]
	 */
	private static function find_matching_drafts( string $email_address ): array {
		$email_address = trim( $email_address );

		if ( '' === $email_address ) {
			return array();
		}

		$matches = array();

		foreach ( ( new SaveContinueRepository() )->find_candidates_by_email( $email_address ) as $draft ) {
			if ( 0 === strcasecmp( trim( (string) $draft->email ), $email_address ) ) {
				$matches[] = $draft;
				continue;
			}

			$draft_data = json_decode( (string) $draft->entry_data, true );

			if ( is_array( $draft_data ) && self::contains_email( $draft_data, $email_address ) ) {
				$matches[] = $draft;
			}
		}

		return $matches;
	}

	/**
	 * Esamina un lotto di `PAGE_SIZE` candidate (prefiltro SQL) e tiene le
	 * risposte (di qualunque formulario) che contengono
	 * l'indirizzo email richiesto in almeno uno dei valori salvati —
	 * confronto esatto, case-insensitive, su ogni valore stringa annidato
	 * (inclusi i sotto-campi `text2col` e i metadati dei file caricati) — **o**
	 * che sono state inviate dall'utente WordPress registrato con quell'indirizzo
	 * (`user_id`, LI-004, popolato solo se una regola "per account" era attiva
	 * al momento dell'invio — docs/ARCHITECTURE.md §14.9): un utente può avere
	 * entry a lui riconducibili senza aver mai scritto la propria email in un
	 * campo del form.
	 *
	 * @param string $email_address Indirizzo email da cercare.
	 * @param int    $after_id      Solo candidate con id maggiore (cursore del cancellatore).
	 * @param int    $offset        Candidate da saltare (pagine dell'esportatore).
	 * @return array{matches: object[], scanned: int, last_id: int}
	 */
	private static function find_matching_entries( string $email_address, int $after_id, int $offset ): array {
		$email_address = trim( $email_address );
		$result        = array(
			'matches' => array(),
			'scanned' => 0,
			'last_id' => $after_id,
		);

		if ( '' === $email_address ) {
			return $result;
		}

		$user    = get_user_by( 'email', $email_address );
		$user_id = $user instanceof \WP_User ? $user->ID : 0;

		$candidates        = ( new EntryRepository() )->find_privacy_candidates( $email_address, $user_id, $after_id, self::PAGE_SIZE, $offset );
		$result['scanned'] = count( $candidates );
		$matches           = array();

		foreach ( $candidates as $entry ) {
			$result['last_id'] = max( $result['last_id'], (int) $entry->id );

			if ( $user_id > 0 && (int) $entry->user_id === $user_id ) {
				$matches[] = $entry;
				continue;
			}

			$entry_data = json_decode( (string) $entry->entry_data, true );

			if ( is_array( $entry_data ) && self::contains_email( $entry_data, $email_address ) ) {
				$matches[] = $entry;
			}
		}

		$result['matches'] = $matches;

		return $result;
	}

	/**
	 * Cerca ricorsivamente un valore stringa uguale (case-insensitive)
	 * all'indirizzo email richiesto tra i valori annidati di una risposta.
	 * Nessuna dipendenza da funzioni WordPress (a differenza del resto della
	 * classe): reso `public` per essere testabile da solo, stesso principio
	 * già applicato a `Submission\SafeRedirect::is_same_host()` e
	 * `Sanitization\IpSanitizer::is_valid()`.
	 *
	 * @param mixed  $value         Valore (o sotto-valore) da analizzare.
	 * @param string $email_address Indirizzo email da cercare.
	 * @return bool
	 */
	public static function contains_email( $value, string $email_address ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::contains_email( $item, $email_address ) ) {
					return true;
				}
			}

			return false;
		}

		return is_scalar( $value ) && 0 === strcasecmp( trim( (string) $value ), $email_address );
	}

	/**
	 * Suggerisce il contenuto per la pagina "Privacy" del sito (Impostazioni →
	 * Privacy → "Guida ai criteri di riservatezza"), come raccomandato dalle
	 * linee guida WordPress.org per i plugin che raccolgono dati personali.
	 * Coerente con REQ-T-07 ("documentazione chiara di cosa viene raccolto,
	 * dove, e per quanto tempo"): qui il riferimento è per i visitatori del
	 * sito, mentre `docs/SECURITY.md` copre lo stesso elenco per
	 * sviluppatori/revisori.
	 *
	 * @return void
	 */
	public static function register_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = '<p class="privacy-policy-tutorial">' . esc_html__( 'Logicoo Form collects and stores entries submitted through the forms published on this site: the values entered in each form, the sender\'s IP address (unless disabled in the plugin settings), and the submission date. This data remains in the database until manually deleted by an administrator or until the plugin is uninstalled (unless the data retention option has been explicitly enabled).', 'logicoo-form' ) . '</p>';

		$paragraphs = array(
			__( 'Together with the values entered, each entry stores the browser user agent (like the IP address, it is not stored when IP anonymization is enabled in the plugin settings) and, only for forms with a per-account submission limit, the ID of the logged-in user.', 'logicoo-form' ),
			__( 'Files uploaded by visitors, signatures and generated PDF documents are stored in a protected folder of the site and are deleted together with the entry they belong to.', 'logicoo-form' ),
			__( 'Forms that use a per-session submission limit set a cookie named "logicoo_form_session": a random identifier with no personal data, valid for one year. Other forms set no cookie.', 'logicoo-form' ),
			__( 'Save and Continue: when a visitor saves a draft, the email address they provide and the answers entered so far are stored, and a resume link is sent to that address. A draft is deleted when the form is submitted from the resume link, or automatically when the link expires (30 days by default, configurable in the plugin settings).', 'logicoo-form' ),
			__( 'When a form is submitted without JavaScript and cannot be accepted, the answers entered are kept on the site for at most 15 minutes, so that the form can be shown again already filled in, and are deleted as soon as it is shown.', 'logicoo-form' ),
			__( 'reCAPTCHA: if enabled on a form, the browser of the visitor loads Google reCAPTCHA, and the verification token and, unless IP anonymization is enabled in the plugin settings, the IP address of the visitor are sent to Google (see the Google privacy policy).', 'logicoo-form' ),
			__( 'Notification emails that contain the submitted data are sent to the recipients configured for each form.', 'logicoo-form' ),
			__( 'If the Autoclean option is enabled, entries older than the configured number of days are deleted automatically. Entries and drafts can also be exported or erased with the WordPress personal data tools.', 'logicoo-form' ),
			__( 'Erasing personal data deletes an entry only when the email address is in the field that identifies the person the entry belongs to (chosen for each form, by default the first Email field) or when the entry was sent by that registered user. In entries of other people that mention the address, only the address itself is anonymized. In forms with several Email fields, only the chosen field counts.', 'logicoo-form' ),
		);

		foreach ( $paragraphs as $paragraph ) {
			$content .= '<p>' . esc_html( $paragraph ) . '</p>';
		}

		wp_add_privacy_policy_content( __( 'Logicoo Form', 'logicoo-form' ), wp_kses_post( $content ) );
	}
}
