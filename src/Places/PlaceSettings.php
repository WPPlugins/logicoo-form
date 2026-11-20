<?php
/**
 * Impostazioni dei posti limitati nella struttura del form (BK-020…BK-024, BK-052).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Places;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Forma fissa delle impostazioni dei posti, scritte nel campo e nelle sue opzioni (docs/ARCHITECTURE.md §56.2):
 *
 * - campo a scelta (Radio, Select, Checkbox): `places_enabled` (bool), `places_date_field` e `places_quantity_field`
 *   (id di un campo o vuoto), `places_show` (`always`/`below`/`never`) con `places_show_below`;
 * - ogni opzione: `places` (intero ≥ 0, oppure `''` = illimitati);
 * - campo Data: `day_places` (intero ≥ 0, oppure `''` = nessun limite per giorno).
 *
 * `normalize()` (da `Form\StructureSanitizer`) tocca solo le chiavi presenti, così un form che non usa i posti resta
 * identico anche nell'esportazione (BK-054); `read()` restituisce sempre la forma completa con i valori predefiniti.
 * Spegnere "Limited places" lascia salvati i numeri delle opzioni (BK-020).
 */
final class PlaceSettings {

	/**
	 * Tipi di campo con posti per opzione.
	 *
	 * @var string[]
	 */
	public const CHOICE_TYPES = array( 'radio', 'select', 'checkbox' );

	/**
	 * Valori ammessi per "Show places left".
	 *
	 * @var string[]
	 */
	public const SHOW_MODES = array( 'always', 'below', 'never' );

	/**
	 * Soglia predefinita di "Show places left" con la modalità `below`.
	 *
	 * @var int
	 */
	public const DEFAULT_SHOW_BELOW = 5;

	/**
	 * Posti massimi di un'opzione o di un giorno.
	 *
	 * @var int
	 */
	public const MAX_PLACES = 1000000;

	/**
	 * Formato di un id di campo (come `StructureSanitizer`).
	 *
	 * @var string
	 */
	private const ID_PATTERN = '/^[A-Za-z0-9_\-]{1,64}$/';

	/**
	 * Normalizza le impostazioni dei posti di un campo già ripulito, solo per le chiavi presenti.
	 *
	 * @param array<string, mixed> $field Campo.
	 * @return array<string, mixed>
	 */
	public static function normalize( array $field ): array {
		$type = (string) ( $field['type'] ?? '' );

		if ( 'datemanual' === $type && array_key_exists( 'day_places', $field ) ) {
			$field['day_places'] = self::places( $field['day_places'] );
		}

		if ( ! in_array( $type, self::CHOICE_TYPES, true ) ) {
			return $field;
		}

		if ( array_key_exists( 'places_enabled', $field ) ) {
			$field['places_enabled'] = self::flag( $field['places_enabled'] );
		}

		foreach ( array( 'places_date_field', 'places_quantity_field' ) as $key ) {
			if ( array_key_exists( $key, $field ) ) {
				$field[ $key ] = self::field_id( $field[ $key ] );
			}
		}

		if ( array_key_exists( 'places_show', $field ) ) {
			$field['places_show'] = in_array( $field['places_show'], self::SHOW_MODES, true ) ? $field['places_show'] : 'below';
		}

		if ( array_key_exists( 'places_show_below', $field ) ) {
			$below                      = self::places( $field['places_show_below'] );
			$field['places_show_below'] = '' === $below ? self::DEFAULT_SHOW_BELOW : $below;
		}

		if ( isset( $field['options'] ) && is_array( $field['options'] ) ) {
			foreach ( $field['options'] as $index => $option ) {
				if ( is_array( $option ) && array_key_exists( 'places', $option ) ) {
					$field['options'][ $index ]['places'] = self::places( $option['places'] );
				}
			}
		}

		return $field;
	}

	/**
	 * Impostazioni dei posti di un campo a scelta, nella forma completa.
	 *
	 * @param array<string, mixed> $field Campo.
	 * @return array{enabled: bool, date_field: string, quantity_field: string, show: string, show_below: int, options: array<int, int|string>}
	 *         `options`: posti per indice di opzione (`''` = illimitati).
	 */
	public static function read( array $field ): array {
		$normalized = self::normalize(
			array_merge(
				array(
					'places_enabled'        => false,
					'places_date_field'     => '',
					'places_quantity_field' => '',
					'places_show'           => 'below',
					'places_show_below'     => self::DEFAULT_SHOW_BELOW,
				),
				$field
			)
		);
		$options    = array();

		foreach ( array_values( is_array( $normalized['options'] ?? null ) ? $normalized['options'] : array() ) as $index => $option ) {
			$options[ $index ] = is_array( $option ) ? self::places( $option['places'] ?? '' ) : '';
		}

		return array(
			'enabled'        => in_array( (string) ( $field['type'] ?? '' ), self::CHOICE_TYPES, true ) && true === $normalized['places_enabled'],
			'date_field'     => (string) $normalized['places_date_field'],
			'quantity_field' => (string) $normalized['places_quantity_field'],
			'show'           => (string) $normalized['places_show'],
			'show_below'     => (int) $normalized['places_show_below'],
			'options'        => $options,
		);
	}

	/**
	 * Posti per giorno di un campo Data (`''` = nessun limite).
	 *
	 * @param array<string, mixed> $field Campo Data.
	 * @return int|string
	 */
	public static function day_places( array $field ) {
		return 'datemanual' === ( $field['type'] ?? '' ) ? self::places( $field['day_places'] ?? '' ) : '';
	}

	/**
	 * Chiave stabile di un'opzione: `md5` dell'etichetta, cioè del valore inviato (le opzioni non hanno un id).
	 *
	 * @param string $label Etichetta dell'opzione.
	 * @return string
	 */
	public static function option_key( string $label ): string {
		return md5( $label );
	}

	/**
	 * @param mixed $value Numero di posti grezzo.
	 * @return int|string Intero tra 0 e `MAX_PLACES`, oppure `''` (illimitati) per vuoto o non numerico.
	 */
	private static function places( $value ) {
		if ( is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^\s*\d+\s*$/', $value ) ) || ( is_float( $value ) && is_finite( $value ) && $value >= 0 ) ) {
			return max( 0, min( self::MAX_PLACES, (int) $value ) );
		}

		return '';
	}

	/**
	 * @param mixed $value Valore grezzo.
	 * @return bool
	 */
	private static function flag( $value ): bool {
		return true === $value || 1 === $value || '1' === $value || 'true' === $value;
	}

	/**
	 * @param mixed $value Id grezzo.
	 * @return string Id valido o vuoto.
	 */
	private static function field_id( $value ): string {
		return is_string( $value ) && 1 === preg_match( self::ID_PATTERN, $value ) ? $value : '';
	}
}
