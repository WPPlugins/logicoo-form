<?php
/**
 * Modelli di form offerti dagli addon.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Form\FormFeatures;
use LogicooForm\ImportExport\FormImporter;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Support\Capabilities;
use LogicooForm\Support\Nonces;

/**
 * QC-013 (`docs/ARCHITECTURE.md` §34.3): un addon offre modelli con il filtro `logicoo_form_form_templates`. Con almeno
 * un modello, "Aggiungi nuovo" mostra prima la scelta fra un form vuoto e i modelli; senza modelli nulla cambia.
 *
 * Un modello è un pacchetto nel formato di esportazione (`FormExporter`): si crea con `FormImporter` (stessa
 * sanitizzazione di un file importato, form in bozza) e poi si accende la funzione dell'addon che lo offre.
 */
final class FormTemplates {

	/**
	 * Parametro GET con la scelta: `blank` o l'id di un modello.
	 *
	 * @var string
	 */
	public const QUERY_ARG = 'logicoo_form_template';

	/**
	 * Registra l'hook.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'load-post-new.php', array( self::class, 'maybe_handle' ) );
	}

	/**
	 * Modelli validi, indicizzati per id.
	 *
	 * @return array<string, array{label: string, description: string, feature: string, package: array<string, mixed>}>
	 */
	public static function all(): array {
		/**
		 * Modelli di form offerti dagli addon (QC-013).
		 *
		 * @since 1.4.0
		 *
		 * @param array<int, array{id: string, label: string, description?: string, feature?: string, package: array<string, mixed>}> $templates Modelli (vuoto).
		 */
		$raw       = apply_filters( 'logicoo_form_form_templates', array() );
		$features  = FormFeatures::all();
		$templates = array();

		foreach ( is_array( $raw ) ? $raw : array() as $template ) {
			if ( ! is_array( $template ) || ! is_string( $template['id'] ?? null ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $template['id'] )
				|| 'blank' === $template['id'] || ! is_string( $template['label'] ?? null ) || '' === $template['label']
				|| ! is_array( $template['package'] ?? null ) || empty( $template['package']['logicoo_form_export_version'] ) ) {
				continue;
			}

			$feature = is_string( $template['feature'] ?? null ) ? $template['feature'] : '';

			if ( '' !== $feature && ! isset( $features[ $feature ] ) ) {
				continue;
			}

			$templates[ $template['id'] ] = array(
				'label'       => $template['label'],
				'description' => is_string( $template['description'] ?? null ) ? $template['description'] : '',
				'feature'     => $feature,
				'package'     => $template['package'],
			);
		}

		return $templates;
	}

	/**
	 * Su "Aggiungi nuovo" del tipo di post: scelta, creazione dal modello o editor vuoto.
	 *
	 * @return void
	 */
	public static function maybe_handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- lettura della scelta; il nonce è verificato in create() prima di creare qualunque cosa.
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( (string) $_GET['post_type'] ) ) : 'post';
		$choice    = isset( $_GET[ self::QUERY_ARG ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::QUERY_ARG ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( FormPostType::POST_TYPE !== $post_type || 'blank' === $choice ) {
			return;
		}

		$templates = self::all();

		if ( array() === $templates || ! Capabilities::current_user_can_manage() ) {
			return;
		}

		if ( '' !== $choice ) {
			self::create( $choice, $templates );

			return;
		}

		self::render_chooser( $templates );
	}

	/**
	 * Crea il form dal modello e apre il builder.
	 *
	 * @param string                              $id        Id del modello.
	 * @param array<string, array<string, mixed>> $templates Modelli validi.
	 * @return void
	 */
	private static function create( string $id, array $templates ): void {
		check_admin_referer( Nonces::FORM_TEMPLATE );

		if ( ! isset( $templates[ $id ] ) ) {
			wp_die( esc_html__( 'This template is no longer available.', 'logicoo-form' ) );
		}

		$template = $templates[ $id ];
		// Titolo del pacchetto (o il nome del modello), senza il suffisso di un file importato.
		$name   = is_string( $template['package']['post_title'] ?? null ) && '' !== trim( $template['package']['post_title'] ) ? $template['package']['post_title'] : $template['label'];
		$result = FormImporter::import_from_json( (string) wp_json_encode( $template['package'] ), $name );

		if ( empty( $result['success'] ) || empty( $result['post_id'] ) ) {
			wp_die( esc_html__( 'The form could not be created from this template.', 'logicoo-form' ) );
		}

		$post_id = (int) $result['post_id'];

		if ( '' !== $template['feature'] ) {
			$state                         = FormFeatures::stored( $post_id );
			$state[ $template['feature'] ] = array_merge( $state[ $template['feature'] ] ?? array(), array( 'enabled' => '1' ) );
			FormFeatures::import( $post_id, $state );
		}

		wp_safe_redirect( (string) get_edit_post_link( $post_id, 'raw' ) );
		exit;
	}

	/**
	 * Pagina di scelta, al posto dell'editor vuoto.
	 *
	 * @param array<string, array<string, mixed>> $templates Modelli validi.
	 * @return void
	 */
	private static function render_chooser( array $templates ): void {
		global $title;

		$title = __( 'Add New Form', 'logicoo-form' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- titolo della schermata letto da admin-header.php.
		$base  = admin_url( 'post-new.php?post_type=' . FormPostType::POST_TYPE );

		// La schermata è "post" ma la bozza non esiste ancora: la voce "Visualizza/Modifica" della barra leggerebbe
		// `post_type` di un post nullo (warning di `wp_admin_bar_edit_menu()`); qui non ha nulla da mostrare.
		remove_action( 'admin_bar_menu', 'wp_admin_bar_edit_menu', 80 );

		require_once ABSPATH . 'wp-admin/admin-header.php';

		echo '<div class="wrap logicoo-form-templates">';
		echo '<h1>' . esc_html( $title ) . '</h1>';
		echo '<p>' . esc_html__( 'Start from an empty form or from a template.', 'logicoo-form' ) . '</p>';
		echo '<ul class="logicoo-form-templates-list">';

		printf(
			'<li class="card"><h2>%1$s</h2><p>%2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a></p></li>',
			esc_html__( 'Blank form', 'logicoo-form' ),
			esc_html__( 'An empty form, built field by field.', 'logicoo-form' ),
			esc_url( add_query_arg( self::QUERY_ARG, 'blank', $base ) ),
			esc_html__( 'Create', 'logicoo-form' )
		);

		foreach ( $templates as $id => $template ) {
			printf(
				'<li class="card"><h2>%1$s</h2><p>%2$s</p><p><a class="button" href="%3$s">%4$s</a></p></li>',
				esc_html( $template['label'] ),
				esc_html( $template['description'] ),
				esc_url( wp_nonce_url( add_query_arg( self::QUERY_ARG, $id, $base ), Nonces::FORM_TEMPLATE ) ),
				esc_html__( 'Use this template', 'logicoo-form' )
			);
		}

		echo '</ul></div>';

		require_once ABSPATH . 'wp-admin/admin-footer.php';
		exit;
	}
}
