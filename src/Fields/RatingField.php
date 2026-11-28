<?php
/**
 * Tipo di campo: valutazione (stelle o slider voto).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\ValidationResult;

/**
 * Raccoglie una valutazione numerica (RT-XXX) in una delle due modalità
 * mutuamente esclusive
 * (`rating_mode`):
 *
 * - `stars` (default): 1-5 stelle, rese come un gruppo di 5
 *   `<input type="radio">` nativi condivisi sullo stesso `name` — mai
 *   `display:none`/`visibility:hidden` (REQ-T-05), solo visivamente
 *   nascosti dietro la propria `<label>` a forma di stella
 *   (`.logicoo-form-visually-hidden`, `assets/frontend/css/base.css`).
 *   L'effetto "le stelle fino a quella scelta restano colorate" è
 *   interamente CSS (`~` fratello generale + ordine di markup discendente
 *   5→1 con `flex-direction: row-reverse`, nessun JavaScript necessario:
 *   il campo resta pienamente funzionante — click, tastiera, screen
 *   reader — anche a JavaScript disattivato).
 * - `slider` ("Sistema voto"): 1-10, un `<input type="range">` nativo — un
 *   potenziometro/slider nativo del browser è già di per sé interamente
 *   accessibile/funzionante senza JavaScript; l'unico enhancement JS
 *   opzionale (`assets/frontend/js/rating-field.js`) mostra il numero
 *   scelto in un `<output>` adiacente, tenuto nascosto finché JS non lo
 *   popola (mai un valore stantio mostrato senza JS: assente è più onesto
 *   di sbagliato).
 *
 * Validazione: intervallo (1-5 o 1-10 a seconda della modalità) applicato
 * sempre server-side, difesa in profondità reale.
 */
final class RatingField extends AbstractField {

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'rating';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Rating', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'label'                 => __( 'Rating', 'logicoo-form' ),
			'rating_mode'           => 'stars',
			// Rilevante solo per `rating_mode: 'slider'`: in modalità stelle
			// resta nel pannello proprietà ma inerte, come ogni altra proprietà
			// "condizionale" del builder (es. `date_limit_type`/`_value`,
			// rilevanti solo se `date_limit_enabled`).
			'rating_slider_default' => 1,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $field, $context );

		return is_numeric( $raw_value ) ? (int) $raw_value : '';
	}

	/**
	 * VE — messaggi del campo per il catalogo nella pagina (docs/ARCHITECTURE.md §60), gli stessi di `validate()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		return array(
			'rating_range' => sprintf(
				/* translators: 1: field label, 2: maximum allowed. */
				__( 'The field "%1$s" must be a rating between 1 and %2$d.', 'logicoo-form' ),
				(string) ( $field['label'] ?? '' ),
				self::is_slider( $field ) ? 10 : 5
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$max   = self::is_slider( $field ) ? 10 : 5;
		$value = is_numeric( $value ) ? (int) $value : null;

		if ( null === $value ) {
			if ( ! empty( $field['required'] ) ) {
				// Stesso msgid di `AbstractField::required_message()` (privato,
				// non riusabile qui): una sola traduzione per entrambi.
				return ValidationResult::failure(
					array(
						sprintf(
							/* translators: %s: field label. */
							__( 'The field "%s" is required.', 'logicoo-form' ),
							(string) ( $field['label'] ?? '' )
						),
					)
				);
			}

			return ValidationResult::success();
		}

		if ( $value < 1 || $value > $max ) {
			return ValidationResult::failure( array( $this->client_error_texts( $field )['rating_range'] ) );
		}

		return ValidationResult::success();
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		$value = $context['value'] ?? '';

		$input_html = self::is_slider( $field )
			? $this->render_slider( $field, $value )
			: $this->render_stars( $field, $value );

		// Solo le stelle sono un gruppo di radio (titolo = role="group", nessuna
		// doppia etichetta); lo slider è un solo controllo con il suo label for.
		return $this->render_wrapper( $field, $input_html, ! self::is_slider( $field ) );
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return bool
	 */
	private static function is_slider( array $field ): bool {
		return 'slider' === (string) ( $field['rating_mode'] ?? 'stars' );
	}

	/**
	 * 5 `<input type="radio">` nativi, valori discendenti (5→1, vedi il
	 * docblock di classe per il motivo) — `checked`/`required` per opzione,
	 * stesso pattern di `Fields\RadioField::render()`. L'id "grezzo"
	 * (`field_input_id()`, senza suffisso) va sulla prima opzione renderizzata
	 * (qui la stella "5", prima nel markup); il titolo del gruppo è un
	 * `role="group"` (`render_wrapper()` con `$as_group`), non un `<label for>`
	 * che darebbe due etichette alla stella "5" (REQ-T-05).
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @param mixed                $value Valore corrente (contesto di rendering).
	 * @return string
	 */
	private function render_stars( array $field, $value ): string {
		$selected = is_numeric( $value ) ? (int) $value : 0;
		$name     = $this->field_name( $field );
		$required = ! empty( $field['required'] );
		$html     = '';

		for ( $star = 5; $star >= 1; $star-- ) {
			$input_id = 5 === $star
				? $this->field_input_id( $field )
				: $this->field_input_id( $field ) . '-' . $star;

			$html .= sprintf(
				'<input type="radio" class="logicoo-form-rating-star-input logicoo-form-visually-hidden" id="%1$s" name="%2$s" value="%3$d"%4$s%5$s>' .
				'<label for="%1$s" class="logicoo-form-rating-star-icon"><span class="logicoo-form-visually-hidden">%6$s</span></label>',
				esc_attr( $input_id ),
				esc_attr( $name ),
				$star,
				$star === $selected ? ' checked' : '',
				$required ? ' required' : '',
				esc_html(
					sprintf(
						/* translators: %d: number of stars (1-5). */
						_n( '%d star', '%d stars', $star, 'logicoo-form' ),
						$star
					)
				)
			);
		}

		return '<div class="logicoo-form-rating logicoo-form-rating--stars">' . $html . '</div>';
	}

	/**
	 * `<input type="range">` nativo (1-10) + un `<output>` associato, tenuto
	 * `hidden` finché `assets/frontend/js/rating-field.js` non lo popola —
	 * vedi il docblock di classe. Il punto di partenza (`rating_slider_default`)
	 * si applica solo quando non
	 * c'è ancora un valore da mostrare (form appena caricato) — un `$value`
	 * già presente (rivisualizzazione dopo un errore di validazione senza
	 * JS) resta sempre quello realmente inviato, mai
	 * sovrascritto dal default configurato.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @param mixed                $value Valore corrente (contesto di rendering).
	 * @return string
	 */
	private function render_slider( array $field, $value ): string {
		$default   = self::clamp_slider_value( $field['rating_slider_default'] ?? 1 );
		$selected  = is_numeric( $value ) && (int) $value >= 1 && (int) $value <= 10 ? (int) $value : $default;
		$id        = $this->field_input_id( $field );
		$output_id = $id . '-value';

		$input = sprintf(
			'<input type="range" class="logicoo-form-rating-slider-input" id="%1$s" name="%2$s" min="1" max="10" step="1" value="%3$d" aria-describedby="%4$s"%5$s>',
			esc_attr( $id ),
			esc_attr( $this->field_name( $field ) ),
			$selected,
			esc_attr( $output_id ),
			! empty( $field['required'] ) ? ' required' : ''
		);

		$output = sprintf(
			'<output class="logicoo-form-rating-slider-value" id="%1$s" for="%2$s" hidden>%3$d</output>',
			esc_attr( $output_id ),
			esc_attr( $id ),
			$selected
		);

		return '<div class="logicoo-form-rating logicoo-form-rating--slider">' . $input . $output . '</div>';
	}

	/**
	 * @param mixed $value Valore grezzo (tipicamente `rating_slider_default` di configurazione).
	 * @return int Sempre compreso tra 1 e 10.
	 */
	private static function clamp_slider_value( $value ): int {
		$value = is_numeric( $value ) ? (int) $value : 1;

		return max( 1, min( 10, $value ) );
	}
}
