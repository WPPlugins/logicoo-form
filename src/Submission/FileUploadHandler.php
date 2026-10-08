<?php
/**
 * Caricamento sicuro degli allegati lato server.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\FileField;
use LogicooForm\Storage\ProtectedFileStorage;

/**
 * Blocklist
 * di estensioni pericolose sempre attiva (indipendente da qualunque
 * configurazione dell'admin), whitelist per campo (`file_extensions`,
 * **sempre epurata** dalla blocklist con `array_diff`, anche se l'admin la
 * includesse per errore), controllo della doppia estensione (`file.php.jpg`),
 * verifica del tipo MIME reale (`wp_check_filetype_and_ext()`, non solo
 * l'estensione dichiarata), limiti di dimensione/conteggio per campo,
 * salvataggio nella cartella privata del plugin (`Storage\ProtectedFileStorage`),
 * mai nella libreria media pubblica.
 *
 * Unico punto della pipeline di submission con accesso a `$_FILES` (vedi
 * `Fields\FileField::validate()`, che non lo tocca deliberatamente).
 *
 * I file non hanno mai un URL pubblico: il valore salvato per ciascuno è
 * `{name, path, type}` (`path` = nome casuale non enumerabile nello storage
 * privato) e il download passa solo da `Admin\AttachmentDownloadController`
 * (nonce + capability).
 */
final class FileUploadHandler {

	/**
	 * Funzione che salva il singolo file (`ProtectedFileStorage::store_file()` se non iniettata).
	 * Iniettabile solo per i test: un vero upload HTTP non è riproducibile in PHPUnit.
	 *
	 * @var callable
	 */
	private $store;

	/**
	 * @param callable|null $store Sostituto di `ProtectedFileStorage::store_file()` con la stessa firma `(sorgente, estensione): ?string` (solo test).
	 */
	public function __construct( ?callable $store = null ) {
		$this->store = $store ?? array( ProtectedFileStorage::class, 'store_file' );
	}

	/**
	 * Estensioni sempre bloccate, indipendentemente dalla configurazione
	 * dell'admin: eseguibili, script lato server per vari
	 * linguaggi, file di configurazione/accesso server, formati con
	 * contenuto attivo.
	 *
	 * @var string[]
	 */
	private const DANGEROUS_EXTENSIONS = array(
		'php',
		'php2',
		'php3',
		'php4',
		'php5',
		'php7',
		'phtml',
		'pht',
		'phar',
		'phps',
		'exe',
		'bat',
		'cmd',
		'com',
		'msi',
		'scr',
		'dll',
		'cpl',
		'jar',
		'js',
		'jse',
		'vbs',
		'vbe',
		'wsf',
		'wsh',
		'ps1',
		'ps1xml',
		'psc1',
		'sh',
		'bash',
		'py',
		'pl',
		'rb',
		'cgi',
		'asp',
		'aspx',
		'jsp',
		'jspx',
		'htaccess',
		'htpasswd',
		'env',
		'ini',
		'svg',
		'xml',
		'html',
		'htm',
	);

	/**
	 * Processa gli allegati inviati per un campo `file`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo (`file_extensions`/`file_max_count`/`file_max_size`/`required`/`label`).
	 * @param array<string, mixed> $files Voce di `$_FILES` per questo campo, in forma "array" (`Submission\SubmissionRequest::files_for_field()`).
	 * @param bool                 $store Se `false` (campo escluso dai dati, A-02) i file sono validati ma mai scritti su disco: il descrittore restituito ha `path` vuoto.
	 * @return array{success: bool, files: array<int, array<string, string>>, errors: string[]}
	 */
	public function process( array $field, array $files, bool $store = true ): array {
		$entries = array_values(
			array_filter(
				self::normalize_files_array( $files ),
				static function ( array $entry ): bool {
					return UPLOAD_ERR_NO_FILE !== (int) $entry['error'];
				}
			)
		);

		if ( array() === $entries ) {
			if ( ! empty( $field['required'] ) ) {
				return array(
					'success' => false,
					'files'   => array(),
					'errors'  => array( self::required_error( $field ) ),
				);
			}

			return array(
				'success' => true,
				'files'   => array(),
				'errors'  => array(),
			);
		}

		$max_count = max( 1, (int) ( $field['file_max_count'] ?? 5 ) );

		if ( count( $entries ) > $max_count ) {
			return array(
				'success' => false,
				'files'   => array(),
				'errors'  => array( self::too_many_error( $field, $max_count ) ),
			);
		}

		$max_bytes = max( 1, (int) ( $field['file_max_size'] ?? 5 ) ) * MB_IN_BYTES;
		$allowed   = self::allowed_extensions( $field );

		$errors  = array();
		$results = array();

		foreach ( $entries as $entry ) {
			$outcome = $this->process_single( $entry, $field, $allowed, $max_bytes, $store );

			if ( null !== $outcome['error'] ) {
				$errors[] = $outcome['error'];
				continue;
			}

			$results[] = $outcome['file'];
		}

		if ( array() !== $errors ) {
			// Invio rifiutato: i file già salvati in questo giro (uno valido accanto a uno
			// rifiutato) non hanno alcuna risposta a cui appartenere, quindi non restano su disco.
			foreach ( $results as $stored_file ) {
				ProtectedFileStorage::delete( $stored_file['path'] );
			}

			return array(
				'success' => false,
				'files'   => array(),
				'errors'  => $errors,
			);
		}

		return array(
			'success' => true,
			'files'   => $results,
			'errors'  => array(),
		);
	}

	/**
	 * @param array<string, mixed> $entry     Voce normalizzata di un singolo file (`name`/`type`/`tmp_name`/`error`/`size`).
	 * @param array<string, mixed> $field     Configurazione del campo.
	 * @param string[]             $allowed   Estensioni ammesse per questo campo (già epurate dalla blocklist).
	 * @param int                  $max_bytes Dimensione massima consentita, in byte.
	 * @param bool                 $store     Se scrivere il file nello storage privato (vedi `process()`).
	 * @return array{file: array<string, string>|null, error: string|null}
	 */
	private function process_single( array $entry, array $field, array $allowed, int $max_bytes, bool $store ): array {
		if ( UPLOAD_ERR_OK !== (int) $entry['error'] ) {
			return array(
				'file'  => null,
				'error' => __( 'Error while uploading the file.', 'logicoo-form' ),
			);
		}

		$name = (string) $entry['name'];

		if ( self::has_dangerous_extension( $name ) ) {
			return array(
				'file'  => null,
				'error' => self::rejected_error( $field, $name ),
			);
		}

		$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );

		if ( '' === $extension || ! in_array( $extension, $allowed, true ) ) {
			return array(
				'file'  => null,
				'error' => self::rejected_error( $field, $name ),
			);
		}

		if ( (int) $entry['size'] > $max_bytes ) {
			return array(
				'file'  => null,
				'error' => self::too_large_error( $field, $name ),
			);
		}

		$checked = wp_check_filetype_and_ext( (string) $entry['tmp_name'], $name );

		if ( empty( $checked['ext'] ) || empty( $checked['type'] ) || ! in_array( strtolower( (string) $checked['ext'] ), $allowed, true ) ) {
			return array(
				'file'  => null,
				'error' => self::rejected_error( $field, $name ),
			);
		}

		$stored = $store ? ( $this->store )( (string) $entry['tmp_name'], (string) $checked['ext'] ) : '';

		if ( null === $stored ) {
			return array(
				'file'  => null,
				'error' => self::rejected_error( $field, $name ),
			);
		}

		return array(
			'file'  => array(
				'name' => sanitize_file_name( $name ),
				'path' => $stored,
				'type' => (string) $checked['type'],
			),
			'error' => null,
		);
	}

	/**
	 * Controllo doppia estensione: ogni segmento del nome file
	 * dopo il primo (il nome base) è trattato come una possibile estensione
	 * — `file.php.jpg` viene rifiutato anche se l'estensione "finale" (`jpg`)
	 * sarebbe ammessa.
	 *
	 * @param string $name Nome file originale.
	 * @return bool
	 */
	private static function has_dangerous_extension( string $name ): bool {
		$segments = array_map( 'strtolower', explode( '.', $name ) );
		array_shift( $segments );

		foreach ( $segments as $segment ) {
			if ( in_array( $segment, self::DANGEROUS_EXTENSIONS, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo (`file_extensions`, CSV).
	 * @return string[]
	 */
	private static function allowed_extensions( array $field ): array {
		$configured = array_filter(
			array_map( 'trim', explode( ',', strtolower( (string) ( $field['file_extensions'] ?? FileField::DEFAULT_EXTENSIONS ) ) ) ),
			static function ( string $item ): bool {
				return '' !== $item;
			}
		);

		return array_values( array_diff( $configured, self::DANGEROUS_EXTENSIONS ) );
	}

	/**
	 * Normalizza una voce di `$_FILES` (già in forma "array", vedi
	 * `SubmissionRequest::files_for_field()`) in un elenco di voci singole.
	 *
	 * @param array<string, mixed> $raw Voce grezza (`name[]`/`type[]`/`tmp_name[]`/`error[]`/`size[]`).
	 * @return array<int, array<string, mixed>>
	 */
	private static function normalize_files_array( array $raw ): array {
		if ( ! isset( $raw['name'] ) || ! is_array( $raw['name'] ) ) {
			return array();
		}

		$entries = array();

		foreach ( array_keys( $raw['name'] ) as $index ) {
			$entries[] = array(
				'name'     => $raw['name'][ $index ] ?? '',
				'type'     => $raw['type'][ $index ] ?? '',
				'tmp_name' => $raw['tmp_name'][ $index ] ?? '',
				'error'    => $raw['error'][ $index ] ?? UPLOAD_ERR_NO_FILE,
				'size'     => $raw['size'][ $index ] ?? 0,
			);
		}

		return $entries;
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	private static function required_error( array $field ): string {
		return sprintf(
			/* translators: %s: etichetta del campo. */
			__( 'The field "%s" is required.', 'logicoo-form' ),
			(string) ( $field['label'] ?? '' )
		);
	}

	/**
	 * @param array<string, mixed> $field     Configurazione del campo.
	 * @param int                  $max_count Numero massimo di file consentiti.
	 * @return string
	 */
	private static function too_many_error( array $field, int $max_count ): string {
		return sprintf(
			/* translators: 1: etichetta del campo, 2: numero massimo di file. */
			__( 'The field "%1$s" accepts at most %2$d files.', 'logicoo-form' ),
			(string) ( $field['label'] ?? '' ),
			$max_count
		);
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @param string               $name  Nome del file rifiutato.
	 * @return string
	 */
	private static function rejected_error( array $field, string $name ): string {
		return sprintf(
			/* translators: 1: nome del file, 2: etichetta del campo. */
			__( 'The file "%1$s" is not allowed for the field "%2$s".', 'logicoo-form' ),
			$name,
			(string) ( $field['label'] ?? '' )
		);
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @param string               $name  Nome del file rifiutato.
	 * @return string
	 */
	private static function too_large_error( array $field, string $name ): string {
		return sprintf(
			/* translators: 1: nome del file, 2: etichetta del campo. */
			__( 'The file "%1$s" exceeds the maximum size allowed for the field "%2$s".', 'logicoo-form' ),
			$name,
			(string) ( $field['label'] ?? '' )
		);
	}
}
