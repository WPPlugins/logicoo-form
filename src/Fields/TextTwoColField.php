<?php
/**
 * Tipo di campo: testo doppio (2 colonne).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Sanitization\SubmittedTextSanitizer;
use LogicooForm\Validation\ValidationResult;
use LogicooForm\Validation\Rules\RequiredRule;

/**
 * Tipo di campo testo doppio: esattamente 2 sotto-campi indipendenti
 * (`sub[]`), ciascuno con proprio `id`/`label`/`required`/`placeholder`/
 * `exclude_from_data`. Ogni sotto-campo genera una propria chiave
 * `field_{sub.id}` nei dati inviati/salvati — **indipendente** dal campo
 * padre.
 *
 * Per questo motivo `$value`/`$raw_value` per questo tipo non sono una
 * stringa singola come per gli altri campi a valore testuale, ma un array
 * associativo `sub_id => valore`, fuori dal modello "valore singolo" di
 * `AbstractField::validate_text_value()`.
 * Non ha `col_width` (ha sempre un proprio layout interno a 2 colonne fisse).
 */
final class TextTwoColField extends AbstractField implements AcceptsArrayValue {

	/**
	 * {@inheritDoc}
	 *
	 * Sempre: il valore è la mappa `sub_id => valore` dei due sotto-campi.
	 */
	public function accepts_array( array $field ): bool {
		unset( $field );

		return true;
	}


	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'text2col';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Two-column text', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function default_properties(): array {
		$properties          = parent::default_properties();
		$properties['label'] = __( 'Double field', 'logicoo-form' );
		unset( $properties['col_width'] );

		$properties['sub'] = array(
			array(
				'id'                => '',
				'label'             => __( 'First name', 'logicoo-form' ),
				'required'          => false,
				'placeholder'       => '',
				'exclude_from_data' => false,
			),
			array(
				'id'                => '',
				'label'             => __( 'Last name', 'logicoo-form' ),
				'required'          => false,
				'placeholder'       => '',
				'exclude_from_data' => false,
			),
		);

		return $properties;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed>|mixed $raw_value Array associativo `sub_id => valore grezzo`.
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $context );

		$raw_value = is_array( $raw_value ) ? $raw_value : array();
		$sanitized = array();

		foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
			$sub_id = (string) ( $sub['id'] ?? '' );

			if ( '' === $sub_id ) {
				continue;
			}

			$sub_value            = $raw_value[ $sub_id ] ?? '';
			$sanitized[ $sub_id ] = is_scalar( $sub_value ) ? SubmittedTextSanitizer::text( (string) $sub_value ) : '';
		}

		return $sanitized;
	}

	/**
	 * VE — messaggi del campo per il catalogo nella pagina (docs/ARCHITECTURE.md §60), gli stessi di `validate()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		$texts = array();

		foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
			$sub_id = sanitize_key( (string) ( $sub['id'] ?? '' ) );

			if ( '' !== $sub_id && ! empty( $sub['required'] ) ) {
				$texts[ 'required__' . $sub_id ] = RequiredRule::message( (array) $sub );
			}
		}

		return $texts;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed>|mixed $value Array associativo `sub_id => valore`.
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$value  = is_array( $value ) ? $value : array();
		$errors = array();

		foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
			$sub_id = (string) ( $sub['id'] ?? '' );

			if ( '' === $sub_id ) {
				continue;
			}

			$sub_value = trim( (string) ( $value[ $sub_id ] ?? '' ) );

			if ( ! empty( $sub['required'] ) && '' === $sub_value ) {
				$errors[] = sprintf(
					/* translators: %s: sub-field label. */
					__( 'The field "%s" is required.', 'logicoo-form' ),
					(string) ( $sub['label'] ?? '' )
				);
			}
		}

		return array() === $errors ? ValidationResult::success() : ValidationResult::failure( $errors );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		$values = (array) ( $context['value'] ?? array() );
		$items  = '';

		$instance = (string) ( $field['_dom_instance'] ?? '' );

		// P-15 — errori di un invio senza JavaScript sotto il campo, come `render_wrapper()` per gli altri tipi: il
		// messaggio è collegato ai sotto-campi obbligatori rimasti vuoti, gli unici che lo causano.
		$errors     = array_filter( array_map( 'strval', (array) ( $field['_errors'] ?? array() ) ), 'strlen' );
		$error_id   = $this->field_input_id( $field ) . '-error';
		$error_html = array() !== $errors
			? '<p class="logicoo-form-field-error" id="' . esc_attr( $error_id ) . '">' . esc_html( implode( ' ', $errors ) ) . '</p>'
			: '';

		foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
			$sub_id     = (string) ( $sub['id'] ?? '' );
			$element_id = 'logicoo-form-field-' . sanitize_html_class( $sub_id );
			$element_id = '' !== $instance ? $element_id . '-' . sanitize_html_class( $instance ) : $element_id;
			$name       = 'field_' . sanitize_key( $sub_id );
			$value      = (string) ( $values[ $sub_id ] ?? '' );
			$invalid    = '' !== $error_html && ! empty( $sub['required'] ) && '' === trim( $value );

			$items .= sprintf(
				'<div class="logicoo-form-field-subcolumn"><label class="logicoo-form-field-label" for="%1$s">%2$s%3$s</label><input class="logicoo-form-input" type="text" id="%1$s" name="%4$s" value="%5$s"%6$s%7$s%8$s></div>',
				esc_attr( $element_id ),
				esc_html( (string) ( $sub['label'] ?? '' ) ),
				$this->required_mark( $sub ),
				esc_attr( $name ),
				esc_attr( $value ),
				! empty( $sub['required'] ) ? ' required' : '',
				'' !== (string) ( $sub['placeholder'] ?? '' ) ? ' placeholder="' . esc_attr( (string) $sub['placeholder'] ) . '"' : '',
				$invalid ? ' aria-invalid="true" aria-describedby="' . esc_attr( $error_id ) . '"' : ''
			);
		}

		return '<div class="logicoo-form-field logicoo-form-field--text2col' . ( '' !== $error_html ? ' logicoo-form-field--invalid' : '' ) . '"><div class="logicoo-form-field-subcolumns">' . $items . '</div>' . $error_html . '</div>';
	}
}
