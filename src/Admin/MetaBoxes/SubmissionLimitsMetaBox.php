<?php
/**
 * Meta box "Limiti di invio".
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\MetaBoxes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Form\LimitRuleRepository;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Support\Nonces;

/**
 * Meta box "Limiti di invio" (LI-001, docs/SPECIFICATION.md §17,
 * docs/ARCHITECTURE.md §14.8) — mirror esatto di
 * `Admin\MetaBoxes\EmailNotificationsMetaBox`: repeater di regole
 * indipendenti, interamente client-side (`assets/admin/js/limits.js`), stato
 * in memoria sincronizzato in un `<textarea hidden>` ad ogni modifica,
 * salvato con il normale invio del form di modifica post — nessun
 * meccanismo AJAX separato.
 *
 * **Elenco dei campi disponibili come sorgente per il limite cumulativo**:
 * letto dalla struttura del formulario così com'è salvata
 * (`Form\FormRepository::get_active_pages()`), non dallo stato in-memoria
 * non ancora salvato del builder nella stessa schermata — stessa
 * limitazione pragmatica già documentata per `EmailNotificationsMetaBox`.
 */
final class SubmissionLimitsMetaBox {

	/**
	 * Nome del campo POST che contiene la lista regole in JSON.
	 *
	 * @var string
	 */
	private const LIMITS_FIELD = 'logicoo_form_limits';

	/**
	 * Nome del campo nonce.
	 *
	 * @var string
	 */
	private const NONCE_FIELD = 'logicoo_form_limits_nonce';

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add_meta_box' ) );
		add_action( 'save_post_' . FormPostType::POST_TYPE, array( self::class, 'save' ) );
	}

	/**
	 * @return void
	 */
	public static function add_meta_box(): void {
		add_meta_box(
			'logicoo_form_limits',
			__( 'Submission Limits', 'logicoo-form' ),
			array( self::class, 'render' ),
			FormPostType::POST_TYPE,
			'normal',
			'default'
		);
	}

	/**
	 * Renderizza lo scheletro della meta box: nonce, textarea nascosto con
	 * le regole correnti (JSON), contenitore che il JS popola al
	 * caricamento.
	 *
	 * @param \WP_Post $post Post formulario in modifica.
	 * @return void
	 */
	public static function render( \WP_Post $post ): void {
		wp_nonce_field( Nonces::limits_save( $post->ID ), self::NONCE_FIELD );

		/** @var LimitRuleRepository $repository */
		$repository = Plugin::instance()->container()->get( 'form.limit_rule_repository' );
		$limits     = $repository->get_limits( $post->ID );

		echo '<div id="logicoo-form-limits" class="logicoo-form-limits" data-form-id="' . esc_attr( (string) $post->ID ) . '">';

		printf(
			'<textarea id="logicoo-form-limits-structure" name="%1$s" hidden>%2$s</textarea>',
			esc_attr( self::LIMITS_FIELD ),
			esc_textarea( (string) wp_json_encode( $limits ) )
		);

		echo '<div class="logicoo-form-limits-list" id="logicoo-form-limits-list"></div>';
		echo '<button type="button" class="button" id="logicoo-form-limits-add">' . esc_html__( '+ Add rule', 'logicoo-form' ) . '</button>';

		echo '<noscript><p class="logicoo-form-limits-noscript">' . esc_html__( 'Managing submission limits requires JavaScript to be enabled in your browser.', 'logicoo-form' ) . '</p></noscript>';

		echo '</div>';
	}

	/**
	 * Salva le regole inviate dal repeater — protetto da nonce
	 * per-formulario, guardia autosave, capability `edit_post` sul
	 * formulario specifico (stessa protezione di `EmailNotificationsMetaBox::save()`).
	 * `LimitRuleRepository::save_limits()` normalizza/ri-sanitizza ogni
	 * regola prima del salvataggio (nessuna fiducia nel JSON grezzo inviato
	 * dal browser).
	 *
	 * @param int $post_id ID del post in salvataggio.
	 * @return void
	 */
	public static function save( int $post_id ): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) );

		if ( ! wp_verify_nonce( $nonce, Nonces::limits_save( $post_id ) ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( ! isset( $_POST[ self::LIMITS_FIELD ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON: decodificato e sanitizzato subito sotto da LimitRuleRepository::sanitize_limits().
		$raw_json = wp_unslash( $_POST[ self::LIMITS_FIELD ] );
		$decoded  = is_string( $raw_json ) && '' !== trim( $raw_json ) ? json_decode( $raw_json, true ) : null;
		$limits   = LimitRuleRepository::sanitize_limits( is_array( $decoded ) ? $decoded : array() );

		/** @var LimitRuleRepository $repository */
		$repository = Plugin::instance()->container()->get( 'form.limit_rule_repository' );
		$repository->save_limits( $post_id, $limits );
	}
}
