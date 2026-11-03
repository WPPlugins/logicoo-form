<?php
/**
 * Avviso di form non disponibile per un campo di un tipo non registrato.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\FieldTypeRegistry;
use LogicooForm\Support\Capabilities;

/**
 * Markup dell'avviso di UT-002/UT-003 (`docs/ARCHITECTURE.md` §30.3): al posto dell'intero form quando il campo è
 * sempre visibile, al posto del solo campo quando ha una condizione. Il visitatore legge un testo generico; chi
 * gestisce i form legge anche quale campo richiede un addon non attivo.
 */
final class UnavailableNotice {

	/**
	 * Testo per il visitatore, uguale nella pagina e nell'esito di un invio rifiutato.
	 *
	 * @return string
	 */
	public static function message(): string {
		return __( 'This form is temporarily unavailable. Please try again later.', 'logicoo-form' );
	}

	/**
	 * Avviso che sostituisce l'intero form. Il contenitore `logicoo-form` porta le variabili dei colori e gli stili
	 * globali; senza `data-logicoo-form` il JavaScript non lo avvia.
	 *
	 * @param array<string, array<string, mixed>> $unregistered Campi senza tipo registrato.
	 * @return string
	 */
	public static function form( array $unregistered ): string {
		return sprintf(
			'<div class="logicoo-form logicoo-form-unavailable"><div class="logicoo-form-notice logicoo-form-notice--warning" role="status"><p>%1$s</p>%2$s</div></div>',
			esc_html( self::message() ),
			self::details( $unregistered )
		);
	}

	/**
	 * QC-012 — avviso che sostituisce l'intero form quando manca una funzione necessaria di un addon.
	 *
	 * @param array<string, string> $lines Righe per chi gestisce i form (`FormFeatures::missing_required()`).
	 * @return string
	 */
	public static function features( array $lines ): string {
		$details = '';

		if ( Capabilities::current_user_can_manage() ) {
			foreach ( $lines as $line ) {
				$details .= '<p>' . esc_html( $line ) . '</p>';
			}
		}

		return sprintf(
			'<div class="logicoo-form logicoo-form-unavailable"><div class="logicoo-form-notice logicoo-form-notice--warning" role="status"><p>%1$s</p>%2$s</div></div>',
			esc_html( self::message() ),
			$details
		);
	}

	/**
	 * Avviso al posto di un campo con una condizione, nello stesso contenitore che `form-core.js` mostra e nasconde
	 * con le condizioni.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	public static function field( array $field ): string {
		return sprintf(
			'<div class="logicoo-form-field logicoo-form-field--unavailable" data-logicoo-form-field="%1$s"><div class="logicoo-form-notice logicoo-form-notice--warning" role="status"><p>%2$s</p>%3$s</div></div>',
			esc_attr( (string) ( $field['id'] ?? '' ) ),
			esc_html( self::message() ),
			self::details( array( $field ) )
		);
	}

	/**
	 * Una riga per campo, solo per chi gestisce i form.
	 *
	 * @param array<int|string, array<string, mixed>> $fields Campi senza tipo registrato.
	 * @return string
	 */
	private static function details( array $fields ): string {
		if ( ! Capabilities::current_user_can_manage() ) {
			return '';
		}

		$html = '';

		foreach ( $fields as $field ) {
			if ( null !== FieldTypeRegistry::get( (string) ( $field['type'] ?? '' ) ) ) {
				/* translators: 1: label of the field, 2: ID of the field. */
				$format = __( 'Field "%1$s" (%2$s) cannot be used inside a repeatable group: move it out of the group.', 'logicoo-form' );
			} else {
				/* translators: 1: label of the field, 2: ID of the field. */
				$format = __( 'Field "%1$s" (%2$s) needs an add-on that is not active.', 'logicoo-form' );
			}

			$html .= '<p>' . esc_html( sprintf( $format, (string) ( $field['label'] ?? '' ), (string) ( $field['id'] ?? '' ) ) ) . '</p>';
		}

		return $html;
	}
}
