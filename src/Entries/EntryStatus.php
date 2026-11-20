<?php
/**
 * API pubblica dello stato di una risposta (QC-027).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntriesTable;

/**
 * Stato di una risposta, "in attesa" o "confermata", tenuto dagli addon (docs/ARCHITECTURE.md §48.6).
 * **API stabile dal core 1.6.0** (`ecosystem/CONTRATTO-ADDON.md` §1.1).
 *
 * - Ogni addon tiene il proprio stato per una risposta (`set()`), salvato in `EntryMeta` con l'addon del core e la
 *   chiave `_status:{slug}`: si cancella con la risposta, in ogni percorso.
 * - Lo stato effettivo (`get()`) è `pending` se almeno un addon tiene la risposta in attesa, altrimenti `confirmed`,
 *   anche senza nessuno stato salvato (le risposte salvate prima della 1.6.0 sono confermate).
 * - L'azione `logicoo_form_entry_status_changed( $entry_id, $form_id, $new, $old, $cause )` parte solo quando lo
 *   stato effettivo cambia; `$cause` (aggiunto in coda nel core 1.8.0) è `addon`, `manual` o `expired`.
 * - Dal core 1.8.0 (BK-030, docs/ARCHITECTURE.md §56.2) il gestore può confermare o annullare una risposta: la sua
 *   scelta (`_status_manual`) vince sugli addon, e "cancelled" vince su tutto. La scrive solo
 *   `Entries\StatusActions` (interna), che rilascia e riprende anche i posti. Ogni cambio dello stato effettivo si
 *   registra in `_status_log` (ultime 50 voci).
 */
final class EntryStatus {

	/**
	 * In attesa (per esempio di un pagamento).
	 *
	 * @var string
	 */
	public const PENDING = 'pending';

	/**
	 * Confermata.
	 *
	 * @var string
	 */
	public const CONFIRMED = 'confirmed';

	/**
	 * Annullata dal gestore o scaduta (core 1.8.0).
	 *
	 * @var string
	 */
	public const CANCELLED = 'cancelled';

	/**
	 * Chiave della scelta del gestore. Non usa il prefisso `_status:` per non confondersi con lo stato di un addon.
	 *
	 * @var string
	 */
	private const MANUAL_KEY = '_status_manual';

	/**
	 * Chiave dello storico dei cambi dello stato effettivo.
	 *
	 * @var string
	 */
	private const LOG_KEY = '_status_log';

	/**
	 * Voci massime dello storico.
	 *
	 * @var int
	 */
	private const LOG_MAX = 50;

	/**
	 * Cause ammesse di un cambio.
	 *
	 * @var string[]
	 */
	private const CAUSES = array( 'addon', 'manual', 'expired' );

	/**
	 * Stati in ordine di presentazione (filtro, CSV).
	 *
	 * @var string[]
	 */
	public const ALL = array( self::PENDING, self::CONFIRMED, self::CANCELLED );

	/**
	 * Nome di uno stato nella lingua corrente (BK-032, BK-035).
	 *
	 * @param string $state Stato.
	 * @return string Vuoto per uno stato sconosciuto.
	 */
	public static function label( string $state ): string {
		switch ( $state ) {
			case self::PENDING:
				return __( 'Pending', 'logicoo-form' );
			case self::CONFIRMED:
				return __( 'Confirmed', 'logicoo-form' );
			case self::CANCELLED:
				return __( 'Cancelled', 'logicoo-form' );
		}

		return '';
	}

	/**
	 * Condizione SQL "la risposta `{$alias}.id` ha lo stato effettivo `$state`", con la stessa regola di `get()`, per
	 * filtrare la lista senza leggere le risposte (BK-032).
	 *
	 * @internal Per `Entries\EntryListQuery`.
	 *
	 * @param string $state Stato (uno di `ALL`).
	 * @param string $alias Alias della tabella delle risposte nella query.
	 * @return array{sql: string, args: array<int, string>}|null `null` per uno stato sconosciuto. `sql` con segnaposto
	 *         `%s`, valori in `args` nell'ordine.
	 */
	public static function sql_condition( string $state, string $alias = 'e' ): ?array {
		global $wpdb;

		if ( ! in_array( $state, self::ALL, true ) || 1 !== preg_match( '/^[a-z]{1,8}$/', $alias ) ) {
			return null;
		}

		$meta    = \LogicooForm\Database\EntryMetaTable::table_name();
		$manual  = static function ( string $name, bool $with_value ) use ( $meta, $alias ): string {
			return "EXISTS (SELECT 1 FROM `{$meta}` {$name} WHERE {$name}.entry_id = {$alias}.id AND {$name}.addon = %s AND {$name}.meta_key = %s" . ( $with_value ? " AND {$name}.meta_value = %s)" : ')' );
		};
		$pending = "EXISTS (SELECT 1 FROM `{$meta}` sp WHERE sp.entry_id = {$alias}.id AND sp.addon = %s AND sp.meta_key LIKE %s AND sp.meta_value = %s)";
		$like    = $wpdb->esc_like( self::PREFIX ) . '%';

		if ( self::CANCELLED === $state ) {
			return array(
				'sql'  => $manual( 'sc', true ),
				'args' => array( self::OWNER, self::MANUAL_KEY, self::CANCELLED ),
			);
		}

		if ( self::PENDING === $state ) {
			return array(
				'sql'  => 'NOT ' . $manual( 'sm', false ) . ' AND ' . $pending,
				'args' => array( self::OWNER, self::MANUAL_KEY, self::OWNER, $like, self::PENDING ),
			);
		}

		return array(
			'sql'  => 'NOT ' . $manual( 'sc', true ) . ' AND ( ' . $manual( 'sf', true ) . ' OR NOT ' . $pending . ' )',
			'args' => array( self::OWNER, self::MANUAL_KEY, self::CANCELLED, self::OWNER, self::MANUAL_KEY, self::CONFIRMED, self::OWNER, $like, self::PENDING ),
		);
	}

	/**
	 * "Addon" delle righe di `EntryMeta` scritte da questa classe.
	 *
	 * @var string
	 */
	private const OWNER = 'logicoo-form';

	/**
	 * Prefisso della chiave, seguito dallo slug dell'addon.
	 *
	 * @var string
	 */
	private const PREFIX = '_status:';

	/**
	 * Imposta lo stato tenuto da un addon.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $slug     Slug dell'addon (`/^[a-z0-9-]{1,56}$/`).
	 * @param string $state    `pending` o `confirmed`.
	 * @return bool `false` se la risposta non esiste, lo slug o lo stato non sono validi, o la scrittura fallisce.
	 */
	public static function set( int $entry_id, string $slug, string $state ): bool {
		if ( ! in_array( $state, array( self::PENDING, self::CONFIRMED ), true ) || ! self::valid_slug( $slug ) ) {
			return false;
		}

		$form_id = self::form_id( $entry_id );

		if ( 0 === $form_id ) {
			return false;
		}

		$old = self::get( $entry_id );

		if ( ! EntryMeta::update( $entry_id, self::OWNER, self::PREFIX . $slug, $state ) ) {
			return false;
		}

		self::announce( $entry_id, $form_id, $old );

		return true;
	}

	/**
	 * Toglie lo stato tenuto da un addon (per esempio alla sua disinstallazione): non conta più nello stato effettivo.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $slug     Slug dell'addon.
	 * @return bool `true` se c'era uno stato da togliere.
	 */
	public static function clear( int $entry_id, string $slug ): bool {
		if ( ! self::valid_slug( $slug ) ) {
			return false;
		}

		$form_id = self::form_id( $entry_id );

		if ( 0 === $form_id ) {
			return false;
		}

		$old = self::get( $entry_id );

		if ( 0 === EntryMeta::delete( $entry_id, self::OWNER, self::PREFIX . $slug ) ) {
			return false;
		}

		self::announce( $entry_id, $form_id, $old );

		return true;
	}

	/**
	 * Stato effettivo di una risposta.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return string `pending` o `confirmed`; dal core 1.8.0 anche `cancelled` (solo se il gestore ha annullato la
	 *                risposta o un'attesa è scaduta).
	 */
	public static function get( int $entry_id ): string {
		$meta   = EntryMeta::get_all( $entry_id, self::OWNER );
		$manual = $meta[ self::MANUAL_KEY ][0] ?? '';

		if ( self::CANCELLED === $manual || self::CONFIRMED === $manual ) {
			return $manual;
		}

		return in_array( self::PENDING, self::states_from( $meta ), true ) ? self::PENDING : self::CONFIRMED;
	}

	/**
	 * Scelta del gestore.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return string|null `confirmed`, `cancelled` o `null` se il gestore non ha scelto.
	 */
	public static function manual( int $entry_id ): ?string {
		$value = EntryMeta::get( $entry_id, self::OWNER, self::MANUAL_KEY );

		return in_array( $value, array( self::CONFIRMED, self::CANCELLED ), true ) ? $value : null;
	}

	/**
	 * Scrive o toglie la scelta del gestore.
	 *
	 * @internal Solo per `Entries\StatusActions`, che tiene allineati i posti; non fa parte del contratto con gli addon.
	 *
	 * @param int         $entry_id Id della risposta.
	 * @param string|null $state    `confirmed`, `cancelled` o `null` (nessuna scelta: torna la regola degli addon).
	 * @param string      $cause    `manual` o `expired`.
	 * @param int         $user_id  Utente che cambia lo stato (0 = sistema).
	 * @return bool
	 */
	public static function set_manual( int $entry_id, ?string $state, string $cause = 'manual', int $user_id = 0 ): bool {
		if ( null !== $state && ! in_array( $state, array( self::CONFIRMED, self::CANCELLED ), true ) ) {
			return false;
		}

		$form_id = self::form_id( $entry_id );

		if ( 0 === $form_id ) {
			return false;
		}

		$old = self::get( $entry_id );

		if ( null === $state ) {
			EntryMeta::delete( $entry_id, self::OWNER, self::MANUAL_KEY );
		} elseif ( ! EntryMeta::update( $entry_id, self::OWNER, self::MANUAL_KEY, $state ) ) {
			return false;
		}

		self::announce( $entry_id, $form_id, $old, $cause, $user_id );

		return true;
	}

	/**
	 * Storico dei cambi dello stato effettivo, dal più vecchio.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return array<int, array{at: string, user_id: int, from: string, to: string, cause: string}> `at` in UTC
	 *         (`Y-m-d H:i:s`).
	 */
	public static function history( int $entry_id ): array {
		$decoded = json_decode( (string) EntryMeta::get( $entry_id, self::OWNER, self::LOG_KEY ), true );
		$out     = array();

		foreach ( is_array( $decoded ) ? $decoded : array() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$out[] = array(
				'at'      => (string) preg_replace( '/[^0-9: -]/', '', (string) ( $item['at'] ?? '' ) ),
				'user_id' => absint( $item['user_id'] ?? 0 ),
				'from'    => sanitize_key( (string) ( $item['from'] ?? '' ) ),
				'to'      => sanitize_key( (string) ( $item['to'] ?? '' ) ),
				'cause'   => sanitize_key( (string) ( $item['cause'] ?? '' ) ),
			);
		}

		return $out;
	}

	/**
	 * Stato tenuto da un addon.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $slug     Slug dell'addon.
	 * @return string|null `null` se l'addon non ha salvato uno stato.
	 */
	public static function get_for( int $entry_id, string $slug ): ?string {
		if ( ! self::valid_slug( $slug ) ) {
			return null;
		}

		return self::states( $entry_id )[ $slug ] ?? null;
	}

	/**
	 * Stati di una risposta per addon.
	 *
	 * @param int $entry_id Id della risposta.
	 * @return array<string, string> Slug => stato, in ordine di slug.
	 */
	public static function states( int $entry_id ): array {
		return self::states_from( EntryMeta::get_all( $entry_id, self::OWNER ) );
	}

	/**
	 * @param array<string, string[]> $meta Righe di `EntryMeta` del core per la risposta.
	 * @return array<string, string> Slug => stato, in ordine di slug.
	 */
	private static function states_from( array $meta ): array {
		$states = array();

		foreach ( $meta as $key => $values ) {
			$key = (string) $key;

			if ( 0 === strpos( $key, self::PREFIX ) && in_array( $values[0], array( self::PENDING, self::CONFIRMED ), true ) ) {
				$states[ substr( $key, strlen( self::PREFIX ) ) ] = $values[0];
			}
		}

		ksort( $states, SORT_STRING );

		return $states;
	}

	/**
	 * Lancia l'azione se lo stato effettivo è cambiato.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param int    $form_id  Id del form.
	 * @param string $old      Stato effettivo prima della scrittura.
	 * @param string $cause    `addon`, `manual` o `expired`.
	 * @param int    $user_id  Utente (0 = sistema o addon).
	 * @return void
	 */
	private static function announce( int $entry_id, int $form_id, string $old, string $cause = 'addon', int $user_id = 0 ): void {
		$new   = self::get( $entry_id );
		$cause = in_array( $cause, self::CAUSES, true ) ? $cause : 'addon';

		if ( $new !== $old ) {
			self::log( $entry_id, $old, $new, $cause, $user_id );

			/**
			 * Lo stato effettivo di una risposta è cambiato.
			 *
			 * @since 1.6.0
			 * @since 1.8.0 Stato `cancelled` e argomento `$cause`.
			 *
			 * @param int    $entry_id Id della risposta.
			 * @param int    $form_id  Id del form.
			 * @param string $new      Nuovo stato (`pending`, `confirmed` o `cancelled`).
			 * @param string $old      Stato precedente.
			 * @param string $cause    `addon` (uno stato tenuto da un addon), `manual` (il gestore) o `expired` (attesa
			 *                         scaduta).
			 */
			do_action( 'logicoo_form_entry_status_changed', $entry_id, $form_id, $new, $old, $cause );
		}
	}

	/**
	 * Aggiunge una voce allo storico (ultime `LOG_MAX`).
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $from     Stato precedente.
	 * @param string $to       Stato nuovo.
	 * @param string $cause    Causa.
	 * @param int    $user_id  Utente.
	 * @return void
	 */
	private static function log( int $entry_id, string $from, string $to, string $cause, int $user_id ): void {
		$log   = self::history( $entry_id );
		$log[] = array(
			'at'      => gmdate( 'Y-m-d H:i:s' ),
			'user_id' => max( 0, $user_id ),
			'from'    => $from,
			'to'      => $to,
			'cause'   => $cause,
		);

		EntryMeta::update( $entry_id, self::OWNER, self::LOG_KEY, (string) wp_json_encode( array_slice( $log, -self::LOG_MAX ) ) );
	}

	/**
	 * @param string $slug Slug dell'addon.
	 * @return bool La chiave `_status:{slug}` resta entro i 64 caratteri di `EntryMeta`.
	 */
	private static function valid_slug( string $slug ): bool {
		return 1 === preg_match( '/^[a-z0-9-]{1,56}$/', $slug );
	}

	/**
	 * @param int $entry_id Id della risposta.
	 * @return int Id del form, 0 se la risposta non esiste.
	 */
	private static function form_id( int $entry_id ): int {
		if ( $entry_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		$table = EntriesTable::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo il nome tabella è interpolato; lettura puntuale della tabella del plugin.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT form_id FROM `{$table}` WHERE id = %d", $entry_id ) );
	}
}
