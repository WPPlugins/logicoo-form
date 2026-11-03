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
	 * Operatori ammessi in una condizione (`Form\FormStructure` scarta le condizioni di pagina con un altro operatore).
	 *
	 * @var string[]
	 */
	public const OPERATORS = array( 'any', 'specific', 'not', 'greater', 'gte', 'less' );

	/**
	 * Campi nascosti per scelta di un addon (QC-009 bis), indicizzati per id: valgono come nascosti da una condizione.
	 *
	 * @var array<string, true>
	 */
	private array $forced_hidden;

	/**
	 * PC-SEC-1 — esiti già calcolati durante una valutazione (indicizzati per id di campo), `null` fuori da una
	 * valutazione. Senza questa memoria il costo raddoppia a ogni anello di una catena di condizioni (pagine il cui
	 * cancello ha due condizioni sulla pagina prima: 2^N).
	 *
	 * @var array<string, bool>|null
	 */
	private ?array $memo = null;

	/**
	 * Volte in cui la guardia anti-ciclo ha risposto durante la valutazione in corso: un esito si ricorda solo se il
	 * suo calcolo non l'ha mai attivata, perché solo allora non dipende dal percorso che l'ha raggiunto (in un ciclo
	 * l'esito di un campo cambia secondo il campo da cui si parte, come prima di questa memoria).
	 *
	 * @var int
	 */
	private int $guard_hits = 0;

	/**
	 * @param string[] $forced_hidden Id dei campi da considerare nascosti in ogni caso (`Submission\VisibleFields`).
	 */
	public function __construct( array $forced_hidden = array() ) {
		$this->forced_hidden = array_fill_keys( $forced_hidden, true );
	}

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
		// La memoria vale per una sola chiamata dall'esterno: campi e valori possono cambiare tra una chiamata e l'altra.
		if ( null !== $this->memo ) {
			return $this->field_visible( $field, $fields_by_id, $submitted_values, $visiting );
		}

		$this->memo       = array();
		$this->guard_hits = 0;

		try {
			return $this->field_visible( $field, $fields_by_id, $submitted_values, $visiting );
		} finally {
			$this->memo = null;
		}
	}

	/**
	 * Corpo di `is_field_visible()`, con la memoria degli esiti (PC-SEC-1).
	 *
	 * @param array<string, mixed>                $field            Configurazione del campo.
	 * @param array<string, array<string, mixed>> $fields_by_id     Tutti i campi di primo livello, indicizzati per id.
	 * @param array<string, mixed>                $submitted_values Valori inviati, indicizzati per id di campo.
	 * @param array<string, bool>                 $visiting         Guardia anti-ciclo.
	 * @return bool
	 */
	private function field_visible( array $field, array $fields_by_id, array $submitted_values, array $visiting ): bool {
		$field_id = (string) ( $field['id'] ?? '' );

		if ( '' !== $field_id && isset( $this->forced_hidden[ $field_id ] ) ) {
			return false;
		}

		if ( '' !== $field_id && isset( $this->memo[ $field_id ] ) ) {
			return $this->memo[ $field_id ];
		}

		// Guardia anti-ciclo: se una catena di dipendenze tornasse su un campo
		// già in valutazione (configurazione errata del builder, non prevenuta
		// a monte), lo si considera visibile invece di ricorrere all'infinito —
		// difesa, non un caso atteso in una struttura valida.
		if ( '' !== $field_id && isset( $visiting[ $field_id ] ) ) {
			++$this->guard_hits;

			return true;
		}

		$hits_before = $this->guard_hits;
		$visible     = $this->compute_visibility( $field, $field_id, $fields_by_id, $submitted_values, $visiting );

		if ( '' !== $field_id && $hits_before === $this->guard_hits ) {
			$this->memo[ $field_id ] = $visible;
		}

		return $visible;
	}

	/**
	 * Gruppo, cancello della pagina e condizioni proprie di un campo.
	 *
	 * @param array<string, mixed>                $field            Configurazione del campo.
	 * @param string                              $field_id         Id del campo (anche vuoto).
	 * @param array<string, array<string, mixed>> $fields_by_id     Tutti i campi di primo livello, indicizzati per id.
	 * @param array<string, mixed>                $submitted_values Valori inviati, indicizzati per id di campo.
	 * @param array<string, bool>                 $visiting         Guardia anti-ciclo.
	 * @return bool
	 */
	private function compute_visibility( array $field, string $field_id, array $fields_by_id, array $submitted_values, array $visiting ): bool {

		// RP-012 — un campo di una riga è nascosto se il suo gruppo è nascosto (`Form\RepeaterExpander`).
		$parent_id = (string) ( $field['_lf_parent'] ?? '' );

		if ( '' !== $parent_id && isset( $fields_by_id[ $parent_id ] ) && ! $this->field_visible( $fields_by_id[ $parent_id ], $fields_by_id, $submitted_values, $visiting ) ) {
			return false;
		}

		// PC-002 — un campo di una pagina nascosta è nascosto: le condizioni della pagina (`_lf_page`, messe da
		// `ServerValidationPipeline::flatten_fields()`) sono un cancello in più, con la stessa logica di quelle del campo.
		$page = $field['_lf_page'] ?? null;

		if ( is_array( $page ) && ! empty( $page['conditions'] ) ) {
			$page_key = '_lf_page:' . (int) ( $page['index'] ?? 0 );

			// Guardia anti-ciclo: una condizione di pagina che punta a un campo della stessa pagina (configurazione
			// segnalata dal builder) la considera soddisfatta invece di ricorrere all'infinito.
			if ( isset( $visiting[ $page_key ] ) ) {
				++$this->guard_hits;
			} elseif ( ! $this->conditions_hold( (array) $page['conditions'], (string) ( $page['cond_logic'] ?? 'and' ), $fields_by_id, $submitted_values, array( $page_key => true ) + $visiting ) ) {
				return false;
			}
		}

		$conditions = (array) ( $field['conditions'] ?? array() );

		if ( array() === $conditions ) {
			return true;
		}

		if ( '' !== $field_id ) {
			$visiting[ $field_id ] = true;
		}

		return $this->conditions_hold( $conditions, (string) ( $field['cond_logic'] ?? 'and' ), $fields_by_id, $submitted_values, $visiting );
	}

	/**
	 * Se un elenco di condizioni (di un campo o di una pagina) è soddisfatto, combinato con `and`/`or`.
	 *
	 * @param array<int, mixed>                   $conditions       Condizioni (`target`/`type`/`val`); voci non array ignorate.
	 * @param string                              $logic            `or`, altrimenti `and`.
	 * @param array<string, array<string, mixed>> $fields_by_id     Tutti i campi di primo livello, indicizzati per id.
	 * @param array<string, mixed>                $submitted_values Valori inviati, indicizzati per id di campo.
	 * @param array<string, bool>                 $visiting         Guardia anti-ciclo.
	 * @return bool `true` anche se non resta nessuna condizione valutabile.
	 */
	private function conditions_hold( array $conditions, string $logic, array $fields_by_id, array $submitted_values, array $visiting ): bool {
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
		if ( ! $this->field_visible( $fields_by_id[ $target_id ], $fields_by_id, $submitted_values, $visiting ) ) {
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
