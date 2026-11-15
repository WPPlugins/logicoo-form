<?php
/**
 * Esportazione JSON di un singolo formulario.
 *
 * @package LogicooForm
 */

namespace LogicooForm\ImportExport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\PostType\FormCategoryTaxonomy;
use LogicooForm\Email\NotificationRepository;
use LogicooForm\Form\AddonConfig;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Form\LimitRuleRepository;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Support\Capabilities;
use LogicooForm\Support\Nonces;

/**
 * Export JSON di un formulario: **nessuna whitelist di chiavi mantenuta a
 * mano**. La
 * lista delle impostazioni scalari esportate è **derivata direttamente**
 * da `Form\FormMetaSchema::config_keys()` — la stessa fonte unica di
 * verità già usata da `Admin\MetaBoxes\FormSettingsMetaBox`/
 * `Form\FormSettingsRepository` per leggere/scrivere quelle impostazioni:
 * una chiave aggiunta in futuro a `config_keys()` viene inclusa
 * automaticamente nell'export, senza dover aggiornare questo file.
 *
 * Struttura (`Form\FormStructure`), CSS personalizzato, notifiche
 * (`Email\NotificationRepository`) e regole di limite di invio
 * (`Form\LimitRuleRepository`) restano gestiti dai rispettivi repository,
 * come già in `ImportExport\FormImporter` — stesso principio "una sola fonte
 * per chiave", non un dump grezzo di post meta.
 *
 * Innescato da un link nella meta box "Costruttore di Formulario"
 * (`Admin\MetaBoxes\BuilderMetaBox`) tramite il meccanismo nativo
 * `admin_action_{$action}` di WordPress (eseguito da `wp-admin/admin.php`
 * **prima** di qualunque output HTML, su qualunque schermata admin) —
 * a differenza di `Admin\Pages\EntriesPage`/`Admin\Pages\ImportPage`, che
 * usano `load-{hook}` perché vivono su una propria sotto-pagina di menu con
 * un hook suffix noto: la schermata di modifica di un formulario
 * (`post.php`) non ne ha uno specifico per formulario, quindi
 * `admin_action_` (dispatch per nome di azione, non per schermata) è il
 * meccanismo corretto qui.
 */
final class FormExporter {

	/**
	 * Versione del formato di export — incrementata solo se il formato
	 * cambia in modo incompatibile con un import precedente.
	 *
	 * @var string
	 */
	public const EXPORT_VERSION = '1';

	/**
	 * Nome dell'azione registrata con `admin_action_{action}`.
	 *
	 * @var string
	 */
	private const ACTION = 'logicoo_form_export_form';

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_action_' . self::ACTION, array( self::class, 'handle_export_request' ) );
	}

	/**
	 * Costruisce l'URL (già nonceato) del pulsante "Esporta formulario (JSON)".
	 *
	 * @param int $post_id ID del post formulario.
	 * @return string
	 */
	public static function export_url( int $post_id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'post'   => $post_id,
				),
				admin_url( 'admin.php' )
			),
			Nonces::form_export( $post_id )
		);
	}

	/**
	 * Callback di `admin_action_{$action}`: verifica capability + nonce,
	 * costruisce l'export e lo invia come download — non ritorna mai
	 * normalmente (`exit` o `wp_die()`).
	 *
	 * @return void
	 */
	public static function handle_export_request(): void {
		Capabilities::require_or_die();

		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- il valore seleziona solo quale azione nonce verificare subito sotto; nessun output prima del controllo.

		if ( $post_id <= 0 || FormPostType::POST_TYPE !== get_post_type( $post_id ) ) {
			wp_die( esc_html__( 'Form not found.', 'logicoo-form' ), '', array( 'response' => 404 ) );
		}

		check_admin_referer( Nonces::form_export( $post_id ) );

		self::stream( self::build_export_data( $post_id ), $post_id );
	}

	/**
	 * Costruisce i dati di export di un formulario — separata da
	 * `handle_export_request()` così la forma dei dati esportati resta
	 * verificabile/testabile indipendentemente dalla parte HTTP (stesso
	 * principio "core vs adattatore di trasporto" già applicato a
	 * `Submission\SubmissionController`).
	 *
	 * @param int $post_id ID del post formulario.
	 * @return array<string, mixed>
	 */
	public static function build_export_data( int $post_id ): array {
		/** @var FormRepository $forms */
		$forms = Plugin::instance()->container()->get( 'form.repository' );
		/** @var NotificationRepository $notifications */
		$notifications = Plugin::instance()->container()->get( 'email.notification_repository' );
		/** @var FormSettingsRepository $settings */
		$settings = Plugin::instance()->container()->get( 'form.settings_repository' );

		$export = array(
			'logicoo_form_export_version' => self::EXPORT_VERSION,
			// Titolo salvato, non `get_the_title()`: le entità e le virgolette tipografiche di `wptexturize()` finirebbero nel form importato (P-08).
			'post_title'                  => (string) get_post_field( 'post_title', $post_id, 'raw' ),
			'structure'                   => $forms->get_structure( $post_id )->to_array(),
			'notifications'               => $notifications->get_notifications( $post_id ),
			'config'                      => $settings->get_all( $post_id ),
			'limits'                      => ( new LimitRuleRepository() )->get_limits( $post_id ),
			'features'                    => FormFeatures::stored( $post_id ),
		);

		// QC-022 — solo se c'è: l'esportazione di un form senza configurazione degli addon resta come prima.
		$addon_config = AddonConfig::stored( $post_id );

		if ( array() !== $addon_config ) {
			$export['addon_config'] = $addon_config;
		}

		// FC-009 — il nome della categoria, solo se il form ne ha una (anche con la funzione spenta).
		$category = FormCategoryTaxonomy::export_name( $post_id );

		if ( '' !== $category ) {
			$export['category'] = $category;
		}

		return $export;
	}

	/**
	 * @param array<string, mixed> $export  Dati di export (`build_export_data()`).
	 * @param int                  $post_id ID del post formulario (solo per il nome del file).
	 * @return void
	 */
	private static function stream( array $export, int $post_id ): void {
		$json     = (string) wp_json_encode( $export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
		$filename = sanitize_file_name( 'logicoo-form-' . $post_id . '-' . gmdate( 'Y-m-d' ) . '.json' );

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'Content-Length: ' . strlen( $json ) );

		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON grezzo per un download di file, non markup HTML.
		exit;
	}
}
