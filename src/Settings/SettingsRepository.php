<?php
/**
 * Accesso alle impostazioni globali del plugin.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unico punto di lettura/scrittura delle option dichiarate in
 * `SettingsSchema` — applica sempre il sanitizzatore dichiarato prima di
 * scrivere (e anche in lettura, come doppia validazione: principio
 * "difesa in profondità" applicato a ogni impostazione) — impossibile
 * salvare o leggere un valore fuori schema da nessun punto del codice
 * (vedi docs/ARCHITECTURE.md §4.5).
 */
final class SettingsRepository {

	/**
	 * Legge un'impostazione, sanitizzandola di nuovo in lettura (difesa in
	 * profondità: un valore scritto direttamente in `wp_options` da fuori il
	 * plugin, es. da un altro plugin o da un import DB manuale, non può mai
	 * uscire dallo schema dichiarato).
	 *
	 * @param string $key Chiave dell'option (deve esistere in `SettingsSchema::all()`).
	 * @return mixed
	 */
	public function get( string $key ) {
		$raw = get_option( $key, SettingsSchema::default( $key ) );

		return SettingsSchema::sanitize( $key, $raw );
	}

	/**
	 * Scrive un'impostazione, sanitizzandola secondo lo schema prima del
	 * salvataggio.
	 *
	 * @param string $key       Chiave dell'option (deve esistere in `SettingsSchema::all()`).
	 * @param mixed  $raw_value Valore grezzo da sanitizzare e salvare.
	 * @return void
	 */
	public function set( string $key, $raw_value ): void {
		update_option( $key, SettingsSchema::sanitize( $key, $raw_value ) );
	}

	/**
	 * Legge tutte le impostazioni, ciascuna già sanitizzata.
	 *
	 * @return array<string, mixed>
	 */
	public function get_all(): array {
		$values = array();

		foreach ( array_keys( SettingsSchema::all() ) as $key ) {
			$values[ $key ] = $this->get( $key );
		}

		return $values;
	}

	/**
	 * Salva tutte le impostazioni a partire da un array tipo `$_POST`
	 * (tipicamente passato da `Admin\Pages\SettingsPage` dopo la verifica
	 * del nonce). Le checkbox sono trattate in base alla sola presenza della
	 * chiave (una checkbox non spuntata non compare nel POST, comportamento
	 * standard dei form HTML).
	 *
	 * @param array<string, mixed> $request Dati grezzi della richiesta (tipicamente `$_POST`).
	 * @return void
	 */
	public function save_from_request( array $request ): void {
		$request = wp_unslash( $request );

		foreach ( SettingsSchema::all() as $key => $definition ) {
			if ( 'checkbox' === $definition['control'] ) {
				$raw = isset( $request[ $key ] ) ? '1' : '0';
			} else {
				$raw = $request[ $key ] ?? '';
			}

			$this->set( $key, $raw );
		}
	}

	/**
	 * Ripristina ai valori di default dichiarati tutte le impostazioni di un
	 * singolo gruppo (es. `'style'`), lasciando invariate quelle degli altri
	 * gruppi — usata da `Admin\Pages\SettingsPage` per il pulsante "Ripristina
	 * i valori predefiniti" della scheda "Stile globale dei form".
	 *
	 * @param string $group Identificativo del gruppo (vedi `SettingsSchema::groups()`).
	 * @return void
	 */
	public function reset_group( string $group ): void {
		foreach ( SettingsSchema::keys_by_group( $group ) as $key ) {
			$this->set( $key, SettingsSchema::default( $key ) );
		}
	}
}
