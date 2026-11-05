<?php
/**
 * Comando WP-CLI della coda dei lavori (QC-015).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Esegue la coda dal cron di sistema (siti con `DISABLE_WP_CRON`), docs/ARCHITECTURE.md §48.1.
 */
final class JobsCommand {

	/**
	 * Registra `wp logicoo-form jobs` quando WP-CLI è attivo.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'logicoo-form jobs', self::class );
		}
	}

	/**
	 * Runs the jobs that are ready.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Maximum number of jobs to run.
	 * ---
	 * default: 25
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp logicoo-form jobs run --limit=50
	 *
	 * @param array<int, string>    $args       Argomenti posizionali.
	 * @param array<string, string> $assoc_args Opzioni.
	 * @return void
	 */
	public function run( array $args, array $assoc_args ): void {
		$limit = max( 1, min( 500, (int) ( $assoc_args['limit'] ?? JobRunner::DEFAULT_LIMIT ) ) );
		$stats = JobRunner::run( $limit, 240 );

		if ( array() === $stats ) {
			\WP_CLI::success( 'No jobs were ready.' );
			return;
		}

		foreach ( $stats as $outcome => $count ) {
			\WP_CLI::log( sprintf( '%s: %d', $outcome, $count ) );
		}

		\WP_CLI::success( sprintf( '%d job(s) processed.', array_sum( $stats ) ) );
	}
}
