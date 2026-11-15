<?php
/**
 * Interventi degli addon sul markup pubblico del form.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Form\EffectiveChoices;

/**
 * QC-009 (`docs/ARCHITECTURE.md` §34.3): un addon può cambiare l'ordine dei campi di una pagina e delle opzioni di un
 * campo (domande e risposte mescolate), aggiungere attributi `data-*` al form e ai campi, e un blocco di HTML in testa e
 * in coda al form (un timer, un campo nascosto con l'elenco firmato delle domande mostrate). Senza filtri il markup resta
 * identico byte per byte (QC-011).
 *
 * - Un ordine si accetta solo se è una permutazione degli stessi elementi: un addon non aggiunge né toglie campi o
 *   opzioni qui (per nascondere un campo all'invio c'è `logicoo_form_hidden_fields`).
 * - Attributi: nomi `data-[a-z0-9-]+` fuori dagli spazi del core (`data-logicoo-form…`, `data-lf-…`), valori scalari
 *   ≤ 1.024 caratteri, `esc_attr()`.
 * - HTML: `wp_kses()` con i tag di `wp_kses_post` più `input type="hidden"` e `button type="button"`, senza `form`,
 *   `textarea`, `select`, `option`, `optgroup` e `datalist`.
 */
final class AddonMarkup {

	/**
	 * Attributi letti per elemento.
	 */
	private const MAX_ATTRIBUTES = 20;

	/**
	 * Lunghezza massima del valore di un attributo, in caratteri.
	 */
	private const MAX_ATTRIBUTE_CHARS = 1024;

	/**
	 * Tag tolti dall'HTML degli addon anche se un filtro di `wp_kses_allowed_html` li ammette (QC-SEC-3).
	 */
	private const REMOVED_TAGS = array( 'form', 'textarea', 'select', 'option', 'optgroup', 'datalist' );

	/**
	 * Ordine dei campi di ogni pagina e delle opzioni di ogni campo (anche dentro un gruppo).
	 *
	 * @param int                              $form_id Id del form.
	 * @param array<int, array<string, mixed>> $pages   Pagine pronte per il rendering.
	 * @return array<int, array<string, mixed>>
	 */
	public static function arrange( int $form_id, array $pages ): array {
		foreach ( $pages as $index => $page ) {
			$fields = array_values( (array) ( $page['fields'] ?? array() ) );

			/**
			 * Ordine dei campi di una pagina del form (QC-009). Accettato solo se è una permutazione degli stessi campi.
			 *
			 * @since 1.4.0
			 *
			 * @param array<int, array<string, mixed>> $fields  Campi della pagina.
			 * @param int                              $form_id Id del form.
			 * @param int                              $page    Indice della pagina (da 0).
			 */
			$fields = self::permutation( $fields, apply_filters( 'logicoo_form_page_fields', $fields, $form_id, (int) $index ) );

			foreach ( $fields as $position => $field ) {
				$fields[ $position ] = self::arrange_options( $form_id, $field, '' );
			}

			$pages[ $index ]['fields'] = $fields;
		}

		return $pages;
	}

	/**
	 * @param int    $form_id Id del form.
	 * @param mixed  $field   Campo.
	 * @param string $group   Id del gruppo che contiene il campo, vuoto al primo livello.
	 * @return mixed
	 */
	private static function arrange_options( int $form_id, $field, string $group ) {
		if ( ! is_array( $field ) ) {
			return $field;
		}

		// WD-C5 — prima del riordino e di `data-lf-fields`: riga modello e configurazione hanno le stesse opzioni.
		$field = EffectiveChoices::for_render( $field, $form_id, $group );

		if ( isset( $field['options'] ) && is_array( $field['options'] ) && count( $field['options'] ) > 1 ) {
			$options = array_values( $field['options'] );

			/**
			 * Ordine delle opzioni di un campo a scelta (QC-009). Accettato solo se è una permutazione delle stesse opzioni.
			 *
			 * @since 1.4.0
			 *
			 * @param array<int, array<string, mixed>> $options Opzioni del campo.
			 * @param array<string, mixed>             $field   Campo.
			 * @param int                              $form_id Id del form.
			 */
			$field['options'] = self::permutation( $options, apply_filters( 'logicoo_form_field_options', $options, $field, $form_id ) );
		}

		if ( isset( $field['fields'] ) && is_array( $field['fields'] ) ) {
			foreach ( $field['fields'] as $key => $child ) {
				$field['fields'][ $key ] = self::arrange_options( $form_id, $child, (string) ( $field['id'] ?? '' ) );
			}
		}

		return $field;
	}

	/**
	 * @param array<int, mixed> $original Elementi di partenza.
	 * @param mixed             $proposed Ordine proposto.
	 * @return array<int, mixed> Il proposto se contiene esattamente gli stessi elementi, altrimenti l'originale.
	 */
	private static function permutation( array $original, $proposed ): array {
		if ( ! is_array( $proposed ) || count( $proposed ) !== count( $original ) ) {
			return $original;
		}

		$proposed = array_values( $proposed );
		$a        = array_map( 'serialize', $original );
		$b        = array_map( 'serialize', $proposed );

		sort( $a );
		sort( $b );

		return $a === $b ? $proposed : $original;
	}

	/**
	 * Attributi `data-*` di un addon, pronti da accodare a un tag (stringa vuota se nessuno).
	 *
	 * @param mixed $attributes `nome => valore`.
	 * @return string
	 */
	public static function attributes( $attributes ): string {
		if ( ! is_array( $attributes ) || array() === $attributes ) {
			return '';
		}

		$html = '';

		foreach ( array_slice( $attributes, 0, self::MAX_ATTRIBUTES, true ) as $name => $value ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/^data-[a-z0-9-]+$/', $name ) || 0 === strpos( $name, 'data-logicoo-form' ) || 0 === strpos( $name, 'data-lf-' ) || ! is_scalar( $value ) ) {
				continue;
			}

			$value = is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value;

			if ( mb_strlen( $value ) <= self::MAX_ATTRIBUTE_CHARS ) {
				$html .= sprintf( ' %1$s="%2$s"', $name, esc_attr( $value ) );
			}
		}

		return $html;
	}

	/**
	 * HTML di un addon in testa o in coda al form.
	 *
	 * @param mixed $html HTML proposto.
	 * @return string
	 */
	public static function html( $html ): string {
		if ( ! is_string( $html ) || '' === trim( $html ) ) {
			return '';
		}

		$allowed = wp_kses_allowed_html( 'post' );

		// Nessun altro controllo che invii dati, né un form annidato (WordPress ammette `form` se un filtro ammette
		// `input` o `select`): il server legge solo i campi dichiarati e `logicoo_form_addon[…]`.
		foreach ( self::REMOVED_TAGS as $tag ) {
			unset( $allowed[ $tag ] );
		}

		$allowed['input']  = array(
			'type'   => true,
			'name'   => true,
			'value'  => true,
			'id'     => true,
			'class'  => true,
			'data-*' => true,
		);
		$allowed['button'] = array(
			'type'          => true,
			'id'            => true,
			'class'         => true,
			'aria-label'    => true,
			'aria-pressed'  => true,
			'aria-controls' => true,
			'disabled'      => true,
			'data-*'        => true,
		);

		$clean = wp_kses( $html, $allowed );

		// Solo campi nascosti: un altro tipo di `input` finirebbe nei dati del form come un campo non dichiarato.
		$clean = (string) preg_replace( '/<input\b(?![^>]*\btype="hidden")[^>]*>/i', '', $clean );

		// Un pulsante non invia mai il form.
		return (string) preg_replace_callback(
			'/<button\b([^>]*)>/i',
			static function ( array $tag ): string {
				return '<button type="button"' . preg_replace( '/\s+type="[^"]*"/i', '', $tag[1] ) . '>';
			},
			$clean
		);
	}
}
