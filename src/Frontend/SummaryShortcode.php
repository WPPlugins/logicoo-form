<?php
/**
 * Shortcode del punto di ancoraggio del riepilogo dal vivo.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `[logicoo_form_summary]` / `[logicoo_form_summary id="X"]`: emette un
 * segnaposto vuoto in cui `assets/frontend/js/summary.js` sposta il
 * riepilogo dal vivo dei formulari con posizione "Con shortcode". Senza
 * `id` il segnaposto serve il primo formulario della pagina che non ne ha
 * uno dedicato; con `id` serve solo quel formulario. Nessun contenuto
 * finché il JavaScript non lo riempie: il riepilogo è comunque solo un
 * miglioramento JavaScript.
 */
final class SummaryShortcode {

	public const TAG = 'logicoo_form_summary';

	/**
	 * Registra lo shortcode.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_shortcode( self::TAG, array( self::class, 'render' ) );
	}

	/**
	 * @param array<string, mixed>|string $atts Attributi grezzi dello shortcode.
	 * @return string
	 */
	public static function render( $atts ): string {
		$atts = shortcode_atts(
			array( 'id' => 0 ),
			is_array( $atts ) ? $atts : array(),
			self::TAG
		);

		$form_id = absint( $atts['id'] );

		return sprintf(
			'<div class="logicoo-form logicoo-form-summary-slot" data-logicoo-form-summary-for="%s"></div>',
			esc_attr( $form_id > 0 ? (string) $form_id : '' )
		);
	}
}
