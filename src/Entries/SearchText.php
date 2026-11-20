<?php
/**
 * Testo cercabile di una risposta (traccia ES).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryDataFormatter;
use LogicooForm\Form\FormRepository;
use LogicooForm\Plugin;
use LogicooForm\Support\EntryDataKeys;

/**
 * Costruisce e normalizza il testo dell'indice di ricerca (docs/ARCHITECTURE.md §53.2).
 *
 * Il testo è fatto delle righe del dettaglio della risposta (valori come etichette, righe dei gruppi, testo
 * accessorio) senza file, firme e subtotali, più il riferimento e i valori `EntryMeta` che gli addon dichiarano
 * cercabili (ES-014). Un valore per riga: un termine non scavalca due campi. Mai IP, user agent, nomi interni,
 * risultati degli addon (`_results`).
 */
final class SearchText {

	/**
	 * Lunghezza massima del testo di una risposta.
	 */
	public const MAX_LENGTH = 100000;

	/**
	 * Lunghezza massima di un valore `EntryMeta` dichiarato.
	 */
	public const MAX_META_LENGTH = 1000;

	/**
	 * Tipi di campo esclusi (ES-003): nomi di file, percorsi e firme non si cercano.
	 */
	private const EXCLUDED_TYPES = array( 'file', 'signature' );

	/**
	 * Form che tengono gli stati, per richiesta (BK-036).
	 *
	 * @var array<int, bool>
	 */
	private static $tracking = array();

	/**
	 * Dimentica quali form tengono gli stati (impostazione cambiata, test).
	 *
	 * @return void
	 */
	public static function forget_tracking(): void {
		self::$tracking = array();
	}

	/**
	 * Normalizzazione comune a testo e termini: accenti tolti, minuscole, spazi compressi (decisione A1).
	 *
	 * La località è fissa (`en_US`), così "ä" diventa sempre "a" e il risultato non dipende dalla lingua del sito
	 * (con il tedesco `remove_accents()` scriverebbe "ae"). "ß" diventa "ss" prima: `remove_accents()` lo scriverebbe "s",
	 * e "strasse" non troverebbe "Straße".
	 *
	 * @param string $text Testo.
	 * @return string
	 */
	public static function normalize( string $text ): string {
		$text = remove_accents( str_replace( array( 'ß', 'ẞ' ), 'ss', $text ), 'en_US' );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Testo normalizzato di una risposta.
	 *
	 * @param object                                                       $entry      Riga con `id`, `form_id`, `entry_data`.
	 * @param array<int, array<string, mixed>>                             $meta_cache Mappe dei campi per form, condivise in un lotto.
	 * @param array<int, array{addon: string, key: string, label: string}> $declared Voci `EntryMeta` dichiarate.
	 * @return string
	 */
	public static function for_entry( object $entry, array &$meta_cache, array $declared ): string {
		$form_id = (int) $entry->form_id;
		$data    = json_decode( (string) $entry->entry_data, true );
		$parts   = EntryDataKeys::split( is_array( $data ) ? $data : array() );

		if ( ! isset( $meta_cache[ $form_id ] ) ) {
			/** @var FormRepository $forms */
			$forms                  = Plugin::instance()->container()->get( 'form.repository' );
			$meta_cache[ $form_id ] = EntryDataFormatter::build_field_meta_map( $form_id, $forms );
		}

		$lines = array();

		if ( '' !== $parts['reference'] ) {
			$lines[] = $parts['reference'];
		}

		foreach ( EntryDataFormatter::build_detail_rows( $parts['values'], $meta_cache[ $form_id ], $parts['accessory'] ) as $row ) {
			$id = (string) ( $row['id'] ?? '' );

			if ( in_array( (string) ( $row['type'] ?? '' ), self::EXCLUDED_TYPES, true ) || self::ends_with( $id, ':' . EntryDataKeys::SUBTOTAL ) ) {
				continue;
			}

			$value = is_scalar( $row['value'] ?? null ) ? (string) $row['value'] : '';

			if ( '' !== trim( $value ) ) {
				$lines[] = $value;
			}
		}

		foreach ( self::meta_values( (int) $entry->id, $declared ) as $value ) {
			$lines[] = $value;
		}

		// BK-036 — stato tradotto nella lingua del sito al momento della scrittura.
		if ( ! isset( self::$tracking[ $form_id ] ) ) {
			self::$tracking[ $form_id ] = StatusActions::tracking( $form_id );
		}

		if ( self::$tracking[ $form_id ] ) {
			$lines[] = EntryStatus::label( EntryStatus::get( (int) $entry->id ) );
		}

		$normalized = array();

		foreach ( $lines as $line ) {
			$line = self::normalize( $line );

			if ( '' !== $line ) {
				$normalized[] = $line;
			}
		}

		$text = implode( "\n", $normalized );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_LENGTH ) : substr( $text, 0, self::MAX_LENGTH );
	}

	/**
	 * Valori `EntryMeta` delle voci dichiarate (ES-014).
	 *
	 * @param int                                                          $entry_id Id della risposta.
	 * @param array<int, array{addon: string, key: string, label: string}> $declared Voci dichiarate.
	 * @return string[]
	 */
	private static function meta_values( int $entry_id, array $declared ): array {
		$by_addon = array();

		foreach ( $declared as $item ) {
			$by_addon[ $item['addon'] ][] = $item['key'];
		}

		$values = array();

		foreach ( $by_addon as $addon => $keys ) {
			$all = EntryMeta::get_all( $entry_id, (string) $addon );

			foreach ( $keys as $key ) {
				foreach ( $all[ $key ] ?? array() as $value ) {
					$values[] = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::MAX_META_LENGTH ) : substr( $value, 0, self::MAX_META_LENGTH );
				}
			}
		}

		return $values;
	}

	/**
	 * `str_ends_with()` per PHP 7.4.
	 *
	 * @param string $haystack Testo.
	 * @param string $needle   Fine cercata.
	 * @return bool
	 */
	private static function ends_with( string $haystack, string $needle ): bool {
		return '' !== $needle && substr( $haystack, -strlen( $needle ) ) === $needle;
	}
}
