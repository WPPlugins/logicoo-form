<?php
/**
 * Adattatore per WPML.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n\Backend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lingue e cambio di lingua con gli hook pubblici di WPML (`wpml_active_languages`, `wpml_default_language`,
 * `wpml_current_language`, `wpml_switch_language`).
 */
final class WpmlBackend implements LanguageBackend {

	/**
	 * Codici WPML messi da parte dai `switch_to()` annidati.
	 *
	 * @var array<int, string|null>
	 */
	private $stack = array();

	/**
	 * WPML è attivo.
	 *
	 * @return bool
	 */
	public static function detected(): bool {
		return defined( 'ICL_SITEPRESS_VERSION' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'wpml';
	}

	/**
	 * {@inheritDoc}
	 */
	public function site_locale(): string {
		$code    = apply_filters( 'wpml_default_language', null );
		$locales = $this->codes();

		return is_string( $code ) && isset( $locales[ $code ] ) ? $locales[ $code ]['locale'] : ( new NoBackend() )->site_locale();
	}

	/**
	 * {@inheritDoc}
	 */
	public function languages(): array {
		$result = array();

		foreach ( $this->codes() as $language ) {
			$result[ $language['locale'] ] = $language['name'];
		}

		return array() !== $result ? $result : array( $this->site_locale() => $this->site_locale() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $locale Codice di WordPress, già tra le lingue attive.
	 */
	public function switch_to( string $locale ): void {
		$code = '';

		foreach ( $this->codes() as $language_code => $language ) {
			if ( $language['locale'] === $locale ) {
				$code = (string) $language_code;
				break;
			}
		}

		$current       = apply_filters( 'wpml_current_language', null );
		$this->stack[] = '' === $code ? false : ( is_string( $current ) ? $current : null );

		if ( '' !== $code ) {
			do_action( 'wpml_switch_language', $code );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function restore(): void {
		if ( array() === $this->stack ) {
			return;
		}

		$previous = array_pop( $this->stack );

		if ( false !== $previous ) {
			do_action( 'wpml_switch_language', $previous );
		}
	}

	/**
	 * Tipo dei pacchetti di stringhe di WPML (uno per form).
	 */
	public const PACKAGE_KIND = 'Logicoo Form';

	/**
	 * Pacchetto di stringhe del form: registrazione delle righe, poi cancellazione di quelle non più registrate.
	 *
	 * @param int                                                             $form_id Id del form.
	 * @param string                                                          $title   Titolo del form.
	 * @param array<string, array{text: string, kind: string, label: string}> $strings Inventario.
	 * @return void
	 */
	public function register_form( int $form_id, string $title, array $strings ): void {
		$package = self::package( $form_id, $title );
		$types   = array(
			'line' => 'LINE',
			'area' => 'AREA',
			'html' => 'VISUAL',
		);

		do_action( 'wpml_start_string_package_registration', $package );

		foreach ( $strings as $name => $row ) {
			do_action( 'wpml_register_string', $row['text'], $name, $package, $row['label'], $types[ $row['kind'] ] ?? 'LINE' );
		}

		do_action( 'wpml_delete_unused_package_strings', $package );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $form_id Id del form.
	 */
	public function unregister_form( int $form_id ): void {
		do_action( 'wpml_delete_package', self::package( $form_id, '' )['name'], self::PACKAGE_KIND );
	}

	/**
	 * `wpml_translate_string` traduce nella lingua corrente di WPML: la si porta per il tempo della lettura nella lingua
	 * chiesta e poi si ripristina.
	 *
	 * @param int    $form_id  Id del form.
	 * @param string $name     Nome stabile.
	 * @param string $original Testo originale.
	 * @param string $locale   Lingua.
	 * @return string|null
	 */
	public function translate( int $form_id, string $name, string $original, string $locale ): ?string {
		$this->switch_to( $locale );

		try {
			$translated = apply_filters( 'wpml_translate_string', $original, $name, self::package( $form_id, \LogicooForm\Form\FormRepository::plain_title( $form_id ) ) );
		} finally {
			$this->restore();
		}

		return is_string( $translated ) && $translated !== $original ? $translated : null;
	}

	/**
	 * Descrizione del pacchetto di un form.
	 *
	 * @param int    $form_id Id del form.
	 * @param string $title   Titolo del form.
	 * @return array{kind: string, name: string, title: string, edit_link: string, view_link: string}
	 */
	public static function package( int $form_id, string $title ): array {
		// ML-009 — testi generali degli addon: un pacchetto a parte, non legato a un form.
		if ( \LogicooForm\I18n\StringRegistry::GLOBAL_ID === $form_id ) {
			return array(
				'kind'      => self::PACKAGE_KIND,
				'name'      => 'global',
				'title'     => __( 'Logicoo Form – Global texts', 'logicoo-form' ),
				'edit_link' => '',
				'view_link' => '',
			);
		}

		return array(
			'kind'      => self::PACKAGE_KIND,
			'name'      => (string) $form_id,
			/* translators: 1: form title, 2: form ID. */
			'title'     => sprintf( __( 'Logicoo Form – %1$s (#%2$d)', 'logicoo-form' ), $title, $form_id ),
			'edit_link' => (string) get_edit_post_link( $form_id, 'raw' ),
			'view_link' => '',
		);
	}

	/**
	 * Lingue attive per codice WPML.
	 *
	 * @return array<string, array{locale: string, name: string}>
	 */
	private function codes(): array {
		$active = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		$result = array();

		foreach ( is_array( $active ) ? $active : array() as $code => $language ) {
			if ( ! is_array( $language ) ) {
				continue;
			}

			$locale = (string) ( $language['default_locale'] ?? '' );

			if ( '' === $locale ) {
				continue;
			}

			$result[ (string) $code ] = array(
				'locale' => $locale,
				'name'   => (string) ( $language['native_name'] ?? $language['translated_name'] ?? $locale ),
			);
		}

		return $result;
	}
}
