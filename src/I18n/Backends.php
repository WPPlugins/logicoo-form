<?php
/**
 * Scelta del motore di traduzione.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\I18n\Backend\LanguageBackend;
use LogicooForm\I18n\Backend\NoBackend;
use LogicooForm\I18n\Backend\PolylangBackend;
use LogicooForm\I18n\Backend\TranslatePressBackend;
use LogicooForm\I18n\Backend\WpmlBackend;

/**
 * Un motore per richiesta (docs/ARCHITECTURE.md §62.2): Polylang prima di WPML, perché Polylang imita una parte
 * dell'API di WPML; poi TranslatePress; altrimenti nessuno. Il motore si memorizza solo dopo `plugins_loaded`, quando
 * gli altri plugin hanno già definito le loro funzioni.
 */
final class Backends {

	/**
	 * Motore memorizzato.
	 *
	 * @var LanguageBackend|null
	 */
	private static $active = null;

	/**
	 * Motore imposto dai test.
	 *
	 * @var LanguageBackend|null
	 */
	private static $override = null;

	/**
	 * Motore attivo.
	 *
	 * @return LanguageBackend
	 */
	public static function active(): LanguageBackend {
		if ( null !== self::$override ) {
			return self::$override;
		}

		if ( null !== self::$active ) {
			return self::$active;
		}

		$backend = self::detect();

		if ( did_action( 'plugins_loaded' ) ) {
			self::$active = $backend;
		}

		return $backend;
	}

	/**
	 * Il sito usa un plugin multilingue (una lingua per risposta si salva solo in questo caso, ML-004).
	 *
	 * @return bool
	 */
	public static function is_multilingual(): bool {
		return 'none' !== self::active()->id();
	}

	/**
	 * Solo per i test: impone un motore (`null` torna al rilevamento).
	 *
	 * @internal
	 * @param LanguageBackend|null $backend Motore.
	 * @return void
	 */
	public static function override( ?LanguageBackend $backend ): void {
		self::$override = $backend;
		self::$active   = null;
	}

	/**
	 * Rilevamento.
	 *
	 * @return LanguageBackend
	 */
	private static function detect(): LanguageBackend {
		if ( PolylangBackend::detected() ) {
			return new PolylangBackend();
		}

		if ( WpmlBackend::detected() ) {
			return new WpmlBackend();
		}

		if ( TranslatePressBackend::detected() ) {
			return new TranslatePressBackend();
		}

		return new NoBackend();
	}
}
