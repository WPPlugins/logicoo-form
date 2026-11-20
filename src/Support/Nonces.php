<?php
/**
 * Nomi delle azioni nonce usate dal plugin.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fonte unica di verità per i nomi di azione nonce, sul modello di
 * `Capabilities` per le capability (vedi docs/ARCHITECTURE.md §5) — evita
 * che la stessa stringa d'azione sia scritta a mano sia dove il nonce viene
 * generato (`wp_nonce_field()`) sia dove viene verificato
 * (`check_admin_referer()`), con il rischio di disallineamento silenzioso.
 * Ogni nuova azione protetta aggiunge qui la propria costante o il proprio
 * metodo (mappa nonce/capability in `docs/ARCHITECTURE.md` §5).
 */
final class Nonces {

	/**
	 * Azione nonce per il salvataggio delle impostazioni globali.
	 *
	 * @var string
	 */
	public const SETTINGS_SAVE = 'logicoo_form_settings_save';

	/**
	 * Creazione rapida di una categoria dal riquadro "Category" (FC-003, docs/ARCHITECTURE.md §54.2).
	 *
	 * @var string
	 */
	public const FORM_CATEGORY_ADD = 'logicoo_form_add_category';

	/**
	 * Salvataggio della categoria di un form, per post (stesso principio di `form_settings_save()`).
	 *
	 * @param int $form_id ID del post formulario.
	 * @return string
	 */
	public static function form_category_save( int $form_id ): string {
		return 'logicoo_form_save_category_' . $form_id;
	}

	/**
	 * Azione nonce per il salvataggio della struttura di un formulario dal
	 * builder — parametrizzata per post: un nonce generato per il
	 * formulario A non deve poter salvare il formulario B.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return string
	 */
	public static function form_save( int $form_id ): string {
		return 'logicoo_form_save_form_' . $form_id;
	}

	/**
	 * Azione nonce per il salvataggio della meta box "Configurazione
	 * formulario" — parametrizzata per post, stesso principio di
	 * `form_save()`/`notifications_save()`.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return string
	 */
	public static function form_settings_save( int $form_id ): string {
		return 'logicoo_form_save_settings_' . $form_id;
	}

	/**
	 * Azione nonce per il salvataggio della lista di notifiche email di un
	 * formulario dal meta box "Notifiche Email" — parametrizzata per post,
	 * stesso principio di `form_save()` (un nonce generato per il formulario A
	 * non deve poter salvare le notifiche del formulario B).
	 *
	 * @param int $form_id ID del post formulario.
	 * @return string
	 */
	public static function notifications_save( int $form_id ): string {
		return 'logicoo_form_save_notifications_' . $form_id;
	}

	/**
	 * Azione nonce per il salvataggio delle regole di limite di invio di un
	 * formulario dal meta box "Limiti di invio" (LI-009, docs/ARCHITECTURE.md
	 * §14.8) — parametrizzata per post, stesso principio di
	 * `notifications_save()`.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return string
	 */
	public static function limits_save( int $form_id ): string {
		return 'logicoo_form_save_limits_' . $form_id;
	}

	/**
	 * Azione nonce per la submission pubblica di un formulario —
	 * parametrizzata per formulario: condivisa da entrambi gli adattatori di trasporto
	 * (`Submission\AjaxSubmissionHandler`/`Submission\ClassicSubmissionHandler`),
	 * verificata in un solo punto (`Submission\SubmissionController::process()`).
	 *
	 * @param int $form_id ID del post formulario.
	 * @return string
	 */
	public static function submission( int $form_id ): string {
		return 'logicoo_form_submit_' . $form_id;
	}

	/**
	 * Azione nonce per l'eliminazione di una singola risposta dalla
	 * schermata "Risposte ricevute" — parametrizzata per entry,
	 * stesso principio di `form_save()`: un nonce generato per eliminare la
	 * risposta A non deve, nemmeno in teoria, poter eliminare la risposta B.
	 *
	 * @param int $entry_id ID della risposta.
	 * @return string
	 */
	public static function entry_delete( int $entry_id ): string {
		return 'logicoo_form_delete_entry_' . $entry_id;
	}

	/**
	 * Azione nonce per l'eliminazione bulk di più risposte — unica,
	 * non parametrizzata: l'insieme di id da eliminare arriva nel corpo della
	 * richiesta POST stessa, non da un singolo id nell'azione nonce.
	 *
	 * @var string
	 */
	public const ENTRIES_BULK_DELETE = 'logicoo_form_entries_bulk_delete';

	/**
	 * Azione nonce per l'export CSV delle risposte — unica, non
	 * parametrizzata: l'export non agisce su una singola risorsa (rispetta
	 * il filtro per formulario eventualmente attivo, ma non è un'azione
	 * distruttiva legata a un id specifico come `entry_delete()`).
	 *
	 * @var string
	 */
	public const ENTRIES_EXPORT_CSV = 'logicoo_form_entries_export_csv';

	/**
	 * Azione nonce dell'aggiornamento in tempo reale della lista delle Risposte (ES-005, ES-012): sola lettura.
	 *
	 * @var string
	 */
	public const ENTRIES_LIST = 'logicoo_form_entries_list';

	/**
	 * Azione nonce dei cambi di stato dal dettaglio di una risposta (BK-032, AJAX).
	 *
	 * @var string
	 */
	public const ENTRY_STATUS = 'logicoo_form_entry_status';

	/**
	 * Azione nonce per l'export JSON di un singolo formulario —
	 * parametrizzata per formulario, stesso principio di `form_save()`.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return string
	 */
	public static function form_export( int $form_id ): string {
		return 'logicoo_form_export_form_' . $form_id;
	}

	/**
	 * Azione nonce per l'importazione di un formulario — unica, non
	 * parametrizzata: l'import crea sempre un **nuovo** formulario (mai
	 * sovrascrive una risorsa esistente), quindi non c'è un id a cui legare
	 * il nonce.
	 *
	 * @var string
	 */
	public const IMPORT_FORM = 'logicoo_form_import_form';

	/**
	 * Azione del nonce di "nuovo form da un modello" (QC-013, `Admin\FormTemplates`).
	 *
	 * @var string
	 */
	public const FORM_TEMPLATE = 'logicoo_form_form_template';

	/**
	 * Azione nonce per il download di un allegato protetto (allegato, firma
	 * digitale o PDF generato) di una risposta dalla schermata "Risposte ricevute"
	 * (SG-006/PD-006, docs/ARCHITECTURE.md §17.7) — parametrizzata per
	 * entry, stesso principio di `entry_delete()`: un nonce generato per
	 * scaricare gli allegati della risposta A non deve poter scaricare
	 * quelli della risposta B. Un solo nonce copre tutti i file della stessa
	 * entry (non parametrizzato anche per `kind`/campo): sono
	 * entrambi dati della stessa risorsa, stesso livello di sensibilità.
	 *
	 * @param int $entry_id ID della risposta.
	 * @return string
	 */
	public static function download_attachment( int $entry_id ): string {
		return 'logicoo_form_download_attachment_' . $entry_id;
	}

	/**
	 * Azione nonce per il salvataggio di una bozza (SV-XXX, "Salva e
	 * Continua", `SaveContinue\SaveProgressHandler`) — parametrizzata per
	 * formulario, stesso principio di `submission()`: un nonce generato per
	 * salvare i progressi del formulario A non deve poter salvare quelli del
	 * formulario B. Nonce di breve durata come `submission()`: copre solo
	 * l'azione di salvataggio stessa, mai il link di ripresa successivo, che
	 * non può usare un nonce WordPress per costruzione (pensato per una
	 * ripresa a giorni/settimane di distanza — vedi `docs/ARCHITECTURE.md`
	 * §19.3/§19.4).
	 *
	 * @param int $form_id ID del post formulario.
	 * @return string
	 */
	public static function save_progress( int $form_id ): string {
		return 'logicoo_form_save_progress_' . $form_id;
	}
}
