<?php
/**
 * Tabelle dei posti limitati (traccia BK, schema 1.9.0).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tabelle `{prefix}logicoo_form_bookings` e `{prefix}logicoo_form_places` (docs/ARCHITECTURE.md §56.1, §56.2).
 *
 * - `bookings`: una riga per posto preso (risposta, campo, opzione, giorno, quantità), **fonte di verità**. `option_key`
 *   vuoto = posti della data (`day_places`); `day` = `1000-01-01` = posti senza data. `released_at` segna un posto
 *   tornato libero senza togliere la riga (annullamento, BK-M4).
 * - `places`: un contatore per posto (`taken`), con la chiave primaria sul posto, per la presa atomica con un `UPDATE`
 *   condizionato. Si ricostruisce sempre da `bookings` (`Places\Recount`).
 *
 * Il motore non si impone (con `NO_ENGINE_SUBSTITUTION` un `ENGINE=InnoDB` non disponibile farebbe fallire la
 * creazione): si legge con `transactional()` e l'invio sceglie tra transazione e compensazione (§56.3 punto 4).
 */
final class PlacesTables {

	/**
	 * Suffisso della tabella delle prenotazioni.
	 *
	 * @var string
	 */
	private const BOOKINGS_SUFFIX = 'logicoo_form_bookings';

	/**
	 * Suffisso della tabella dei contatori.
	 *
	 * @var string
	 */
	private const PLACES_SUFFIX = 'logicoo_form_places';

	/**
	 * Giorno dei posti senza data (`day` non è mai `NULL`, così la chiave del posto resta unica).
	 *
	 * @var string
	 */
	public const NO_DAY = '1000-01-01';

	/**
	 * Opzione con l'esito di `transactional()`, scritta a ogni installazione o aggiornamento dello schema.
	 *
	 * @var string
	 */
	public const ENGINE_OPTION = 'logicoo_form_places_transactional';

	/**
	 * Tabella delle prenotazioni, per `table_name()`.
	 *
	 * @var string
	 */
	public const BOOKINGS = 'bookings';

	/**
	 * Tabella dei contatori, per `table_name()`.
	 *
	 * @var string
	 */
	public const PLACES = 'places';

	/**
	 * Nome completo di una delle due tabelle. Le query lo leggono da qui: Plugin Check riconosce come sicuro solo un nome
	 * di tabella che viene da un metodo chiamato `table_name` (`docs/DEV-NOTES.md` §3).
	 *
	 * @param string $which `PlacesTables::PLACES` (predefinito) o `PlacesTables::BOOKINGS`.
	 * @return string
	 */
	public static function table_name( string $which = self::PLACES ): string {
		return self::BOOKINGS === $which ? self::bookings() : self::places();
	}

	/**
	 * @return string Nome completo della tabella delle prenotazioni.
	 */
	public static function bookings(): string {
		global $wpdb;

		return $wpdb->prefix . self::BOOKINGS_SUFFIX;
	}

	/**
	 * @return string Nome completo della tabella dei contatori.
	 */
	public static function places(): string {
		global $wpdb;

		return $wpdb->prefix . self::PLACES_SUFFIX;
	}

	/**
	 * Crea (o aggiorna, `dbDelta()` è idempotente) le due tabelle e registra se reggono le transazioni.
	 *
	 * @return bool True se entrambe esistono dopo l'operazione.
	 */
	public static function install(): bool {
		global $wpdb;

		$bookings        = self::bookings();
		$places          = self::places();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = array(
			"CREATE TABLE {$bookings} (
			id          bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			entry_id    bigint(20) unsigned NOT NULL,
			form_id     bigint(20) unsigned NOT NULL,
			field_id    varchar(64) NOT NULL,
			option_key  char(32) NOT NULL DEFAULT '',
			day         date NOT NULL DEFAULT '1000-01-01',
			qty         int(10) unsigned NOT NULL DEFAULT 1,
			released_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY entry_id (entry_id),
			KEY slot (form_id,field_id,option_key,day)
		) {$charset_collate};",
			"CREATE TABLE {$places} (
			form_id     bigint(20) unsigned NOT NULL,
			field_id    varchar(64) NOT NULL,
			option_key  char(32) NOT NULL DEFAULT '',
			day         date NOT NULL DEFAULT '1000-01-01',
			taken       int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (form_id,field_id,option_key,day)
		) {$charset_collate};",
		);

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta( $sql );

		$exists = self::exists();

		if ( $exists ) {
			update_option( self::ENGINE_OPTION, self::read_engines() ? '1' : '0', false );
		}

		return $exists;
	}

	/**
	 * Indica se le due tabelle esistono.
	 *
	 * @return bool
	 */
	public static function exists(): bool {
		global $wpdb;

		foreach ( array( self::bookings(), self::places() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verifica di esistenza della tabella del plugin, il risultato deve essere sempre aggiornato.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * `exists()` una sola volta per richiesta (rilascio a ogni eliminazione di risposte).
	 *
	 * @return bool
	 */
	public static function exists_cached(): bool {
		static $exists = null;

		if ( null === $exists ) {
			$exists = self::exists();
		}

		return $exists;
	}

	/**
	 * Vero se risposte, prenotazioni e contatori stanno in tabelle transazionali (InnoDB), così la presa dei posti e
	 * l'inserimento della risposta stanno nella stessa transazione. Letto all'installazione dello schema.
	 *
	 * @return bool
	 */
	public static function transactional(): bool {
		return '1' === get_option( self::ENGINE_OPTION, '0' );
	}

	/**
	 * Elimina le due tabelle e l'opzione (disinstallazione).
	 *
	 * @return void
	 */
	public static function drop(): void {
		global $wpdb;

		foreach ( array( self::BOOKINGS, self::PLACES ) as $which ) {
			$table = self::table_name( $which );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- disinstallazione: elimina una tabella del plugin, nome interno.
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}

		delete_option( self::ENGINE_OPTION );
	}

	/**
	 * @return bool Vero se le tre tabelle coinvolte nella presa usano InnoDB.
	 */
	private static function read_engines(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lettura del motore delle tabelle del plugin all'installazione dello schema.
		$engines = $wpdb->get_col( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ( %s, %s, %s )', EntriesTable::table_name(), self::bookings(), self::places() ) );

		return 3 === count( $engines ) && array( 'innodb' ) === array_values( array_unique( array_map( 'strtolower', array_map( 'strval', $engines ) ) ) );
	}
}
