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

use LogicooForm\Validation\Rules\DateCalendarRules;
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
 *
 * BK-001…BK-012 (`docs/ARCHITECTURE.md` §56): con `date_input` = `calendar` il campo resta di testo e ha in più il
 * pulsante "Choose a date" (mostrato da `assets/frontend/js/date-calendar.js`), l'indicazione delle date permesse e
 * le regole di `Validation\Rules\DateCalendarRules`, che in questa modalità sostituiscono il vecchio limite di data.
 * Con `date_range` il valore è un intervallo: due date nel formato del campo separate da " – ".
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
			// BK-001: "Typed" per i campi nuovi ed esistenti; le regole del calendario valgono solo con "Calendar".
			'date_input'         => 'typed',
		);
	}

	/**
	 * VE — messaggi del campo per il catalogo nella pagina (docs/ARCHITECTURE.md §60), gli stessi di `validate()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		if ( DateCalendarRules::is_range( $field ) ) {
			return ( new DateCalendarRules() )->messages_for_page( $field );
		}

		if ( DateCalendarRules::is_calendar( $field ) ) {
			return self::rule_texts( $field, array( new RealDateRule() ) ) + ( new DateCalendarRules() )->messages_for_page( $field );
		}

		return self::rule_texts( $field, array( new RealDateRule(), new DateLimitRule() ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$value = is_string( $value ) ? trim( $value ) : '';

		if ( DateCalendarRules::is_range( $field ) ) {
			return $this->validate_text_value( $value, $field, array( new DateCalendarRules() ) );
		}

		if ( DateCalendarRules::is_calendar( $field ) ) {
			return $this->validate_text_value( $value, $field, array( new RealDateRule(), new DateCalendarRules() ) );
		}

		return $this->validate_text_value( $value, $field, array( new RealDateRule(), new DateLimitRule() ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Un intervallo si salva sempre con il separatore " – ", anche se il visitatore ha scritto un trattino.
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		$value = parent::sanitize_value( $raw_value, $field, $context );

		return is_string( $value ) && DateCalendarRules::is_range( $field ) ? DateCalendarRules::canonical_range( $value ) : $value;
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		$value  = (string) ( $context['value'] ?? '' );
		$format = DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) );

		$calendar = DateCalendarRules::is_calendar( $field );
		$range    = DateCalendarRules::is_range( $field );
		$example  = DateFormatSupport::example( $format );
		$pattern  = DateFormatSupport::html_pattern( $format );

		$placeholder = '' !== (string) ( $field['placeholder'] ?? '' )
			? (string) $field['placeholder']
			: ( $range ? $example . DateCalendarRules::RANGE_SEPARATOR . $example : $example );

		$input_id = $this->field_input_id( $field );
		$hint     = $calendar ? DateCalendarRules::hint( $field ) : '';
		$hint_id  = $input_id . '-hint';

		$input = sprintf(
			'<input class="logicoo-form-input" type="text" id="%1$s" name="%2$s" value="%3$s" placeholder="%4$s" maxlength="%8$d" autocomplete="off" data-logicoo-form-date-format="%5$s" pattern="%6$s"%9$s%7$s>',
			esc_attr( $input_id ),
			esc_attr( $this->field_name( $field ) ),
			esc_attr( $value ),
			esc_attr( $placeholder ),
			esc_attr( $format ),
			esc_attr( $range ? $pattern . '(?:\s*[–—]\s*|\s+-\s+)' . $pattern : $pattern ),
			! empty( $field['required'] ) ? ' required' : '',
			$range ? 25 : 10,
			$calendar ? ' data-logicoo-form-date-input="' . ( $range ? 'range' : 'calendar' ) . '"' . ( '' !== $hint ? ' aria-describedby="' . esc_attr( $hint_id ) . '"' : '' ) : ''
		);

		if ( $calendar ) {
			// BK-002/BK-003: il pulsante resta nascosto finché `date-calendar.js` non lo prepara; senza JavaScript resta
			// il campo di testo con l'indicazione delle date permesse.
			$input = '<div class="logicoo-form-date-calendar">' . $input .
				'<button type="button" class="logicoo-form-date-calendar__button" data-logicoo-form-date-button hidden>' .
				'<span class="logicoo-form-date-calendar__icon" aria-hidden="true"></span>' .
				'<span class="logicoo-form-date-calendar__text">' . esc_html( $range ? __( 'Choose dates', 'logicoo-form' ) : __( 'Choose a date', 'logicoo-form' ) ) . '</span>' .
				'</button></div>' .
				( '' !== $hint ? '<p class="logicoo-form-date-hint" id="' . esc_attr( $hint_id ) . '">' . esc_html( $hint ) . '</p>' : '' );
		}

		return $this->render_wrapper( $field, $input );
	}
}
