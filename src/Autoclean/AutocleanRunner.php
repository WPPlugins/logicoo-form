<?php
/**
 * Task quotidiano di cancellazione automatica delle risposte scadute.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Autoclean;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Logging\Logger;
use LogicooForm\Plugin;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Settings\SettingsSchema;
use LogicooForm\Support\EntryFileCleaner;

/**
 * Agganciata da `AutocleanScheduler::register()` all'azione
 * `AutocleanScheduler::HOOK`, eseguita quotidianamente da WP-Cron
 * (docs/ARCHITECTURE.md §18.3). Nessun parametro in ingresso, nessuna
 * richiesta HTTP diretta possibile: legge solo la soglia già salvata
 * dall'amministratore.
 */
final class AutocleanRunner {

	/**
	 * Numero massimo di righe elaborate per iterazione (AC-006) — evita di
	 * caricare in memoria un intero archivio storico in un colpo solo.
	 *
	 * @var int
	 */
	private const BATCH_SIZE = 200;

	/**
	 * Registra il callback sull'azione pianificata.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( AutocleanScheduler::HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Individua ed elimina definitivamente (riga + file collegati) tutte le
	 * risposte più vecchie della soglia configurata. No-op immediato se la
	 * soglia è `0` (AC-005, disattivato).
	 *
	 * @return void
	 */
	public static function run(): void {
		/** @var SettingsRepository $settings */
		$settings = Plugin::instance()->container()->get( 'settings.repository' );
		$days     = (int) $settings->get_all()[ SettingsSchema::AUTOCLEAN_RETENTION_DAYS_KEY ];

		if ( $days <= 0 ) {
			return;
		}

		/** @var EntryRepository $entries */
		$entries = Plugin::instance()->container()->get( 'entries.repository' );

		$cutoff        = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days", time() ) );
		$deleted_total = 0;

		do {
			$rows       = $entries->find_older_than( $cutoff, self::BATCH_SIZE );
			$rows_count = count( $rows );

			foreach ( $rows as $row ) {
				EntryFileCleaner::delete_files_for_entry( $row );
			}

			$ids            = wp_list_pluck( $rows, 'id' );
			$deleted_total += $entries->bulk_delete( $ids );
		} while ( self::BATCH_SIZE === $rows_count );

		if ( $deleted_total > 0 ) {
			Logger::info( sprintf( 'Autoclean: %d entries deleted (threshold %d days).', $deleted_total, $days ) );
		}
	}
}
