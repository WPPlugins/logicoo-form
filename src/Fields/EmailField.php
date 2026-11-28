<?php
/**
 * Tipo di campo: email.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\Rules\EmailFormatRule;
use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo email: solo `placeholder` come proprietà specifica, formato
 * verificato sempre lato server con `is_email()`.
 */
final class EmailField extends AbstractField {

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'email';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Email', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'placeholder' => '',
		);
	}

	/**
	 * VE — messaggi del campo per il catalogo nella pagina (docs/ARCHITECTURE.md §60), gli stessi di `validate()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		return self::rule_texts( $field, array( new EmailFormatRule() ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$value = is_string( $value ) ? trim( $value ) : '';

		return $this->validate_text_value( $value, $field, array( new EmailFormatRule() ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		$value = (string) ( $context['value'] ?? '' );

		/*
		 * `pattern`: il controllo nativo del browser per `type="email"`
		 * (usato da `validateScope()` al click su "Avanti") non richiede un
		 * punto nel dominio e accetta `"a@b"`, che `is_email()` (validazione
		 * server-side, `EmailFormatRule`, autorevole) rifiuta: il valore
		 * passerebbe la pagina per essere bloccato solo all'invio. Questo
		 * pattern (un punto e almeno 2 lettere nel TLD) è solo un aiuto lato
		 * client: allinea il rigore del controllo nativo a quello del server
		 * senza mai essere più stretto di `is_email()`.
		 */
		$input = sprintf(
			'<input class="logicoo-form-input" type="email" id="%1$s" name="%2$s" value="%3$s" pattern="%4$s"%5$s%6$s>',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( $this->field_name( $field ) ),
			esc_attr( $value ),
			esc_attr( '[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}' ),
			! empty( $field['required'] ) ? ' required' : '',
			'' !== (string) ( $field['placeholder'] ?? '' ) ? ' placeholder="' . esc_attr( (string) $field['placeholder'] ) . '"' : ''
		);

		return $this->render_wrapper( $field, $input );
	}
}
