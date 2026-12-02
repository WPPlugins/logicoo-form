<?php
/**
 * Dati collegati a un formulario eliminato definitivamente.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Database\SaveContinueRepository;
use LogicooForm\Database\ViewsRepository;
use LogicooForm\Limits\OptionCumulativeTotalStore;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Support\EntryFileCleaner;
use LogicooForm\Support\EntryFiles;

/**
 * D-01 (b): spostare un form nel cestino non tocca nulla; l'eliminazione
 * definitiva (`before_delete_post`, anche svuotando il cestino) elimina le
 * sue risposte con i loro file, le bozze di "Salva e continua", le viste e il
 * totale cumulativo memorizzato. Senza questo passaggio i dati personali
 * resterebbero in tabella, irraggiungibili da qualunque pagina admin.
 */
final class FormDeletionCleaner {

	/**
	 * Righe lette ed eliminate per lotto.
	 *
	 * @var int
	 */
	private const BATCH_SIZE = 200;

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'before_delete_post', array( self::class, 'on_before_delete_post' ), 10, 2 );
	}

	/**
	 * @param int           $post_id ID del post in eliminazione definitiva.
	 * @param \WP_Post|null $post    Post in eliminazione (passato da WordPress 5.5).
	 * @return void
	 */
	public static function on_before_delete_post( $post_id, $post = null ): void {
		$post = $post instanceof \WP_Post ? $post : get_post( (int) $post_id );

		if ( ! $post instanceof \WP_Post || FormPostType::POST_TYPE !== $post->post_type ) {
			return;
		}

		self::purge( (int) $post->ID );
	}

	/**
	 * Elimina tutti i dati del plugin collegati a un formulario.
	 *
	 * @param int $form_id ID del formulario.
	 * @return void
	 */
	public static function purge( int $form_id ): void {
		if ( $form_id <= 0 ) {
			return;
		}

		self::purge_entries( $form_id );
		self::purge_drafts( $form_id );
		( new ViewsRepository() )->delete_by_form( $form_id );
		self::purge_cumulative_totals( $form_id );
		// ML-002 — testi del form tolti dal plugin di traduzione.
		\LogicooForm\I18n\StringRegistry::unregister( $form_id );
	}

	/**
	 * @param int $form_id ID del formulario.
	 * @return void
	 */
	private static function purge_entries( int $form_id ): void {
		$entries = new EntryRepository();

		do {
			$rows = $entries->find_batch_by_form( $form_id, self::BATCH_SIZE );

			foreach ( $rows as $row ) {
				EntryFileCleaner::delete_files_for_entry( $row );
			}

			$fetched = count( $rows );
			$deleted = 0 === $fetched ? 0 : $entries->bulk_delete( wp_list_pluck( $rows, 'id' ) );
		} while ( self::BATCH_SIZE === $fetched && $deleted > 0 );
	}

	/**
	 * Le bozze salvate prima della 1.1.0 potevano contenere il PNG di una firma.
	 *
	 * @param int $form_id ID del formulario.
	 * @return void
	 */
	private static function purge_drafts( int $form_id ): void {
		$drafts = new SaveContinueRepository();

		do {
			$rows = $drafts->find_batch_by_form( $form_id, self::BATCH_SIZE );

			foreach ( $rows as $row ) {
				$data = json_decode( (string) $row->entry_data, true );
				EntryFiles::delete( is_array( $data ) ? $data : array() );
			}

			$fetched = count( $rows );
			$deleted = 0 === $fetched ? 0 : $drafts->bulk_delete( wp_list_pluck( $rows, 'id' ) );
		} while ( self::BATCH_SIZE === $fetched && $deleted > 0 );
	}

	/**
	 * Totali del limite cumulativo (`logicoo_form_cumtotal_{form_id}_{hash}`).
	 *
	 * @param int $form_id ID del formulario.
	 * @return void
	 */
	private static function purge_cumulative_totals( int $form_id ): void {
		global $wpdb;

		$like = $wpdb->esc_like( OptionCumulativeTotalStore::PREFIX . $form_id . '_' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- option con chiave dal prefisso noto e hash non enumerabile: nessuna API per cancellarle per prefisso.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );

		foreach ( (array) $names as $name ) {
			delete_option( (string) $name );
		}
	}
}
