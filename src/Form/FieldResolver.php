<?php
/**
 * Campi di primo livello sostituiti da un addon nelle letture di esecuzione.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\FieldTypeRegistry;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Logging\Logger;

/**
 * SR-001…SR-004 (`docs/SPECIFICATION.md` §45, `docs/ARCHITECTURE.md` §45): passa ogni campo di primo livello di tutte
 * le pagine dal filtro `logicoo_form_resolve_field` e mette al suo posto i campi restituiti, con le stesse regole del
 * salvataggio. Un risultato non valido lascia il campo salvato così com'è. Senza filtri restituisce la stessa istanza.
 * Usata solo da `FormRepository::get_resolved_structure()`, che tiene il risultato in memoria.
 */
final class FieldResolver {

	/**
	 * Nome del filtro.
	 */
	public const FILTER = 'logicoo_form_resolve_field';

	/**
	 * Identifica le funzioni agganciate al filtro, per priorità (stessa idea di `FieldTypeRegistry`): cambia se un
	 * addon lo registra più tardi nella richiesta, così la struttura in memoria si ricalcola.
	 *
	 * @return string
	 */
	public static function signature(): string {
		global $wp_filter;

		if ( ! isset( $wp_filter[ self::FILTER ] ) || ! $wp_filter[ self::FILTER ] instanceof \WP_Hook ) {
			return '';
		}

		$signature = '';

		foreach ( $wp_filter[ self::FILTER ]->callbacks as $priority => $callbacks ) {
			$signature .= $priority . ':' . implode( ',', array_keys( $callbacks ) ) . ';';
		}

		return $signature;
	}

	/**
	 * @param FormStructure $structure Struttura salvata.
	 * @param int           $form_id   Id del form.
	 * @return FormStructure
	 */
	public static function resolve( FormStructure $structure, int $form_id ): FormStructure {
		if ( ! has_filter( self::FILTER ) ) {
			return $structure;
		}

		$used    = self::stored_ids( $structure );
		$pages   = $structure->pages();
		$changed = false;

		foreach ( $pages as $page_index => $page ) {
			$fields = array();

			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				if ( RepeaterField::TYPE === $field['type'] ) {
					$fields[] = $field;
					continue;
				}

				/**
				 * Campi che prendono il posto di un campo di primo livello nelle letture di esecuzione (pagina pubblica,
				 * invio, bozze, notifiche, PDF, Risposte, esito, privacy, `FormRepository::fields_by_id()`); builder e
				 * salvataggio vedono sempre il campo salvato. Ogni campo restituito passa dalle regole del salvataggio:
				 * tipo registrato e diverso da `repeater`, id valido e unico nel form (può riprendere quello del campo
				 * sostituito). Un risultato non valido lascia il campo salvato. Non chiamato per i gruppi ripetibili.
				 *
				 * @since 1.5.0
				 *
				 * @param array<int, array<string, mixed>> $fields  Campi al posto di `$field`, all'inizio `array( $field )`.
				 * @param array<string, mixed>             $field   Campo salvato.
				 * @param int                              $form_id Id del form.
				 */
				// Nome letterale (uguale a `self::FILTER`): Plugin Check controlla il prefisso solo su una stringa.
				$result = apply_filters( 'logicoo_form_resolve_field', array( $field ), $field, $form_id );

				if ( array( $field ) === $result ) {
					$fields[] = $field;
					continue;
				}

				$resolved = self::accept( $result, $field, $used );

				if ( null === $resolved ) {
					$fields[] = $field;
					continue;
				}

				$changed = true;

				foreach ( $resolved as $resolved_field ) {
					$fields[] = $resolved_field;
				}
			}

			$pages[ $page_index ]['fields'] = $fields;
		}

		return $changed ? FormStructure::from_array( array( 'pages' => $pages ) ) : $structure;
	}

	/**
	 * Controlla il risultato del filtro per un campo: tutto valido, oppure `null`.
	 *
	 * @param mixed                $result Valore restituito dal filtro.
	 * @param array<string, mixed> $field  Campo salvato.
	 * @param array<string, bool>  $used   Id usati nel form (aggiornato se il risultato è valido).
	 * @return array<int, array<string, mixed>>|null
	 */
	private static function accept( $result, array $field, array &$used ): ?array {
		if ( ! is_array( $result ) ) {
			self::log( 'the filter did not return an array' );

			return null;
		}

		foreach ( $result as $candidate ) {
			if ( ! is_array( $candidate ) ) {
				self::log( 'a returned field is not an array' );

				return null;
			}

			$type = (string) ( $candidate['type'] ?? '' );

			if ( RepeaterField::TYPE === $type || ! FieldTypeRegistry::has( $type ) ) {
				self::log( sprintf( 'field type "%s" is not registered or not allowed', $type ) );

				return null;
			}
		}

		// Gli id del campo sostituito si liberano solo per questo campo: un elemento può riprenderli.
		$own       = self::field_ids( $field );
		$available = array_diff_key( $used, $own );
		$clean     = StructureSanitizer::sanitize_resolved_fields( array_values( $result ), $available );

		if ( null === $clean ) {
			self::log( sprintf( 'a field replacing "%s" has an invalid or duplicate id', (string) $field['id'] ) );

			return null;
		}

		$normalized = FormStructure::from_array( array( 'pages' => array( array( 'fields' => $clean ) ) ) )->pages()[0]['fields'];

		if ( count( $normalized ) !== count( $clean ) ) {
			self::log( sprintf( 'a field replacing "%s" is malformed', (string) $field['id'] ) );

			return null;
		}

		// Gli id del campo sostituito restano riservati anche se nessun elemento li riprende.
		$used = $available + $own;

		return $normalized;
	}

	/**
	 * Id di tutti i campi della struttura salvata (pagine disattivate, sotto-campi e figli dei gruppi compresi).
	 *
	 * @param FormStructure $structure Struttura salvata.
	 * @return array<string, bool>
	 */
	private static function stored_ids( FormStructure $structure ): array {
		$used = array();

		foreach ( $structure->pages() as $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				$used += self::field_ids( $field );

				if ( RepeaterField::TYPE === $field['type'] ) {
					foreach ( (array) ( $field['fields'] ?? array() ) as $child ) {
						$used += self::field_ids( (array) $child );
					}
				}
			}
		}

		return $used;
	}

	/**
	 * Id di un campo e dei suoi sotto-campi (`text2col`).
	 *
	 * @param array<string, mixed> $field Campo.
	 * @return array<string, bool>
	 */
	private static function field_ids( array $field ): array {
		$ids = array( (string) ( $field['id'] ?? '' ) => true );

		foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
			if ( is_array( $sub ) && isset( $sub['id'] ) ) {
				$ids[ (string) $sub['id'] ] = true;
			}
		}

		return $ids;
	}

	/**
	 * Una riga nel log per richiesta, come `FieldTypeRegistry` per `logicoo_form_field_types`.
	 *
	 * @param string $reason Motivo.
	 * @return void
	 */
	private static function log( string $reason ): void {
		static $logged = false;

		if ( $logged ) {
			return;
		}

		$logged = true;
		Logger::error( sprintf( '%s: %s.', self::FILTER, $reason ) );
	}
}
