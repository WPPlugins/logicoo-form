<?php
/**
 * Id stabili delle pagine di un form.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Traccia ML (docs/ARCHITECTURE.md §62.3): ogni pagina riceve al salvataggio un `id` di 8 caratteri che non cambia
 * quando le pagine si spostano, così il titolo della pagina ha un nome stabile nel plugin di traduzione. Stessa regola di
 * `OptionIds`: un id valido e unico resta, uno mancante o ripetuto si rigenera. Il builder conserva le chiavi della
 * pagina che non conosce, quindi l'id sopravvive ai salvataggi.
 */
final class PageIds {

	/**
	 * Forma di un id ammesso.
	 */
	public const PATTERN = '/^[a-z0-9]{1,32}$/';

	/**
	 * Lunghezza degli id generati.
	 */
	private const LENGTH = 8;

	/**
	 * Struttura con un id a ogni pagina.
	 *
	 * @param FormStructure $structure Struttura già ripulita.
	 * @return FormStructure
	 */
	public static function assign( FormStructure $structure ): FormStructure {
		$data = $structure->to_array();
		$seen = array();

		foreach ( $data['pages'] as $index => $page ) {
			if ( ! is_array( $page ) ) {
				continue;
			}

			$id = is_string( $page['id'] ?? null ) && 1 === preg_match( self::PATTERN, $page['id'] ) ? $page['id'] : '';

			if ( '' === $id || isset( $seen[ $id ] ) ) {
				do {
					$id = strtolower( wp_generate_password( self::LENGTH, false, false ) );
				} while ( isset( $seen[ $id ] ) );
			}

			$seen[ $id ]                   = true;
			$data['pages'][ $index ]['id'] = $id;
		}

		return FormStructure::from_array( $data );
	}
}
