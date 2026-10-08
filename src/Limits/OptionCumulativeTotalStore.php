<?php
/**
 * Conservazione dei totali cumulativi in `wp_options` (senza autoload).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Limits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Una option per (formulario, campo sorgente), chiave con prefisso `logicoo_form_cumtotal_`: rimossa alla
 * disinstallazione (`Uninstall\UninstallCleaner`). Non è mai la fonte di verità: la regola la riconvalida a ogni
 * lettura (numero di risposte fino all'ultimo id visto) e la ricostruisce da zero se non coincide.
 */
final class OptionCumulativeTotalStore implements CumulativeTotalStore {

	/**
	 * Prefisso delle option create da questa classe.
	 *
	 * @var string
	 */
	public const PREFIX = 'logicoo_form_cumtotal_';

	/**
	 * {@inheritDoc}
	 *
	 * @param string $key Chiave della coppia (formulario, campo sorgente).
	 * @return array<string, mixed>|null
	 */
	public function get( string $key ): ?array {
		$stored = get_option( self::PREFIX . $key, null );

		return is_array( $stored ) ? $stored : null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string               $key  Chiave della coppia (formulario, campo sorgente).
	 * @param array<string, mixed> $data Voce da salvare.
	 * @return void
	 */
	public function put( string $key, array $data ): void {
		update_option( self::PREFIX . $key, $data, false );
	}
}
