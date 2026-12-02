<?php
/**
 * Opzioni effettive di un campo a scelta, decise da un addon (WD-C5).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\ChoiceOptions;
use LogicooForm\Logging\Logger;
use LogicooForm\Sanitization\SubmittedTextSanitizer;

/**
 * Stesso filtro alla stampa della pagina e all'invio, così il valore scelto si valida contro le opzioni mostrate
 * (`docs/ARCHITECTURE.md` §52.2). Vale anche per i figli dei gruppi ripetibili. Senza filtri il campo resta identico.
 * Il valore salvato di una scelta è la sua etichetta (P-19): le risposte già salvate non dipendono dalle opzioni attuali.
 */
final class EffectiveChoices {

	/**
	 * Nome del filtro.
	 */
	public const FILTER = 'logicoo_form_field_choices';

	/**
	 * Opzioni accettate per campo.
	 */
	public const MAX_OPTIONS = 1000;

	/**
	 * Tipi di campo interessati.
	 */
	private const TYPES = array( 'select', 'radio', 'checkbox' );

	/**
	 * Campo per la stampa della pagina.
	 *
	 * @param array<string, mixed> $field   Campo (per un figlio di un gruppo, la configurazione senza id di riga).
	 * @param int                  $form_id Id del form.
	 * @param string               $group   Id del gruppo che contiene il campo, vuoto al primo livello.
	 * @return array<string, mixed>
	 */
	public static function for_render( array $field, int $form_id, string $group = '' ): array {
		return self::apply(
			$field,
			$form_id,
			array(
				'phase'     => 'render',
				'field_id'  => (string) ( $field['id'] ?? '' ),
				'group'     => $group,
				'row'       => null,
				'submitted' => array(),
			)
		);
	}

	/**
	 * Campi in forma espansa (`RepeaterExpander::expand()`) per la validazione di un invio.
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi espansi.
	 * @param array<string, mixed>                $submitted    Valori espansi, indicizzati per id.
	 * @param int                                 $form_id      Id del form.
	 * @return array<string, array<string, mixed>>
	 */
	public static function for_submission( array $fields_by_id, array $submitted, int $form_id ): array {
		if ( ! has_filter( self::FILTER ) ) {
			return $fields_by_id;
		}

		foreach ( $fields_by_id as $field_id => $field ) {
			$fields_by_id[ $field_id ] = self::apply(
				$field,
				$form_id,
				array(
					'phase'     => 'submit',
					'field_id'  => (string) ( $field[ RepeaterExpander::CHILD ] ?? $field_id ),
					'group'     => (string) ( $field[ RepeaterExpander::PARENT ] ?? '' ),
					'row'       => isset( $field[ RepeaterExpander::ROW ] ) ? (int) $field[ RepeaterExpander::ROW ] : null,
					'submitted' => $submitted,
				)
			);
		}

		return $fields_by_id;
	}

	/**
	 * @param array<string, mixed> $field   Campo.
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $context `phase`, `field_id`, `group`, `row`, `submitted`.
	 * @return array<string, mixed>
	 */
	private static function apply( array $field, int $form_id, array $context ): array {
		if ( ! has_filter( self::FILTER ) || ! in_array( $field['type'] ?? '', self::TYPES, true ) ) {
			return $field;
		}

		$options = array_values( (array) ( $field['options'] ?? array() ) );

		// ML-009 (1.11.0) — lingua in cui si mostrano le opzioni (quella della pagina o della notifica in composizione).
		$context['locale'] = \LogicooForm\I18n\RequestLocale::current();

		/**
		 * Opzioni effettive di un campo Selezione, Radio o Caselle: alla stampa (`phase` = `render`) e all'invio
		 * (`phase` = `submit`), anche per i figli dei gruppi ripetibili. All'invio il risultato deve accettare il valore
		 * che il visitatore ha visto. Un risultato non valido lascia le opzioni salvate.
		 *
		 * @since 1.7.0
		 *
		 * @param array<int, mixed>    $options Opzioni (stringhe o array con `label`).
		 * @param array<string, mixed> $field   Campo (all'invio, per un figlio, con l'id di riga).
		 * @param int                  $form_id Id del form.
		 * @param array<string, mixed> $context `phase`, `field_id` (id senza riga), `group`, `row` (chiave della riga, solo all'invio), `submitted`, `locale` (dal 1.11.0: lingua delle opzioni mostrate).
		 */
		// Nome letterale (uguale a `self::FILTER`): Plugin Check controlla il prefisso solo su una stringa.
		$result = apply_filters( 'logicoo_form_field_choices', $options, $field, $form_id, $context );

		if ( $result === $options ) {
			return $field;
		}

		$accepted = self::accept( $result );

		if ( null === $accepted ) {
			return $field;
		}

		$field['options'] = $accepted;

		return $field;
	}

	/**
	 * Controlla il risultato del filtro. Le etichette possono arrivare da fonti esterne: passano dalla stessa pulizia dei
	 * testi inviati.
	 *
	 * @param mixed $result Valore restituito dal filtro.
	 * @return array<int, mixed>|null
	 */
	private static function accept( $result ): ?array {
		if ( ! is_array( $result ) || count( $result ) > self::MAX_OPTIONS ) {
			self::log( 'the filter did not return a list of at most ' . self::MAX_OPTIONS . ' options' );

			return null;
		}

		$accepted = array();

		foreach ( $result as $option ) {
			if ( is_scalar( $option ) ) {
				$option = array( 'label' => (string) $option );
			}

			if ( ! is_array( $option ) || ! is_scalar( $option['label'] ?? null ) ) {
				self::log( 'an option has no label' );

				return null;
			}

			$option['label'] = SubmittedTextSanitizer::text( (string) $option['label'] );

			if ( '' === $option['label'] ) {
				self::log( 'an option has an empty label' );

				return null;
			}

			if ( isset( $option['addons'] ) ) {
				$option['addons'] = ChoiceOptions::sanitize_addons( $option['addons'] );
			}

			$accepted[] = $option;
		}

		return $accepted;
	}

	/**
	 * Una riga sola per richiesta: il filtro gira per ogni campo.
	 *
	 * @param string $reason Motivo, in inglese.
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
