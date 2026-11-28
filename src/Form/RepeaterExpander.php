<?php
/**
 * Conversione fra la forma a righe e la forma espansa dei gruppi ripetibili.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\RepeaterField;
use LogicooForm\Support\EntryDataKeys;

/**
 * Due forme dello stesso dato (`ARCHITECTURE.md` §31.1):
 *
 * - **a righe**: il valore di un gruppo `G` è un array di righe nell'ordine di presentazione, ogni riga
 *   `{ id_figlio: valore }`. Dalla richiesta (`Submission\SubmissionRequest::value_for_field()`) le chiavi dell'array
 *   sono le chiavi delle righe inviate dal browser; nei dati salvati sono le posizioni 0…n-1;
 * - **espansa**: ogni figlio `C` di ogni riga `k` diventa un campo di primo livello con id `C__r{k}`, subito dopo il
 *   gruppo, e il valore del gruppo diventa il numero di righe. Validazione, visibilità, upload, firma e ripopolamento
 *   lavorano così su campi normali.
 *
 * I campi virtuali portano `_lf_parent` (id del gruppo), `_lf_child` (id del figlio), `_lf_row` (chiave della riga)
 * e `_lf_position` (posizione da 1): la presenza di `_lf_parent`, o di `_lf_rows` su un gruppo, rende `expand()`
 * idempotente. Il gruppo espanso porta `_lf_min`/`_lf_max` effettivi (con il tetto del plugin) e `_lf_rows` (chiavi
 * delle righe rimaste).
 *
 * Gemello JS: `assets/frontend/js/repeater-expand.js`, vettori in `tests/fixtures/parity/repeater.json`.
 */
final class RepeaterExpander {

	public const PARENT   = '_lf_parent';
	public const CHILD    = '_lf_child';
	public const ROW      = '_lf_row';
	public const POSITION = '_lf_position';

	/**
	 * VE — titolo della riga e etichetta del solo sotto-campo di un figlio virtuale: i messaggi d'errore usano
	 * l'etichetta del sotto-campo e l'elenco degli errori li precede col titolo della riga (docs/ARCHITECTURE.md §60.2).
	 */
	public const ROW_TITLE   = '_lf_row_title';
	public const CHILD_LABEL = '_lf_child_label';
	public const MIN         = '_lf_min';
	public const MAX         = '_lf_max';
	public const ROWS        = '_lf_rows';

	/**
	 * Nome del campo nascosto con le chiavi delle righe di un gruppo, nell'ordine (`lf_rows_{id}` = `"3,0,7"`).
	 *
	 * @var string
	 */
	public const ROWS_INPUT_PREFIX = 'lf_rows_';

	/**
	 * Chiave più alta accettata per una riga (il browser conta da 0 senza mai riusare una chiave nella pagina).
	 *
	 * @var int
	 */
	public const MAX_ROW_KEY = 999;

	/**
	 * Righe lette al massimo da una richiesta per un gruppo (RP-SEC-1): una più del tetto rigido, così un invio con
	 * troppe righe resta riconoscibile e rifiutato, ma nessuna richiesta fa costruire ed espandere 1000 righe.
	 *
	 * @var int
	 */
	public const MAX_REQUEST_ROWS = RepeaterField::HARD_CEILING + 1;

	/**
	 * Chiave della riga modello (`<template>`), mai inviata.
	 *
	 * @var string
	 */
	public const TEMPLATE_KEY = 'x';

	/**
	 * Id del campo virtuale di un figlio in una riga.
	 *
	 * @param string     $child_id Id del figlio.
	 * @param int|string $row_key  Chiave della riga (o `x` per il modello).
	 * @return string
	 */
	public static function virtual_id( string $child_id, $row_key ): string {
		return $child_id . '__r' . $row_key;
	}

	/**
	 * Chiavi delle righe inviate: solo interi da 0 a `MAX_ROW_KEY`, senza duplicati, nell'ordine ricevuto (RP-005: le
	 * chiavi non valide si scartano).
	 *
	 * @param mixed $raw Valore di `lf_rows_{id}`.
	 * @return int[]
	 */
	public static function parse_row_keys( $raw ): array {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return array();
		}

		$keys = array();

		foreach ( explode( ',', $raw, self::MAX_ROW_KEY + 2 ) as $part ) {
			$part = trim( $part );

			if ( 1 !== preg_match( '/^\d{1,3}$/', $part ) ) {
				continue;
			}

			$key = (int) $part;

			if ( ! in_array( $key, $keys, true ) ) {
				$keys[] = $key;

				if ( count( $keys ) >= self::MAX_REQUEST_ROWS ) {
					break;
				}
			}
		}

		return $keys;
	}

	/**
	 * Configurazione di un figlio come campo della riga `$row_key`: id virtuale e, per le Due colonne, sotto-campi
	 * virtuali (i nomi nel DOM devono essere unici per riga). Le condizioni restano quelle del figlio: le riscrive
	 * `expand()`, che conosce i fratelli.
	 *
	 * @param array<string, mixed> $child   Configurazione del figlio.
	 * @param int|string           $row_key Chiave della riga.
	 * @return array<string, mixed>
	 */
	public static function virtual_child( array $child, $row_key ): array {
		$child['id'] = self::virtual_id( (string) ( $child['id'] ?? '' ), $row_key );

		if ( isset( $child['sub'] ) && is_array( $child['sub'] ) ) {
			foreach ( $child['sub'] as $index => $sub ) {
				if ( is_array( $sub ) && '' !== (string) ( $sub['id'] ?? '' ) ) {
					$child['sub'][ $index ]['id'] = self::virtual_id( (string) $sub['id'], $row_key );
				}
			}
		}

		return $child;
	}

	/**
	 * Se la mappa dei campi è già in forma espansa.
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi indicizzati per id.
	 * @return bool
	 */
	public static function is_expanded( array $fields_by_id ): bool {
		foreach ( $fields_by_id as $field ) {
			// Anche un gruppo senza righe: dopo l'espansione porta `_lf_rows`.
			if ( isset( $field[ self::PARENT ] ) || isset( $field[ self::ROWS ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Forma espansa di campi e valori.
	 *
	 * @param array<string, array<string, mixed>>  $fields_by_id Campi di primo livello (`ServerValidationPipeline::flatten_fields()`).
	 * @param array<string, mixed>                 $submitted    Valori per id; per un gruppo, le righe (forma a righe).
	 * @param array{enabled?: bool, ceiling?: int} $options     `enabled`: funzione `repeater` accesa per il form (RP-001,
	 *                                                          default `true`); `ceiling`: tetto del plugin (RP-005).
	 * @return array{fields_by_id: array<string, array<string, mixed>>, submitted: array<string, mixed>}
	 */
	public static function expand( array $fields_by_id, array $submitted, array $options = array() ): array {
		if ( self::is_expanded( $fields_by_id ) ) {
			return array(
				'fields_by_id' => $fields_by_id,
				'submitted'    => $submitted,
			);
		}

		$enabled    = $options['enabled'] ?? true;
		$ceiling    = (int) ( $options['ceiling'] ?? RepeaterField::DEFAULT_CEILING );
		$group_of   = self::child_groups( $fields_by_id );
		$rows_of    = array();
		$out_fields = array();
		$out_values = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( $enabled && RepeaterField::TYPE === ( $field['type'] ?? '' ) ) {
				$rows_of[ (string) $field_id ] = isset( $submitted[ $field_id ] ) && is_array( $submitted[ $field_id ] ) ? array_keys( $submitted[ $field_id ] ) : array();
			}
		}

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( RepeaterField::TYPE !== ( $field['type'] ?? '' ) ) {
				// RP-013 — un figlio come sorgente di un Totale diventa una sorgente per riga.
				if ( in_array( $field['type'] ?? '', array( 'total', 'total_quantity' ), true ) && isset( $field['source_fields'] ) && is_array( $field['source_fields'] ) && array() !== $group_of ) {
					$field['source_fields'] = self::rewrite_sources( $field['source_fields'], $group_of, $rows_of );
				}

				$out_fields[ $field_id ] = $field;

				if ( array_key_exists( $field_id, $submitted ) ) {
					$out_values[ $field_id ] = $submitted[ $field_id ];
				}

				continue;
			}

			// RP-001 — funzione spenta: il gruppo e i suoi figli non esistono per l'invio.
			if ( ! $enabled ) {
				continue;
			}

			$rows                = isset( $submitted[ $field_id ] ) && is_array( $submitted[ $field_id ] ) ? $submitted[ $field_id ] : array();
			list( $min, $max )   = RepeaterField::bounds( $field, $ceiling );
			$field[ self::MIN ]  = $min;
			$field[ self::MAX ]  = $max;
			$field[ self::ROWS ] = array_map( 'intval', array_keys( $rows ) );
			unset( $field['fields'] );

			$out_fields[ $field_id ] = $field;
			$out_values[ $field_id ] = array() === $rows ? '' : (string) count( $rows );

			$children = self::children( $fields_by_id[ $field_id ] );
			$position = 0;

			foreach ( $rows as $row_key => $row ) {
				++$position;
				$row = is_array( $row ) ? $row : array();

				foreach ( $children as $child ) {
					$child_id = (string) $child['id'];
					$virtual  = self::virtual_child( $child, $row_key );

					$virtual['conditions']        = self::rewrite_conditions( (array) ( $child['conditions'] ?? array() ), (string) $field_id, $row_key, $group_of );
					$row_title                    = self::row_label( $fields_by_id[ $field_id ], $children, $row, $position );
					$virtual['label']             = $row_title . ' – ' . (string) ( $child['label'] ?? '' );
					$virtual[ self::ROW_TITLE ]   = $row_title;
					$virtual[ self::CHILD_LABEL ] = (string) ( $child['label'] ?? '' );
					$virtual[ self::PARENT ]      = (string) $field_id;
					$virtual[ self::CHILD ]       = $child_id;
					$virtual[ self::ROW ]         = (int) $row_key;
					$virtual[ self::POSITION ]    = $position;

					$out_fields[ $virtual['id'] ] = $virtual;
					$out_values[ $virtual['id'] ] = self::virtual_value( $child, $row[ $child_id ] ?? '', $row_key );
				}
			}
		}

		// Un campo esterno non può avere come bersaglio un figlio (RP-012, ambiguo): il suo id non esiste più nella
		// forma espansa, quindi la condizione non è mai soddisfatta senza bisogno di riscriverla.
		return array(
			'fields_by_id' => $out_fields,
			'submitted'    => $out_values,
		);
	}

	/**
	 * Forma espansa se i campi contengono gruppi in forma a righe, per chi riceve i campi del form così come sono
	 * (`Calculation\TotalCalculator::compute()` chiamato da un addon, dati salvati riletti da `EntryValueResolver`).
	 * Il campo `$field` è sostituito dalla sua versione espansa (sorgenti per riga, RP-013).
	 *
	 * @param array<string, mixed>                $field        Campo che chiede il calcolo.
	 * @param array<string, array<string, mixed>> $fields_by_id Campi di primo livello.
	 * @param array<string, mixed>                $values       Valori per id; per un gruppo, le righe.
	 * @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: array<string, mixed>}
	 */
	public static function ensure_expanded( array $field, array $fields_by_id, array $values ): array {
		$has_groups = false;

		foreach ( $fields_by_id as $candidate ) {
			if ( RepeaterField::TYPE === ( $candidate['type'] ?? '' ) ) {
				$has_groups = true;
				break;
			}
		}

		if ( ! $has_groups || self::is_expanded( $fields_by_id ) ) {
			return array( $field, $fields_by_id, $values );
		}

		$expanded = self::expand( $fields_by_id, self::rows_from_expanded_values( $fields_by_id, $values ) );
		$field_id = (string) ( $field['id'] ?? '' );

		return array( $expanded['fields_by_id'][ $field_id ] ?? $field, $expanded['fields_by_id'], $expanded['submitted'] );
	}

	/**
	 * Valori del browser in forma espansa (`LFF.Validation.collectValues()`: gruppo = numero di righe, figli
	 * `C__r{k}`) riportati alla forma a righe, per chi li passa insieme ai campi di primo livello (il campo Pagamento di
	 * Payments & Shop all'avvio del pagamento). Righe nell'ordine in cui compaiono le chiavi, senza le righe vuote oltre
	 * il minimo (`drop_empty_rows()`, come all'invio); se nessun figlio ha un valore (righe senza campi di dati) le righe
	 * sono tante quanto il numero del gruppo. I valori già in forma a righe restano come sono.
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi di primo livello.
	 * @param array<string, mixed>                $values       Valori per id.
	 * @return array<string, mixed>
	 */
	private static function rows_from_expanded_values( array $fields_by_id, array $values ): array {
		foreach ( $fields_by_id as $group_id => $group ) {
			$group_id = (string) $group_id;

			if ( RepeaterField::TYPE !== ( $group['type'] ?? '' ) || ( isset( $values[ $group_id ] ) && is_array( $values[ $group_id ] ) ) ) {
				continue;
			}

			$child_ids = array();

			foreach ( self::children( $group ) as $child ) {
				$child_ids[ (string) $child['id'] ] = true;
			}

			$rows = array();

			foreach ( $values as $key => $value ) {
				if ( ! preg_match( '/^(.+)__r(\d{1,3})$/', (string) $key, $match ) || ! isset( $child_ids[ $match[1] ] ) ) {
					continue;
				}

				$row_key = (int) $match[2];

				// RP-SEC-1 — come `parse_row_keys()`: al massimo una riga oltre il tetto rigido.
				if ( ! isset( $rows[ $row_key ] ) && count( $rows ) >= self::MAX_REQUEST_ROWS ) {
					unset( $values[ $key ] );
					continue;
				}

				if ( is_array( $value ) ) {
					$real = array();

					foreach ( $value as $sub_id => $sub_value ) {
						$real[ (string) preg_replace( '/__r' . $row_key . '$/', '', (string) $sub_id ) ] = $sub_value;
					}

					$value = $real;
				}

				$rows[ $row_key ][ $match[1] ] = $value;
				unset( $values[ $key ] );
			}

			if ( array() === $rows ) {
				// Righe senza campi di dati (solo File, Sezione, HTML): conta il numero del gruppo.
				$missing = min( self::row_count( $values[ $group_id ] ?? '' ), RepeaterField::HARD_CEILING );

				for ( $row_key = 0; $row_key < $missing; $row_key++ ) {
					$rows[ $row_key ] = array();
				}
			} else {
				// RP-010 — come all'invio: le righe vuote oltre il minimo non contano, così l'importo coincide con quello
				// che il core ricalcola sui dati inviati.
				list( $min ) = RepeaterField::bounds( $group, RepeaterField::HARD_CEILING );
				$rows        = self::drop_empty_rows( $group, $rows, $min );
			}

			$values[ $group_id ] = $rows;
		}

		return $values;
	}

	/**
	 * Numero di righe di un gruppo dal suo valore: lista di righe (forma a righe, dati salvati) o numero (forma
	 * espansa, vuoto con 0 righe).
	 *
	 * @param mixed $value Valore del gruppo.
	 * @return int
	 */
	public static function row_count( $value ): int {
		if ( is_array( $value ) ) {
			return count( $value );
		}

		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * Righe di un gruppo da scartare perché vuote oltre il minimo (RP-010): vuota = ogni figlio vuoto o uguale al
	 * valore che il controllo invia senza essere toccato, nessun file. Si scartano dalla fine, finché restano almeno
	 * `$min` righe.
	 *
	 * @param array<string, mixed>       $group     Configurazione del gruppo (con `fields`).
	 * @param array<int|string, mixed>   $rows      Righe nella forma a righe, per chiave.
	 * @param int                        $min       Minimo effettivo delle righe.
	 * @param callable(array): bool|null $has_files Riceve la configurazione virtuale di un figlio `file`, dice se porta un file.
	 * @return array<int|string, mixed> Righe rimaste, nello stesso ordine e con le stesse chiavi.
	 */
	public static function drop_empty_rows( array $group, array $rows, int $min, ?callable $has_files = null ): array {
		$children = self::children( $group );
		$keys     = array_reverse( array_keys( $rows ) );

		foreach ( $keys as $key ) {
			if ( count( $rows ) <= $min ) {
				break;
			}

			if ( self::is_row_empty( $children, is_array( $rows[ $key ] ) ? $rows[ $key ] : array(), $key, $has_files ) ) {
				unset( $rows[ $key ] );
			}
		}

		return $rows;
	}

	/**
	 * Forma a righe dei dati raccolti in forma espansa: i valori `C__r{k}` tornano nella riga del gruppo, righe
	 * rinumerate per posizione (da 0), informazioni accessorie in `_accessory["C__{posizione}"]` (da 1). Un gruppo
	 * senza valore (nascosto, spento) resta assente.
	 *
	 * @param array<string, mixed>                $entry_data   Dati raccolti in forma espansa.
	 * @param array<string, array<string, mixed>> $fields_by_id Campi in forma espansa.
	 * @return array<string, mixed>
	 */
	public static function fold( array $entry_data, array $fields_by_id ): array {
		$rows      = array();
		$accessory = isset( $entry_data[ EntryDataKeys::ACCESSORY ] ) && is_array( $entry_data[ EntryDataKeys::ACCESSORY ] ) ? $entry_data[ EntryDataKeys::ACCESSORY ] : array();

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( RepeaterField::TYPE === ( $field['type'] ?? '' ) && array_key_exists( $field_id, $entry_data ) ) {
				$rows[ (string) $field_id ] = array_fill( 0, count( (array) ( $field[ self::ROWS ] ?? array() ) ), array() );
			}
		}

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( ! isset( $field[ self::PARENT ] ) ) {
				continue;
			}

			$group    = (string) $field[ self::PARENT ];
			$child_id = (string) $field[ self::CHILD ];
			$index    = (int) $field[ self::POSITION ] - 1;

			if ( isset( $accessory[ $field_id ] ) ) {
				$accessory[ $child_id . '__' . ( $index + 1 ) ] = $accessory[ $field_id ];
				unset( $accessory[ $field_id ] );
			}

			if ( ! array_key_exists( $field_id, $entry_data ) ) {
				continue;
			}

			$value = $entry_data[ $field_id ];
			unset( $entry_data[ $field_id ] );

			if ( isset( $rows[ $group ][ $index ] ) ) {
				$rows[ $group ][ $index ][ $child_id ] = self::real_value( $field, $value );
			}
		}

		foreach ( $rows as $group => $group_rows ) {
			$entry_data[ $group ] = $group_rows;
		}

		if ( array() !== $accessory ) {
			$entry_data[ EntryDataKeys::ACCESSORY ] = $accessory;
		}

		return $entry_data;
	}

	/**
	 * Titolo di una riga (RP-007): `item_title` con `{n}` = posizione e `{id_figlio}` = valore testuale del figlio
	 * nella riga; vuoto vale "Item {n}".
	 *
	 * @param array<string, mixed>             $group    Configurazione del gruppo.
	 * @param array<int, array<string, mixed>> $children Figli del gruppo.
	 * @param array<string, mixed>             $row      Valori grezzi della riga.
	 * @param int                              $position Posizione della riga, da 1.
	 * @return string
	 */
	public static function row_label( array $group, array $children, array $row, int $position ): string {
		$title = str_replace( '{n}', (string) $position, RepeaterField::item_title( $group ) );

		foreach ( $children as $child ) {
			$child_id = (string) $child['id'];
			$value    = $row[ $child_id ] ?? '';

			if ( false !== strpos( $title, '{' . $child_id . '}' ) ) {
				$title = str_replace( '{' . $child_id . '}', is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '', $title );
			}
		}

		return trim( $title );
	}

	/**
	 * Figli validi di un gruppo, con id.
	 *
	 * @param array<string, mixed> $group Configurazione del gruppo.
	 * @return array<int, array<string, mixed>>
	 */
	public static function children( array $group ): array {
		$children = array();

		foreach ( (array) ( $group['fields'] ?? array() ) as $child ) {
			if ( is_array( $child ) && '' !== (string) ( $child['id'] ?? '' ) && RepeaterField::accepts_child_type( (string) ( $child['type'] ?? '' ) ) ) {
				$children[] = $child;
			}
		}

		return $children;
	}

	/**
	 * Id del figlio → id del suo gruppo, per tutti i gruppi.
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi di primo livello.
	 * @return array<string, string>
	 */
	private static function child_groups( array $fields_by_id ): array {
		$map = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( RepeaterField::TYPE !== ( $field['type'] ?? '' ) ) {
				continue;
			}

			foreach ( self::children( $field ) as $child ) {
				$map[ (string) $child['id'] ] = (string) $field_id;
			}
		}

		return $map;
	}

	/**
	 * Condizioni di un figlio in una riga (RP-012): bersaglio nella stessa riga → `T__r{k}`; in un altro gruppo →
	 * nessun bersaglio (mai soddisfatta); esterno → invariato.
	 *
	 * @param array<int, mixed>     $conditions Condizioni del figlio.
	 * @param string                $group_id   Id del gruppo.
	 * @param int|string            $row_key    Chiave della riga.
	 * @param array<string, string> $group_of   Id del figlio → id del gruppo.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rewrite_conditions( array $conditions, string $group_id, $row_key, array $group_of ): array {
		$out = array();

		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) ) {
				continue;
			}

			$target = (string) ( $condition['target'] ?? '' );

			if ( isset( $group_of[ $target ] ) ) {
				$condition['target'] = $group_of[ $target ] === $group_id ? self::virtual_id( $target, $row_key ) : '';
			}

			$out[] = $condition;
		}

		return $out;
	}

	/**
	 * Sorgenti di un Totale o Totale quantità (RP-013): un figlio `C` di `G` diventa una sorgente `C__r{k}` per ogni
	 * riga, con il moltiplicatore `Q__r{k}` se `Q` è nella stessa riga, `Q` se esterno, nessuno se in un altro gruppo
	 * o se è `G` stesso (il numero di righe moltiplica solo le sorgenti esterne). Una sorgente esterna resta com'è:
	 * `G` come moltiplicatore o come sorgente del Totale quantità vale il numero di righe.
	 *
	 * @param array<int, mixed>     $sources  Righe `{field_id, quantity_field_id}`.
	 * @param array<string, string> $group_of Id del figlio → id del gruppo.
	 * @param array<string, int[]>  $rows_of  Id del gruppo → chiavi delle righe.
	 * @return array<int, mixed>
	 */
	private static function rewrite_sources( array $sources, array $group_of, array $rows_of ): array {
		$out = array();

		foreach ( $sources as $source ) {
			$source_id = is_array( $source ) ? (string) ( $source['field_id'] ?? '' ) : '';

			if ( ! isset( $group_of[ $source_id ] ) ) {
				$out[] = $source;
				continue;
			}

			$group       = $group_of[ $source_id ];
			$quantity_id = (string) ( $source['quantity_field_id'] ?? '' );

			foreach ( $rows_of[ $group ] ?? array() as $row_key ) {
				$row_source             = $source;
				$row_source['field_id'] = self::virtual_id( $source_id, $row_key );

				if ( isset( $group_of[ $quantity_id ] ) ) {
					$row_source['quantity_field_id'] = $group_of[ $quantity_id ] === $group ? self::virtual_id( $quantity_id, $row_key ) : '';
				} elseif ( $quantity_id === $group ) {
					$row_source['quantity_field_id'] = '';
				}

				$out[] = $row_source;
			}
		}

		return $out;
	}

	/**
	 * Valore di un figlio nella forma espansa: per le Due colonne le chiavi diventano i sotto-campi virtuali.
	 *
	 * @param array<string, mixed> $child   Configurazione del figlio.
	 * @param mixed                $value   Valore grezzo nella riga.
	 * @param int|string           $row_key Chiave della riga.
	 * @return mixed
	 */
	private static function virtual_value( array $child, $value, $row_key ) {
		if ( 'text2col' !== ( $child['type'] ?? '' ) || ! is_array( $value ) ) {
			return $value;
		}

		$out = array();

		foreach ( $value as $sub_id => $sub_value ) {
			$out[ self::virtual_id( (string) $sub_id, $row_key ) ] = $sub_value;
		}

		return $out;
	}

	/**
	 * Valore salvato di un campo virtuale con gli id reali (Due colonne: sotto-campi senza il suffisso della riga).
	 *
	 * @param array<string, mixed> $field Campo virtuale.
	 * @param mixed                $value Valore sanitizzato.
	 * @return mixed
	 */
	private static function real_value( array $field, $value ) {
		if ( 'text2col' !== ( $field['type'] ?? '' ) || ! is_array( $value ) ) {
			return $value;
		}

		$suffix = '__r' . (string) $field[ self::ROW ];
		$out    = array();

		foreach ( $value as $sub_id => $sub_value ) {
			$sub_id = (string) $sub_id;
			$real   = substr( $sub_id, -strlen( $suffix ) ) === $suffix ? substr( $sub_id, 0, -strlen( $suffix ) ) : $sub_id;

			$out[ $real ] = $sub_value;
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $children  Figli del gruppo.
	 * @param array<string, mixed>             $row       Valori grezzi della riga.
	 * @param int|string                       $row_key   Chiave della riga.
	 * @param callable(array): bool|null       $has_files Vedi `drop_empty_rows()`.
	 * @return bool
	 */
	private static function is_row_empty( array $children, array $row, $row_key, ?callable $has_files ): bool {
		foreach ( $children as $child ) {
			$type = (string) ( $child['type'] ?? '' );

			if ( 'file' === $type ) {
				if ( null !== $has_files && $has_files( self::virtual_child( $child, $row_key ) ) ) {
					return false;
				}

				continue;
			}

			// Il visitatore non tocca un campo nascosto (WD-C2): il suo valore non rende piena una riga.
			if ( in_array( $type, array( 'section', 'html', 'hidden' ), true ) ) {
				continue;
			}

			if ( ! self::is_pristine( $child, $row[ (string) $child['id'] ] ?? '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Se un valore è quello che il controllo invia senza essere toccato: vuoto, oppure il valore iniziale del tipo
	 * (Quantità, Valutazione a slider, URL, Ora a tendine).
	 *
	 * @param array<string, mixed> $child Configurazione del figlio.
	 * @param mixed                $value Valore grezzo.
	 * @return bool
	 */
	private static function is_pristine( array $child, $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( ! is_scalar( $item ) || '' !== trim( (string) $item ) ) {
					return false;
				}
			}

			return true;
		}

		if ( ! is_scalar( $value ) && null !== $value ) {
			return false;
		}

		$value = trim( (string) $value );

		if ( '' === $value ) {
			return true;
		}

		$untouched = self::untouched_value( $child );

		if ( null === $untouched ) {
			return false;
		}

		return is_numeric( $untouched ) && is_numeric( $value ) ? (float) $untouched === (float) $value : $untouched === $value;
	}

	/**
	 * Valore che il controllo di un tipo invia senza essere toccato, se non è vuoto: Quantità (predefinito), Valutazione
	 * a slider, URL predefinito, Ora a tendine. Lo usa anche il frontend (`untouched` nella configurazione,
	 * `repeater-expand.js`) per la stessa regola delle righe vuote.
	 *
	 * @param array<string, mixed> $child Configurazione del campo.
	 * @return string|null
	 */
	public static function untouched_value( array $child ): ?string {
		switch ( (string) ( $child['type'] ?? '' ) ) {
			case 'quantity':
				return (string) (float) ( $child['qty_default'] ?? 0 );

			case 'rating':
				return 'slider' === ( $child['rating_mode'] ?? 'stars' ) ? (string) (int) ( $child['rating_slider_default'] ?? 1 ) : null;

			case 'url':
				$default = trim( (string) ( $child['default_value'] ?? '' ) );

				return '' === $default ? null : $default;

			case 'time':
				if ( 'text' === ( $child['time_mode'] ?? 'select' ) ) {
					return null;
				}

				return '12' === (string) ( $child['time_format'] ?? '24' ) ? '01:00 AM' : '00:00';
		}

		return null;
	}
}
