<?php
/**
 * Autoloader PSR-4 minimale, senza dipendenza runtime da Composer.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mappa il namespace `LogicooForm\` alla cartella `src/`, secondo la
 * convenzione PSR-4. Deliberatamente privo di qualunque dipendenza (nessuna
 * funzione WordPress, nessuna libreria esterna): è il primo codice caricato
 * dal plugin e deve poter funzionare da solo.
 */
final class Autoloader {

	/**
	 * Prefisso di namespace gestito da questo autoloader.
	 *
	 * @var string
	 */
	private const NAMESPACE_PREFIX = 'LogicooForm\\';

	/**
	 * Registra l'autoloader nello stack SPL.
	 *
	 * @return void
	 */
	public static function register(): void {
		spl_autoload_register( array( self::class, 'autoload' ) );
	}

	/**
	 * Risolve e carica il file corrispondente a una classe, se di nostra
	 * competenza (prefisso di namespace `LogicooForm\`).
	 *
	 * @param string $class_name Nome completo della classe richiesta.
	 * @return void
	 */
	public static function autoload( string $class_name ): void {
		if ( 0 !== strpos( $class_name, self::NAMESPACE_PREFIX ) ) {
			return;
		}

		$relative_class = substr( $class_name, strlen( self::NAMESPACE_PREFIX ) );
		$relative_path  = str_replace( '\\', DIRECTORY_SEPARATOR, $relative_class ) . '.php';
		$file           = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . $relative_path;

		if ( is_file( $file ) ) {
			require $file;
		}
	}
}
