<?php
/**
 * Sanitizzazione delle fasce di prezzo per opzione (SC-001 – SC-007).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Sanitization;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Servizio di sanitizzazione (§4.10/§15.1 di docs/ARCHITECTURE.md), stesso
 * stile di `NumericValueSanitizer` — nessuna dipendenza
 * da funzioni WordPress, testabile in isolamento.
 *
 * Due responsabilità distinte, deliberatamente non unificate (§15.1): `sanitize()`
 * valida solo la forma di ogni riga presa singolarmente (min/max numerici,
 * min ≤ max), `is_coherent()` valida la relazione tra righe già sanitizzate
 * (nessuna sovrapposizione, nessun intervallo scoperto). Il chiamante
 * (`Fields\ChoiceOptions::normalize()`, §15.1/§15.2) decide cosa fare se
 * `is_coherent()` fallisce — questa classe non lo decide da sola.
 */
final class PricingTiersSanitizer {

	/**
	 * @param array<int, mixed> $raw_tiers Righe grezze `{min, max, price}`.
	 * @return array<int, array{min: int, max: int, price: string|null}> Righe canoniche, ordinate per `min` crescente.
	 */
	public static function sanitize( array $raw_tiers ): array {
		$rows = array();

		foreach ( $raw_tiers as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}

			if ( ! is_numeric( $raw['min'] ?? null ) || ! is_numeric( $raw['max'] ?? null ) ) {
				continue;
			}

			$min = (int) $raw['min'];
			$max = (int) $raw['max'];

			if ( $min > $max ) {
				continue;
			}

			$rows[] = array(
				'min'   => $min,
				'max'   => $max,
				'price' => NumericValueSanitizer::sanitize_optional( $raw['price'] ?? null ),
			);
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return $a['min'] <=> $b['min'];
			}
		);

		return $rows;
	}

	/**
	 * Vero se le righe (già sanitizzate e ordinate da `sanitize()`) coprono un
	 * intervallo di quantità continuo senza sovrapposizioni né buchi — ogni
	 * fascia deve iniziare esattamente un'unità dopo la fine della precedente.
	 * Almeno una fascia è richiesta (SC-002): un elenco vuoto non è coerente.
	 *
	 * @param array<int, array{min: int, max: int, price: string|null}> $tiers Righe già sanitizzate da `sanitize()`.
	 * @return bool
	 */
	public static function is_coherent( array $tiers ): bool {
		if ( array() === $tiers ) {
			return false;
		}

		$previous_max = null;

		foreach ( $tiers as $tier ) {
			if ( null !== $previous_max && $tier['min'] !== $previous_max + 1 ) {
				return false;
			}

			$previous_max = $tier['max'];
		}

		return true;
	}
}
