<?php
/**
 * Accesso alle impostazioni scalari di un singolo formulario.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Equivalente diretto di `Settings\SettingsRepository`, ma per le
 * impostazioni per-formulario dichiarate in `FormMetaSchema::config_keys()`
 * — mai la
 * struttura pagine/campi né la lista notifiche, gestite dai rispettivi
 * repository dedicati (`FormRepository`, `Email\NotificationRepository`).
 *
 * Applica sempre il sanitizzatore dichiarato, sia in lettura (difesa in
 * profondità, stesso principio di `Settings\SettingsRepository::get()`) sia
 * in scrittura — impossibile leggere o salvare un valore fuori schema da
 * nessun punto del codice.
 */
final class FormSettingsRepository {

	/**
	 * Legge un'impostazione di un formulario, sanitizzandola di nuovo in
	 * lettura. Un meta mai salvato (formulario mai salvato dalla meta box
	 * "Configurazione", o impostazione aggiunta dopo) produce il
	 * default dichiarato — distinto da "salvato esplicitamente vuoto"
	 * tramite `metadata_exists()`, non da un confronto con la stringa vuota
	 * (che non distinguerebbe i due casi).
	 *
	 * @param int    $form_id   ID del post formulario.
	 * @param string $short_key Nome breve dell'impostazione (`FormMetaSchema::config_keys()`).
	 * @return mixed
	 */
	public function get( int $form_id, string $short_key ) {
		$meta_key = FormMetaSchema::meta_key( $short_key );
		$exists   = metadata_exists( 'post', $form_id, $meta_key );
		$raw      = $exists ? get_post_meta( $form_id, $meta_key, true ) : FormMetaSchema::default( $short_key );

		return FormMetaSchema::sanitize( $short_key, $raw );
	}

	/**
	 * Legge tutte le impostazioni di un formulario, ciascuna già sanitizzata.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return array<string, mixed>
	 */
	public function get_all( int $form_id ): array {
		$values = array();

		foreach ( array_keys( FormMetaSchema::config_keys() ) as $short_key ) {
			$values[ $short_key ] = $this->get( $form_id, $short_key );
		}

		return $values;
	}

	/**
	 * Scrive un'impostazione di un formulario, sanitizzata secondo lo schema
	 * prima del salvataggio.
	 *
	 * @param int    $form_id   ID del post formulario.
	 * @param string $short_key Nome breve dell'impostazione.
	 * @param mixed  $raw_value Valore grezzo da sanitizzare e salvare.
	 * @return void
	 */
	public function set( int $form_id, string $short_key, $raw_value ): void {
		// `wp_slash()`: `update_post_meta()` toglie sempre gli slash dal valore, e senza questo
		// un `\` legittimo (es. nel messaggio di conferma) andrebbe perso — stesso motivo di
		// `FormRepository::save_structure()`.
		update_post_meta( $form_id, FormMetaSchema::meta_key( $short_key ), wp_slash( FormMetaSchema::sanitize( $short_key, $raw_value ) ) );
	}

	/**
	 * Salva tutte le impostazioni a partire da un array tipo `$_POST`
	 * (già "unslashed" dal chiamante — tipicamente
	 * `Admin\MetaBoxes\FormSettingsMetaBox::save()` dopo la verifica del
	 * nonce). Le checkbox sono trattate in base alla sola presenza della
	 * chiave (una checkbox non spuntata non compare nel POST, comportamento
	 * standard dei form HTML) — stesso principio di
	 * `Settings\SettingsRepository::save_from_request()`.
	 *
	 * @param int                  $form_id ID del post formulario.
	 * @param array<string, mixed> $request Dati grezzi della richiesta.
	 * @return void
	 */
	public function save_from_request( int $form_id, array $request ): void {
		foreach ( FormMetaSchema::config_keys() as $short_key => $definition ) {
			$field_name = FormMetaSchema::meta_key( $short_key );

			if ( 'checkbox' === $definition['control'] ) {
				$raw = isset( $request[ $field_name ] ) ? '1' : '0';
			} else {
				$raw = $request[ $field_name ] ?? '';
			}

			$this->set( $form_id, $short_key, $raw );
		}
	}
}
