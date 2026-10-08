<?php
/**
 * Tipo di campo: codice HTML.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo codice HTML: contenuto HTML libero inserito
 * dall'amministratore (`content`), filtrato
 * in output con `wp_kses_post()` — consente markup ricco ma blocca sempre
 * `<script>`. Nessun dato raccolto, nessuna validazione.
 */
final class HtmlField extends AbstractField {

	/**
	 * {@inheritDoc}
	 *
	 * Nessun dato inviato.
	 */
	protected function default_max_value_length(): int {
		return 0;
	}


	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'html';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'HTML code', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array( 'content' => '' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $raw_value, $field, $context );

		return '';
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $value, $field, $context );

		return ValidationResult::success();
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		unset( $context );

		return '<div class="logicoo-form-field logicoo-form-field--html">' . wp_kses_post( (string) ( $field['content'] ?? '' ) ) . '</div>';
	}
}
