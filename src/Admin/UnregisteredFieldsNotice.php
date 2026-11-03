<?php
/**
 * Avviso in wp-admin per i form pubblicati con un campo di un addon non attivo.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\UnregisteredFields;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Form\FormRepository;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Support\Capabilities;

/**
 * UT-009 (`docs/ARCHITECTURE.md` §30.4): senza questo avviso il gestore saprebbe dei form bloccati solo dal registro.
 * Solo nelle schermate di Logicoo Form (elenco, builder e sottopagine, tutte con il tipo di post del plugin) e solo
 * per chi gestisce i form. Calcolato a ogni caricamento, senza cache: sparisce appena l'addon torna attivo.
 */
final class UnregisteredFieldsNotice {

	/**
	 * Registra l'hook dell'avviso.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
	}

	/**
	 * Stampa l'avviso quando serve.
	 *
	 * @return void
	 */
	public static function render(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen instanceof \WP_Screen || FormPostType::POST_TYPE !== $screen->post_type || ! Capabilities::current_user_can_manage() ) {
			return;
		}

		self::render_missing_features();

		$forms = self::affected_forms();

		if ( array() === $forms ) {
			return;
		}

		$items = '';

		foreach ( $forms as $form ) {
			$title = '' !== $form->post_title ? $form->post_title : sprintf(
				/* translators: %d: ID of the form. */
				__( 'Form #%d', 'logicoo-form' ),
				$form->ID
			);
			$link = get_edit_post_link( $form->ID );

			$items .= null !== $link && '' !== $link
				? sprintf( '<li><a href="%1$s">%2$s</a></li>', esc_url( $link ), esc_html( $title ) )
				: sprintf( '<li>%s</li>', esc_html( $title ) );
		}

		printf(
			'<div class="notice notice-warning"><p>%1$s</p><ul>%2$s</ul></div>',
			esc_html__( 'These published forms contain fields of an add-on that is not active. They cannot be sent until the add-on is activated again:', 'logicoo-form' ),
			$items // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ogni parte è già passata da esc_url()/esc_html() sopra.
		);
	}

	/**
	 * QC-012 — form pubblicati che hanno accesa una funzione necessaria il cui addon manca o non può servirla: un
	 * elenco a parte, con il motivo accanto a ogni form.
	 *
	 * @return void
	 */
	private static function render_missing_features(): void {
		$items = '';

		foreach ( ( new FormRepository() )->get_published_forms() as $form ) {
			$missing = FormFeatures::missing_required( $form->ID );

			if ( array() === $missing ) {
				continue;
			}

			$title = '' !== $form->post_title ? $form->post_title : sprintf(
				/* translators: %d: ID of the form. */
				__( 'Form #%d', 'logicoo-form' ),
				$form->ID
			);
			$link = get_edit_post_link( $form->ID );
			$name = null !== $link && '' !== $link ? sprintf( '<a href="%1$s">%2$s</a>', esc_url( $link ), esc_html( $title ) ) : esc_html( $title );

			$items .= '<li>' . $name . ' — ' . esc_html( implode( ' ', $missing ) ) . '</li>';
		}

		if ( '' === $items ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%1$s</p><ul>%2$s</ul></div>',
			esc_html__( 'These published forms need an add-on feature that is not available. They cannot be sent until it is available again:', 'logicoo-form' ),
			$items // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ogni parte è già passata da esc_url()/esc_html() sopra.
		);
	}

	/**
	 * Form pubblicati con almeno un campo di un tipo non registrato, nelle pagine attive.
	 *
	 * @return \WP_Post[]
	 */
	private static function affected_forms(): array {
		$repository = new FormRepository();
		$affected   = array();

		foreach ( $repository->get_published_forms() as $form ) {
			if ( array() !== UnregisteredFields::from_pages( $repository->get_active_pages( $form->ID ) ) ) {
				$affected[] = $form;
			}
		}

		return $affected;
	}
}
