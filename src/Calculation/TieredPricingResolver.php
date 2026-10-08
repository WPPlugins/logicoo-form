<?php
/**
 * Calcolo del prezzo a scaglioni di quantità per una singola opzione (SC-001 – SC-007).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Calculation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mirror strutturale di `TotalCalculator` per stile (docs/ARCHITECTURE.md
 * §15.3): nessuna dipendenza WordPress, eseguibile con PHPUnit puro. Consuma
 * solo opzioni già normalizzate da `Fields\ChoiceOptions::normalize()` —
 * `tiers` sempre ordinate per `min` crescente e già verificate coerenti
 * (`Sanitization\PricingTiersSanitizer::is_coherent()`); il chiamante
 * (`TotalCalculator`) non invoca mai questa classe per un'opzione con
 * `pricing_mode` diverso da `'tiered'`.
 *
 * Ritorna sempre `null`, non `0.0`, quando l'opzione non contribuisce per
 * costruzione (overflow bloccante raggiunto, prezzo di fascia assente) —
 * stessa distinzione esplicita già tracciata da LF-002 tra "nessun valore" e
 * "valore zero", estesa qui allo stesso principio.
 */
final class TieredPricingResolver {

	/**
	 * @param array<string, mixed> $option   Opzione normalizzata, con `tiers`/`tier_calc_mode`/`tier_overflow`.
	 * @param int                  $quantity Quantità sottomessa per il campo Quantità collegato.
	 * @return float|null Contributo dell'opzione per questa quantità, o `null` se non risolvibile.
	 */
	public static function resolve( array $option, int $quantity ): ?float {
		$tiers = array_values( (array) ( $option['tiers'] ?? array() ) );

		if ( array() === $tiers ) {
			return null;
		}

		$calc_mode  = (string) ( $option['tier_calc_mode'] ?? 'unit' );
		$overflow   = (string) ( $option['tier_overflow'] ?? 'block' );
		$last_index = count( $tiers ) - 1;

		if ( $quantity > $tiers[ $last_index ]['max'] ) {
			return 'extend' === $overflow ? self::price_for_reached_tier( $tiers, $last_index, $quantity, $calc_mode ) : null;
		}

		if ( $quantity < $tiers[0]['min'] ) {
			return 'extend' === $overflow ? self::price_below_first_tier( $tiers[0], $quantity, $calc_mode ) : null;
		}

		foreach ( $tiers as $index => $tier ) {
			if ( $quantity >= $tier['min'] && $quantity <= $tier['max'] ) {
				return self::price_for_reached_tier( $tiers, $index, $quantity, $calc_mode );
			}
		}

		// Difesa: non dovrebbe accadere se `is_coherent()` ha validato le fasce (nessun buco tra $tiers[0]['min'] e $tiers[$last_index]['max']).
		return null;
	}

	/**
	 * Prezzo per la fascia raggiunta da `$quantity` (o per l'ultima fascia, se
	 * `$quantity` la supera e `tier_overflow` è `'extend'` — il ramo
	 * `progressive` gestisce l'estensione per costruzione: `$upper` diventa
	 * `$quantity` invece del `max` nominale della fascia raggiunta).
	 *
	 * @param array<int, array{min: int, max: int, price: string|null}> $tiers         Tutte le fasce, ordinate per `min` crescente.
	 * @param int                                                       $reached_index Indice della fascia raggiunta (o dell'ultima, se estesa).
	 * @param int                                                       $quantity      Quantità sottomessa.
	 * @param string                                                    $calc_mode     `'unit'`|`'progressive'`|`'package'`.
	 * @return float|null
	 */
	private static function price_for_reached_tier( array $tiers, int $reached_index, int $quantity, string $calc_mode ): ?float {
		$price = $tiers[ $reached_index ]['price'];

		if ( null === $price ) {
			return null;
		}

		if ( 'package' === $calc_mode ) {
			return (float) $price;
		}

		if ( 'progressive' === $calc_mode ) {
			$total = 0.0;

			for ( $i = 0; $i <= $reached_index; $i++ ) {
				$tier_price = $tiers[ $i ]['price'];

				if ( null === $tier_price ) {
					continue;
				}

				$upper  = $i === $reached_index ? $quantity : $tiers[ $i ]['max'];
				$total += ( $upper - $tiers[ $i ]['min'] + 1 ) * (float) $tier_price;
			}

			return $total;
		}

		// 'unit', e qualunque valore non riconosciuto — stesso fallback già
		// applicato da `ChoiceOptions::normalize_tiered_pricing()` (§15.1),
		// qui riapplicato per difesa in profondità: questa classe non deve
		// fidarsi che il chiamante le passi sempre un'opzione già sanitizzata.
		return (float) $price * $quantity;
	}

	/**
	 * Quantità sotto il `min` della prima fascia, con `tier_overflow: 'extend'`
	 * — l'intera quantità è nella prima fascia estesa verso il basso, nessuna
	 * fascia precedente da sommare: `unit`/`progressive` coincidono qui
	 * (nessuna ragione di trattarli diversamente per un'unica fascia estesa
	 * senza limite inferiore), `package` resta il prezzo fisso della fascia.
	 *
	 * @param array{min: int, max: int, price: string|null} $first_tier Prima fascia (indice 0).
	 * @param int                                           $quantity   Quantità sottomessa.
	 * @param string                                        $calc_mode  `'unit'`|`'progressive'`|`'package'`.
	 * @return float|null
	 */
	private static function price_below_first_tier( array $first_tier, int $quantity, string $calc_mode ): ?float {
		if ( null === $first_tier['price'] ) {
			return null;
		}

		return 'package' === $calc_mode ? (float) $first_tier['price'] : (float) $first_tier['price'] * $quantity;
	}
}
