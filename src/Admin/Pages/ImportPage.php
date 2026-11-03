<?php
/**
 * Schermata "Importazione" — crea un nuovo formulario da un file JSON esportato.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\ImportExport\FormImporter;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Support\Capabilities;
use LogicooForm\Support\Nonces;

/**
 * Schermata "Importazione". Come `Admin\Pages\EntriesPage`, l'elaborazione della
 * richiesta avviene in `handle_import()`, agganciata da `Admin\MenuManager`
 * a `load-{hook}` — **prima** che `admin-header.php` invii l'intestazione,
 * quindi un vero redirect PRG (`wp_safe_redirect()` + `exit`) è possibile
 * qui (a differenza di `SettingsPage`, che elabora dentro il proprio
 * `render()` e non può rediregere).
 *
 * Tutta la logica di validazione/creazione vive in `ImportExport\FormImporter`
 * (core), questa classe è solo l'adattatore HTTP: legge `$_POST`/`$_FILES`,
 * chiama il core, traduce l'esito in un redirect con notice — stesso
 * principio "core vs adattatore" già applicato a `Submission\SubmissionController`.
 */
final class ImportPage {

	/**
	 * Slug della sotto-pagina di menu — unica fonte di verità, letta anche
	 * da `Admin\MenuManager`.
	 *
	 * @var string
	 */
	public const MENU_SLUG = 'logicoo-form-import';

	/**
	 * @var string
	 */
	private const FILE_FIELD = 'logicoo_form_import_file';

	/**
	 * @var string
	 */
	private const TITLE_FIELD = 'logicoo_form_import_title';

	/**
	 * @var string
	 */
	private const SUBMIT_FIELD = 'logicoo_form_do_import';

	/**
	 * @var string
	 */
	private const RESULT_QUERY_ARG = 'logicoo_form_import_result';

	/**
	 * @var string
	 */
	private const ERROR_QUERY_ARG = 'logicoo_form_import_error';

	/**
	 * @var string
	 */
	private const IMPORTED_ID_QUERY_ARG = 'logicoo_form_imported_id';

	/**
	 * Elabora un'eventuale importazione e redirige — agganciata da
	 * `Admin\MenuManager` a `load-{hook}` della sotto-pagina, prima di
	 * qualunque output.
	 *
	 * @return void
	 */
	public static function handle_import(): void {
		Capabilities::require_or_die();

		if ( ! isset( $_POST[ self::SUBMIT_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo marcatore di presenza, il nonce è verificato subito sotto prima di leggere qualunque altro dato della richiesta.
			return;
		}

		check_admin_referer( Nonces::IMPORT_FORM );

		$custom_title = isset( $_POST[ self::TITLE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::TITLE_FIELD ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato dalla riga precedente.

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato sopra; $_FILES non è mai soggetto a magic-quotes (nessun wp_unslash necessario).
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_FILES è un array di metadati controllati da PHP (tmp_name/size/error), validato da FormImporter::import_from_uploaded_file() (estensione/dimensione/contenuto), non un valore testuale da sanitizzare inline.
		$file = is_array( $_FILES[ self::FILE_FIELD ] ?? null ) ? $_FILES[ self::FILE_FIELD ] : array();

		$result = FormImporter::import_from_uploaded_file( $file, $custom_title );

		if ( ! $result['success'] ) {
			self::redirect_error( $result['error'] );
		}

		self::redirect_success( $result['post_id'] );
	}

	/**
	 * @param string $code Codice di errore (`ImportExport\FormImporter::ERROR_*`).
	 * @return void
	 */
	private static function redirect_error( string $code ): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type'           => FormPostType::POST_TYPE,
					'page'                => self::MENU_SLUG,
					self::ERROR_QUERY_ARG => $code,
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}

	/**
	 * @param int $post_id Id del nuovo formulario importato.
	 * @return void
	 */
	private static function redirect_success( int $post_id ): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type'                 => FormPostType::POST_TYPE,
					'page'                      => self::MENU_SLUG,
					self::RESULT_QUERY_ARG      => '1',
					self::IMPORTED_ID_QUERY_ARG => $post_id,
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}

	/**
	 * Renderizza la schermata — chiamata dal callback registrato in
	 * `Admin\MenuManager`, dopo che `handle_import()` ha già elaborato ed
	 * eventualmente rediretto.
	 *
	 * @return void
	 */
	public static function render(): void {
		Capabilities::require_or_die();

		/*
		 * `logicoo-form-import` è un marcatore puramente presentazionale
		 * (circoscrive `import.css` senza toccare lo stile nativo di WordPress
		 * su altre schermate), sullo stesso modello di `.logicoo-form-entries`
		 * di `EntriesPage`.
		 */
		echo '<div class="wrap logicoo-form-import">';
		echo '<h1>' . esc_html__( 'Form import', 'logicoo-form' ) . '</h1>';

		self::render_notice();

		echo '<div class="card" style="box-sizing:border-box;max-width:600px;padding:1px 20px 20px;margin-top:16px;">';
		echo '<p>' . esc_html__( 'Import a .json file previously exported from Logicoo Form. A new form will be created with the pages, fields, email notifications, and configuration contained in the file — an existing form is never overwritten.', 'logicoo-form' ) . '</p>';

		echo '<form method="post" enctype="multipart/form-data">';
		wp_nonce_field( Nonces::IMPORT_FORM );
		echo '<table class="form-table" role="presentation">';

		echo '<tr><th scope="row"><label for="' . esc_attr( self::TITLE_FIELD ) . '">' . esc_html__( 'Imported form name', 'logicoo-form' ) . '</label></th><td>';
		printf(
			'<input type="text" id="%1$s" name="%1$s" class="regular-text" placeholder="%2$s">',
			esc_attr( self::TITLE_FIELD ),
			esc_attr__( 'Leave empty to use the original name', 'logicoo-form' )
		);
		echo '<p class="description">' . esc_html__( 'If left empty, the original name will be used with the suffix " (imported)".', 'logicoo-form' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="' . esc_attr( self::FILE_FIELD ) . '">' . esc_html__( 'JSON file to import', 'logicoo-form' ) . '</label></th><td>';
		printf(
			'<input type="file" id="%1$s" name="%1$s" accept=".json" required>',
			esc_attr( self::FILE_FIELD )
		);
		printf(
			'<p class="description">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: maximum file size, e.g. "2 MB". */
					__( 'Select a .json file exported from Logicoo Form (maximum %s).', 'logicoo-form' ),
					size_format( FormImporter::MAX_FILE_SIZE )
				)
			)
		);
		echo '</td></tr>';

		echo '</table>';
		printf(
			'<p class="submit"><button type="submit" name="%1$s" value="1" class="button button-primary button-hero">%2$s</button></p>',
			esc_attr( self::SUBMIT_FIELD ),
			esc_html__( 'Import the form', 'logicoo-form' )
		);
		echo '</form>';
		echo '</div>';

		echo '<div class="notice notice-info" style="box-sizing:border-box;max-width:600px;margin-top:16px;padding:12px 16px;">';
		echo '<p><strong>' . esc_html__( 'How do I export a form?', 'logicoo-form' ) . '</strong></p>';
		echo '<p>' . esc_html__( 'Open the form you want to export and use the "Export form (JSON)" button at the top of the builder. A .json file will be downloaded automatically.', 'logicoo-form' ) . '</p>';
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Notice di conferma/errore dopo un redirect (sola lettura, nessuna
	 * scrittura innescata da questi parametri).
	 *
	 * @return void
	 */
	private static function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- sola lettura per un messaggio di conferma, nessuna scrittura.
		if ( isset( $_GET[ self::RESULT_QUERY_ARG ] ) && '1' === sanitize_key( wp_unslash( (string) $_GET[ self::RESULT_QUERY_ARG ] ) ) ) {
			$imported_id = absint( $_GET[ self::IMPORTED_ID_QUERY_ARG ] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- vedi sopra.
			$is_form     = $imported_id > 0
				&& FormPostType::POST_TYPE === get_post_type( $imported_id )
				&& current_user_can( 'edit_post', $imported_id );
			$edit_link   = $is_form ? get_edit_post_link( $imported_id ) : '';

			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Form imported as a draft: it is not shown on the site and sends no email until you publish it.', 'logicoo-form' );

			if ( $edit_link ) {
				printf(
					' <a href="%s" class="button button-primary">%s</a>',
					esc_url( $edit_link ),
					esc_html__( 'Edit the imported form', 'logicoo-form' )
				);
			}

			echo '</p>';

			if ( $is_form ) {
				self::render_recipients( FormImporter::notification_recipients( $imported_id ) );
			}

			echo '</div>';

			return;
		}

		if ( ! isset( $_GET[ self::ERROR_QUERY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- vedi sopra.
			return;
		}

		$code = sanitize_key( wp_unslash( (string) $_GET[ self::ERROR_QUERY_ARG ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- vedi sopra.

		printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( self::error_message( $code ) ) );
	}

	/**
	 * Riepilogo dei destinatari delle notifiche del form importato (B-06).
	 *
	 * @param array<int, array{subject: string, addresses: array<int, string>, fields: array<int, array{id: string, label: string}>}> $recipients Da `FormImporter::notification_recipients()`.
	 * @return void
	 */
	private static function render_recipients( array $recipients ): void {
		if ( array() === $recipients ) {
			echo '<p>' . esc_html__( 'The form has no email notifications.', 'logicoo-form' ) . '</p>';
			return;
		}

		echo '<p>' . esc_html__( 'Check who receives its email notifications before publishing it:', 'logicoo-form' ) . '</p><ul class="ul-disc">';

		foreach ( $recipients as $index => $recipient ) {
			$subject = '' !== $recipient['subject']
				? $recipient['subject']
				/* translators: %d: sequential number of the notification. */
				: sprintf( __( 'Notification %d', 'logicoo-form' ), $index + 1 );

			$parts = $recipient['addresses'];

			foreach ( $recipient['fields'] as $field ) {
				$parts[] = sprintf(
					/* translators: %s: label of the form field. */
					__( 'the address typed by the visitor in the field "%s"', 'logicoo-form' ),
					'' !== $field['label'] ? $field['label'] : '{' . $field['id'] . '}'
				);
			}

			$to = array() !== $parts ? implode( ', ', $parts ) : __( 'no recipient', 'logicoo-form' );

			printf( '<li><strong>%s</strong>: %s</li>', esc_html( $subject ), esc_html( $to ) );
		}

		echo '</ul>';
	}

	/**
	 * @param string $code Codice di errore (`ImportExport\FormImporter::ERROR_*`).
	 * @return string
	 */
	private static function error_message( string $code ): string {
		$messages = array(
			FormImporter::ERROR_NO_FILE          => __( 'No file received, or an error occurred during upload.', 'logicoo-form' ),
			FormImporter::ERROR_BAD_EXTENSION    => __( 'The file must have a .json extension, exported from Logicoo Form.', 'logicoo-form' ),
			FormImporter::ERROR_TOO_LARGE        => sprintf(
				/* translators: %s: maximum file size, e.g. "2 MB". */
				__( 'File too large (maximum %s).', 'logicoo-form' ),
				size_format( FormImporter::MAX_FILE_SIZE )
			),
			FormImporter::ERROR_UNREADABLE       => __( 'Unable to read the uploaded file.', 'logicoo-form' ),
			FormImporter::ERROR_INVALID_JSON     => __( 'Invalid or corrupted JSON file.', 'logicoo-form' ),
			FormImporter::ERROR_NOT_LOGICOO_FORM => __( 'This file was not exported from Logicoo Form.', 'logicoo-form' ),
			FormImporter::ERROR_POST_CREATION    => __( 'An error occurred while creating the form.', 'logicoo-form' ),
		);

		return $messages[ $code ] ?? __( 'Import failed.', 'logicoo-form' );
	}
}
