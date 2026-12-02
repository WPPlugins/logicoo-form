<?php
/**
 * Struttura e impostazioni di un form nella lingua del visitatore.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\ChoiceOptions;
use LogicooForm\Form\FormMetaSchema;

/**
 * ML-002, ML-005 (docs/ARCHITECTURE.md §62.6). Copia tradotta di pagine, campi e impostazioni, per il rendering e per i
 * messaggi della validazione. Le opzioni ricevono `display_label` (il testo mostrato) e tengono `label` originale, che
 * resta il valore inviato: dati, condizioni, calcoli e limiti non cambiano. Senza plugin multilingue o nella lingua del
 * sito l'ingresso torna invariato.
 */
final class FormTexts {

	/**
	 * Chiavi dei campi tradotte, con il tipo di testo (le stesse dell'inventario).
	 */
	private const FIELD_KEYS = array(
		'label'        => TextInventory::LINE,
		'description'  => TextInventory::HTML,
		'placeholder'  => TextInventory::LINE,
		'add_label'    => TextInventory::LINE,
		'item_title'   => TextInventory::LINE,
		'remove_label' => TextInventory::LINE,
	);

	/**
	 * La traduzione serve (motore attivo, lingua diversa da quella del sito).
	 *
	 * @param string $locale Lingua.
	 * @return bool
	 */
	public static function needed( string $locale ): bool {
		return Backends::is_multilingual() && Locale::site() !== $locale && Locale::is_active( $locale );
	}

	/**
	 * Pagine (con `id` e `title`) e loro campi.
	 *
	 * @param array<int, array<string, mixed>> $pages   Pagine risolte.
	 * @param int                              $form_id Id del form.
	 * @param string                           $locale  Lingua.
	 * @return array<int, array<string, mixed>>
	 */
	public static function pages( array $pages, int $form_id, string $locale ): array {
		if ( ! self::needed( $locale ) ) {
			return $pages;
		}

		foreach ( $pages as $index => $page ) {
			if ( ! is_array( $page ) ) {
				continue;
			}

			if ( is_string( $page['id'] ?? null ) && is_string( $page['title'] ?? null ) ) {
				$pages[ $index ]['title'] = Texts::get( $form_id, 'page:' . $page['id'] . ':title', $page['title'], $locale );
			}

			if ( isset( $page['fields'] ) && is_array( $page['fields'] ) ) {
				$pages[ $index ]['fields'] = self::fields( $page['fields'], $form_id, $locale );
			}
		}

		return $pages;
	}

	/**
	 * Campi (lista o mappa per id): stesse chiavi in uscita.
	 *
	 * @param array<int|string, mixed> $fields  Campi.
	 * @param int                      $form_id Id del form.
	 * @param string                   $locale  Lingua.
	 * @return array<int|string, mixed>
	 */
	public static function fields( array $fields, int $form_id, string $locale ): array {
		if ( ! self::needed( $locale ) ) {
			return $fields;
		}

		foreach ( $fields as $key => $field ) {
			if ( is_array( $field ) ) {
				$fields[ $key ] = self::field( $field, $form_id, $locale, '' );
			}
		}

		return $fields;
	}

	/**
	 * Impostazioni del form: testi tradotti; un pulsante lasciato al testo predefinito della lingua del sito diventa il
	 * testo predefinito della lingua chiesta (lo traduce translate.wordpress.org).
	 *
	 * @param array<string, mixed> $values  Impostazioni (`FormSettingsRepository::get_all()`).
	 * @param int                  $form_id Id del form.
	 * @param string               $locale  Lingua.
	 * @return array<string, mixed>
	 */
	public static function settings( array $values, int $form_id, string $locale ): array {
		if ( ! self::needed( $locale ) ) {
			return $values;
		}

		foreach ( TextInventory::setting_keys() as $key => $kind ) {
			if ( ! isset( $values[ $key ] ) || ! is_string( $values[ $key ] ) ) {
				continue;
			}

			$values[ $key ] = self::setting( $form_id, $key, $values[ $key ], $locale, $kind );
		}

		return $values;
	}

	/**
	 * Una impostazione di testo del form.
	 *
	 * @param int    $form_id Id del form.
	 * @param string $key     Chiave corta (`FormMetaSchema`).
	 * @param string $value   Valore salvato.
	 * @param string $locale  Lingua.
	 * @param string $kind    Tipo di testo.
	 * @return string
	 */
	public static function setting( int $form_id, string $key, string $value, string $locale, string $kind = TextInventory::LINE ): string {
		if ( ! self::needed( $locale ) || '' === $value ) {
			return $value;
		}

		$site_default = self::default_in( $key, Locale::site() );

		if ( '' !== $site_default && $value === $site_default ) {
			return self::default_in( $key, $locale );
		}

		$translated = Texts::get( $form_id, 'setting:' . $key, $value, $locale, $kind );

		// Stessa ripulitura del valore salvato (es. l'indirizzo di reindirizzamento).
		return $translated === $value ? $value : (string) FormMetaSchema::sanitize( $key, $translated );
	}

	/**
	 * Valore predefinito di un'impostazione in una lingua, calcolato una volta per richiesta.
	 *
	 * @param string $key    Chiave corta.
	 * @param string $locale Lingua.
	 * @return string
	 */
	private static function default_in( string $key, string $locale ): string {
		static $defaults = array();

		if ( ! isset( $defaults[ $locale ][ $key ] ) ) {
			$defaults[ $locale ][ $key ] = (string) Locale::run_in(
				$locale,
				static function () use ( $key ) {
					return FormMetaSchema::default( $key );
				}
			);
		}

		return $defaults[ $locale ][ $key ];
	}

	/**
	 * Un campo e, per un gruppo, i suoi figli.
	 *
	 * @param array<string, mixed> $field   Campo.
	 * @param int                  $form_id Id del form.
	 * @param string               $locale  Lingua.
	 * @param string               $group   Id del gruppo, vuoto fuori da un gruppo.
	 * @return array<string, mixed>
	 */
	private static function field( array $field, int $form_id, string $locale, string $group ): array {
		if ( ! is_string( $field['id'] ?? null ) || '' === $field['id'] ) {
			return $field;
		}

		$id = '' === $group ? $field['id'] : $group . '/' . $field['id'];

		foreach ( self::FIELD_KEYS as $key => $kind ) {
			if ( isset( $field[ $key ] ) && is_string( $field[ $key ] ) ) {
				$field[ $key ] = Texts::get( $form_id, 'field:' . $id . ':' . $key, $field[ $key ], $locale, $kind );
			}
		}

		if ( 'html' === ( $field['type'] ?? '' ) && is_string( $field['content'] ?? null ) ) {
			$field['content'] = Texts::get( $form_id, 'field:' . $id . ':content', $field['content'], $locale, TextInventory::HTML );
		}

		if ( isset( $field['options'] ) && is_array( $field['options'] ) ) {
			foreach ( $field['options'] as $index => $option ) {
				$option_id = ChoiceOptions::option_id( $option );

				if ( '' !== $option_id && is_array( $option ) && is_string( $option['label'] ?? null ) ) {
					$field['options'][ $index ]['display_label'] = Texts::get( $form_id, 'field:' . $id . ':option:' . $option_id, $option['label'], $locale );
				}
			}
		}

		if ( isset( $field['sub'] ) && is_array( $field['sub'] ) ) {
			foreach ( $field['sub'] as $index => $sub ) {
				if ( ! is_array( $sub ) || ! is_string( $sub['id'] ?? null ) || '' === $sub['id'] ) {
					continue;
				}

				foreach ( array( 'label', 'placeholder' ) as $key ) {
					if ( is_string( $sub[ $key ] ?? null ) ) {
						$field['sub'][ $index ][ $key ] = Texts::get( $form_id, 'field:' . $id . '/' . $sub['id'] . ':' . $key, $sub[ $key ], $locale );
					}
				}
			}
		}

		if ( '' === $group && isset( $field['fields'] ) && is_array( $field['fields'] ) ) {
			foreach ( $field['fields'] as $index => $child ) {
				if ( is_array( $child ) ) {
					$field['fields'][ $index ] = self::field( $child, $form_id, $locale, $field['id'] );
				}
			}
		}

		return $field;
	}

	/**
	 * ML-006 (M4) — struttura del form con i testi tradotti (pagine, campi, opzioni con `display_label`), per email e PDF.
	 *
	 * @param \LogicooForm\Form\FormStructure $structure Struttura risolta.
	 * @param int                             $form_id   Id del form.
	 * @param string                          $locale    Lingua.
	 * @return \LogicooForm\Form\FormStructure
	 */
	public static function structure( \LogicooForm\Form\FormStructure $structure, int $form_id, string $locale ): \LogicooForm\Form\FormStructure {
		if ( ! self::needed( $locale ) ) {
			return $structure;
		}

		$data          = $structure->to_array();
		$data['pages'] = self::pages( (array) ( $data['pages'] ?? array() ), $form_id, $locale );

		return \LogicooForm\Form\FormStructure::from_array( $data );
	}

	/**
	 * ML-006 (M4) — testi di una notifica tradotti (oggetto, corpo, evento, blocchi), con i nomi dell'inventario. Un testo
	 * tradotto ripassa dalla stessa ripulitura del salvataggio (`Texts::get()`: `wp_kses_post()` per l'HTML).
	 *
	 * @param array<string, mixed> $notification Notifica normalizzata.
	 * @param int                  $form_id      Id del form.
	 * @param string               $locale       Lingua.
	 * @return array<string, mixed>
	 */
	public static function notification( array $notification, int $form_id, string $locale ): array {
		$id = is_string( $notification['id'] ?? null ) ? $notification['id'] : '';

		if ( '' === $id || ! self::needed( $locale ) ) {
			return $notification;
		}

		$prefix = 'notification:' . $id . ':';

		foreach ( TextInventory::NOTIFICATION_KEYS as $key => $kind ) {
			if ( is_string( $notification[ $key ] ?? null ) && '' !== $notification[ $key ] ) {
				$text                 = Texts::get( $form_id, $prefix . $key, $notification[ $key ], $locale, $kind );
				$notification[ $key ] = TextInventory::LINE === $kind ? sanitize_text_field( $text ) : $text;
			}
		}

		foreach ( (array) ( $notification['blocks'] ?? array() ) as $index => $block ) {
			if ( ! is_array( $block ) || ! is_string( $block['name'] ?? null ) || '' === $block['name'] ) {
				continue;
			}

			foreach ( array( 'body', 'else' ) as $key ) {
				if ( is_string( $block[ $key ] ?? null ) && '' !== $block[ $key ] ) {
					$notification['blocks'][ $index ][ $key ] = Texts::get( $form_id, $prefix . 'block:' . $block['name'] . ':' . $key, $block[ $key ], $locale, TextInventory::HTML );
				}
			}
		}

		return $notification;
	}
}
