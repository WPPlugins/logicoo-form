<?php
/**
 * Tipo di campo: allegati (file).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo allegati: `file_extensions` (CSV), `file_max_count`,
 * `file_max_size` (MB).
 *
 * **Requisito di accessibilità obbligatorio (REQ-T-05)**: qui viene
 * renderizzato solo l'`<input type="file">` nativo, sempre visibile e
 * utilizzabile — mai `style="display:none"`, per non nascondere l'input
 * reale dietro un'unica via di apertura affidata al JavaScript. La
 * dropzone con drag&drop (`assets/frontend/js/file-upload.js`) è un
 * livello di enhancement sovrapposto a questo input nativo, mai un
 * sostituto (docs/ARCHITECTURE.md §4.12).
 */
final class FileField extends AbstractField {

	/**
	 * {@inheritDoc}
	 *
	 * Nessun valore testuale: gli allegati arrivano da `$_FILES`.
	 */
	protected function default_max_value_length(): int {
		return 0;
	}


	/**
	 * Estensioni ammesse di default quando `file_extensions` non è impostata
	 * esplicitamente sul campo — condivisa con
	 * `Submission\FileUploadHandler::allowed_extensions()`, che deve usare lo
	 * stesso fallback (altrimenti un campo `file` privo di questa proprietà,
	 * possibile solo con un JSON di struttura importato/costruito a mano,
	 * mostrerebbe queste estensioni nell'`accept` dell'`<input>` ma le
	 * rifiuterebbe tutte lato server).
	 *
	 * @var string
	 */
	public const DEFAULT_EXTENSIONS = 'pdf,doc,docx,jpg,jpeg,png';

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'file';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Attachments', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'label'           => __( 'Attachments', 'logicoo-form' ),
			'file_extensions' => self::DEFAULT_EXTENSIONS,
			'file_max_count'  => 5,
			'file_max_size'   => 5,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $field, $context );

		return $raw_value;
	}

	/**
	 * Nessuna validazione qui: un campo file lavora su `$_FILES`, non sul
	 * valore passato a questo metodo. Il controllo reale (presenza se
	 * obbligatorio, doppia estensione, verifica MIME reale, blocklist
	 * estensioni pericolose, limiti dimensione/conteggio) è responsabilità
	 * di `Submission\FileUploadHandler`, l'unico punto della pipeline con
	 * accesso a `$_FILES`.
	 *
	 * @inheritDoc
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $value, $field, $context );

		return ValidationResult::success();
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		unset( $context );

		$max_count  = (int) ( $field['file_max_count'] ?? 5 );
		$extensions = (string) ( $field['file_extensions'] ?? self::DEFAULT_EXTENSIONS );
		$accept     = implode(
			',',
			array_map(
				static function ( string $extension ): string {
					return '.' . trim( $extension );
				},
				explode( ',', $extensions )
			)
		);

		$input = sprintf(
			'<input class="logicoo-form-file-input" type="file" id="%1$s" name="%2$s[]" accept="%3$s"%4$s%5$s>',
			esc_attr( $this->field_input_id( $field ) ),
			esc_attr( $this->field_name( $field ) ),
			esc_attr( $accept ),
			$max_count > 1 ? ' multiple' : '',
			! empty( $field['required'] ) ? ' required' : ''
		);

		/*
		 * Testo informativo (estensioni/numero massimo/dimensione massima) —
		 * renderizzato qui, non da JS: resta visibile anche nel percorso
		 * senza JavaScript (progressive enhancement, non solo estetica —
		 * stesso principio già seguito per l'input stesso, mai
		 * `display:none`), e legge direttamente la configurazione del campo
		 * già disponibile qui, senza bisogno di propagarla a `file-upload.js`
		 * via attributi `data-*` aggiuntivi.
		 */
		$hint = sprintf(
			'<p class="logicoo-form-file-hint">%s</p>',
			esc_html( $this->build_hint_text( $extensions, $max_count, (int) ( $field['file_max_size'] ?? 5 ) ) )
		);

		return $this->render_wrapper( $field, '<div class="logicoo-form-file-field">' . $input . $hint . '</div>' );
	}

	/**
	 * @param string $extensions CSV delle estensioni consentite.
	 * @param int    $max_count  Numero massimo di file.
	 * @param int    $max_size   Dimensione massima per file, in MB.
	 * @return string
	 */
	private function build_hint_text( string $extensions, int $max_count, int $max_size ): string {
		$parts = array_filter(
			array_map(
				static function ( string $extension ): string {
					return strtoupper( trim( $extension ) );
				},
				explode( ',', $extensions )
			)
		);

		$parts[] = sprintf(
			/* translators: %d: numero massimo di file consentiti. */
			__( 'Max. %d files', 'logicoo-form' ),
			$max_count
		);

		$parts[] = sprintf(
			/* translators: %d: dimensione massima in MB per singolo file. */
			__( '%d MB per file', 'logicoo-form' ),
			$max_size
		);

		return implode( ' · ', $parts );
	}
}
