<?php
/**
 * Lingua salvata con una bozza di "Salva e continua".
 *
 * @package LogicooForm
 */

namespace LogicooForm\SaveContinue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\I18n\Backends;
use LogicooForm\I18n\Locale;
use LogicooForm\I18n\RequestLocale;

/**
 * ML-006 (M4b) — la lingua della pagina da cui si salva il progresso viaggia nei dati della bozza, sotto una chiave
 * che nessun id di campo può avere (`Form\StructureSanitizer`, come `Support\EntryDataKeys`): nessuna colonna, nessuna
 * migrazione. Si scrive solo con un plugin multilingue (ML-010: senza, la bozza resta identica). Chi legge i dati di
 * una bozza per mostrarli (ripresa, esportazione dei dati personali) la toglie con `split()`.
 */
final class DraftLocale {

	/**
	 * Chiave nei dati della bozza.
	 *
	 * @var string
	 */
	public const KEY = '_locale';

	/**
	 * Aggiunge ai dati la lingua della richiesta, se il sito usa un plugin multilingue.
	 *
	 * @param array<string, mixed> $entry_data Valori dei campi.
	 * @return array<string, mixed>
	 */
	public static function with( array $entry_data ): array {
		if ( Backends::is_multilingual() ) {
			$entry_data[ self::KEY ] = RequestLocale::current();
		}

		return $entry_data;
	}

	/**
	 * Separa i valori dei campi dalla lingua salvata (vuota se assente o non valida).
	 *
	 * @param array<string, mixed> $entry_data Dati decodificati della bozza.
	 * @return array{values: array<string, mixed>, locale: string}
	 */
	public static function split( array $entry_data ): array {
		$locale = isset( $entry_data[ self::KEY ] ) && is_string( $entry_data[ self::KEY ] ) ? Locale::normalize( $entry_data[ self::KEY ] ) : '';

		unset( $entry_data[ self::KEY ] );

		return array(
			'values' => $entry_data,
			'locale' => $locale,
		);
	}
}
