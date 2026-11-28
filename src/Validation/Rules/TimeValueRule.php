<?php
/**
 * Regola: formato del campo "Ora" (LF-015).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opera sul valore combinato prodotto da
 * `Submission\SubmissionRequest::value_for_field()` — `"HH:MM"` (24 ore) o
 * `"HH:MM AM/PM"` (12 ore), sempre 2 cifre per ora/minuti. Verifica forma,
 * intervallo (0-23 o 1-12 per l'ora, 0-59 per i minuti) e — se
 * `minute_step` è maggiore di 1 — che i minuti siano un multiplo esatto del
 * passo configurato (es. solo `:00`/`:15`/`:30`/`:45` con passo 15): un
 * `<select>` in frontend non può mai inviare un valore fuori da queste
 * opzioni, ma un `<input type="number">` (`time_mode` "Campi di testo") sì —
 * questa regola resta comunque l'unica autorevole, mai il solo `min`/`max`/
 * `step` HTML lato client.
 */
final class TimeValueRule implements RuleInterface {

	/**
	 * @param string               $value Valore già stringa, trim-ato, non vuoto.
	 * @param array<string, mixed> $field Configurazione del campo (`time_format`/`minute_step`).
	 * @return string|null
	 */
	public function check( string $value, array $field ): ?string {
		$label  = (string) ( $field['label'] ?? '' );
		$is_12h = '12' === (string) ( $field['time_format'] ?? '24' );
		$step   = max( 1, (int) ( $field['minute_step'] ?? 1 ) );

		if ( $is_12h ) {
			if ( 1 !== preg_match( '/^(\d{1,2}):(\d{2}) (AM|PM)$/', $value, $matches ) ) {
				return $this->format_error( $label );
			}

			$hour = (int) $matches[1];

			if ( $hour < 1 || $hour > 12 ) {
				return $this->format_error( $label );
			}
		} else {
			if ( 1 !== preg_match( '/^(\d{1,2}):(\d{2})$/', $value, $matches ) ) {
				return $this->format_error( $label );
			}

			$hour = (int) $matches[1];

			if ( $hour < 0 || $hour > 23 ) {
				return $this->format_error( $label );
			}
		}

		$minute = (int) $matches[2];

		if ( $minute < 0 || $minute > 59 ) {
			return $this->format_error( $label );
		}

		if ( 0 !== $minute % $step ) {
			return $this->messages( $field )['minutes'];
		}

		return null;
	}

	/**
	 * VE — testi della regola per questo campo, senza un valore da controllare (catalogo dei messaggi nella pagina,
	 * `Frontend\ErrorTexts`, docs/ARCHITECTURE.md §60): codice → messaggio, gli stessi che restituisce `check()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function messages( array $field ): array {
		$label    = (string) ( $field['label'] ?? '' );
		$step     = max( 1, (int) ( $field['minute_step'] ?? 1 ) );
		$messages = array( 'time' => $this->format_error( $label ) );

		if ( $step > 1 ) {
			$messages['minutes'] = sprintf(
				/* translators: 1: field label, 2: allowed minute interval (e.g. 15). */
				__( 'The "%1$s" field only accepts minutes that are multiples of %2$d.', 'logicoo-form' ),
				$label,
				$step
			);
		}

		return $messages;
	}

	/**
	 * @param string $label Etichetta del campo.
	 * @return string
	 */
	private function format_error( string $label ): string {
		/* translators: %s: field label. */
		return sprintf( __( 'The "%s" field must be a valid time.', 'logicoo-form' ), $label );
	}
}
