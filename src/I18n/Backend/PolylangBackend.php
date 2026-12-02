<?php
/**
 * Adattatore per Polylang.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n\Backend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lingue lette con l'API pubblica di Polylang (`pll_languages_list()`, `pll_default_language()`). Il cambio di
 * lingua usa `PLL()->curlang`, l'unico modo che Polylang offre fuori da una pagina (cron, AJAX, cambio di stato).
 */
final class PolylangBackend implements LanguageBackend {

	/**
	 * Lingue messe da parte dai `switch_to()` annidati.
	 *
	 * @var array<int, mixed>
	 */
	private $stack = array();

	/**
	 * Polylang è attivo.
	 *
	 * @return bool
	 */
	public static function detected(): bool {
		return function_exists( 'pll_register_string' ) && function_exists( 'pll_languages_list' ) && function_exists( 'pll_default_language' );
	}

	/**
	 * Aggancio: Polylang non conserva le stringhe registrate, le chiede a ogni lettura dell'elenco (pagina "Traduzioni
	 * delle stringhe", importazione ed esportazione) con il filtro `pll_get_strings`: lì si aggiungono quelle dei form,
	 * lette dall'inventario salvato. Nessun costo sulle altre pagine. Il form non è mai un contenuto da tradurre.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_filter( 'pll_get_strings', array( self::class, 'add_strings' ) );
		add_filter( 'pll_get_post_types', array( self::class, 'exclude_form_type' ), 99 );
	}

	/**
	 * Stringhe dei form per Polylang (chiave `md5` del testo, come le sue).
	 *
	 * @param mixed $strings Stringhe già registrate.
	 * @return mixed
	 */
	public static function add_strings( $strings ) {
		if ( ! is_array( $strings ) ) {
			return $strings;
		}

		$groups = \LogicooForm\I18n\StringRegistry::stored_indexes();
		// ML-009 — testi generali degli addon, in un gruppo a parte.
		$groups[ \LogicooForm\I18n\StringRegistry::GLOBAL_ID ] = \LogicooForm\I18n\StringRegistry::stored_global_index();

		foreach ( $groups as $form_id => $index ) {
			$group = self::group_name( (int) $form_id );

			foreach ( $index as $row ) {
				$strings[ md5( $row['text'] ) ] = array(
					'name'      => $row['label'],
					'string'    => $row['text'],
					'context'   => $group,
					'multiline' => 'line' !== $row['kind'],
				);
			}
		}

		return $strings;
	}

	/**
	 * Nome del gruppo nella pagina delle stringhe: il form, o i testi generali degli addon.
	 *
	 * @param int $form_id Id del form, `StringRegistry::GLOBAL_ID` per i testi generali.
	 * @return string
	 */
	public static function group_name( int $form_id ): string {
		if ( \LogicooForm\I18n\StringRegistry::GLOBAL_ID === $form_id ) {
			return __( 'Logicoo Form – Global texts', 'logicoo-form' );
		}

		/* translators: 1: form title, 2: form ID. */
		return sprintf( __( 'Logicoo Form – %1$s (#%2$d)', 'logicoo-form' ), \LogicooForm\Form\FormRepository::plain_title( $form_id ), $form_id );
	}

	/**
	 * Toglie il tipo dei form dai contenuti traducibili di Polylang (ML-002: un solo form, mai una copia per lingua).
	 *
	 * @param mixed $post_types Tipi traducibili.
	 * @return mixed
	 */
	public static function exclude_form_type( $post_types ) {
		if ( is_array( $post_types ) ) {
			unset( $post_types[ \LogicooForm\PostType\FormPostType::POST_TYPE ] );
			$post_types = array_diff( $post_types, array( \LogicooForm\PostType\FormPostType::POST_TYPE ) );
		}

		return $post_types;
	}

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'polylang';
	}

	/**
	 * {@inheritDoc}
	 */
	public function site_locale(): string {
		$locale = pll_default_language( 'locale' );

		return is_string( $locale ) && '' !== $locale ? $locale : ( new NoBackend() )->site_locale();
	}

	/**
	 * {@inheritDoc}
	 */
	public function languages(): array {
		$locales = pll_languages_list( array( 'fields' => 'locale' ) );
		$names   = pll_languages_list( array( 'fields' => 'name' ) );
		$result  = array();

		foreach ( is_array( $locales ) ? array_values( $locales ) : array() as $index => $locale ) {
			if ( is_string( $locale ) && '' !== $locale ) {
				$name              = is_array( $names ) && isset( $names[ $index ] ) && is_string( $names[ $index ] ) ? $names[ $index ] : $locale;
				$result[ $locale ] = $name;
			}
		}

		return array() !== $result ? $result : array( $this->site_locale() => $this->site_locale() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $locale Codice di WordPress, già tra le lingue attive.
	 */
	public function switch_to( string $locale ): void {
		$pll = function_exists( 'PLL' ) ? PLL() : null;

		if ( ! is_object( $pll ) || ! isset( $pll->model ) || ! is_object( $pll->model ) || ! method_exists( $pll->model, 'get_language' ) ) {
			$this->stack[] = false;

			return;
		}

		$language = $pll->model->get_language( $locale );

		if ( ! is_object( $language ) ) {
			$this->stack[] = false;

			return;
		}

		$this->stack[] = array( $pll->curlang ?? null );
		$pll->curlang  = $language; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- proprietà di Polylang, ripristinata in restore().
	}

	/**
	 * {@inheritDoc}
	 */
	public function restore(): void {
		$previous = array_pop( $this->stack );

		if ( ! is_array( $previous ) || ! function_exists( 'PLL' ) ) {
			return;
		}

		$pll = PLL();

		if ( is_object( $pll ) ) {
			$pll->curlang = $previous[0];
		}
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
	 * Polylang traduce per testo originale: `pll_translate_string()` con la lingua esplicita (accetta il codice di
	 * WordPress); restituisce l'originale se non c'è una traduzione.
	 *
	 * @param int    $form_id  Id del form.
	 * @param string $name     Nome stabile.
	 * @param string $original Testo originale.
	 * @param string $locale   Lingua.
	 */
	public function translate( int $form_id, string $name, string $original, string $locale ): ?string {
		unset( $form_id, $name );

		if ( ! function_exists( 'pll_translate_string' ) ) {
			return null;
		}

		$translated = pll_translate_string( $original, $locale );

		return is_string( $translated ) && $translated !== $original ? $translated : null;
	}
}
