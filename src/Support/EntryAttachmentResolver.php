<?php
/**
 * Risoluzione dei percorsi locali degli allegati (`file`/`signature`) di un inserimento.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\RepeaterField;
use LogicooForm\Storage\ProtectedFileStorage;

/**
 * File da allegare a una notifica (`Email\NotificationMailer`, SG-007): i
 * valori dei campi `file` e `signature` non esclusi dai dati, anche nelle
 * righe di un gruppo ripetibile. Ogni percorso
 * passa da `ProtectedFileStorage::absolute_path()`, che verifica il
 * contenimento nella cartella privata.
 *
 * Riceve `$fields_by_id` già risolto (non un `form_id` da cui ricavarlo)
 * perché `NotificationMailer` lo ha già calcolato nello stesso punto della
 * pipeline. L'eliminazione dei file di una risposta non passa da qui ma da
 * `Support\EntryFiles`, che li ricava dalla risposta stessa (A-02).
 */
final class EntryAttachmentResolver {

	/**
	 * Tipi di campo il cui valore rappresenta un file allegabile.
	 *
	 * @var string[]
	 */
	private const ATTACHABLE_FIELD_TYPES = array( 'file', 'signature' );

	/**
	 * Percorsi locali dei file allegabili (`file`, `signature`) non esclusi
	 * (`exclude_from_data`) di un inserimento.
	 *
	 * Un file caricato è indicizzato con il nome originale (`name` del descrittore, reso unico): `wp_mail()` lo usa
	 * come nome dell'allegato da WordPress 6.2, le versioni precedenti ignorano la chiave e usano il nome interno.
	 * Firma e altri file restano con chiave numerica (nome interno).
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi di primo livello noti (già risolti dal chiamante).
	 * @param array<string, mixed>                $entry_data   Dati salvati della submission.
	 * @return array<int|string, string> Percorsi assoluti, con il nome da mostrare come chiave quando noto.
	 */
	public static function resolve( array $fields_by_id, array $entry_data ): array {
		$paths = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( RepeaterField::TYPE === ( $field['type'] ?? '' ) && empty( $field['exclude_from_data'] ) ) {
				// File e firme delle righe (RP-011): stesse regole dei campi di primo livello, riga per riga.
				foreach ( (array) ( $entry_data[ $field_id ] ?? array() ) as $row ) {
					foreach ( (array) ( $field['fields'] ?? array() ) as $child ) {
						if ( is_array( $row ) && is_array( $child ) ) {
							$paths = self::collect( $child, $row[ (string) ( $child['id'] ?? '' ) ] ?? null, $paths );
						}
					}
				}

				continue;
			}

			$paths = self::collect( $field, $entry_data[ $field_id ] ?? null, $paths );
		}

		return $paths;
	}

	/**
	 * Aggiunge ai percorsi raccolti i file del valore di un campo `file` o `signature` non escluso.
	 *
	 * @param array<string, mixed>      $field Configurazione del campo.
	 * @param mixed                     $value Valore salvato per il campo.
	 * @param array<int|string, string> $paths Percorsi già raccolti.
	 * @return array<int|string, string>
	 */
	private static function collect( array $field, $value, array $paths ): array {
		$type = (string) ( $field['type'] ?? '' );

		if ( ! in_array( $type, self::ATTACHABLE_FIELD_TYPES, true ) || ! empty( $field['exclude_from_data'] ) ) {
			return $paths;
		}

		if ( 'signature' === $type ) {
			$path = is_array( $value ) ? self::attachment_path_from_storage( (string) ( $value['path'] ?? '' ) ) : null;

			if ( null !== $path ) {
				$paths[] = $path;
			}

			return $paths;
		}

		foreach ( (array) ( $value ?? array() ) as $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}

			// Solo `{name, path, type}` con `path` nello storage privato (B-07/D-09): un
			// descrittore con `url` (formato di prima dello storage privato) o con un
			// percorso fuori dalla cartella non viene né allegato né cancellato.
			$path = self::attachment_path_from_storage( (string) ( $file['path'] ?? '' ) );

			if ( null === $path ) {
				continue;
			}

			$name = sanitize_file_name( (string) ( $file['name'] ?? '' ) );

			if ( '' === $name ) {
				$paths[] = $path;
				continue;
			}

			$paths[ self::unique_name( $name, $paths ) ] = $path;
		}

		return $paths;
	}

	/**
	 * Due file con lo stesso nome non si sovrascrivono: `nome-2.ext`, `nome-3.ext`, …
	 *
	 * @param string                    $name  Nome già ripulito.
	 * @param array<int|string, string> $taken Allegati già raccolti.
	 * @return string
	 */
	public static function unique_name( string $name, array $taken ): string {
		$dot       = strrpos( $name, '.' );
		$base      = false !== $dot && $dot > 0 ? substr( $name, 0, $dot ) : $name;
		$extension = false !== $dot && $dot > 0 ? substr( $name, $dot ) : '';
		$candidate = $name;

		for ( $suffix = 2; isset( $taken[ $candidate ] ); $suffix++ ) {
			$candidate = $base . '-' . $suffix . $extension;
		}

		return $candidate;
	}

	/**
	 * Risolve il path locale di un allegato `signature` — il riferimento
	 * salvato per questo tipo è già un nome file relativo dentro la cartella
	 * protetta (`Storage\ProtectedFileStorage`), mai un URL: la verifica di
	 * sicurezza (path realmente dentro la cartella protetta) è già
	 * interamente delegata a `ProtectedFileStorage::absolute_path()`.
	 *
	 * @param string $relative_path Nome file relativo salvato in `entry_data`.
	 * @return string|null
	 */
	private static function attachment_path_from_storage( string $relative_path ): ?string {
		return '' !== $relative_path ? ProtectedFileStorage::absolute_path( $relative_path ) : null;
	}
}
