<?php
/**
 * Contratto di sola lettura sulle risposte già ricevute, per le regole di limite.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Limits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sottoinsieme di `Database\EntryRepository` (`docs/ARCHITECTURE.md` §21.2,
 * TC-009): i soli metodi chiamati da `Limits\Rules\*`, non l'intera
 * superficie del repository. `EntryRepository` (classe `final`) la
 * implementa; lo scopo è rendere `Limits\Rules\*`/`LimitEvaluator`
 * testabili con un doppio di test, perché una classe `final` non si può
 * simulare con PHPUnit.
 */
interface EntryLookup {

	/**
	 * Risposte dello stesso mittente: stesso IPv4, o stessa rete /64 per un IPv6.
	 *
	 * @param int    $form_id ID del formulario.
	 * @param string $ip      Indirizzo IP da cercare.
	 * @return int
	 */
	public function count_by_ip( int $form_id, string $ip ): int;

	/**
	 * @param int    $form_id ID del formulario.
	 * @param string $token   Token di sessione anonima da cercare.
	 * @return int
	 */
	public function count_by_session( int $form_id, string $token ): int;

	/**
	 * @param int $form_id ID del formulario.
	 * @param int $user_id ID dell'utente WordPress da cercare.
	 * @return int
	 */
	public function count_by_user( int $form_id, int $user_id ): int;

	/**
	 * @param int $form_id ID del formulario.
	 * @return int
	 */
	public function count_by_form( int $form_id ): int;

	/**
	 * @param int $form_id ID del formulario.
	 * @param int $max_id  Ultimo id da considerare (compreso).
	 * @return int Risposte del formulario con id non superiore a `$max_id`.
	 */
	public function count_by_form_up_to( int $form_id, int $max_id ): int;

	/**
	 * @param int $form_id ID del formulario.
	 * @param int $after_id Id dopo il quale leggere (escluso).
	 * @return iterable<object> Righe grezze con id maggiore di `$after_id`, in ordine crescente, lette a lotti (ogni oggetto espone `id` ed `entry_data`).
	 */
	public function iterate_by_form_after( int $form_id, int $after_id ): iterable;

	/**
	 * @param int $form_id ID del formulario.
	 * @return iterable<object> Righe grezze una alla volta (ogni oggetto espone almeno `entry_data`), lette a lotti: mai tutte in memoria.
	 */
	public function iterate_by_form( int $form_id ): iterable;
}
