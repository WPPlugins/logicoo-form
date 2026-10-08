<?php
/**
 * Tipo di campo: data (inserimento manuale).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\Rules\DateFormatSupport;
use LogicooForm\Validation\Rules\DateLimitRule;
use LogicooForm\Validation\Rules\RealDateRule;
use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo data a inserimento manuale: campo testuale libero, formato
 * configurabile per campo (`date_format` — CD-001: gg/mm/aaaa
 * di default; mm/gg/aaaa; aaaa-mm-gg), verifica di realtà calendario
 * opzionale (`date_check_valid`), limite di data opzionale
 * (`date_limit_enabled`/`date_limit_type`/`date_limit_value`). Nessun
 * `<input type="date">` nativo, nessun date-picker — campo testuale con
 * auto-formattazione JS all'inserimento in
 * `assets/frontend/js/date-field.js`, format-aware; il
 * campo resta completamente funzionale senza JS, la validazione
 * server-side — anch'essa format-aware, `Validation\Rules\DateFormatSupport`
 * — resta sempre autorevole).
 */
final class DateManualField extends AbstractField {

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'datemanual';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		// Etichetta "Data", senza suffisso tecnico (il tipo interno resta `datemanual`, vedi type()).
		return __( 'Date', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'label'              => __( 'Date', 'logicoo-form' ),
			'placeholder'        => '',
			'date_format'        => 'd/m/Y',
			'date_check_valid'   => true,
			'date_limit_enabled' => false,
			'date_limit_type'    => 'after',
			'date_limit_value'   => '',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$value = is_string( $value ) ? trim( $value ) : '';

		return $this->validate_text_value( $value, $field, array( new RealDateRule(), new DateLimitRule() ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		$value  = (string) ( $context['value'] ?? '' );
		$format = DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) );

		$placeholder = '' !== (string) ( $field['placeholder'] ?? '' )
			? (string) $field['placeholder']
			: DateFormatSupport::example( $format );

		$input = sprintf(
			'<input class="logicoo-form-input" type="text" id="%1$s" name="%2$s" value="%3$s" placeholder="%4$s" maxlength="10" autocomplete="off" data-logicoo-form-date-format="%5$s" pattern="%6$s"%7$s>',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( $this->field_name( $field ) ),
			esc_attr( $value ),
			esc_attr( $placeholder ),
			esc_attr( $format ),
			esc_attr( DateFormatSupport::html_pattern( $format ) ),
			! empty( $field['required'] ) ? ' required' : ''
		);

		return $this->render_wrapper( $field, $input );
	}
}
