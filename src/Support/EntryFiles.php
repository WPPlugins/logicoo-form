<?php
/**
 * File dello storage privato che appartengono a una risposta.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Storage\ProtectedFileStorage;

/**
 * Una risposta possiede i file che registra (A-02): i descrittori scritti
 * dai gestori di file e firma dentro `entry_data` più il PDF di `pdf_path`.
 * La struttura attuale del form non conta: un campo tolto dal builder, una
 * pagina disattivata o un campo diventato "escluso dai dati" non rendono
 * irraggiungibili i file di una risposta già salvata.
 *
 * Si riconoscono solo le due forme esatte scritte dal plugin, al primo
 * livello di `entry_data`:
 *
 * - firma (`Fields\SignatureField`): `{path}`;
 * - allegati (`Submission\FileUploadHandler`): lista di `{name, path, type}`.
 *
 * Ogni nome passa da `ProtectedFileStorage::absolute_path()`, che rifiuta
 * separatori di percorso e qualunque file fuori dalla cartella privata.
 */
final class EntryFiles {

	/**
	 * Nomi relativi (nello storage privato) dei file registrati da una risposta.
	 *
	 * @param array<string, mixed> $entry_data Dati della risposta, già decodificati.
	 * @param string               $pdf_path   Valore della colonna `pdf_path` (vuoto se nessun PDF).
	 * @return string[]
	 */
	public static function relative_names( array $entry_data, string $pdf_path = '' ): array {
		return array_values( array_unique( array_column( self::items( $entry_data, $pdf_path ), 'path' ) ) );
	}

	/**
	 * File registrati da una risposta, nell'ordine di `entry_data` e con il PDF per ultimo, con ciò che serve a dar loro
	 * un nome (ZIP degli allegati, AZ-004): tipo, campo, posizione della riga in un gruppo, nome originale di un allegato.
	 * Non verifica che il file esista su disco.
	 *
	 * @param array<string, mixed> $entry_data Dati della risposta, già decodificati.
	 * @param string               $pdf_path   Valore della colonna `pdf_path` (vuoto se nessun PDF).
	 * @return array<int, array{path: string, kind: string, field: string, row: int|null, name: string}>
	 */
	public static function items( array $entry_data, string $pdf_path = '' ): array {
		$items = array();

		foreach ( $entry_data as $key => $value ) {
			if ( EntryDataKeys::is_reserved( $key ) || ! is_array( $value ) ) {
				continue;
			}

			$found = self::items_in_value( $value, (string) $key, null );

			if ( array() === $found && self::is_row_list( $value ) ) {
				foreach ( $value as $position => $row ) {
					foreach ( $row as $child_key => $child_value ) {
						if ( ! EntryDataKeys::is_reserved( $child_key ) && is_array( $child_value ) ) {
							$found = array_merge( $found, self::items_in_value( $child_value, (string) $child_key, (int) $position ) );
						}
					}
				}
			}

			$items = array_merge( $items, $found );
		}

		if ( '' !== $pdf_path ) {
			$items[] = array(
				'path'  => $pdf_path,
				'kind'  => 'pdf',
				'field' => '',
				'row'   => null,
				'name'  => '',
			);
		}

		return array_values(
			array_filter(
				$items,
				static function ( array $item ): bool {
					return '' !== $item['path'];
				}
			)
		);
	}

	/**
	 * Percorsi assoluti, già verificati dentro la cartella privata, dei file
	 * registrati da una risposta che esistono ancora su disco.
	 *
	 * @param array<string, mixed> $entry_data Dati della risposta, già decodificati.
	 * @param string               $pdf_path   Valore della colonna `pdf_path`.
	 * @return string[]
	 */
	public static function paths( array $entry_data, string $pdf_path = '' ): array {
		$paths = array();

		foreach ( self::relative_names( $entry_data, $pdf_path ) as $name ) {
			$path = ProtectedFileStorage::absolute_path( $name );

			if ( null !== $path ) {
				$paths[] = $path;
			}
		}

		return $paths;
	}

	/**
	 * Elimina dal disco i file registrati da una risposta.
	 *
	 * @param array<string, mixed> $entry_data Dati della risposta, già decodificati.
	 * @param string               $pdf_path   Valore della colonna `pdf_path`.
	 * @return void
	 */
	public static function delete( array $entry_data, string $pdf_path = '' ): void {
		foreach ( self::paths( $entry_data, $pdf_path ) as $path ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * @param array<mixed> $value Valore di un campo.
	 * @param string       $field Id del campo.
	 * @param int|null     $row   Posizione della riga in un gruppo, `null` al primo livello.
	 * @return array<int, array{path: string, kind: string, field: string, row: int|null, name: string}> File registrati dal valore, se ha una delle due forme dei file.
	 */
	private static function items_in_value( array $value, string $field, ?int $row ): array {
		if ( self::is_signature_descriptor( $value ) ) {
			return array(
				array(
					'path'  => $value['path'],
					'kind'  => 'signature',
					'field' => $field,
					'row'   => $row,
					'name'  => '',
				),
			);
		}

		if ( ! self::is_attachment_list( $value ) ) {
			return array();
		}

		$items = array();

		foreach ( $value as $file ) {
			$items[] = array(
				'path'  => $file['path'],
				'kind'  => 'file',
				'field' => $field,
				'row'   => $row,
				'name'  => $file['name'],
			);
		}

		return $items;
	}

	/**
	 * @param array<mixed> $value Valore di un campo.
	 * @return bool Se il valore è una lista non vuota di righe, ognuna un array con chiavi stringa (gruppo ripetibile).
	 */
	private static function is_row_list( array $value ): bool {
		if ( array() === $value || array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			return false;
		}

		foreach ( $value as $row ) {
			if ( ! is_array( $row ) || array() === $row || array_filter( array_keys( $row ), 'is_int' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<mixed> $value Valore di un campo.
	 * @return bool Se il valore è esattamente `{path: string}`.
	 */
	private static function is_signature_descriptor( array $value ): bool {
		return array( 'path' ) === array_keys( $value ) && is_string( $value['path'] );
	}

	/**
	 * @param array<mixed> $value Valore di un campo.
	 * @return bool Se il valore è una lista non vuota di `{name, path, type}` con valori stringa.
	 */
	private static function is_attachment_list( array $value ): bool {
		if ( array() === $value || array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			return false;
		}

		foreach ( $value as $file ) {
			if ( ! is_array( $file ) ) {
				return false;
			}

			$keys = array_keys( $file );
			sort( $keys );

			if ( array( 'name', 'path', 'type' ) !== $keys ) {
				return false;
			}

			foreach ( $file as $part ) {
				if ( ! is_string( $part ) ) {
					return false;
				}
			}
		}

		return true;
	}
}
