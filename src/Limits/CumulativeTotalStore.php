<?php
/**
 * Contratto di conservazione del totale storico di una regola cumulativa.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Limits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tiene, per (formulario, campo sorgente), il totale già calcolato delle risposte esistenti, così che il
 * controllo cumulativo (eseguito sotto il blocco per formulario) legga solo le risposte nuove invece di
 * ripercorrerle tutte a ogni invio (`Limits\Rules\CumulativeValueLimitRule`).
 */
interface CumulativeTotalStore {

	/**
	 * @param string $key Chiave della coppia (formulario, campo sorgente).
	 * @return array<string, mixed>|null Voce salvata (`sig`, `total`, `last_id`, `count`) o `null`.
	 */
	public function get( string $key ): ?array;

	/**
	 * @param string               $key  Chiave della coppia (formulario, campo sorgente).
	 * @param array<string, mixed> $data Voce da salvare.
	 * @return void
	 */
	public function put( string $key, array $data ): void;
}
