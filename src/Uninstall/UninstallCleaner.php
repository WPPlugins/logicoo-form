<?php
/**
 * Pulizia dei dati alla disinstallazione del plugin.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Uninstall;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntrySearchTable;
use LogicooForm\Database\PlacesTables;
use LogicooForm\Entries\SearchIndexer;
use LogicooForm\PostType\FormCategoryTaxonomy;
use LogicooForm\Limits\OptionCumulativeTotalStore;
use LogicooForm\Activation\SchemaVersion;
use LogicooForm\Autoclean\AutocleanScheduler;
use LogicooForm\SaveContinue\SaveContinueScheduler;
use LogicooForm\Privacy\PrivacyIntegration;
use LogicooForm\Database\EntriesTable;
use LogicooForm\Database\Migrations\Migration_1_5_0;
use LogicooForm\Database\EntryMetaTable;
use LogicooForm\Database\JobLogTable;
use LogicooForm\Database\JobsTable;
use LogicooForm\Jobs\JobRunner;
use LogicooForm\Security\SecretStore;
use LogicooForm\Database\SavedProgressTable;
use LogicooForm\Database\ViewsTable;
use LogicooForm\Form\FormDeletionCleaner;
use LogicooForm\Logging\ErrorLog;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Settings\SettingsSchema;
use LogicooForm\Storage\ProtectedFileStorage;
use LogicooForm\Submission\SubmissionController;

/**
 * Chiamata da `uninstall.php`. Rimuove tabelle custom, option, transient,
 * formulari (in ogni stato) e la cartella `logicoo-form-private/`
 * (allegati, firme e PDF, `Storage\ProtectedFileStorage`, PD-010), in
 * ogni sito di una rete (docs/SPECIFICATION.md REQ-T-03, M-16).
 *
 * Rispetta l'impostazione di conservazione dei dati
 * (`SettingsSchema::PRESERVE_DATA_ON_UNINSTALL_KEY`, default: non
 * conservare) di ciascun sito, esposta in `Admin\Pages\SettingsPage`: la
 * stessa scelta vale anche per i file.
 */
final class UninstallCleaner {

	/**
	 * Esegue la pulizia, salvo che l'amministratore abbia richiesto
	 * esplicitamente di conservare i dati.
	 *
	 * @return void
	 */
	public static function clean(): void {
		if ( ! is_multisite() ) {
			self::clean_current_site();

			return;
		}

		// M-16 — in una rete ogni sito ha tabelle, option, form e cartella privata propri, e la
		// propria impostazione "conserva i dati".
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );

			try {
				self::clean_current_site();
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Pulizia del sito corrente, salvo che il suo amministratore abbia chiesto di conservare i dati.
	 *
	 * @return void
	 */
	private static function clean_current_site(): void {
		if ( self::should_preserve_data() ) {
			return;
		}

		self::drop_entries_table();
		self::drop_views_table();
		self::drop_saved_progress_table();
		self::drop_entry_meta_table();
		self::drop_entry_search_table();
		PlacesTables::drop();
		self::drop_jobs_tables();
		self::delete_all_forms();
		\LogicooForm\I18n\StringRegistry::unregister_global();
		self::delete_form_categories();
		self::delete_options();
		self::delete_rate_limit_transients();
		// La disattivazione di rete rimuove gli eventi solo dal sito principale.
		wp_clear_scheduled_hook( AutocleanScheduler::HOOK );
		wp_clear_scheduled_hook( SaveContinueScheduler::HOOK );
		wp_clear_scheduled_hook( JobRunner::HOOK );
		wp_clear_scheduled_hook( SearchIndexer::HOOK );
		wp_clear_scheduled_hook( \LogicooForm\Places\Recount::HOOK );
		wp_clear_scheduled_hook( \LogicooForm\I18n\StringRegistry::CRON_HOOK );
		ProtectedFileStorage::remove_directory();
	}

	/**
	 * Indica se l'amministratore ha richiesto di conservare i dati alla disinstallazione.
	 *
	 * @return bool
	 */
	public static function should_preserve_data(): bool {
		return '1' === get_option( SettingsSchema::PRESERVE_DATA_ON_UNINSTALL_KEY, '0' );
	}

	/**
	 * Rimuove la tabella custom delle risposte.
	 *
	 * @return void
	 */
	private static function drop_entries_table(): void {
		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- nessun valore utente, solo il nome tabella (costante interna) interpolato; DROP TABLE non è comunque parametrizzabile con $wpdb->prepare().
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );

		// M-02 — copia di sicurezza delle date originali (`Migration_1_5_0`).
		$backup = esc_sql( Migration_1_5_0::backup_table_name() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- nessun valore utente, solo il nome tabella (costante interna) interpolato.
		$wpdb->query( "DROP TABLE IF EXISTS `{$backup}`" );
	}

	/**
	 * Rimuove la tabella custom delle viste aggregate (ST-002), mirror
	 * esatto di `drop_entries_table()`.
	 *
	 * @return void
	 */
	private static function drop_views_table(): void {
		global $wpdb;

		$table = ViewsTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- nessun valore utente, solo il nome tabella (costante interna) interpolato; DROP TABLE non è comunque parametrizzabile con $wpdb->prepare().
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}

	/**
	 * Tabella dei dati degli addon legati alle risposte (QC-014).
	 *
	 * @return void
	 */
	private static function drop_entry_meta_table(): void {
		global $wpdb;

		$table = EntryMetaTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- nessun valore utente, solo il nome tabella (costante interna) interpolato; DROP TABLE non è comunque parametrizzabile con $wpdb->prepare().
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}

	/**
	 * Tabelle della coda dei lavori degli addon (QC-015).
	 *
	 * @return void
	 */
	private static function drop_jobs_tables(): void {
		global $wpdb;

		$table = JobsTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- nessun valore utente, solo il nome tabella (costante interna) interpolato; DROP TABLE non è comunque parametrizzabile con $wpdb->prepare().
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );

		$table = JobLogTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- vedi sopra.
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}

	/**
	 * Rimuove la tabella custom delle bozze salvate (SV-XXX, Salva e
	 * Continua), mirror esatto di `drop_views_table()`.
	 *
	 * @return void
	 */
	private static function drop_saved_progress_table(): void {
		global $wpdb;

		$table = SavedProgressTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- nessun valore utente, solo il nome tabella (costante interna) interpolato; DROP TABLE non è comunque parametrizzabile con $wpdb->prepare().
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}

	/**
	 * Rimuove tutti i formulari (post + post meta associati) creati con il
	 * plugin. `wp_delete_post( $id, true )` forza l'eliminazione definitiva (bypassa
	 * il cestino) e rimuove automaticamente il post meta collegato, senza
	 * bisogno di una query diretta separata. Tutti gli stati registrati (M-16):
	 * `any` escluderebbe cestino e `auto-draft`.
	 *
	 * @return void
	 */
	private static function delete_all_forms(): void {
		// Tabelle e cartella privata sono già eliminate per intero: la pulizia per singolo form
		// (D-01), se il plugin è caricato, interrogherebbe tabelle che non esistono più.
		remove_action( 'before_delete_post', array( FormDeletionCleaner::class, 'on_before_delete_post' ), 10 );

		$form_ids = get_posts(
			array(
				'post_type'     => FormPostType::POST_TYPE,
				'post_status'   => array_keys( get_post_stati() ),
				'numberposts'   => -1,
				'fields'        => 'ids',
				'no_found_rows' => true,
			)
		);

		foreach ( $form_ids as $form_id ) {
			// ML-SEC-1 — testi del form tolti dal plugin di traduzione (pacchetto WPML, stringhe di Polylang): il gancio
			// `before_delete_post` che lo fa di solito è staccato qui sopra.
			\LogicooForm\I18n\StringRegistry::unregister( (int) $form_id );
			wp_delete_post( $form_id, true );
		}
	}

	/**
	 * Elimina la tabella dell'indice di ricerca (ES, docs/ARCHITECTURE.md §53.4).
	 *
	 * @return void
	 */
	private static function drop_entry_search_table(): void {
		global $wpdb;

		$table = EntrySearchTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- disinstallazione: elimina la tabella del plugin, nome interno.
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		SearchIndexer::reset_cache();
	}

	/**
	 * Elimina le categorie dei form (FC-011). Le relazioni sono già sparite con i form; la tassonomia si registra qui
	 * se il plugin non l'ha ancora fatto, perché `wp_delete_term()` la richiede.
	 *
	 * @return void
	 */
	private static function delete_form_categories(): void {
		if ( ! taxonomy_exists( FormCategoryTaxonomy::TAXONOMY ) ) {
			FormCategoryTaxonomy::register_taxonomy();
		}

		$term_ids = get_terms(
			array(
				'taxonomy'   => FormCategoryTaxonomy::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);

		foreach ( is_array( $term_ids ) ? $term_ids : array() as $term_id ) {
			wp_delete_term( (int) $term_id, FormCategoryTaxonomy::TAXONOMY );
		}
	}

	/**
	 * Rimuove tutte le option globali create dal plugin.
	 *
	 * @return void
	 */
	private static function delete_options(): void {
		foreach ( self::option_keys() as $option_key ) {
			delete_option( $option_key );
		}
	}

	/**
	 * Elenco delle option globali create dal plugin: la versione di schema
	 * DB (metadato tecnico interno, non un'impostazione utente) più tutte le
	 * chiavi dichiarate in `SettingsSchema`, lette da lì e non duplicate a
	 * mano (docs/ARCHITECTURE.md §4.5/§4.6/§4.18, principio 3). I post meta
	 * per formulario (`Form\FormMetaSchema`) non servono qui: li elimina
	 * `delete_all_forms()` insieme al post.
	 *
	 * @return string[]
	 */
	private static function option_keys(): array {
		return array_merge(
			array( SchemaVersion::option_name(), SchemaVersion::checked_option_name(), ErrorLog::OPTION_NAME, Migration_1_5_0::OPTION_NAME, JobRunner::CHANNELS_OPTION, JobRunner::PENDING_OPTION, SecretStore::OPTION_NAME, SearchIndexer::SIGNATURE_OPTION, \LogicooForm\I18n\StringRegistry::BACKEND_OPTION, \LogicooForm\I18n\StringRegistry::GLOBAL_OPTION, \LogicooForm\I18n\StringRegistry::GLOBAL_HASH_OPTION ),
			array_keys( SettingsSchema::all() )
		);
	}

	/**
	 * Rimuove gli eventuali transient del rate limiting (`Submission\RateLimiter`)
	 * ancora presenti. Sono opzioni a tutti gli effetti (`_transient_*`/
	 * `_transient_timeout_*` in `wp_options`, WordPress non usa un object cache
	 * persistente per default) che scadrebbero comunque da sole entro la
	 * finestra configurata, ma restare in attesa della scadenza naturale dopo
	 * la disinstallazione contraddirebbe REQ-T-03 ("tutte le option create dal
	 * plugin"). La chiave del transient è un hash non enumerabile
	 * (`sha256(ip . '_' . form_id)`), quindi la rimozione avviene per prefisso
	 * (`LIKE`) invece che per chiave esatta come `delete_options()`.
	 *
	 * @return void
	 */
	private static function delete_rate_limit_transients(): void {
		global $wpdb;

		// Contatori dei limiti di frequenza (invii riusciti `rl_`, rifiuti costosi `rlf_`, "Salva e continua" `scrl_`,
		// per IP e per email): transient con chiave dal prefisso noto, hash non enumerabile.
		$transient_likes = array(
			$wpdb->esc_like( 'logicoo_form_rl_' ) . '%',
			$wpdb->esc_like( 'logicoo_form_rlf_' ) . '%',
			$wpdb->esc_like( 'logicoo_form_scrl_' ) . '%',
			$wpdb->esc_like( PrivacyIntegration::CURSOR_TRANSIENT_PREFIX ) . '%',
			// P-01: una riga al giorno nel registro per un tipo di limite sconosciuto (`Limits\LimitEvaluator`).
			$wpdb->esc_like( 'logicoo_form_unknown_limit_' ) . '%',
			// B-04: una riga al giorno nel registro per un destinatario non valido (`NotificationMailer`).
			$wpdb->esc_like( 'logicoo_form_bad_recipient_' ) . '%',
			// M-17: esito di un invio senza JavaScript, 15 minuti al massimo (`ClassicOutcomeStore`).
			$wpdb->esc_like( 'logicoo_form_outcome_' ) . '%',
			// M-08: esito di un invio riuscito per chiave di idempotenza, un'ora (`IdempotencyStore`).
			$wpdb->esc_like( 'logicoo_form_idem_' ) . '%',
			// M-08: una riga al giorno nel registro per un database senza `GET_LOCK()` (`SubmissionController`).
			$wpdb->esc_like( 'logicoo_form_lock_unavailable' ) . '%',
			// UT-SEC-1: una riga all'ora nel registro per un form con un campo di un addon non attivo (`SubmissionController`).
			$wpdb->esc_like( SubmissionController::UNREGISTERED_LOG_TRANSIENT_PREFIX ) . '%',
			// ML-SEC-1: testi dei form cambiati da segnalare, per utente, un'ora (`I18n\StringRegistry`).
			$wpdb->esc_like( \LogicooForm\I18n\StringRegistry::CHANGED_TRANSIENT ) . '%',
		);

		foreach ( $transient_likes as $like ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella delle option è interpolato; i prefissi passano da segnaposto.
			$sql = $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE %s OR option_name LIKE %s", '_transient_' . $like, '_transient_timeout_' . $like );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql è già il risultato di $wpdb->prepare() sopra, non una stringa grezza.
			$wpdb->query( $sql );
		}

		// Totali già calcolati del limite cumulativo (option, non transient).
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- solo il nome tabella delle option è interpolato; il prefisso passa da segnaposto.
		$sql = $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE %s", $wpdb->esc_like( OptionCumulativeTotalStore::PREFIX ) . '%' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql è già il risultato di $wpdb->prepare() sopra, non una stringa grezza.
		$wpdb->query( $sql );
	}
}
