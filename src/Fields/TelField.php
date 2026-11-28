<?php
/**
 * Tipo di campo: numero di telefono.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Support\PhonePrefixes;
use LogicooForm\Validation\Rules\PhoneNumberRule;
use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo numero di telefono: nella forma base solo cifre, senza
 * prefisso, più queste proprietà opzionali, tutte disattivate di default:
 *
 * - `prefix_enabled`: mostra un menu a tendina "bandiera + nome + prefisso"
 *   (`Support\PhonePrefixes`, ~90 paesi) accanto al numero.
 * - `prefix_restrict_enabled`/`prefix_restrict_value`: quando attivo, blocca
 *   il prefisso a un unico valore prestabilito — il menu a tendina non viene
 *   più mostrato, sostituito da un prefisso fisso in sola lettura.
 * - `digits_exact_enabled`/`digits_exact_count`: il numero (esclusa la parte
 *   di prefisso) deve contenere esattamente N cifre.
 *
 * Prefisso e numero sono **due controlli HTML distinti** (`field_{id}_prefix`
 * + `field_{id}`) ma un **unico valore salvato**: combinati in una stringa
 * `"{prefisso} {numero}"` da `Submission\SubmissionRequest::value_for_field()`
 * (stesso principio già in uso per `text2col`, adattato: qui il risultato
 * resta una stringa singola, non un array, per restare compatibile senza
 * modifiche con riepilogo/notifiche/CSV/tabella "Risposte ricevute", che si
 * aspettano tutti un valore testuale semplice per questo tipo di campo).
 */
final class TelField extends AbstractField {

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'tel';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Phone number', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'placeholder'             => '',
			'prefix_enabled'          => false,
			'prefix_restrict_enabled' => false,
			'prefix_restrict_value'   => '+39',
			'digits_exact_enabled'    => false,
			'digits_exact_count'      => 10,
		);
	}

	/**
	 * VE — messaggi del campo per il catalogo nella pagina (docs/ARCHITECTURE.md §60), gli stessi di `validate()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		return self::rule_texts( $field, array( new PhoneNumberRule() ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$value = is_string( $value ) ? trim( $value ) : '';

		return $this->validate_text_value( $value, $field, array( new PhoneNumberRule() ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		// Valore già combinato "{prefisso} {numero}" da `value_for_field()`
		// quando il campo viene ri-renderizzato con un valore già inviato
		// (submission classica non riuscita) — va scomposto per ripopolare
		// i 2 controlli separati.
		$combined       = (string) ( $context['value'] ?? '' );
		$prefix_enabled = ! empty( $field['prefix_enabled'] );
		$number_value   = $combined;

		// "Prefisso prestabilito" (`prefix_restrict_value`) è la
		// preselezione del menu a tendina anche quando il prefisso non è
		// bloccato: "prestabilito" significa preimpostato, non "unico
		// ammesso" (quello è "Limita a un prefisso prestabilito", vedi
		// `render_prefix_control()` sotto).
		$selected_prefix = (string) ( $field['prefix_restrict_value'] ?? '' );

		if ( $prefix_enabled && '' !== $combined ) {
			$parts           = explode( ' ', $combined, 2 );
			$selected_prefix = $parts[0] ?? '';
			$number_value    = $parts[1] ?? '';
		}

		$prefix_html = $prefix_enabled ? $this->render_prefix_control( $field, $selected_prefix ) : '';

		// `pattern` — come per i campi Data/Email: allineare il controllo
		// nativo del browser al click su "Avanti" con la regola server-side
		// (`Validation\Rules\PhoneNumberRule`),
		// non solo "non vuoto". Con un numero di cifre esatto richiesto,
		// `{N}` sostituisce `+` — un valore troppo corto/lungo blocca già la
		// pagina, non solo l'invio finale.
		$digits_pattern = ! empty( $field['digits_exact_enabled'] )
			? '[0-9]{' . max( 1, (int) ( $field['digits_exact_count'] ?? 0 ) ) . '}'
			: '[0-9]+';

		$number_input = sprintf(
			'<input class="logicoo-form-input logicoo-form-tel-number" type="tel" id="%1$s" name="%2$s" value="%3$s" pattern="%4$s"%5$s%6$s>',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( $this->field_name( $field ) ),
			esc_attr( $number_value ),
			esc_attr( $digits_pattern ),
			! empty( $field['required'] ) ? ' required' : '',
			'' !== (string) ( $field['placeholder'] ?? '' ) ? ' placeholder="' . esc_attr( (string) $field['placeholder'] ) . '"' : ''
		);

		$input = $prefix_enabled
			? '<div class="logicoo-form-tel-group">' . $prefix_html . $number_input . '</div>'
			: $number_input;

		return $this->render_wrapper( $field, $input );
	}

	/**
	 * @param array<string, mixed> $field            Configurazione del campo.
	 * @param string               $selected_prefix  Prefisso già selezionato (ri-rendering dopo submission classica fallita).
	 * @return string
	 */
	private function render_prefix_control( array $field, string $selected_prefix ): string {
		$name = $this->field_name( $field ) . '_prefix';

		if ( ! empty( $field['prefix_restrict_enabled'] ) ) {
			$fixed = (string) ( $field['prefix_restrict_value'] ?? '' );

			// Prefisso fisso: mai un `<select>` (nulla da scegliere) — un
			// riquadro di sola lettura + un hidden per il valore realmente
			// inviato, stesso `name` che avrebbe avuto il `<select>`, così
			// `value_for_field()` non ha bisogno di un ramo dedicato per
			// questo caso.
			return sprintf(
				'<span class="logicoo-form-tel-prefix-fixed">%1$s</span><input type="hidden" name="%2$s" value="%1$s">',
				esc_attr( $fixed ),
				esc_attr( $name )
			);
		}

		$options_html = '';

		foreach ( PhonePrefixes::all() as $entry ) {
			$option_value = $entry['dial'];
			// "XX (+dial)" (codice ISO, non bandiera+nome): Windows non ha un
			// font emoji per gli indicatori regionali e mostrerebbe "FR France
			// (+33)" invece della bandiera. Il codice ISO dà un'etichetta
			// compatta su ogni piattaforma e distingue i pochi prefissi
			// condivisi da più paesi (`+1`).
			$options_html .= sprintf(
				'<option value="%1$s"%2$s>%3$s (%1$s)</option>',
				esc_attr( $option_value ),
				selected( $selected_prefix, $option_value, false ),
				esc_html( $entry['iso'] )
			);
		}

		return sprintf(
			'<select class="logicoo-form-select logicoo-form-tel-prefix" name="%1$s" aria-label="%2$s">%3$s</select>',
			esc_attr( $name ),
			esc_attr__( 'International prefix', 'logicoo-form' ),
			$options_html
		);
	}
}
