<?php
/**
 * Tipo di campo: firma digitale (cattura grafica interattiva).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Storage\ProtectedFileStorage;
use LogicooForm\Validation\ValidationResult;

/**
 * Tipo di campo firma (SG-001–SG-010, `docs/SPECIFICATION.md` §20,
 * `docs/ARCHITECTURE.md` §17): permette all'utente che compila il form di
 * apporre una firma elettronica **semplice** (acquisizione grafica, non
 * qualificata/basata su certificati — SG-010) tramite un'area interattiva
 * (`<canvas>`, mouse/touch/penna via Pointer Events).
 *
 * **Eccezione dichiarata al principio "funziona senza JavaScript"** del
 * resto del progetto: un'area di disegno non ha equivalente HTML nativo,
 * stesso trattamento del reCAPTCHA (limite dichiarato nel `readme.txt`).
 *
 * Il valore grezzo ricevuto via POST è una stringa `data:image/png;base64,...`
 * scritta dal client (`assets/frontend/js/signature-field.js`) nell'hidden
 * input prima dell'invio. A differenza di `FileField` (che riceve il
 * binario via `$_FILES`, gestito da `Submission\FileUploadHandler`), qui la
 * conversione in file avviene direttamente in `sanitize_value()` — l'unico
 * punto della pipeline che vede questo valore prima che sia scritto in
 * `entry_data` (§17.2). Il file risultante vive in
 * `Storage\ProtectedFileStorage`, mai nella libreria media pubblica: solo un
 * riferimento (`{'path': ...}`) è salvato in `entry_data`, mai il binario
 * inline (stesso principio di `file`).
 */
final class SignatureField extends AbstractField {

	/**
	 * {@inheritDoc}
	 *
	 * Nessun limite di caratteri: la firma ha un proprio limite in byte.
	 */
	protected function default_max_value_length(): int {
		return 0;
	}


	/**
	 * Prefisso atteso del data URL — solo PNG, mai un altro formato immagine.
	 *
	 * @var string
	 */
	private const DATA_URL_PREFIX = 'data:image/png;base64,';

	/**
	 * Firma binaria (byte magici) di un file PNG reale — verificata sul
	 * contenuto decodificato, non sulla sola dichiarazione del prefisso
	 * (stessa filosofia di `wp_check_filetype_and_ext()`, mai fidarsi del
	 * solo tipo dichiarato dal client).
	 *
	 * @var string
	 */
	private const PNG_MAGIC_BYTES = "\x89PNG\r\n\x1a\n";

	/**
	 * Dimensione massima del PNG decodificato (M-08): una firma è un disegno semplice su fondo trasparente, pochi
	 * KB anche alla densità di pixel più alta.
	 *
	 * @var int
	 */
	private const MAX_BYTES = 1024 * 1024;

	/**
	 * Larghezza massima dell'immagine in pixel (M-08). `signature-field.js` non crea mai un canvas più largo: riduce
	 * la densità di pixel quando larghezza CSS × `devicePixelRatio` supererebbe questo valore.
	 *
	 * @var int
	 */
	public const MAX_WIDTH = 4096;

	/**
	 * Altezza massima dell'immagine in pixel (M-08): l'altezza massima dell'area di firma nello "Stile globale"
	 * (400 px) per il `devicePixelRatio` massimo usato da `signature-field.js` (3).
	 *
	 * @var int
	 */
	public const MAX_HEIGHT = 1200;

	/**
	 * Soglia minima euristica per distinguere una firma reale da un canvas
	 * mai toccato (che esporta comunque un PNG trasparente di dimensione
	 * minima e deterministica) — non una prova crittografica di autenticità
	 * (coerente con SG-010), solo un secondo strato di difesa oltre al
	 * controllo lato client.
	 *
	 * @var int
	 */
	private const MIN_BYTES = 100;

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return 'signature';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Digital signature', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'label' => __( 'Digital signature', 'logicoo-form' ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Il file viene scritto su disco **solo qui**, non in `validate()` (che
	 * si limita a decodificare per verificarne la validità) — coerente con
	 * l'ordine reale della pipeline (`Submission\SubmissionController::process()`):
	 * `sanitize_value()`/`EntryDataCollector::collect()` girano solo **dopo** che
	 * l'intera submission ha già superato la validazione, mai per un
	 * inserimento che verrà comunque rifiutato: questo campo non produce mai
	 * un file protetto orfano per una submission fallita (per gli allegati di
	 * `file`, scritti prima, se ne occupa `SubmissionController`).
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $field, $context );

		$binary = self::decode_data_url( (string) $raw_value );

		if ( null === $binary ) {
			return null;
		}

		$relative_path = ProtectedFileStorage::write( $binary, 'png' );

		return null === $relative_path ? null : array( 'path' => $relative_path );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$binary = self::decode_data_url( (string) $value );

		if ( null === $binary && ! empty( $field['required'] ) ) {
			return ValidationResult::failure(
				array(
					sprintf(
						/* translators: %s: field label. */
						__( 'The field "%s" is required.', 'logicoo-form' ),
						(string) ( $field['label'] ?? '' )
					),
				)
			);
		}

		return ValidationResult::success();
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, array $context = array() ): string {
		unset( $context );

		$canvas_id = $this->field_input_id( $field );
		$name      = $this->field_name( $field );
		$label     = (string) ( $field['label'] ?? '' );

		$html = sprintf(
			'<div class="logicoo-form-signature" data-logicoo-form-signature>' .
				'<canvas class="logicoo-form-signature-canvas" id="%1$s" tabindex="0" width="600" height="150" aria-label="%2$s"></canvas>' .
				'<button type="button" class="logicoo-form-signature-clear">%3$s</button>' .
				'<input type="hidden" name="%4$s" class="logicoo-form-signature-input">' .
				'<noscript><p class="logicoo-form-signature-noscript">%5$s</p></noscript>' .
			'</div>',
			esc_attr( $canvas_id ),
			esc_attr( $label ),
			esc_html__( 'Clear', 'logicoo-form' ),
			esc_attr( $name ),
			esc_html__( 'This field requires JavaScript to work.', 'logicoo-form' )
		);

		return $this->render_wrapper( $field, $html );
	}

	/**
	 * Decodifica e verifica un data URL PNG (SG-003/SG-004) — logica pura
	 * (nessuna dipendenza WordPress), riusata sia da `sanitize_value()` sia
	 * da `validate()` per non duplicare i controlli, testabile con PHPUnit
	 * puro (stesso principio già in uso per
	 * `Storage\ProtectedFileStorage::is_within_directory()`).
	 *
	 * @param string $raw_value Valore grezzo ricevuto (atteso: `data:image/png;base64,...`).
	 * @return string|null Contenuto binario PNG decodificato, o `null` se vuoto/malformato/fuori soglia.
	 */
	public static function decode_data_url( string $raw_value ): ?string {
		$raw_value = trim( $raw_value );

		if ( '' === $raw_value || 0 !== strpos( $raw_value, self::DATA_URL_PREFIX ) ) {
			return null;
		}

		$encoded = substr( $raw_value, strlen( self::DATA_URL_PREFIX ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodifica del data URL PNG inviato dal canvas (`canvas.toDataURL()`), non offuscamento di codice; `$strict = true` rifiuta qualunque carattere non valido invece di ignorarlo silenziosamente.
		$binary = base64_decode( $encoded, true );

		if ( false === $binary || '' === $binary ) {
			return null;
		}

		$length = strlen( $binary );

		if ( $length < self::MIN_BYTES || $length > self::MAX_BYTES ) {
			return null;
		}

		if ( self::PNG_MAGIC_BYTES !== substr( $binary, 0, 8 ) ) {
			return null;
		}

		// M-08 — dimensioni lette dall'intestazione, senza decodificare l'immagine: un PNG piccolo in byte ma
		// enorme in pixel costerebbe molta memoria a chi lo decodifica (GD, dompdf per il PDF).
		$size = getimagesizefromstring( $binary );

		if ( false === $size || IMAGETYPE_PNG !== ( $size[2] ?? null ) || $size[0] < 1 || $size[1] < 1 || $size[0] > self::MAX_WIDTH || $size[1] > self::MAX_HEIGHT ) {
			return null;
		}

		return $binary;
	}
}
