<?php
/**
 * Versionamento e migrazione dello schema del database.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Activation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\Migrations\Migration_1_0_0;
use LogicooForm\Database\Migrations\Migration_1_1_0;
use LogicooForm\Database\Migrations\Migration_1_2_0;
use LogicooForm\Database\Migrations\Migration_1_3_0;
use LogicooForm\Database\Migrations\Migration_1_4_0;
use LogicooForm\Database\Migrations\Migration_1_5_0;
use LogicooForm\Database\Migrations\Migration_1_6_0;
use LogicooForm\Database\Migrations\Migration_1_7_0;
use LogicooForm\Database\Migrations\Migration_1_8_0;
use LogicooForm\Database\Migrations\Migration_1_9_0;
use LogicooForm\Logging\Logger;
use LogicooForm\PostType\FormPostType;

/**
 * Confronta la versione di schema salvata con quella target ed esegue in
 * ordine le migrazioni pendenti, invece di limitarsi a un singolo controllo
 * "la tabella esiste?".
 */
final class SchemaVersion {

	/**
	 * Nome della option che conserva la versione di schema attualmente installata.
	 *
	 * @var string
	 */
	private const OPTION_NAME = 'logicoo_form_db_version';

	/**
	 * Option (in autoload) con l'istante dell'ultima verifica riuscita dell'esistenza delle tabelle.
	 *
	 * @var string
	 */
	private const CHECKED_OPTION_NAME = 'logicoo_form_db_checked';

	/**
	 * Ogni quanto ripetere la verifica delle tabelle (`SHOW TABLES`) a versione già aggiornata.
	 *
	 * @var int
	 */
	private const CHECK_INTERVAL = DAY_IN_SECONDS;

	/**
	 * Migrazioni disponibili, in ordine crescente di versione target.
	 *
	 * @var array<string, class-string<\LogicooForm\Database\Migrations\MigrationInterface>>
	 */
	private const MIGRATIONS = array(
		'1.0.0' => Migration_1_0_0::class,
		'1.1.0' => Migration_1_1_0::class,
		'1.2.0' => Migration_1_2_0::class,
		'1.3.0' => Migration_1_3_0::class,
		'1.4.0' => Migration_1_4_0::class,
		'1.5.0' => Migration_1_5_0::class,
		'1.6.0' => Migration_1_6_0::class,
		'1.7.0' => Migration_1_7_0::class,
		'1.8.0' => Migration_1_8_0::class,
		'1.9.0' => Migration_1_9_0::class,
	);

	/**
	 * Nome della option di versione schema (usato anche da
	 * `Uninstall\UninstallCleaner` per la pulizia dei dati).
	 *
	 * @return string
	 */
	public static function option_name(): string {
		return self::OPTION_NAME;
	}

	/**
	 * Nome della option con l'istante dell'ultima verifica delle tabelle (rimossa alla disinstallazione).
	 *
	 * @return string
	 */
	public static function checked_option_name(): string {
		return self::CHECKED_OPTION_NAME;
	}

	/**
	 * Versione di schema attualmente registrata (0 se mai installata).
	 *
	 * @return string
	 */
	public static function current_version(): string {
		return (string) get_option( self::OPTION_NAME, '0' );
	}

	/**
	 * Versione di schema target dichiarata dal codice corrente del plugin:
	 * l'ultima chiave di `MIGRATIONS`, mai un riferimento diretto alla
	 * costante di una singola tabella — si aggiorna da sola ad ogni nuova
	 * migrazione registrata, nessuna manutenzione manuale (vedi
	 * docs/ARCHITECTURE.md §13.1).
	 *
	 * @return string
	 */
	public static function target_version(): string {
		return (string) array_key_last( self::MIGRATIONS );
	}

	/**
	 * Registra la versione di schema corrente.
	 *
	 * @param string|null $version Versione da registrare; se assente, usa la versione target.
	 * @return void
	 */
	public static function store_current_version( ?string $version = null ): void {
		update_option( self::OPTION_NAME, $version ?? self::target_version(), false );
	}

	/**
	 * Rete di sicurezza eseguita su `plugins_loaded`: porta lo schema del
	 * database alla versione corrente se mancante o non aggiornato,
	 * eseguendo in ordine le migrazioni pendenti, guidata da un elenco
	 * esplicito e versionato invece che da un singolo controllo ad-hoc.
	 *
	 * A versione già aggiornata l'esistenza delle tabelle (`SHOW TABLES`) si verifica al più una volta al giorno
	 * (AU-B1), con una sola scrittura dell'istante della verifica; nelle schermate del plugin la verifica non
	 * aspetta l'intervallo (`verify_on_plugin_screen()`).
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		$current = self::current_version();

		if ( version_compare( $current, self::target_version(), '>=' ) ) {
			$checked = (int) get_option( self::CHECKED_OPTION_NAME, 0 );

			if ( time() - $checked < self::CHECK_INTERVAL ) {
				return;
			}

			if ( self::all_applied() ) {
				update_option( self::CHECKED_OPTION_NAME, time(), true );

				return;
			}
		}

		self::run_pending( $current );
	}

	/**
	 * Callback di `current_screen`: in una schermata del plugin la verifica delle tabelle non aspetta l'intervallo,
	 * così dopo un ripristino del database la tabella mancante si ricrea alla prima visita. Le altre schermate di
	 * amministrazione non fanno nessuna verifica, e se le tabelle ci sono non si scrive nulla (M-14).
	 *
	 * @param \WP_Screen|mixed $screen Schermata corrente.
	 * @return void
	 */
	public static function verify_on_plugin_screen( $screen ): void {
		if ( ! $screen instanceof \WP_Screen || FormPostType::POST_TYPE !== $screen->post_type ) {
			return;
		}

		$current = self::current_version();

		// Versione non aggiornata: `maybe_upgrade()` ha già tentato le migrazioni in questa richiesta.
		if ( version_compare( $current, self::target_version(), '<' ) || self::all_applied() ) {
			return;
		}

		self::run_pending( $current );
	}

	/**
	 * Vero se ogni migrazione risulta applicata. Tutte, non solo l'ultima: una tabella creata da una migrazione
	 * precedente e poi persa (ripristino parziale del database) va ricreata anch'essa.
	 *
	 * @return bool
	 */
	private static function all_applied(): bool {
		foreach ( self::MIGRATIONS as $migration_class ) {
			if ( ! ( new $migration_class() )->is_applied() ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Esegue in ordine le migrazioni non applicate e registra versione e istante della verifica.
	 *
	 * @param string $current Versione di schema registrata.
	 * @return void
	 */
	private static function run_pending( string $current ): void {
		foreach ( self::MIGRATIONS as $version => $migration_class ) {
			/** @var \LogicooForm\Database\Migrations\MigrationInterface $migration */
			$migration = new $migration_class();

			if ( version_compare( $current, $version, '>=' ) && $migration->is_applied() ) {
				continue;
			}

			$success = $migration->run();

			if ( ! $success ) {
				Logger::error( sprintf( 'Schema migration to version %s failed.', $version ) );
				return;
			}

			self::store_current_version( $version );
			$current = $version;
		}

		update_option( self::CHECKED_OPTION_NAME, time(), true );
	}
}
