<?php
/**
 * Motore di traduzione rilevato sul sito.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n\Backend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adattatore interno verso un plugin multilingue (docs/ARCHITECTURE.md §62.2). Le lingue sono sempre codici di
 * WordPress (`fr_FR`): ogni motore converte da e verso i propri codici.
 */
interface LanguageBackend {

	/**
	 * Identificativo stabile del motore (`none`, `polylang`, `wpml`, `translatepress`).
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Lingua principale del sito.
	 *
	 * @return string
	 */
	public function site_locale(): string;

	/**
	 * Lingue attive, con il nome da mostrare.
	 *
	 * @return array<string, string> Codice di WordPress => nome.
	 */
	public function languages(): array;

	/**
	 * Porta il motore nella lingua data (per i testi che il motore filtra da sé, come le opzioni dichiarate in
	 * `wpml-config.xml`). Il core passa comunque la lingua in modo esplicito.
	 *
	 * @param string $locale Codice di WordPress, già tra le lingue attive.
	 * @return void
	 */
	public function switch_to( string $locale ): void;

	/**
	 * Annulla l'ultimo `switch_to()`.
	 *
	 * @return void
	 */
	public function restore(): void;

	/**
	 * Registra (o aggiorna) i testi di un form presso il plugin di traduzione; i testi spariti dall'inventario si tolgono.
	 *
	 * @param int                                                             $form_id Id del form.
	 * @param string                                                          $title   Titolo del form.
	 * @param array<string, array{text: string, kind: string, label: string}> $strings Inventario (`I18n\TextInventory`).
	 * @return void
	 */
	public function register_form( int $form_id, string $title, array $strings ): void;

	/**
	 * Toglie tutti i testi di un form (form cancellato).
	 *
	 * @param int $form_id Id del form.
	 * @return void
	 */
	public function unregister_form( int $form_id ): void;

	/**
	 * Traduzione di un testo di un form in una lingua data, o `null` se il motore non ne ha una.
	 *
	 * @param int    $form_id  Id del form.
	 * @param string $name     Nome stabile (`I18n\TextInventory`).
	 * @param string $original Testo nella lingua del sito.
	 * @param string $locale   Lingua di WordPress, attiva e diversa da quella del sito.
	 * @return string|null
	 */
	public function translate( int $form_id, string $name, string $original, string $locale ): ?string;
}
