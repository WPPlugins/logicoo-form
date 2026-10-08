<?php
/**
 * Lettura di un transient dalla sua fonte, senza la copia già letta nella stessa richiesta.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `get_transient()` restituisce la copia già letta nella richiesta (cache di runtime delle option, anche
 * l'assenza in `notoptions`, o la cache locale di un object cache persistente). Dentro una sezione serializzata
 * (`Database\EntryRepository::acquire_form_lock()`) conta il valore scritto da un'altra richiesta mentre
 * questa aspettava il lock: questa classe scarta la copia locale e legge dalla fonte.
 */
final class FreshTransient {

	/**
	 * @param string $name Nome del transient (senza il prefisso `_transient_`).
	 * @return mixed Valore del transient, `false` se assente o scaduto.
	 */
	public static function get( string $name ) {
		if ( wp_using_ext_object_cache() ) {
			// `$force`: salta la copia locale della richiesta e interroga il backend persistente.
			return wp_cache_get( $name, 'transient', true );
		}

		$option  = '_transient_' . $name;
		$timeout = '_transient_timeout_' . $name;

		wp_cache_delete( $option, 'options' );
		wp_cache_delete( $timeout, 'options' );

		$notoptions = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $notoptions ) && ( isset( $notoptions[ $option ] ) || isset( $notoptions[ $timeout ] ) ) ) {
			unset( $notoptions[ $option ], $notoptions[ $timeout ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}

		return get_transient( $name );
	}
}
