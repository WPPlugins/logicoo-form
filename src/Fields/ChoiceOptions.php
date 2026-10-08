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
 */
final class ChoiceOptions {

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
