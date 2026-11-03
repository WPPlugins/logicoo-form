<?php
/**
 * Meta box "Notifiche Email".
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\MetaBoxes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Admin\Notices;
use LogicooForm\Email\NotificationMailer;
use LogicooForm\Email\NotificationRepository;
use LogicooForm\Form\FormRepository;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Support\Nonces;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Meta box "Notifiche email": repeater di notifiche indipendenti,
 * interamente client-side (`assets/admin/js/notifications.js`, stesso
 * approccio già usato per `BuilderMetaBox` — stato in memoria sincronizzato
 * in un `<textarea hidden>` ad ogni modifica, salvato con il normale invio
 * del form di modifica post, nessun meccanismo AJAX separato).
 *
 * **Elenco dei campi disponibili per destinatario/Reply-To/condizioni**:
 * letto dalla struttura del formulario **così com'è salvata**
 * (`Form\FormRepository::get_structure()`), non dallo stato in-memoria non
 * ancora salvato del builder nella stessa schermata: il menu "Rispondi a..."
 * viene popolato dinamicamente con l'elenco dei campi del formulario
 * corrente al caricamento della pagina, quindi un campo appena aggiunto nel
 * builder compare nei menu di questa meta box solo dopo aver salvato e
 * ricaricato la schermata — limitazione pragmatica accettata, non un bug.
 */
final class EmailNotificationsMetaBox {

	/**
	 * Nome del campo POST che contiene la lista notifiche in JSON.
	 *
	 * @var string
	 */
	private const NOTIFICATIONS_FIELD = 'logicoo_form_notifications';

	/**
	 * Nome del campo nonce.
	 *
	 * @var string
	 */
	private const NONCE_FIELD = 'logicoo_form_notifications_nonce';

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
			'logicoo_form_notifications',
			__( 'Email Notifications', 'logicoo-form' ),
			array( self::class, 'render' ),
			FormPostType::POST_TYPE,
			'normal',
			'default'
		);
	}

	/**
	 * Renderizza lo scheletro della meta box: nonce, textarea nascosto con
	 * le notifiche correnti (JSON), contenitore che il JS popola al
	 * caricamento.
	 *
	 * @param \WP_Post $post Post formulario in modifica.
	 * @return void
	 */
	public static function render( \WP_Post $post ): void {
		wp_nonce_field( Nonces::notifications_save( $post->ID ), self::NONCE_FIELD );

		/** @var NotificationRepository $repository */
		$repository    = Plugin::instance()->container()->get( 'email.notification_repository' );
		$notifications = $repository->get_notifications( $post->ID );

		echo '<div id="logicoo-form-notifications" class="logicoo-form-notifications" data-form-id="' . esc_attr( (string) $post->ID ) . '">';

		printf(
			'<textarea id="logicoo-form-notifications-structure" name="%1$s" hidden>%2$s</textarea>',
			esc_attr( self::NOTIFICATIONS_FIELD ),
			esc_textarea( (string) wp_json_encode( $notifications ) )
		);

		echo '<div class="logicoo-form-notifications-list" id="logicoo-form-notifications-list"></div>';
		echo '<button type="button" class="button" id="logicoo-form-notifications-add">' . esc_html__( '+ Add notification', 'logicoo-form' ) . '</button>';

		echo '<noscript><p class="logicoo-form-notifications-noscript">' . esc_html__( 'Managing email notifications requires JavaScript to be enabled in your browser.', 'logicoo-form' ) . '</p></noscript>';

		echo '</div>';
	}

	/**
	 * Salva le notifiche inviate dal repeater — protetto da nonce
	 * per-formulario, guardia autosave, capability `edit_post` sul
	 * formulario specifico (stessa protezione di `BuilderMetaBox::save()`).
	 * `NotificationRepository::save_notifications()` normalizza/ri-sanitizza
	 * ogni notifica prima del salvataggio (nessuna fiducia nel JSON grezzo
	 * inviato dal browser).
	 *
	 * @param int $post_id ID del post in salvataggio.
	 * @return void
	 */
	public static function save( int $post_id ): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) );

		if ( ! wp_verify_nonce( $nonce, Nonces::notifications_save( $post_id ) ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( ! isset( $_POST[ self::NOTIFICATIONS_FIELD ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON: decodificato e sanitizzato subito sotto da NotificationRepository::sanitize_notifications().
		$raw_json = wp_unslash( $_POST[ self::NOTIFICATIONS_FIELD ] );
		$decoded  = is_string( $raw_json ) && '' !== trim( $raw_json ) ? json_decode( $raw_json, true ) : null;

		/** @var NotificationRepository $repository */
		$repository    = Plugin::instance()->container()->get( 'email.notification_repository' );
		$notifications = NotificationRepository::sanitize_notifications( is_array( $decoded ) ? $decoded : array() );

		$repository->save_notifications( $post_id, $notifications );

		// B-04 — un indirizzo non valido non riceverà nulla: lo si dice subito all'amministratore.
		foreach ( $repository->get_notifications( $post_id ) as $notification ) {
			if ( NotificationMailer::invalid_fixed_count( $notification ) > 0 ) {
				add_filter(
					'redirect_post_location',
					static function ( string $location ): string {
						return Notices::add_to_redirect( $location, 'invalid_notification_recipient' );
					}
				);

				break;
			}
		}

		// PF-020 — un campo di un gruppo ripetibile citato da solo non riceverà nulla. Il controllo si fa al redirect,
		// quando anche il builder ha salvato la struttura del form nella stessa richiesta.
		add_filter(
			'redirect_post_location',
			static function ( string $location ) use ( $post_id, $repository ): string {
				/** @var FormRepository $forms */
				$forms  = Plugin::instance()->container()->get( 'form.repository' );
				$fields = ServerValidationPipeline::flatten_fields( $forms->get_structure( $post_id ) );

				foreach ( $repository->get_notifications( $post_id ) as $notification ) {
					if ( NotificationMailer::group_field_references( $notification, $fields ) > 0 ) {
						return Notices::add_to_redirect( $location, 'repeater_recipient' );
					}
				}

				return $location;
			}
		);
	}
}
