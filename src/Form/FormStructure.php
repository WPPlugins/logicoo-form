<?php
/**
 * Struttura di un formulario (pagine → campi).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Conditions\ConditionEvaluator;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Sanitization\NumericValueSanitizer;

/**
 * Value object che rappresenta la struttura di un formulario, con
 * (de)serializzazione da/verso JSON e validazione di forma (non di
 * contenuto business) al caricamento — vedi docs/ARCHITECTURE.md §4.6.
 * Un campo con `id` malformato o senza `type` viene scartato silenziosamente
 * qui, in un solo punto, invece che ripetuto in output/submission.
 *
 * Nessuna dipendenza da funzioni WordPress eccetto `to_json()`
 * (`wp_json_encode()`, convenzione WPCS) — il resto è testabile con
 * PHPUnit puro.
 */
final class FormStructure {

	/**
	 * @var array<int, array<string, mixed>>
	 */
	private array $pages;

	/**
	 * @param array<int, array<string, mixed>> $pages Pagine già normalizzate.
	 */
	private function __construct( array $pages ) {
		$this->pages = $pages;
	}

	/**
	 * Costruisce la struttura da un array grezzo (es. decodificato da JSON),
	 * normalizzando pagine e campi e scartando quanto malformato. Se non
	 * risulta nessuna pagina valida, ricade su una singola pagina vuota
	 * (`{"pages":[{"title":"","fields":[]}]}`).
	 *
	 * @param array<string, mixed> $data Dati grezzi (tipicamente con chiave `pages`).
	 * @return self
	 */
	public static function from_array( array $data ): self {
		$pages = array();

		foreach ( (array) ( $data['pages'] ?? array() ) as $page ) {
			if ( is_array( $page ) ) {
				$pages[] = self::normalize_page( $page );
			}
		}

		if ( array() === $pages ) {
			$pages[] = self::empty_page();
		}

		return new self( $pages );
	}

	/**
	 * Costruisce la struttura da una stringa JSON (formato di storage in
	 * `_logicoo_form_structure`). Una stringa vuota o JSON non valido
	 * producono la stessa struttura di fallback di `from_array( array() )`.
	 *
	 * @param string $json Stringa JSON, tipicamente letta da post meta.
	 * @return self
	 */
	public static function from_json( string $json ): self {
		if ( '' === trim( $json ) ) {
			return self::from_array( array() );
		}

		$decoded = json_decode( $json, true );

		return self::from_array( is_array( $decoded ) ? $decoded : array() );
	}

	/**
	 * Struttura vuota (un formulario appena creato).
	 *
	 * @return self
	 */
	public static function empty_structure(): self {
		return new self( array( self::empty_page() ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array( 'pages' => $this->pages );
	}

	/**
	 * Serializza in JSON per il salvataggio in post meta.
	 *
	 * @return string
	 */
	public function to_json(): string {
		return (string) wp_json_encode( $this->to_array() );
	}

	/**
	 * Tutte le pagine, attive e disattivate.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function pages(): array {
		return $this->pages;
	}

	/**
	 * Solo le pagine attive, nello stesso ordine: una pagina disattivata è
	 * completamente invisibile a chiunque consumi questo metodo (frontend,
	 * submission), non solo "nascosta" — applicato da un solo posto invece
	 * di più implementazioni parallele (vedi docs/ARCHITECTURE.md §4.6).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function active_pages(): array {
		return array_values(
			array_filter(
				$this->pages,
				static function ( array $page ): bool {
					return empty( $page['disabled'] );
				}
			)
		);
	}

	/**
	 * Tutti i campi delle pagine attive, compresi i figli dei gruppi ripetibili subito dopo il loro gruppo, ciascuno
	 * con `_lf_group` = id del gruppo (vuoto per i campi di primo livello). Per chi deve vedere anche i figli: unicità
	 * degli id, selettori del builder, importazione (`ARCHITECTURE.md` §31.2). `flatten_fields()` resta invece al primo
	 * livello.
	 *
	 * @return array<string, array<string, mixed>> Campi indicizzati per id.
	 */
	public function all_fields_deep(): array {
		$fields = array();

		foreach ( $this->active_pages() as $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				$fields[ (string) $field['id'] ] = array_merge( $field, array( '_lf_group' => '' ) );

				if ( RepeaterField::TYPE !== $field['type'] ) {
					continue;
				}

				foreach ( (array) ( $field['fields'] ?? array() ) as $child ) {
					$fields[ (string) $child['id'] ] = array_merge( $child, array( '_lf_group' => (string) $field['id'] ) );
				}
			}
		}

		return $fields;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function empty_page(): array {
		return array(
			'title'    => '',
			'disabled' => false,
			'fields'   => array(),
		);
	}

	/**
	 * @param array<string, mixed> $page Pagina grezza.
	 * @return array<string, mixed>
	 */
	private static function normalize_page( array $page ): array {
		$fields = array();

		foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
			$normalized = self::normalize_field( $field );

			if ( null !== $normalized ) {
				$fields[] = $normalized;
			}
		}

		$normalized = array(
			'title'    => is_string( $page['title'] ?? null ) ? $page['title'] : '',
			'disabled' => ! empty( $page['disabled'] ),
			'fields'   => $fields,
		);

		// ML — id stabile della pagina (`PageIds`), solo se c'è: le strutture salvate prima restano com'erano.
		if ( is_string( $page['id'] ?? null ) && 1 === preg_match( PageIds::PATTERN, $page['id'] ) ) {
			$normalized = array( 'id' => $page['id'] ) + $normalized;
		}

		// PC-001 — condizioni della pagina, solo se ce ne sono: senza, la struttura salvata resta quella di prima.
		$conditions = self::normalize_page_conditions( $page['conditions'] ?? null );

		if ( array() !== $conditions ) {
			$normalized['cond_logic'] = 'or' === ( $page['cond_logic'] ?? 'and' ) ? 'or' : 'and';
			$normalized['conditions'] = $conditions;
		}

		return $normalized;
	}

	/**
	 * PC-002 — cancello di una pagina attiva per i suoi campi (`_lf_page`, lato server e nella configurazione del
	 * client): `{ index, cond_logic, conditions }`, oppure `null` se la pagina non ha condizioni.
	 *
	 * @param array<string, mixed> $page  Pagina normalizzata.
	 * @param int                  $index Posizione tra le pagine attive (`data-logicoo-form-page` in pagina).
	 * @return array{index: int, cond_logic: string, conditions: array<int, array<string, string>>}|null
	 */
	public static function page_gate( array $page, int $index ): ?array {
		if ( empty( $page['conditions'] ) || ! is_array( $page['conditions'] ) ) {
			return null;
		}

		return array(
			'index'      => $index,
			'cond_logic' => 'or' === ( $page['cond_logic'] ?? 'and' ) ? 'or' : 'and',
			'conditions' => array_values( $page['conditions'] ),
		);
	}

	/**
	 * Condizioni di una pagina nella forma di quelle dei campi (`{ target, type, val }`, stringhe); una voce senza
	 * destinazione o con un operatore sconosciuto si scarta.
	 *
	 * @param mixed $conditions Condizioni grezze.
	 * @return array<int, array{target: string, type: string, val: string}>
	 */
	private static function normalize_page_conditions( $conditions ): array {
		$clean = array();

		foreach ( is_array( $conditions ) ? $conditions : array() as $condition ) {
			if ( ! is_array( $condition ) || ! is_string( $condition['target'] ?? null ) || '' === $condition['target'] ) {
				continue;
			}

			$type = is_string( $condition['type'] ?? null ) ? $condition['type'] : 'any';

			if ( ! in_array( $type, ConditionEvaluator::OPERATORS, true ) ) {
				continue;
			}

			$clean[] = array(
				'target' => $condition['target'],
				'type'   => $type,
				'val'    => is_scalar( $condition['val'] ?? null ) ? (string) $condition['val'] : '',
			);
		}

		return $clean;
	}

	/**
	 * @param mixed $field    Campo grezzo.
	 * @param bool  $in_group Se il campo è un figlio di un gruppo ripetibile (RP-003).
	 * @return array<string, mixed>|null `null` se il campo va scartato (id malformato, tipo assente o non ammesso nel gruppo).
	 */
	private static function normalize_field( $field, bool $in_group = false ): ?array {
		if ( ! is_array( $field ) ) {
			return null;
		}

		$id   = (string) ( $field['id'] ?? '' );
		$type = (string) ( $field['type'] ?? '' );

		if ( '' === $type || ! self::is_valid_field_id( $id ) ) {
			return null;
		}

		// RP-003 — un figlio di un tipo non ammesso (gruppo annidato, totale) si scarta come un campo malformato.
		if ( $in_group && ! RepeaterField::accepts_child_type( $type ) ) {
			return null;
		}

		$field['id']   = $id;
		$field['type'] = $type;

		if ( RepeaterField::TYPE === $type ) {
			$children = array();

			foreach ( (array) ( $field['fields'] ?? array() ) as $child ) {
				$normalized = self::normalize_field( $child, true );

				if ( null !== $normalized ) {
					$children[] = $normalized;
				}
			}

			$field['fields'] = $children;
		}

		if ( 'text2col' === $type && ! self::has_valid_sub_fields( $field ) ) {
			return null;
		}

		if ( in_array( $type, array( 'radio', 'checkbox', 'select' ), true ) && isset( $field['options'] ) ) {
			$field['options'] = self::sanitize_choice_options( (array) $field['options'] );
		}

		return $field;
	}

	/**
	 * Sanitizzazione strutturale del valore numerico opzionale per opzione
	 * (LF-002) — unico punto per i 3 tipi a scelta, stesso principio di
	 * `is_valid_field_id()` sopra. Una riga in forma semplice (stringa) resta
	 * invariata; una riga `{label, value}` con un valore non numerico è
	 * silenziosamente ricondotta a `value: null`, non fa fallire il
	 * salvataggio dell'intera struttura (docs/ARCHITECTURE.md §11.1).
	 *
	 * @param array<int, mixed> $options Righe grezze di `options[]`.
	 * @return array<int, mixed>
	 */
	private static function sanitize_choice_options( array $options ): array {
		return array_map(
			static function ( $option ) {
				if ( ! is_array( $option ) ) {
					return $option;
				}

				$option['value'] = NumericValueSanitizer::sanitize_optional( $option['value'] ?? null );

				return $option;
			},
			$options
		);
	}

	/**
	 * Un campo `text2col` è strutturalmente valido solo con esattamente 2
	 * sotto-campi, ciascuno con un id valido — l'invariante "2 sotto-campi
	 * indipendenti" è più facile da garantire scartando l'intero
	 * campo se non rispettata, piuttosto che tenerne uno solo (che
	 * romperebbe il layout a 2 colonne fisse del tipo).
	 *
	 * @param array<string, mixed> $field Campo `text2col` già con id/type normalizzati.
	 * @return bool
	 */
	private static function has_valid_sub_fields( array $field ): bool {
		$sub = (array) ( $field['sub'] ?? array() );

		if ( 2 !== count( $sub ) ) {
			return false;
		}

		foreach ( $sub as $sub_field ) {
			if ( ! is_array( $sub_field ) || ! self::is_valid_field_id( (string) ( $sub_field['id'] ?? '' ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Valida il formato dell'identificativo di un campo.
	 *
	 * @param string $id Identificativo del campo.
	 * @return bool
	 */
	private static function is_valid_field_id( string $id ): bool {
		return 1 === preg_match( '/^[a-zA-Z0-9_\-]{1,64}$/', $id );
	}
}
