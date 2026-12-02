<?php
/**
 * Nessun plugin multilingue.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n\Backend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Una sola lingua, quella del sito (ML-010): nulla cambia rispetto a un sito senza traduzioni.
 */
final class NoBackend implements LanguageBackend {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'none';
	}

	/**
	 * Lingua impostata in Impostazioni → Generali, anche durante un `switch_to_locale()` (che filtra `get_locale()`).
	 *
	 * @return string
	 */
	public function site_locale(): string {
		if ( function_exists( 'is_locale_switched' ) && is_locale_switched() ) {
			// Stesso ordine di get_locale(): opzione del sito, poi quella della rete.
			$locale = get_option( 'WPLANG' );

			if ( is_multisite() && ( ! is_string( $locale ) || '' === $locale ) ) {
				$locale = get_site_option( 'WPLANG' );
			}

			return is_string( $locale ) && '' !== $locale ? $locale : 'en_US';
		}

		return (string) get_locale();
	}

	/**
	 * {@inheritDoc}
	 */
	public function languages(): array {
		return array( $this->site_locale() => $this->site_locale() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $locale Codice di WordPress, già tra le lingue attive.
	 */
	public function switch_to( string $locale ): void {
	}

	/**
	 * {@inheritDoc}
	 */
	public function restore(): void {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int                                                             $form_id Id del form.
	 * @param string                                                          $title   Titolo del form.
	 * @param array<string, array{text: string, kind: string, label: string}> $strings Inventario.
	 */
	public function register_form( int $form_id, string $title, array $strings ): void {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $form_id Id del form.
	 */
	public function unregister_form( int $form_id ): void {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int    $form_id  Id del form.
	 * @param string $name     Nome stabile.
	 * @param string $original Testo originale.
	 * @param string $locale   Lingua.
	 */
	public function translate( int $form_id, string $name, string $original, string $locale ): ?string {
		return null;
	}
}
