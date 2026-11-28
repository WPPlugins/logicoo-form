<?php
/**
 * Tipo di campo: ora.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\Rules\TimeValueRule;
use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo ora (LF-015): ora/minuti, formato
 * 12 ore (AM/PM) o 24 ore, resi come `<select>` (default) o come
 * `<input type="number">` per ora/minuti (`time_mode`, "Campi di testo") —
 * il selettore AM/PM, quando il formato è a 12 ore, resta **sempre** un
 * `<select>` indipendentemente da `time_mode` (solo 2 valori possibili,
 * nessun beneficio da un campo di testo libero).
 *
 * Come `Fields\TelField` (LF-014): 2-3 controlli HTML distinti
 * (`field_{id}_hour`/`field_{id}_minute`/`field_{id}_period`) ma un unico
 * valore salvato, combinato da `Submission\SubmissionRequest::value_for_field()`
 * nello stesso formato di visualizzazione configurato — `"HH:MM"` (24 ore)
 * o `"HH:MM AM/PM"` (12 ore), sempre 2 cifre — non normalizzato a un
 * formato interno diverso, stesso principio già scelto per il campo Data
 * (`Fields\DateManualField`, salva nel formato configurato, non ISO).
 */
final class TimeField extends AbstractField {

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'time';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Time', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			// Valori ammessi: "12" oppure "24".
			'time_format' => '24',
			// Valori ammessi: "select" oppure "text".
			'time_mode'   => 'select',
			// Stringa (non int) per restare comparabile con `===` nel
			// pannello proprietà del builder (`fields.js::renderRow()`,
			// stesso principio già in uso per `date_format`/`selection_mode`).
			'minute_step' => '1',
		);
	}

	/**
	 * VE — messaggi del campo per il catalogo nella pagina (docs/ARCHITECTURE.md §60), gli stessi di `validate()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		return self::rule_texts( $field, array( new TimeValueRule() ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$value = is_string( $value ) ? trim( $value ) : '';

		return $this->validate_text_value( $value, $field, array( new TimeValueRule() ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		$is_12h  = '12' === (string) ( $field['time_format'] ?? '24' );
		$is_text = 'text' === (string) ( $field['time_mode'] ?? 'select' );
		$step    = max( 1, (int) ( $field['minute_step'] ?? 1 ) );

		list( $hour_value, $minute_value, $period_value ) = $this->split_value( (string) ( $context['value'] ?? '' ), $is_12h );

		$name_base = $this->field_name( $field );
		$id_base   = $this->field_input_id( $field );
		$required  = ! empty( $field['required'] );

		// P-36: più controlli sotto un solo titolo, quindi un `role="group"` con il titolo del campo e un nome
		// proprio per ogni controllo (mai un `<label for>` sull'ora). L'ora tiene l'`id` del campo, bersaglio del
		// fuoco dopo un errore, e `required` (minuti/periodo restano comunque sempre compilati — select con un
		// default, o input numerico con lo stesso `required` — mai lasciabili "a metà").
		$hour_html = $is_text
			? $this->render_number_input( $id_base, $name_base . '_hour', $hour_value, $is_12h ? 1 : 0, $is_12h ? 12 : 23, 1, $required, __( 'Hours', 'logicoo-form' ) )
			: $this->render_select( $id_base, $name_base . '_hour', $hour_value, $this->hour_options( $is_12h ), __( 'Hours', 'logicoo-form' ) );

		$minute_html = $is_text
			? $this->render_number_input( '', $name_base . '_minute', $minute_value, 0, 59, $step, $required, __( 'Minutes', 'logicoo-form' ) )
			: $this->render_select( '', $name_base . '_minute', $minute_value, $this->minute_options( $step ), __( 'Minutes', 'logicoo-form' ) );

		$period_html = $is_12h
			? $this->render_select(
				'',
				$name_base . '_period',
				$period_value,
				array(
					'AM' => 'AM',
					'PM' => 'PM',
				),
				__( 'AM/PM', 'logicoo-form' )
			)
			: '';

		$group = sprintf(
			'<div class="logicoo-form-time-group">%1$s%2$s%3$s</div>',
			$hour_html,
			$minute_html,
			$period_html
		);

		return $this->render_wrapper( $field, $group, true );
	}

	/**
	 * @param string $combined Valore combinato già salvato (es. `"14:05"`/`"02:05 PM"`), o stringa vuota.
	 * @param bool   $is_12h   Se il campo è in formato 12 ore.
	 * @return array{0: string, 1: string, 2: string} Ora, minuti, periodo (`''` se non applicabile/non ancora compilato).
	 */
	private function split_value( string $combined, bool $is_12h ): array {
		if ( '' === $combined ) {
			return array( '', '', $is_12h ? 'AM' : '' );
		}

		if ( $is_12h && 1 === preg_match( '/^(\d{1,2}):(\d{2}) (AM|PM)$/', $combined, $m ) ) {
			return array( $m[1], $m[2], $m[3] );
		}

		if ( ! $is_12h && 1 === preg_match( '/^(\d{1,2}):(\d{2})$/', $combined, $m ) ) {
			return array( $m[1], $m[2], '' );
		}

		return array( '', '', $is_12h ? 'AM' : '' );
	}

	/**
	 * @param bool $is_12h Se il formato è a 12 ore.
	 * @return array<string, string> Valore (sempre 2 cifre) => etichetta.
	 */
	private function hour_options( bool $is_12h ): array {
		$options = array();
		$start   = $is_12h ? 1 : 0;
		$end     = $is_12h ? 12 : 23;

		for ( $hour = $start; $hour <= $end; $hour++ ) {
			$padded             = sprintf( '%02d', $hour );
			$options[ $padded ] = $padded;
		}

		return $options;
	}

	/**
	 * @param int $step Intervallo minuti (1 = ogni minuto, 15 = solo :00/:15/:30/:45, ecc.).
	 * @return array<string, string> Valore (sempre 2 cifre) => etichetta.
	 */
	private function minute_options( int $step ): array {
		$options = array();

		for ( $minute = 0; $minute < 60; $minute += $step ) {
			$padded             = sprintf( '%02d', $minute );
			$options[ $padded ] = $padded;
		}

		return $options;
	}

	/**
	 * @param string               $id         Id HTML del controllo, vuoto per non emetterlo (solo l'ora ne ha uno: è il bersaglio del fuoco dopo un errore).
	 * @param string               $name       Nome del controllo HTML.
	 * @param string               $selected   Valore da preselezionare (già 2 cifre, o `''`).
	 * @param array<string,string> $options    Opzioni (valore => etichetta).
	 * @param string               $aria_label Etichetta accessibile (il controllo non ha una propria `<label>` visibile — il titolo del campo è quello del gruppo).
	 * @return string
	 */
	private function render_select( string $id, string $name, string $selected, array $options, string $aria_label ): string {
		$options_html = '';

		foreach ( $options as $value => $label ) {
			$options_html .= sprintf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $selected, $value, false ),
				esc_html( $label )
			);
		}

		return sprintf(
			'<select class="logicoo-form-select logicoo-form-time-part"%1$s name="%2$s" aria-label="%3$s">%4$s</select>',
			'' !== $id ? ' id="' . esc_attr( $id ) . '"' : '',
			esc_attr( $name ),
			esc_attr( $aria_label ),
			$options_html
		);
	}

	/**
	 * @param string $id         Id HTML del controllo, vuoto per non emetterlo.
	 * @param string $name       Nome del controllo HTML.
	 * @param string $value      Valore corrente (già 2 cifre, o `''`).
	 * @param int    $min        Minimo consentito.
	 * @param int    $max        Massimo consentito.
	 * @param int    $step       Passo consentito.
	 * @param bool   $required   Se il controllo deve avere l'attributo `required`.
	 * @param string $aria_label Etichetta accessibile del controllo (il titolo del campo è quello del gruppo).
	 * @return string
	 */
	private function render_number_input( string $id, string $name, string $value, int $min, int $max, int $step, bool $required, string $aria_label ): string {
		return sprintf(
			'<input class="logicoo-form-input logicoo-form-time-part" type="number"%1$s name="%2$s" value="%3$s" min="%4$d" max="%5$d" step="%6$d"%7$s aria-label="%8$s">',
			'' !== $id ? ' id="' . esc_attr( $id ) . '"' : '',
			esc_attr( $name ),
			esc_attr( $value ),
			$min,
			$max,
			$step,
			$required ? ' required' : '',
			esc_attr( $aria_label )
		);
	}
}
