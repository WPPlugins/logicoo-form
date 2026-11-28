<?php
/**
 * File di una risposta letti da un addon (UR-C2, docs/ARCHITECTURE.md §57.1).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Storage\ProtectedFileStorage;
use LogicooForm\Support\EntryFileStream;

/**
 * Conta i file di un campo "File upload" di una risposta e ne fa una copia temporanea, per esempio da importare nella
 * libreria media con `media_handle_sideload()`. **API stabile dal core 1.9.0** (`docs/ecosystem/CONTRATTO-ADDON.md`
 * §1.1). Nessun controllo di accesso, come `EntryReader`: chi la chiama decide che cosa fare del file.
 */
final class EntryFiles {

	/**
	 * Numero di file salvati di un campo (in un gruppo: `$field_id` è il figlio, `$row` la posizione della riga da 0).
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $field_id Id del campo.
	 * @param string $group    Id del gruppo, vuoto per un campo di primo livello.
	 * @param int    $row      Posizione della riga nel gruppo.
	 * @return int 0 se la risposta o il campo non esistono.
	 */
	public static function count( int $entry_id, string $field_id, string $group = '', int $row = 0 ): int {
		$entry = $entry_id > 0 && $row >= 0 ? ( new EntryRepository() )->find( $entry_id ) : null;
		$value = null !== $entry ? EntryFileStream::stored_value( $entry, $field_id, $group, $row ) : null;

		return is_array( $value ) ? count( $value ) : 0;
	}

	/**
	 * Copia di un file nella cartella temporanea di WordPress (`wp_tempnam()`), che il chiamante sposta (per esempio
	 * `media_handle_sideload()`) o cancella con `wp_delete_file()`. Il file privato della risposta non cambia.
	 *
	 * @param int    $entry_id   Id della risposta.
	 * @param string $field_id   Id del campo (il figlio, in un gruppo).
	 * @param int    $file_index Posizione del file nel campo, da 0.
	 * @param string $group      Id del gruppo, vuoto per un campo di primo livello.
	 * @param int    $row        Posizione della riga nel gruppo, da 0.
	 * @return array{path: string, name: string, type: string, size: int}|null `name` è il nome originale ripulito;
	 *                                                                         `null` se il file non c'è o la copia fallisce.
	 */
	public static function temporary_copy( int $entry_id, string $field_id, int $file_index = 0, string $group = '', int $row = 0 ): ?array {
		if ( $entry_id <= 0 || $file_index < 0 || $row < 0 ) {
			return null;
		}

		$entry  = ( new EntryRepository() )->find( $entry_id );
		$file   = null !== $entry ? EntryFileStream::resolve_file( $entry, $field_id, $file_index, $group, $row ) : null;
		$source = null !== $file ? ProtectedFileStorage::absolute_path( $file['path'] ) : null;

		if ( null === $source || ! is_file( $source ) ) {
			return null;
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$name = '' !== $file['name'] ? $file['name'] : 'attachment';
		$copy = wp_tempnam( $name );

		if ( ! is_string( $copy ) || '' === $copy || ! copy( $source, $copy ) ) {
			if ( is_string( $copy ) && '' !== $copy ) {
				wp_delete_file( $copy );
			}

			return null;
		}

		return array(
			'path' => $copy,
			'name' => $name,
			'type' => $file['type'],
			'size' => (int) filesize( $copy ),
		);
	}
}
