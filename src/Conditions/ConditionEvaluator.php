<?php
/**
 * Valutazione della logica condizionale sui campi.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Conditions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Support\NumberNormalizer;

/**
 * Valuta la visibilità condizionale di un campo: 6 operatori
 * (`any`=compilato/non vuoto, `specific`=valore
 * specifico, `not`=diverso da, `greater`/`gte`/`less`=confronto numerico),
 * combinazione `AND`/`OR` tra più condizioni sullo stesso campo
 * (`cond_logic`), risoluzione **ricorsiva**: se il campo target di una
 * condizione è a sua volta condizionalmente nascosto, la condizione non può
 * essere soddisfatta — protezione contro un utente che
 * forzi via DevTools la visibilità di un campo dipendente da un altro campo
 * nascosto.
 *
 * Nessuna dipendenza da funzioni WordPress: eseguibile con PHPUnit puro.
 * Lato server è l'unico motore di visibilità (`Submission\VisibleFields`,
 * calcoli, notifiche). Il contratto della struttura dati
 * (`cond_logic`/`conditions[]`, ciascuna con `target`/`type`/`val`) è
 * definito qui e replicato in `assets/frontend/js/conditions.js`
 * (docs/ARCHITECTURE.md §4.8); i vettori condivisi di
 * `tests/fixtures/parity/` verificano che i due diano gli stessi esiti (M-06).
 *
 * `val`, per gli operatori `specific`/`not`, è una stringa con più valori
 * ammessi separati da virgola — coerente con l'unico input
 * testuale libero esposto per questi operatori in
 * `assets/admin/js/builder/conditions.js`.
 */
final class ConditionEvaluator {

	/**
	 * Indica se un campo è visibile, valutando ricorsivamente le sue
	 * condizioni (se ne ha) contro i valori inviati.
	 *
	 * @param array<string, mixed>                $field             Configurazione del campo (con eventuali `cond_logic`/`conditions`).
	 * @param array<string, array<string, mixed>> $fields_by_id      Tutti i campi di primo livello del formulario, indicizzati per id (target ammessi dalle condizioni — mai i sotto-campi di `text2col`, non selezionabili come target nel builder).
	 * @param array<string, mixed>                $submitted_values  Valori inviati, indicizzati per id di campo.
	 * @param array<string, bool>                 $visiting          Uso interno (guardia anti-ciclo nella ricorsione) — non passare un valore da chiamante esterno.
	 * @return bool
	 */
	public function is_field_visible( array $field, array $fields_by_id, array $submitted_values, array $visiting = array() ): bool {
		$field_id = (string) ( $field['id'] ?? '' );

		// Guardia anti-ciclo: se una catena di dipendenze tornasse su un campo
		// già in valutazione (configurazione errata del builder, non prevenuta
		// a monte), lo si considera visibile invece di ricorrere all'infinito —
		// difesa, non un caso atteso in una struttura valida.
		if ( '' !== $field_id && isset( $visiting[ $field_id ] ) ) {
			return true;
		}

		// RP-012 — un campo di una riga è nascosto se il suo gruppo è nascosto (`Form\RepeaterExpander`).
		$parent_id = (string) ( $field['_lf_parent'] ?? '' );

		if ( '' !== $parent_id && isset( $fields_by_id[ $parent_id ] ) && ! $this->is_field_visible( $fields_by_id[ $parent_id ], $fields_by_id, $submitted_values, $visiting ) ) {
			return false;
		}

		$conditions = (array) ( $field['conditions'] ?? array() );

		if ( array() === $conditions ) {
			return true;
		}

		if ( '' !== $field_id ) {
			$visiting[ $field_id ] = true;
		}

		$logic   = 'or' === ( $field['cond_logic'] ?? 'and' ) ? 'or' : 'and';
		$results = array();

		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) ) {
				continue;
			}

			$results[] = $this->evaluate_condition( $condition, $fields_by_id, $submitted_values, $visiting );
		}

		if ( array() === $results ) {
			return true;
		}

		return 'or' === $logic ? in_array( true, $results, true ) : ! in_array( false, $results, true );
	}

	/**
	 * @param array<string, mixed>                $condition         Una singola condizione (`target`/`type`/`val`).
	 * @param array<string, array<string, mixed>> $fields_by_id      Tutti i campi di primo livello, indicizzati per id.
	 * @param array<string, mixed>                $submitted_values  Valori inviati, indicizzati per id di campo.
	 * @param array<string, bool>                 $visiting          Guardia anti-ciclo, propagata dalla chiamata ricorsiva.
	 * @return bool
	 */
	private function evaluate_condition( array $condition, array $fields_by_id, array $submitted_values, array $visiting ): bool {
		$target_id = (string) ( $condition['target'] ?? '' );

		if ( '' === $target_id || ! isset( $fields_by_id[ $target_id ] ) ) {
			return false;
		}

		// Ricorsione: un campo che dipende da un target a sua volta nascosto
		// non può mai essere soddisfatto.
		if ( ! $this->is_field_visible( $fields_by_id[ $target_id ], $fields_by_id, $submitted_values, $visiting ) ) {
			return false;
		}

		$value = $submitted_values[ $target_id ] ?? '';
		$type  = (string) ( $condition['type'] ?? 'any' );
		$raw   = (string) ( $condition['val'] ?? '' );

		// RP-012 (d) — un gruppo ripetibile vale il numero di righe: lista di righe (dati salvati, notifiche) o numero
		// (forma espansa). "Qualsiasi valore" = almeno una riga; "valore specifico" `0` = nessuna riga.
		if ( 'repeater' === ( $fields_by_id[ $target_id ]['type'] ?? '' ) ) {
			$count = is_array( $value ) ? count( $value ) : ( is_numeric( $value ) ? max( 0, (int) $value ) : 0 );
			$value = 'any' === $type ? ( $count > 0 ? '1' : '' ) : (string) $count;
		}

		switch ( $type ) {
			case 'any':
				return self::is_filled( $value );

			case 'specific':
				return self::value_in_list( $value, $raw );

			case 'not':
				return ! self::value_in_list( $value, $raw );

			case 'greater':
				return self::to_float( $value ) > self::to_float( $raw );

			case 'gte':
				return self::to_float( $value ) >= self::to_float( $raw );

			case 'less':
				return self::to_float( $value ) < self::to_float( $raw );

			default:
				return false;
		}
	}

	/**
	 * @param mixed $value Valore inviato (stringa o array per i campi a scelta multipla).
	 * @return bool
	 */
	private static function is_filled( $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( '' !== trim( (string) $item ) ) {
					return true;
				}
			}

			return false;
		}

		return '' !== trim( (string) $value );
	}

	/**
	 * @param mixed  $value    Valore inviato (stringa o array).
	 * @param string $raw_list Lista di valori ammessi, separati da virgola.
	 * @return bool
	 */
	private static function value_in_list( $value, string $raw_list ): bool {
		$needles = array_values(
			array_filter(
				array_map( 'trim', explode( ',', $raw_list ) ),
				static function ( string $item ): bool {
					return '' !== $item;
				}
			)
		);

		if ( array() === $needles ) {
			return false;
		}

		$haystacks = is_array( $value )
			? array_map(
				static function ( $item ): string {
					return trim( (string) $item );
				},
				$value
			)
			: array( trim( (string) $value ) );

		foreach ( $haystacks as $haystack ) {
			if ( '' !== $haystack && in_array( $haystack, $needles, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param mixed $value Valore inviato (stringa o array — il primo elemento è usato per gli array).
	 * @return float
	 */
	private static function to_float( $value ): float {
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}

		// M-06 — stessa lettura del JS (`LFF.Numbers.parse()`): `1,5` vale 1,5; `10 kg` e `1e1` non sono numeri.
		return NumberNormalizer::parse( $value ) ?? 0.0;
	}
}
