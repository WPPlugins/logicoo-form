<?php
/**
 * Registrazione dei testi dei form presso il plugin di traduzione.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Form\FormRepository;
use LogicooForm\PostType\FormPostType;

/**
 * ML-002, ML-010, ML-011 (docs/ARCHITECTURE.md §62.4). Ogni scrittura di un meta del form (`_logicoo_form_*`: builder,
 * impostazioni, notifiche, limiti, importazione, modelli, addon) segna il form; a fine richiesta si confronta l'impronta
 * dell'inventario con quella salvata e, se cambia, si registra. Mai durante la visita di una pagina (nessun meta
 * scritto). I form esistenti si registrano con un evento WP-Cron a blocchi quando il motore cambia, oppure con l'azione
 * di gruppo "Register translations" dell'elenco dei form. Senza plugin multilingue non si fa nulla.
 */
final class StringRegistry {

	/**
	 * Impronta dell'ultimo inventario registrato (con il motore).
	 */
	public const HASH_META = '_logicoo_form_i18n_hash';

	/**
	 * Inventario registrato (JSON), letto da Polylang.
	 */
	public const INDEX_META = '_logicoo_form_i18n_strings';

	/**
	 * Motore per cui i form sono stati registrati.
	 */
	public const BACKEND_OPTION = 'logicoo_form_i18n_backend';

	/**
	 * Evento WP-Cron della registrazione di tutti i form.
	 */
	public const CRON_HOOK = 'logicoo_form_i18n_sync_all';

	/**
	 * Azione di gruppo dell'elenco dei form.
	 */
	public const BULK_ACTION = 'logicoo_form_register_translations';

	/**
	 * Parametro dell'avviso dopo l'azione di gruppo.
	 */
	public const NOTICE_ARG = 'logicoo_form_registered';

	/**
	 * Transient per utente dei testi cambiati (avviso di Polylang), con il suffisso dell'id dell'utente.
	 */
	public const CHANGED_TRANSIENT = 'logicoo_form_i18n_changed_';

	/**
	 * Form per esecuzione dell'evento.
	 */
	private const BATCH = 50;

	/**
	 * ML-009 — inventario dei testi generali degli addon (JSON) e la sua impronta.
	 */
	public const GLOBAL_OPTION = 'logicoo_form_i18n_global_strings';

	/**
	 * Impronta dei testi generali registrati.
	 */
	public const GLOBAL_HASH_OPTION = 'logicoo_form_i18n_global_hash';

	/**
	 * Id del gruppo dei testi generali per i motori (nessun form ha id 0).
	 */
	public const GLOBAL_ID = 0;

	/**
	 * Form da registrare a fine richiesta.
	 *
	 * @var array<int, true>
	 */
	private static $dirty = array();

	/**
	 * La registrazione è in corso: le scritture dei propri meta non segnano il form.
	 *
	 * @var bool
	 */
	private static $writing = false;

	/**
	 * Agganci.
	 *
	 * @return void
	 */
	public static function register(): void {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'on_meta_change' ), 10, 3 );
		}

		add_action( 'shutdown', array( self::class, 'flush' ) );
		add_action( self::CRON_HOOK, array( self::class, 'sync_batch' ) );
		add_action( 'admin_init', array( self::class, 'maybe_schedule' ) );
		add_filter( 'bulk_actions-edit-' . FormPostType::POST_TYPE, array( self::class, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-' . FormPostType::POST_TYPE, array( self::class, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		// ML-009 — un addon attivato o tolto cambia i testi da tradurre: alla pagina successiva (con l'addon già
		// caricato o già spento) si ricontrollano tutti i form e i testi generali, registrando solo ciò che è cambiato.
		add_action( 'activated_plugin', array( self::class, 'plugins_changed' ) );
		add_action( 'deactivated_plugin', array( self::class, 'plugins_changed' ) );
		Backend\PolylangBackend::register_hooks();

		if ( Backend\TranslatePressBackend::detected() ) {
			Backend\TranslatePressBackend::register_hooks();
		}
	}

	/**
	 * Un meta del form è cambiato.
	 *
	 * @param mixed $meta_ids  Id del meta.
	 * @param mixed $object_id Id del post.
	 * @param mixed $meta_key  Chiave.
	 * @return void
	 */
	public static function on_meta_change( $meta_ids, $object_id, $meta_key ): void {
		unset( $meta_ids );

		if ( self::$writing || ! is_string( $meta_key ) || 0 !== strpos( $meta_key, '_logicoo_form_' ) || 0 === strpos( $meta_key, '_logicoo_form_i18n_' ) ) {
			return;
		}

		$form_id = (int) $object_id;

		if ( $form_id > 0 && FormPostType::POST_TYPE === get_post_type( $form_id ) ) {
			self::$dirty[ $form_id ] = true;
		}
	}

	/**
	 * Registra i form segnati in questa richiesta.
	 *
	 * @return void
	 */
	public static function flush(): void {
		$dirty       = array_keys( self::$dirty );
		self::$dirty = array();

		foreach ( $dirty as $form_id ) {
			self::sync( $form_id );
		}
	}

	/**
	 * Registra i testi di un form se sono cambiati dall'ultima volta.
	 *
	 * @param int  $form_id Id del form.
	 * @param bool $force   Registra anche con l'impronta uguale.
	 * @return bool Il form è stato registrato.
	 */
	public static function sync( int $form_id, bool $force = false ): bool {
		if ( ! Backends::is_multilingual() || FormPostType::POST_TYPE !== get_post_type( $form_id ) ) {
			return false;
		}

		$backend   = Backends::active();
		$title     = FormRepository::plain_title( $form_id );
		$inventory = TextInventory::for_form( $form_id );
		$json      = (string) wp_json_encode( $inventory );
		$hash      = md5( $backend->id() . '|' . $title . '|' . $json );

		if ( ! $force && get_post_meta( $form_id, self::HASH_META, true ) === $hash ) {
			return false;
		}

		$backend->register_form( $form_id, $title, $inventory );
		self::remember_changed( $form_id, $backend->id(), $inventory );

		self::$writing = true;
		update_post_meta( $form_id, self::INDEX_META, wp_slash( $json ) );
		update_post_meta( $form_id, self::HASH_META, $hash );
		self::$writing = false;

		return true;
	}

	/**
	 * Polylang traduce per testo: un testo cambiato perde la sua traduzione. Si conta quanti testi già registrati sono
	 * cambiati e si avvisa l'utente che ha salvato, alla pagina successiva (docs/ARCHITECTURE.md §62.4).
	 *
	 * @param int                                                             $form_id   Id del form.
	 * @param string                                                          $backend   Motore.
	 * @param array<string, array{text: string, kind: string, label: string}> $inventory Inventario nuovo.
	 * @return void
	 */
	private static function remember_changed( int $form_id, string $backend, array $inventory ): void {
		$user_id = get_current_user_id();

		if ( 'polylang' !== $backend || $user_id <= 0 ) {
			return;
		}

		$old     = json_decode( (string) get_post_meta( $form_id, self::INDEX_META, true ), true );
		$changed = 0;

		foreach ( is_array( $old ) ? $old : array() as $name => $row ) {
			if ( isset( $inventory[ $name ] ) && is_array( $row ) && ( $row['text'] ?? null ) !== $inventory[ $name ]['text'] ) {
				++$changed;
			}
		}

		if ( $changed > 0 ) {
			$pending             = get_transient( self::CHANGED_TRANSIENT . $user_id );
			$pending             = is_array( $pending ) ? $pending : array();
			$pending[ $form_id ] = $changed + (int) ( $pending[ $form_id ] ?? 0 );
			set_transient( self::CHANGED_TRANSIENT . $user_id, $pending, HOUR_IN_SECONDS );
		}
	}

	/**
	 * ML-009 — registra i testi generali degli addon se sono cambiati dall'ultima volta (un inventario vuoto toglie
	 * quelli registrati prima).
	 *
	 * @param bool $force Registra anche con l'impronta uguale.
	 * @return bool I testi sono stati registrati.
	 */
	public static function sync_global( bool $force = false ): bool {
		if ( ! Backends::is_multilingual() ) {
			return false;
		}

		$backend   = Backends::active();
		$inventory = TextInventory::global_texts();
		$json      = (string) wp_json_encode( $inventory );
		$hash      = md5( $backend->id() . '|' . $json );

		if ( ! $force && get_option( self::GLOBAL_HASH_OPTION ) === $hash ) {
			return false;
		}

		$backend->register_form( self::GLOBAL_ID, '', $inventory );
		update_option( self::GLOBAL_OPTION, $json, false );
		update_option( self::GLOBAL_HASH_OPTION, $hash, false );

		return true;
	}

	/**
	 * Inventario salvato dei testi generali.
	 *
	 * @return array<string, array{text: string, kind: string, label: string}>
	 */
	public static function stored_global_index(): array {
		return self::clean_index( json_decode( (string) get_option( self::GLOBAL_OPTION, '' ), true ) );
	}

	/**
	 * Inventario salvato di un form (testi già registrati), per leggere il tipo di un testo.
	 *
	 * @param int $form_id Id del form, `GLOBAL_ID` per i testi generali.
	 * @return array<string, array{text: string, kind: string, label: string}>
	 */
	public static function stored_index( int $form_id ): array {
		if ( self::GLOBAL_ID === $form_id ) {
			return self::stored_global_index();
		}

		return self::clean_index( json_decode( (string) get_post_meta( $form_id, self::INDEX_META, true ), true ) );
	}

	/**
	 * Toglie dal plugin di traduzione i testi generali degli addon (disinstallazione del core).
	 *
	 * @return void
	 */
	public static function unregister_global(): void {
		if ( Backends::is_multilingual() ) {
			Backends::active()->unregister_form( self::GLOBAL_ID );
		}

		delete_option( self::GLOBAL_OPTION );
		delete_option( self::GLOBAL_HASH_OPTION );
	}

	/**
	 * Attivazione o disattivazione di un plugin: la registrazione completa riparte alla prossima pagina del pannello.
	 *
	 * @return void
	 */
	public static function plugins_changed(): void {
		delete_option( self::BACKEND_OPTION );
	}

	/**
	 * Toglie i testi di un form cancellato.
	 *
	 * @param int $form_id Id del form.
	 * @return void
	 */
	public static function unregister( int $form_id ): void {
		unset( self::$dirty[ $form_id ] );

		if ( Backends::is_multilingual() ) {
			Backends::active()->unregister_form( $form_id );
		}

		self::$writing = true;
		delete_post_meta( $form_id, self::INDEX_META );
		delete_post_meta( $form_id, self::HASH_META );
		self::$writing = false;
	}

	/**
	 * Inventari salvati di tutti i form (per Polylang).
	 *
	 * @return array<int, array<string, array{text: string, kind: string, label: string}>>
	 */
	public static function stored_indexes(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- una lettura sola, solo quando Polylang chiede l'elenco delle stringhe.
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status <> 'trash'", self::INDEX_META, FormPostType::POST_TYPE ) );
		$result = array();

		foreach ( (array) $rows as $row ) {
			$result[ (int) $row->post_id ] = self::clean_index( json_decode( (string) $row->meta_value, true ) );
		}

		return $result;
	}

	/**
	 * Inventario salvato ripulito.
	 *
	 * @param mixed $index Valore decodificato.
	 * @return array<string, array{text: string, kind: string, label: string}>
	 */
	private static function clean_index( $index ): array {
		$clean = array();

		foreach ( is_array( $index ) ? $index : array() as $name => $item ) {
			if ( is_array( $item ) && is_string( $item['text'] ?? null ) && '' !== $item['text'] ) {
				$clean[ (string) $name ] = array(
					'text'  => $item['text'],
					'kind'  => in_array( $item['kind'] ?? '', array( TextInventory::LINE, TextInventory::AREA, TextInventory::HTML ), true ) ? $item['kind'] : TextInventory::LINE,
					'label' => sanitize_text_field( (string) ( $item['label'] ?? $name ) ),
				);
			}
		}

		return $clean;
	}

	/**
	 * Nel pannello: se il motore è cambiato dall'ultima registrazione, programma quella di tutti i form.
	 *
	 * @return void
	 */
	public static function maybe_schedule(): void {
		$current = Backends::active()->id() . '|' . ( defined( 'LOGICOO_FORM_VERSION' ) ? LOGICOO_FORM_VERSION : '' );

		if ( get_option( self::BACKEND_OPTION ) === $current ) {
			return;
		}

		update_option( self::BACKEND_OPTION, $current, false );

		if ( Backends::is_multilingual() && ! wp_next_scheduled( self::CRON_HOOK, array( 0 ) ) ) {
			wp_schedule_single_event( time(), self::CRON_HOOK, array( 0 ) );
		}
	}

	/**
	 * Evento WP-Cron: registra un blocco di form a partire dall'id dato e programma il blocco successivo.
	 *
	 * @param mixed $after Id dell'ultimo form del blocco precedente.
	 * @return void
	 */
	public static function sync_batch( $after = 0 ): void {
		if ( ! Backends::is_multilingual() ) {
			return;
		}

		if ( 0 === absint( $after ) ) {
			self::sync_global();
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- elenco a blocchi degli id dei form, in WP-Cron.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft' ) AND ID > %d ORDER BY ID ASC LIMIT %d", FormPostType::POST_TYPE, absint( $after ), self::BATCH ) ) );

		foreach ( $ids as $form_id ) {
			self::sync( $form_id );
		}

		if ( count( $ids ) === self::BATCH ) {
			wp_schedule_single_event( time(), self::CRON_HOOK, array( end( $ids ) ) );
		}
	}

	/**
	 * Azione "Register translations" nell'elenco dei form, solo con un plugin multilingue.
	 *
	 * @param mixed $actions Azioni.
	 * @return mixed
	 */
	public static function bulk_actions( $actions ) {
		if ( is_array( $actions ) && Backends::is_multilingual() ) {
			$actions[ self::BULK_ACTION ] = __( 'Register translations', 'logicoo-form' );
		}

		return $actions;
	}

	/**
	 * Esegue l'azione di gruppo (il nonce `bulk-posts` lo verifica WordPress in `edit.php`).
	 *
	 * @param mixed $redirect Indirizzo di ritorno.
	 * @param mixed $action   Azione scelta.
	 * @param mixed $ids      Form selezionati.
	 * @return mixed
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( self::BULK_ACTION !== $action || ! is_string( $redirect ) ) {
			return $redirect;
		}

		$count   = 0;
		$allowed = false;

		foreach ( array_map( 'intval', (array) $ids ) as $form_id ) {
			if ( $form_id <= 0 || ! current_user_can( 'edit_post', $form_id ) ) {
				continue;
			}

			$allowed = true;

			if ( self::sync( $form_id, true ) ) {
				++$count;
			}
		}

		// ML-SEC-2 — testi generali solo per chi può modificare almeno uno dei form scelti.
		if ( $allowed ) {
			self::sync_global( true );
		}

		return add_query_arg( self::NOTICE_ARG, $count, $redirect );
	}

	/**
	 * Avviso dopo l'azione di gruppo.
	 *
	 * @return void
	 */
	public static function notice(): void {
		self::changed_notice();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo il numero da mostrare, dopo un'azione già verificata.
		if ( ! isset( $_GET[ self::NOTICE_ARG ] ) || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- vedi sopra.
		$count = absint( wp_unslash( $_GET[ self::NOTICE_ARG ] ) );

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of forms. */
					_n( 'Texts of %d form registered for translation.', 'Texts of %d forms registered for translation.', $count, 'logicoo-form' ),
					$count
				)
			)
		);
	}

	/**
	 * Avviso dei testi cambiati con Polylang, una volta sola.
	 *
	 * @return void
	 */
	private static function changed_notice(): void {
		$user_id = get_current_user_id();
		$pending = $user_id > 0 ? get_transient( self::CHANGED_TRANSIENT . $user_id ) : false;

		if ( ! is_array( $pending ) || array() === $pending ) {
			return;
		}

		delete_transient( self::CHANGED_TRANSIENT . $user_id );

		foreach ( $pending as $form_id => $count ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: number of texts, 2: form title. */
						_n( '%1$d text of the form "%2$s" has changed: update its translation in Languages → Translations.', '%1$d texts of the form "%2$s" have changed: update their translations in Languages → Translations.', (int) $count, 'logicoo-form' ),
						(int) $count,
						\LogicooForm\Form\FormRepository::plain_title( (int) $form_id )
					)
				)
			);
		}
	}
}
