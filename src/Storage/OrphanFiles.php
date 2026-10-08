<?php
/**
 * Ricerca ed eliminazione dei file orfani nello storage privato.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Database\SaveContinueRepository;
use LogicooForm\Support\EntryFiles;

/**
 * Procedura una tantum per i file rimasti su disco senza proprietario
 * (A-02): allegati di risposte eliminate dopo che il campo era stato tolto
 * dal form, allegati di campi esclusi dai dati, firme delle bozze.
 *
 * Orfano = file della cartella privata che nessuna risposta (`entry_data`,
 * `pdf_path`) e nessuna bozza di "Salva e continua" referenzia, esclusi i
 * file di protezione e quelli modificati nell'ultima ora (un invio può
 * essere in corso). Se la lettura dei riferimenti non si completa entro il
 * tempo massimo, **non** si elenca né si elimina nulla: un elenco parziale
 * dei riferimenti farebbe sembrare orfani file che non lo sono.
 */
final class OrphanFiles {

	/**
	 * Età minima (secondi) di un file perché possa essere considerato orfano.
	 *
	 * @var int
	 */
	public const MIN_AGE = HOUR_IN_SECONDS;

	/**
	 * Tempo massimo di lavoro per richiesta, in secondi.
	 *
	 * @var int
	 */
	private const TIME_BUDGET = 20;

	/**
	 * Cerca i file orfani.
	 *
	 * @param int|null $now Istante di riferimento (solo test), default `time()`.
	 * @return array{complete: bool, files: array<string, int>} Nome relativo => dimensione in byte, in ordine di nome.
	 */
	public static function find( ?int $now = null ): array {
		$started = microtime( true );
		$now     = $now ?? time();

		$referenced = self::referenced_names( $started );

		if ( null === $referenced ) {
			return array(
				'complete' => false,
				'files'    => array(),
			);
		}

		$directory = ProtectedFileStorage::directory();
		$items     = is_dir( $directory ) ? scandir( $directory ) : array();
		$skip      = array_keys( ProtectedFileStorage::protection_files() );
		$files     = array();

		foreach ( false === $items ? array() : $items as $name ) {
			$path = $directory . DIRECTORY_SEPARATOR . $name;

			if ( '.' === $name || '..' === $name || in_array( $name, $skip, true ) || isset( $referenced[ $name ] ) || ! is_file( $path ) ) {
				continue;
			}

			$modified = filemtime( $path );

			if ( false === $modified || $now - $modified < self::MIN_AGE ) {
				continue;
			}

			$files[ $name ] = (int) filesize( $path );
		}

		ksort( $files );

		return array(
			'complete' => true,
			'files'    => $files,
		);
	}

	/**
	 * Cerca di nuovo gli orfani ed elimina quelli trovati, entro il tempo massimo.
	 *
	 * @return array{complete: bool, deleted: int, remaining: int}
	 */
	public static function delete(): array {
		$started = microtime( true );
		$found   = self::find();
		$deleted = 0;

		if ( ! $found['complete'] ) {
			return array(
				'complete'  => false,
				'deleted'   => 0,
				'remaining' => 0,
			);
		}

		foreach ( array_keys( $found['files'] ) as $name ) {
			if ( microtime( true ) - $started > self::TIME_BUDGET ) {
				break;
			}

			$path = ProtectedFileStorage::absolute_path( $name );

			if ( null !== $path ) {
				wp_delete_file( $path );

				if ( ! file_exists( $path ) ) {
					++$deleted;
				}
			}
		}

		return array(
			'complete'  => true,
			'deleted'   => $deleted,
			'remaining' => count( $found['files'] ) - $deleted,
		);
	}

	/**
	 * Nomi referenziati da risposte e bozze, o `null` se il tempo massimo è stato superato.
	 *
	 * @param float $started Istante di inizio della richiesta (`microtime( true )`).
	 * @return array<string, true>|null
	 */
	private static function referenced_names( float $started ): ?array {
		$referenced = array();

		foreach ( ( new EntryRepository() )->iterate() as $row ) {
			if ( microtime( true ) - $started > self::TIME_BUDGET ) {
				return null;
			}

			$data = json_decode( (string) $row->entry_data, true );

			foreach ( EntryFiles::relative_names( is_array( $data ) ? $data : array(), (string) ( $row->pdf_path ?? '' ) ) as $name ) {
				$referenced[ $name ] = true;
			}
		}

		foreach ( ( new SaveContinueRepository() )->iterate_entry_data() as $entry_data ) {
			if ( microtime( true ) - $started > self::TIME_BUDGET ) {
				return null;
			}

			$data = json_decode( $entry_data, true );

			foreach ( EntryFiles::relative_names( is_array( $data ) ? $data : array() ) as $name ) {
				$referenced[ $name ] = true;
			}
		}

		return $referenced;
	}
}
