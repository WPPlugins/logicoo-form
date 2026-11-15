<?php
/**
 * Riquadro "Category" della modifica del form (traccia FC).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\MetaBoxes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\PostType\FormCategoryTaxonomy;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Support\Capabilities;
use LogicooForm\Support\Nonces;

/**
 * Tendina della categoria nella colonna di destra, con creazione rapida via AJAX (FC-002, FC-003,
 * docs/ARCHITECTURE.md §54.2). Il salvataggio avviene solo se il nonce del riquadro è nella richiesta: con l'opzione
 * spenta il riquadro non c'è e l'assegnazione resta com'è (FC-010).
 */
final class FormCategoryMetaBox {

	/**
	 * Campo della tendina.
	 */
	public const FIELD = 'logicoo_form_category_id';

	/**
	 * Campo del nonce del salvataggio.
	 */
	public const NONCE_FIELD = 'logicoo_form_category_nonce';

	/**
	 * Azione AJAX della creazione rapida.
	 */
	public const AJAX_ACTION = 'logicoo_form_add_category';

	/**
	 * Aggancia gli hook.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes_' . FormPostType::POST_TYPE, array( self::class, 'add_meta_box' ) );
		add_action( 'save_post_' . FormPostType::POST_TYPE, array( self::class, 'save' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( self::class, 'handle_add' ) );
	}

	/**
	 * Registra il riquadro, solo con la funzione accesa.
	 *
	 * @return void
	 */
	public static function add_meta_box(): void {
		if ( ! FormCategoryTaxonomy::enabled() ) {
			return;
		}

		add_meta_box(
			'logicoo_form_category',
			__( 'Category', 'logicoo-form' ),
			array( self::class, 'render' ),
			FormPostType::POST_TYPE,
			'side',
			'default'
		);
	}

	/**
	 * Stampa il riquadro. Senza JavaScript: tendina e link alla gestione; il pannello di creazione resta `hidden`.
	 *
	 * @param \WP_Post $post Form in modifica.
	 * @return void
	 */
	public static function render( \WP_Post $post ): void {
		wp_nonce_field( Nonces::form_category_save( (int) $post->ID ), self::NONCE_FIELD );

		$current = FormCategoryTaxonomy::of_form( (int) $post->ID );
		$current = null !== $current ? (int) $current->term_id : 0;

		echo '<div class="logicoo-form-category-box" data-role="category-box">';
		printf( '<p><label for="logicoo-form-category-select" class="screen-reader-text">%s</label>', esc_html__( 'Form category', 'logicoo-form' ) );
		printf( '<select name="%1$s" id="logicoo-form-category-select" class="widefat">', esc_attr( self::FIELD ) );
		printf( '<option value="0"%1$s>%2$s</option>', selected( $current, 0, false ), esc_html__( 'No category', 'logicoo-form' ) );

		foreach ( FormCategoryTaxonomy::options() as $term_id => $name ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $term_id, selected( $current, $term_id, false ), esc_html( $name ) );
		}

		echo '</select></p>';

		printf(
			'<p hidden data-role="category-toggle-wrap"><button type="button" class="button-link" data-role="category-toggle" aria-expanded="false" aria-controls="logicoo-form-category-new">%s</button></p>',
			esc_html__( 'Add new category', 'logicoo-form' )
		);

		echo '<div id="logicoo-form-category-new" hidden data-role="category-panel">';
		printf( '<p><label for="logicoo-form-category-name">%s</label>', esc_html__( 'New category name', 'logicoo-form' ) );
		echo '<input type="text" id="logicoo-form-category-name" class="widefat" maxlength="200" aria-describedby="logicoo-form-category-error" data-role="category-name"></p>';
		printf( '<p><button type="button" class="button" data-role="category-add">%s</button></p>', esc_html__( 'Add category', 'logicoo-form' ) );
		echo '<p id="logicoo-form-category-error" class="logicoo-form-category-error" data-role="category-error"></p>';
		echo '</div>';

		echo '<p class="screen-reader-text" aria-live="polite" data-role="category-status"></p>';

		printf( '<p><a href="%1$s">%2$s</a></p>', esc_url( FormCategoryTaxonomy::manage_url() ), esc_html__( 'Manage categories', 'logicoo-form' ) );
		echo '</div>';
	}

	/**
	 * Salva la categoria del form.
	 *
	 * @param int $post_id Id del form.
	 * @return void
	 */
	public static function save( int $post_id ): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) );

		if ( ! wp_verify_nonce( $nonce, Nonces::form_category_save( $post_id ) ) ) {
			return;
		}

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$term_id = isset( $_POST[ self::FIELD ] ) ? absint( wp_unslash( $_POST[ self::FIELD ] ) ) : 0;

		FormCategoryTaxonomy::assign( $post_id, $term_id );
	}

	/**
	 * Creazione rapida (FC-003): nonce, capability, nome sanificato, nessun doppione.
	 *
	 * @return void
	 */
	public static function handle_add(): void {
		if ( false === check_ajax_referer( Nonces::FORM_CATEGORY_ADD, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'The page has expired. Reload it and try again.', 'logicoo-form' ) ), 403 );
		}

		if ( ! Capabilities::current_user_can_manage() || ! FormCategoryTaxonomy::enabled() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to create categories.', 'logicoo-form' ) ), 403 );
		}

		$name   = isset( $_POST['name'] ) && is_string( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$result = FormCategoryTaxonomy::create( $name );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		$term = get_term( $result, FormCategoryTaxonomy::TAXONOMY );

		wp_send_json_success(
			array(
				'term_id' => (int) $result,
				'name'    => $term instanceof \WP_Term ? wp_specialchars_decode( $term->name, ENT_QUOTES ) : $name,
			)
		);
	}
}
