<?php
/**
 * Normalizzazione delle opzioni dei campi a scelta (LF-001).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Sanitization\NumericValueSanitizer;
use LogicooForm\Sanitization\PricingTiersSanitizer;

/**
 * Un solo punto di normalizzazione per `options[]`, usato da
 * `RadioField`/`CheckboxField`/`SelectField::render()` (docs/ARCHITECTURE.md
 * §11.1) e da `Calculation\TotalCalculator` (LF-003) per il lookup del
 * valore. `options` accetta due forme indifferentemente: una stringa
 * semplice (l'etichetta è anche il valore) o un array associativo
 * `{label, value}` (`value` una stringa numerica opzionale).
 *
 * **Prezzo a scaglioni di quantità (SC-001 – SC-007, §15.1)**: 4 chiavi
 * aggiuntive — `pricing_mode`/`tiers`/`tier_calc_mode`/`tier_overflow` —
 * **sibling di `value`, mai un suo sostituto**, emesse **solo** quando
 * `pricing_mode: 'tiered'` è effettivamente configurato con fasce coerenti
 * (`PricingTiersSanitizer::is_coherent()`). Un'opzione a prezzo fisso (il
 * caso comune) resta un semplice `{label, value}`, senza chiavi in più.
 * Fasce strutturalmente incoerenti (sovrapposte o con
 * un buco — raggiungibile solo bypassando il builder, che le blocca già al
 * salvataggio, mai tramite il percorso normale) fanno degradare l'intera
 * opzione a prezzo fisso, non un errore fatale né un calcolo indefinito.
 *
 * **Dati degli addon (QC-002, dal 1.4.0)**: `options[i].addons[slug][chiave]`, solo scalari, letti con
 * `addon_data()`. `normalize()` non li restituisce mai: è anche la lista di ciò che arriva nella pagina pubblica
 * (`data-lf-fields`), e un addon (es. le risposte corrette di un quiz) decide da sé cosa mostrare.
 */
final class ChoiceOptions {

	/**
	 * Lunghezza massima di un valore di un addon, in caratteri.
	 *
	 * @var int
	 */
	public const MAX_ADDON_VALUE_CHARS = 200;

	/**
	 * Forma dell'id stabile di un'opzione (QM-C1, dal 1.10.0).
	 *
	 * @var string
	 */
	public const ID_PATTERN = '/^[a-z0-9]{8}$/';

	/**
	 * Id stabile di un'opzione (QM-C5). **API dal core 1.10.0.** Assegnato al salvataggio della struttura
	 * (`Form\OptionIds`), mai nella pagina pubblica: `normalize()` non lo restituisce.
	 *
	 * @param mixed $option Riga grezza di `options[]` (stringa o array).
	 * @return string Id valido, o stringa vuota (forma legacy, form non risalvato dalla 1.10.0).
	 */
	public static function option_id( $option ): string {
		$id = is_array( $option ) && isset( $option['id'] ) && is_string( $option['id'] ) ? $option['id'] : '';

		return 1 === preg_match( self::ID_PATTERN, $id ) ? $id : '';
	}

	/**
	 * Dati di un addon su un'opzione (QC-002). **API stabile dal core 1.4.0.**
	 *
	 * @param mixed  $option Riga grezza di `options[]` (stringa o array).
	 * @param string $addon  Slug dell'addon.
	 * @return array<string, string> Chiave => valore; vuoto se l'opzione non ne ha.
	 */
	public static function addon_data( $option, string $addon ): array {
		$raw = is_array( $option ) && isset( $option['addons'][ $addon ] ) && is_array( $option['addons'][ $addon ] ) ? $option['addons'][ $addon ] : array();

		return self::clean_addon_values( $raw );
	}

	/**
	 * Ripulisce `addons` di un'opzione al salvataggio della struttura (`Form\StructureSanitizer`), anche per gli addon
	 * non attivi: slug `/^[a-z0-9-]{1,64}$/`, chiavi `/^[a-z0-9_]{1,32}$/`, solo scalari, testo semplice.
	 *
	 * @param mixed $addons Valore grezzo di `options[i].addons`.
	 * @return array<string, array<string, string>>
	 */
	public static function sanitize_addons( $addons ): array {
		$clean = array();

		foreach ( is_array( $addons ) ? $addons : array() as $addon => $values ) {
			if ( ! is_string( $addon ) || 1 !== preg_match( '/^[a-z0-9-]{1,64}$/', $addon ) || ! is_array( $values ) ) {
				continue;
			}

			$values = self::clean_addon_values( $values );

			if ( array() !== $values ) {
				$clean[ $addon ] = $values;
			}
		}

		return $clean;
	}

	/**
	 * @param array<mixed, mixed> $values Valori grezzi di un addon.
	 * @return array<string, string>
	 */
	private static function clean_addon_values( array $values ): array {
		$clean = array();

		foreach ( $values as $key => $value ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z0-9_]{1,32}$/', $key ) || ! is_scalar( $value ) ) {
				continue;
			}

			$text = mb_substr( sanitize_text_field( is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value ), 0, self::MAX_ADDON_VALUE_CHARS );

			if ( '' !== $text ) {
				$clean[ $key ] = $text;
			}
		}

		return $clean;
	}

	/**
	 * @param array<int, mixed> $options Righe grezze di `options[]`, forma legacy o nuova mischiate.
	 * @return array<int, array{label: string, value: string|null}> Righe canoniche, con le 4 chiavi a scaglioni in più quando applicabile.
	 */
	public static function normalize( array $options ): array {
		$normalized = array();

		foreach ( $options as $option ) {
			if ( is_array( $option ) ) {
				$row = array(
					'label' => (string) ( $option['label'] ?? '' ),
					'value' => NumericValueSanitizer::sanitize_optional( $option['value'] ?? null ),
				);

				// ML — testo mostrato nella lingua del visitatore (`I18n\FormTexts`); `label` resta il valore inviato.
				if ( isset( $option['display_label'] ) && is_string( $option['display_label'] ) && '' !== $option['display_label'] ) {
					$row['display_label'] = $option['display_label'];
				}

				$tiered = self::normalize_tiered_pricing( $option );

				if ( null !== $tiered ) {
					$row = array_merge( $row, $tiered );
				}

				$normalized[] = $row;

				continue;
			}

			$normalized[] = array(
				'label' => (string) $option,
				'value' => null,
			);
		}

		return $normalized;
	}

	/**
	 * @param array<string, mixed> $option Riga grezza dell'opzione (forma array, mai la forma legacy stringa).
	 * @return array{pricing_mode: 'tiered', tiers: array<int, array{min: int, max: int, price: string|null}>, tier_calc_mode: string, tier_overflow: string}|null `null` se non in modalità a scaglioni, o se le fasce configurate non sono coerenti tra loro (degrado a prezzo fisso, §15.2).
	 */
	private static function normalize_tiered_pricing( array $option ): ?array {
		if ( 'tiered' !== ( $option['pricing_mode'] ?? '' ) ) {
			return null;
		}

		$tiers = PricingTiersSanitizer::sanitize( (array) ( $option['tiers'] ?? array() ) );

		if ( ! PricingTiersSanitizer::is_coherent( $tiers ) ) {
			return null;
		}

		$calc_mode = (string) ( $option['tier_calc_mode'] ?? '' );
		$overflow  = (string) ( $option['tier_overflow'] ?? '' );

		return array(
			'pricing_mode'   => 'tiered',
			'tiers'          => $tiers,
			'tier_calc_mode' => in_array( $calc_mode, array( 'unit', 'progressive', 'package' ), true ) ? $calc_mode : 'unit',
			'tier_overflow'  => in_array( $overflow, array( 'block', 'extend' ), true ) ? $overflow : 'block',
		);
	}
}
