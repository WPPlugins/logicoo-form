<?php
/**
 * File `.ics` temporaneo allegato a una notifica (BK-040).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Calendar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scrive il testo di un evento in un file temporaneo e lo toglie dopo l'invio (docs/ARCHITECTURE.md §56.7).
 *
 * Il file sta in una sottocartella univoca della cartella temporanea di sistema (`get_temp_dir()`, come il PDF
 * temporaneo), fuori dalla radice web: il nome del file è il nome dell'allegato che vede il destinatario (dal titolo
 * dell'evento, `event.ics` se vuoto), senza suffissi casuali. WordPress 6.0 non permette di dare un nome a un allegato
 * di `wp_mail()`.
 */
final class IcsAttachment {

	/**
	 * Prefisso della sottocartella temporanea.
	 *
	 * @var string
	 */
	private const DIR_PREFIX = 'logicoo-form-ics-';

	/**
	 * Scrive il file.
	 *
	 * @param string $ics     Testo del file (`IcsBuilder::build()`), non vuoto.
	 * @param string $summary Titolo dell'evento, per il nome del file.
	 * @return string|null Percorso assoluto, `null` se non si è potuto scrivere (nessun residuo).
	 */
	public static function write( string $ics, string $summary ): ?string {
		if ( '' === $ics ) {
			return null;
		}

		$dir = trailingslashit( get_temp_dir() ) . self::DIR_PREFIX . strtolower( wp_generate_password( 16, false, false ) );

		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}

		$path = $dir . '/' . self::file_name( $summary );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- file temporaneo di sistema in una cartella appena creata, nome ripulito: WP_Filesystem non si applica.
		if ( false === file_put_contents( $path, $ics ) ) {
			self::discard( $path );

			return null;
		}

		return $path;
	}

	/**
	 * Toglie il file e la sua sottocartella.
	 *
	 * @param string $path Percorso restituito da `write()`.
	 * @return void
	 */
	public static function discard( string $path ): void {
		$dir = dirname( $path );

		// Solo una sottocartella creata da `write()`.
		if ( 0 !== strpos( basename( $dir ), self::DIR_PREFIX ) ) {
			return;
		}

		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}

		if ( is_dir( $dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cartella temporanea vuota creata da write().
			rmdir( $dir );
		}
	}

	/**
	 * Nome del file dal titolo: lettere, cifre e trattini, al massimo 60 caratteri, `.ics`.
	 *
	 * @param string $summary Titolo dell'evento.
	 * @return string
	 */
	public static function file_name( string $summary ): string {
		$base = trim( (string) preg_replace( '/[^A-Za-z0-9_-]+/', '-', remove_accents( $summary ) ), '-_' );
		$base = trim( substr( $base, 0, 60 ), '-_' );

		return ( '' === $base ? 'event' : $base ) . '.ics';
	}
}
