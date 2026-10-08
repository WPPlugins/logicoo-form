<?php
/**
 * Task quotidiano di cancellazione automatica delle bozze scadute (Salva e Continua).
 *
 * @package LogicooForm
 */

namespace LogicooForm\SaveContinue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\SaveContinueRepository;
use LogicooForm\Logging\Logger;
use LogicooForm\Support\EntryFiles;
use LogicooForm\Plugin;

/**
 * Agganciata da `SaveContinueScheduler::register()` all'azione
 * `SaveContinueScheduler::HOOK`, eseguita quotidianamente da WP-Cron
 * (`docs/ARCHITECTURE.md` §19.6) — mirror di `Autoclean\AutocleanRunner`, ma
 * più semplice: nessuna soglia globale da leggere (SV-007 la applica già al
 * salvataggio, non alla pulizia — ogni riga porta già la propria scadenza).
 * Una bozza non contiene file (SV-011, e la firma non entra nelle bozze:
 * A-02), salvo quelle salvate prima della 1.1.0 (vedi `run()`).
 */
final class SaveContinueCleaner {

	/**
	 * Numero massimo di righe elaborate per iterazione, stessa tecnica di
	 * chunking senza `OFFSET` già in uso da `Autoclean\AutocleanRunner`.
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
		add_action( SaveContinueScheduler::HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Individua ed elimina definitivamente tutte le bozze già scadute
	 * (`expires_at` nel passato). Cutoff calcolato qui in UTC
	 * (`gmdate('Y-m-d H:i:s')`), mai `NOW()` lato database — stessa
	 * convenzione di `SaveContinueRepository::find_expired()` (il fuso della
	 * sessione del database non è necessariamente UTC).
	 *
	 * @return void
	 */
	public static function run(): void {
		/** @var SaveContinueRepository $repository */
		$repository = Plugin::instance()->container()->get( 'save_continue.repository' );

		$cutoff        = gmdate( 'Y-m-d H:i:s' );
		$deleted_total = 0;

		do {
			$rows       = $repository->find_expired( $cutoff, self::BATCH_SIZE );
			$rows_count = count( $rows );

			foreach ( $rows as $row ) {
				// Le bozze salvate prima della 1.1.0 potevano contenere il PNG di una firma (A-02).
				$data = json_decode( (string) ( $row->entry_data ?? '' ), true );
				EntryFiles::delete( is_array( $data ) ? $data : array() );
			}

			$ids            = wp_list_pluck( $rows, 'id' );
			$deleted_total += $repository->bulk_delete( $ids );
		} while ( self::BATCH_SIZE === $rows_count );

		if ( $deleted_total > 0 ) {
			Logger::info( sprintf( 'Save & Continue: %d expired drafts deleted.', $deleted_total ) );
		}
	}
}
