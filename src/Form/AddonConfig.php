<?php
/**
 * Configurazione strutturata delle funzioni degli addon, per form.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * QC-022 (`docs/ARCHITECTURE.md` §34.4): scale, fasce, profili ed esiti di un quiz non sono impostazioni scalari
 * (`FormFeatures`). Una funzione che dichiara `config: { sanitize, version }` riceve un proprio spazio nel post meta
 * `_logicoo_form_addon_config` = `{ slug: { v, data } }`:
 *
 * - il pannello JS dell'addon riempie il campo nascosto `logicoo_form_addon_config[slug]` (JSON) con
 *   `LFB.Features.setConfig( slug, data )`; al salvataggio della meta box (nonce e capability del core) i dati passano
 *   dalla funzione `sanitize` dell'addon e si salvano con la sua `version`;
 * - con l'addon spento il core **non riscrive** la sua voce (QZ-131): resta com'era fino al ritorno dell'addon;
 * - esportazione e importazione la portano; all'importazione, senza l'addon attivo, passa da una ripulitura generica
 *   (profondità 8, chiavi `[A-Za-z0-9_-]`, testi con `wp_kses_post`, al massimo 256 KB per funzione).
 */
final class AddonConfig {

	/**
	 * Post meta con la configurazione delle funzioni.
	 *
	 * @var string
	 */
	public const META_KEY = '_logicoo_form_addon_config';

	/**
	 * Nome dei campi nascosti nella pagina del form: `logicoo_form_addon_config[slug]` (JSON).
	 *
	 * @var string
	 */
	public const REQUEST_KEY = 'logicoo_form_addon_config';

	/**
	 * Dimensione massima della configurazione di una funzione, in byte di JSON.
	 */
	private const MAX_BYTES = 262144;

	/**
	 * Profondità massima della ripulitura generica.
	 */
	private const MAX_DEPTH = 8;

	/**
	 * Configurazione salvata di una funzione.
	 *
	 * @since 1.4.0
	 *
	 * @param int    $form_id Id del form.
	 * @param string $slug    Id della funzione.
	 * @return array{v: int, data: mixed}|null `null` se non c'è.
	 */
	public static function get( int $form_id, string $slug ): ?array {
		$stored = self::stored( $form_id );

		return isset( $stored[ $slug ] ) ? $stored[ $slug ] : null;
	}

	/**
	 * Tutte le voci salvate, anche di funzioni non registrate.
	 *
	 * @param int $form_id Id del form.
	 * @return array<string, array{v: int, data: mixed}>
	 */
	public static function stored( int $form_id ): array {
		$decoded = json_decode( (string) get_post_meta( $form_id, self::META_KEY, true ), true );
		$stored  = array();

		foreach ( is_array( $decoded ) ? $decoded : array() as $slug => $entry ) {
			if ( is_string( $slug ) && 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug ) && is_array( $entry ) && array_key_exists( 'data', $entry ) ) {
				$stored[ $slug ] = array(
					'v'    => max( 1, (int) ( $entry['v'] ?? 1 ) ),
					'data' => $entry['data'],
				);
			}
		}

		return $stored;
	}

	/**
	 * Dati iniziali per i pannelli del builder: solo le funzioni registrate con `config`.
	 *
	 * @param int $form_id Id del form.
	 * @return array<string, mixed> `slug => data` (`null` se mai salvata).
	 */
	public static function for_builder( int $form_id ): array {
		$stored = self::stored( $form_id );
		$data   = array();

		foreach ( FormFeatures::all() as $slug => $feature ) {
			if ( null !== $feature['config'] ) {
				$data[ $slug ] = $stored[ $slug ]['data'] ?? null;
			}
		}

		return $data;
	}

	/**
	 * Salvataggio dalla meta box (nonce e capability già verificati dal chiamante). Si toccano solo le funzioni
	 * registrate con `config` e presenti nella richiesta; le altre voci restano come sono.
	 *
	 * @param int   $form_id Id del form.
	 * @param mixed $request Valore grezzo di `$_POST[ REQUEST_KEY ]`, già senza slash.
	 * @return void
	 */
	public static function save_from_request( int $form_id, $request ): void {
		if ( ! is_array( $request ) || array() === $request ) {
			return;
		}

		$stored  = self::stored( $form_id );
		$changed = false;

		foreach ( FormFeatures::all() as $slug => $feature ) {
			if ( null === $feature['config'] || ! isset( $request[ $slug ] ) || ! is_string( $request[ $slug ] ) || strlen( $request[ $slug ] ) > self::MAX_BYTES ) {
				continue;
			}

			$decoded = json_decode( $request[ $slug ], true );

			if ( null === $decoded && 'null' !== trim( $request[ $slug ] ) ) {
				continue;
			}

			$entry = self::sanitize_with( $feature['config'], $decoded );

			if ( null !== $entry ) {
				$stored[ $slug ] = $entry;
				$changed         = true;
			}
		}

		if ( $changed ) {
			self::write( $form_id, $stored );
		}
	}

	/**
	 * Importazione: con l'addon attivo i dati passano dalla sua `sanitize`, altrimenti dalla ripulitura generica.
	 *
	 * @param int   $form_id Id del form appena creato.
	 * @param mixed $raw     Valore grezzo di `addon_config` nel file importato.
	 * @return void
	 */
	public static function import( int $form_id, $raw ): void {
		if ( ! is_array( $raw ) ) {
			return;
		}

		$features = FormFeatures::all();
		$stored   = array();

		foreach ( $raw as $slug => $entry ) {
			if ( ! is_string( $slug ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug ) || ! is_array( $entry ) || ! array_key_exists( 'data', $entry ) ) {
				continue;
			}

			$config = $features[ $slug ]['config'] ?? null;
			$clean  = null !== $config
				? self::sanitize_with( $config, $entry['data'] )
				: array(
					'v'    => max( 1, (int) ( $entry['v'] ?? 1 ) ),
					'data' => self::generic( $entry['data'], 0 ),
				);

			if ( null !== $clean && strlen( (string) wp_json_encode( $clean ) ) <= self::MAX_BYTES ) {
				$stored[ $slug ] = $clean;
			}
		}

		if ( array() !== $stored ) {
			self::write( $form_id, $stored );
		}
	}

	/**
	 * @param array{sanitize: callable, version: int} $config Definizione dell'addon.
	 * @param mixed                                   $data   Dati grezzi.
	 * @return array{v: int, data: mixed}|null `null` se la sanitizzazione dell'addon fallisce o supera il limite.
	 */
	private static function sanitize_with( array $config, $data ): ?array {
		$clean = ( $config['sanitize'] )( $data );
		$entry = array(
			'v'    => $config['version'],
			'data' => $clean,
		);

		return strlen( (string) wp_json_encode( $entry ) ) <= self::MAX_BYTES ? $entry : null;
	}

	/**
	 * Ripulitura generica dei dati di un addon non attivo.
	 *
	 * @param mixed $value Valore.
	 * @param int   $depth Profondità corrente.
	 * @return mixed
	 */
	private static function generic( $value, int $depth ) {
		if ( is_array( $value ) ) {
			if ( $depth >= self::MAX_DEPTH ) {
				return array();
			}

			$clean = array();

			foreach ( $value as $key => $item ) {
				if ( is_int( $key ) || ( is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $key ) ) ) {
					$clean[ $key ] = self::generic( $item, $depth + 1 );
				}
			}

			return $clean;
		}

		if ( is_string( $value ) ) {
			return wp_kses_post( $value );
		}

		return is_int( $value ) || is_float( $value ) || is_bool( $value ) ? $value : null;
	}

	/**
	 * @param int                                       $form_id Id del form.
	 * @param array<string, array{v: int, data: mixed}> $stored  Voci da salvare.
	 * @return void
	 */
	private static function write( int $form_id, array $stored ): void {
		// `wp_slash()`: `update_post_meta()` toglie gli slash, come in `FormFeatures::write()`.
		update_post_meta( $form_id, self::META_KEY, wp_slash( (string) wp_json_encode( $stored ) ) );
	}
}
