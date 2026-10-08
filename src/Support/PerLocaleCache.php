<?php
/**
 * Memoria per richiesta dei valori che contengono stringhe tradotte.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gli schemi delle impostazioni (`Settings\SettingsSchema`, `Form\FormMetaSchema`) si ricostruiscono da zero a
 * ogni lettura, con centinaia di chiamate a `__()` e di closure (M-13): qui vengono costruiti una volta per
 * richiesta e per lingua.
 *
 * La lingua fa parte della chiave e un cambio di lingua (`switch_to_locale()`, `restore_previous_locale()`:
 * azione `change_locale`) svuota la memoria, così un'email inviata nella lingua del destinatario non riceve
 * etichette dell'altra lingua. Prima della fine di `init` non si memorizza nulla: i cataloghi del plugin si
 * caricano su `init` e un valore costruito prima resterebbe senza traduzione per tutta la richiesta. Fuori da
 * WordPress (test Unit) il valore si costruisce ogni volta.
 */
final class PerLocaleCache {

	/**
	 * Valori memorizzati, per nome e lingua.
	 *
	 * @var array<string, mixed>
	 */
	private static $values = array();

	/**
	 * Il valore memorizzato con questo nome nella lingua corrente, costruito con `$build` alla prima richiesta.
	 *
	 * @param string   $name  Nome del valore (di solito la classe e il metodo).
	 * @param callable $build Costruisce il valore; chiamata al più una volta per richiesta e per lingua.
	 * @return mixed
	 */
	public static function remember( string $name, callable $build ) {
		if ( ! self::can_remember() ) {
			return $build();
		}

		$key = $name . '|' . determine_locale();

		if ( ! array_key_exists( $key, self::$values ) ) {
			self::$values[ $key ] = $build();
		}

		return self::$values[ $key ];
	}

	/**
	 * Svuota la memoria (azione `change_locale`).
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$values = array();
	}

	/**
	 * Vero quando WordPress ha finito `init`; registra lo svuotamento al cambio di lingua.
	 *
	 * @return bool
	 */
	private static function can_remember(): bool {
		if ( ! function_exists( 'did_action' ) || ! did_action( 'init' ) || doing_action( 'init' ) ) {
			return false;
		}

		// Controllo a ogni chiamata e non con un flag: i test di integrazione ripristinano gli hook tra un test e l'altro.
		if ( false === has_action( 'change_locale', array( self::class, 'flush' ) ) ) {
			add_action( 'change_locale', array( self::class, 'flush' ) );
		}

		return true;
	}
}
