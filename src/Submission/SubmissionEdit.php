<?php
/**
 * Modifica di una risposta da un invio del form (UR-C7, `docs/SPECIFICATION.md` §57, `docs/ARCHITECTURE.md` §57.7).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Logging\Logger;
use LogicooForm\Support\EntryDataKeys;

/**
 * Un addon indica la risposta da aggiornare con il filtro `logicoo_form_submission_edit_entry` e fa da sé i controlli
 * di accesso. Qui si verifica solo che la risposta esista, sia dello stesso form e che il form salvi le risposte.
 */
final class SubmissionEdit {

	/**
	 * Fonte di `logicoo_form_entry_updated` per una modifica fatta con un invio.
	 */
	public const SOURCE = 'submission-edit';

	/**
	 * Risposta della stampa per la modifica in corso, per form (UR-C8).
	 *
	 * @var array<int, int>
	 */
	private static $render_entries = array();

	/**
	 * Risposta da aggiornare con questo invio.
	 *
	 * @param int               $form_id         Id del form.
	 * @param SubmissionRequest $request         Richiesta d'invio.
	 * @param bool              $disable_storage Se il form non salva le risposte.
	 * @return array{entry_id: int, stored: array<string, mixed>, reference: string}|false|null `null` = invio normale;
	 *                                                                                        `false` = invio da fermare.
	 */
	public static function target( int $form_id, SubmissionRequest $request, bool $disable_storage ) {
		/**
		 * Risposta esistente dello stesso form che questo invio deve aggiornare invece di crearne una nuova (UR-C7).
		 * Il core non controlla chi può modificare: lo fa l'addon.
		 *
		 * @since 1.9.0
		 *
		 * @param int               $entry_id Id della risposta, 0 per un invio normale.
		 * @param int               $form_id  Id del form.
		 * @param SubmissionRequest $request  Richiesta d'invio.
		 */
		$entry_id = (int) apply_filters( 'logicoo_form_submission_edit_entry', 0, $form_id, $request );

		if ( $entry_id <= 0 ) {
			return null;
		}

		$row = ( new EntryRepository() )->find( $entry_id );

		if ( $disable_storage || null === $row || (int) $row->form_id !== $form_id ) {
			Logger::warning( sprintf( 'An add-on asked to update entry #%1$d with a submission of form #%2$d, but the entry does not belong to that form or the form does not store entries; the submission was refused.', $entry_id, $form_id ) );

			return false;
		}

		$stored = json_decode( (string) $row->entry_data, true );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'entry_id'  => $entry_id,
			'stored'    => $stored,
			'reference' => (string) ( $stored[ EntryDataKeys::REFERENCE ] ?? '' ),
		);
	}

	/**
	 * Dati salvati della risposta da mostrare in una stampa del form per la modifica, `null` per una stampa normale (anche
	 * se la risposta indicata non va bene: l'invio la rifiuterà comunque).
	 *
	 * @param int $form_id Id del form.
	 * @return array<string, mixed>|null
	 */
	public static function render_target( int $form_id ): ?array {
		unset( self::$render_entries[ $form_id ] );

		/**
		 * Risposta esistente dello stesso form da mostrare per la modifica in questa stampa del form (UR-C7): campi
		 * precompilati con i valori salvati e File e Firma già salvati non obbligatori. Il core non controlla chi può
		 * vederla: lo fa l'addon (lo stesso che indica la risposta con `logicoo_form_submission_edit_entry`).
		 *
		 * @since 1.9.0
		 *
		 * @param int $entry_id Id della risposta, 0 per una stampa normale.
		 * @param int $form_id  Id del form.
		 */
		$entry_id = (int) apply_filters( 'logicoo_form_render_edit_entry', 0, $form_id );

		if ( $entry_id <= 0 ) {
			return null;
		}

		$row      = ( new EntryRepository() )->find( $entry_id );
		$settings = new \LogicooForm\Form\FormSettingsRepository();

		if ( null === $row || (int) $row->form_id !== $form_id || '1' === (string) $settings->get( $form_id, 'disable_storage' ) ) {
			return null;
		}

		$stored = json_decode( (string) $row->entry_data, true );

		self::$render_entries[ $form_id ] = $entry_id;
		self::keep_out_of_cache();

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * SA190-1 — una stampa precompilata con i dati di una risposta non va nella cache delle pagine: costante letta dai
	 * plugin di cache e, se le intestazioni non sono ancora partite, le intestazioni `nocache` di WordPress.
	 *
	 * @return void
	 */
	private static function keep_out_of_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- costante standard dei plugin di cache.
		}

		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * UR-C8 — valori con cui precompilare la stampa per la modifica, dopo `render_target()`: un addon può sostituirli
	 * (per esempio con i valori attuali dell'oggetto creato dalla risposta). I File e le Firme e le note di
	 * `prepare_pages()` restano quelli della risposta: `FormRenderer::edited_value()` non li prende mai da qui.
	 *
	 * @param array<string, mixed> $stored  Dati salvati della risposta.
	 * @param int                  $form_id Id del form.
	 * @return array<string, mixed>
	 */
	public static function render_values( array $stored, int $form_id ): array {
		$entry_id = (int) ( self::$render_entries[ $form_id ] ?? 0 );

		if ( $entry_id <= 0 ) {
			return $stored;
		}

		/**
		 * Valori con cui precompilare il form nella stampa per la modifica di una risposta (UR-C8). Ogni valore passa
		 * dagli stessi controlli della precompilazione; File e Firme restano quelli salvati. Nulla si salva.
		 *
		 * @since 1.9.0
		 *
		 * @param array<string, mixed> $values   Dati salvati della risposta (id del campo => valore, righe dei gruppi).
		 * @param int                  $entry_id Id della risposta.
		 * @param int                  $form_id  Id del form.
		 */
		$values = apply_filters( 'logicoo_form_render_edit_values', $stored, $entry_id, $form_id );

		return is_array( $values ) ? $values : $stored;
	}

	/**
	 * Pagine per la stampa di una modifica: File e Firma di primo livello con un valore salvato non sono obbligatori e
	 * la loro descrizione dice cosa c'è già e come sostituirlo.
	 *
	 * @param array<int, array<string, mixed>> $pages  Pagine attive.
	 * @param array<string, mixed>             $stored Dati salvati.
	 * @return array<int, array<string, mixed>>
	 */
	public static function prepare_pages( array $pages, array $stored ): array {
		foreach ( $pages as $page_index => $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field_index => $field ) {
				$field_id = (string) ( $field['id'] ?? '' );
				$type     = (string) ( $field['type'] ?? '' );

				if ( ! in_array( $type, array( 'file', 'signature' ), true ) || empty( $stored[ $field_id ] ) ) {
					continue;
				}

				$note        = self::kept_note( $type, $stored[ $field_id ] );
				$description = trim( (string) ( $field['description'] ?? '' ) );

				$pages[ $page_index ]['fields'][ $field_index ]['required']    = false;
				$pages[ $page_index ]['fields'][ $field_index ]['description'] = esc_html( $note ) . ( '' !== $description ? "\n" . $description : '' );
			}
		}

		return $pages;
	}

	/**
	 * @param string $type  `file` o `signature`.
	 * @param mixed  $value Valore salvato.
	 * @return string Testo semplice.
	 */
	private static function kept_note( string $type, $value ): string {
		if ( 'signature' === $type ) {
			return __( 'A signature is already saved. Sign again only to replace it.', 'logicoo-form' );
		}

		$names = array();

		foreach ( is_array( $value ) ? $value : array() as $file ) {
			if ( is_array( $file ) && '' !== (string) ( $file['name'] ?? '' ) ) {
				$names[] = (string) $file['name'];
			}
		}

		/* translators: %s: names of the files already saved, separated by commas. */
		return sprintf( _n( 'Current file: %s. Choose a file only to replace it.', 'Current files: %s. Choose files only to replace them.', max( 1, count( $names ) ), 'logicoo-form' ), implode( ', ', $names ) );
	}

	/**
	 * Campi File e Firma di primo livello che conservano i file salvati: visibili, con un valore salvato e nessun file
	 * nuovo. I figli dei gruppi no (le righe cambiano posizione).
	 *
	 * @param array<string, array<string, mixed>> $visible_fields Campi visibili.
	 * @param array<string, mixed>                $stored         Dati salvati.
	 * @param array<string, mixed>                $submitted      Valori inviati.
	 * @param SubmissionRequest                   $request        Richiesta d'invio.
	 * @return string[]
	 */
	public static function kept_ids( array $visible_fields, array $stored, array $submitted, SubmissionRequest $request ): array {
		$kept = array();

		foreach ( $visible_fields as $field_id => $field ) {
			$field_id = (string) $field_id;
			$type     = (string) ( $field['type'] ?? '' );

			if ( isset( $field[ RepeaterExpander::PARENT ] ) || ! in_array( $type, array( 'file', 'signature' ), true ) || empty( $stored[ $field_id ] ) ) {
				continue;
			}

			if ( 'signature' === $type ? self::is_empty_signature( $submitted[ $field_id ] ?? '' ) : ! self::has_new_file( $field, $request ) ) {
				$kept[] = $field_id;
			}
		}

		return $kept;
	}

	/**
	 * @param array<string, mixed> $field   Campo File.
	 * @param SubmissionRequest    $request Richiesta.
	 * @return bool Se l'invio porta almeno un file per il campo.
	 */
	private static function has_new_file( array $field, SubmissionRequest $request ): bool {
		foreach ( (array) ( $request->files_for_field( $field )['error'] ?? array() ) as $error ) {
			if ( UPLOAD_ERR_NO_FILE !== (int) $error ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param mixed $value Valore inviato della firma.
	 * @return bool
	 */
	private static function is_empty_signature( $value ): bool {
		return ! is_string( $value ) || '' === trim( $value );
	}
}
