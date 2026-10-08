<?php
/**
 * Tipo di campo: sezione.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo sezione: puramente visivo (solo `label`, resa come titolo),
 * nessun dato raccolto,
 * nessuna validazione. `show_divider` aggiunge un `<hr>` leggero subito
 * dopo il titolo (opzionale, default disattivato).
 */
final class SectionField extends AbstractField {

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
		return 'section';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Section', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'show_divider' => false,
		);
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

		$divider_html = ! empty( $field['show_divider'] )
			? '<hr class="logicoo-form-section-divider">'
			: '';

		return sprintf(
			'<div class="logicoo-form-field logicoo-form-field--section"><h3 class="logicoo-form-section-title">%s</h3>%s</div>',
			wp_kses( (string) ( $field['label'] ?? '' ), self::allowed_inline_html() ),
			$divider_html
		);
	}

	/**
	 * `wp_kses` limitato per i titoli di sezione/pagina:
	 * `b`/`strong`/`i`/`em`/`u`/`span[style]`/`br`.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_inline_html(): array {
		return array(
			'b'      => array(),
			'strong' => array(),
			'i'      => array(),
			'em'     => array(),
			'u'      => array(),
			'span'   => array( 'style' => true ),
			'br'     => array(),
		);
	}
}
