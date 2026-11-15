<?php
/**
 * Segreti degli addon (chiavi API, token) conservati cifrati (QC-019).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Un segreto per addon (`slug`) e chiave, cifrato con XChaCha20-Poly1305 (docs/ARCHITECTURE.md §48.2).
 *
 * - Chiave di cifratura: HMAC-SHA256 di un'etichetta fissa con materiale che sta **solo in `wp-config.php`**:
 *   `LOGICOO_FORM_SECRET_KEY` (almeno 32 caratteri) o, in sua assenza, `SECURE_AUTH_KEY` + `SECURE_AUTH_SALT`
 *   (non vuoti, non la frase di esempio). Mai i salt che WordPress genera e salva nel database quando mancano le
 *   costanti: starebbero accanto ai segreti cifrati, e un dump del database basterebbe a decifrarli. Senza
 *   materiale `set()`/`get()` restituiscono `no_key` e `has_key_material()` è falso (l'addon mostra un avviso).
 *   Cambiare le costanti rende i segreti illeggibili (`undecryptable`), mai un valore sbagliato.
 * - Dato associato `slug:key`: un valore copiato sotto un'altra chiave non si decifra.
 * - Option `logicoo_form_secrets`, autoload no, `{ slug: { key: "v1:{id chiave}:{base64(nonce‖cifrato)}" } }`.
 *
 * Nessun controllo di accesso: chi salva o mostra un segreto in wp-admin controlla nonce e capability. Il valore in
 * chiaro non va mai stampato: per mostrarlo si usa `mask()`.
 */
final class SecretStore {

	/**
	 * Option dei segreti.
	 *
	 * @var string
	 */
	public const OPTION_NAME = 'logicoo_form_secrets';

	/**
	 * Lunghezza massima di un segreto, in byte.
	 *
	 * @var int
	 */
	public const MAX_BYTES = 8192;

	/**
	 * Formato del valore salvato.
	 *
	 * @var string
	 */
	private const VERSION = 'v1';

	/**
	 * Etichetta per derivare la chiave di cifratura.
	 *
	 * @var string
	 */
	private const KEY_LABEL = 'logicoo-form-secrets-v1';

	/**
	 * Salva (o sostituisce) un segreto.
	 *
	 * @param string $slug  Slug dell'addon.
	 * @param string $key   Chiave (`[a-z0-9_:.-]{1,64}`).
	 * @param string $value Segreto, non vuoto, al massimo 8 KB.
	 * @return true|\WP_Error
	 */
	public static function set( string $slug, string $key, string $value ) {
		if ( ! self::valid_names( $slug, $key ) || '' === $value || strlen( $value ) > self::MAX_BYTES ) {
			return new \WP_Error( 'invalid_secret', 'Invalid secret name or value.' );
		}

		if ( ! self::crypto_available() ) {
			return new \WP_Error( 'crypto_unavailable', 'Encryption is not available on this server.' );
		}

		$encryption_key = self::encryption_key();

		if ( null === $encryption_key ) {
			return new \WP_Error( 'no_key', 'No encryption key is defined in wp-config.php.' );
		}

		$nonce  = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $value, $slug . ':' . $key, $nonce, $encryption_key );

		$all                  = self::all();
		$all[ $slug ][ $key ] = self::VERSION . ':' . self::key_id( $encryption_key ) . ':' . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- dato binario cifrato, non codice.

		update_option( self::OPTION_NAME, $all, false );

		return true;
	}

	/**
	 * Legge un segreto in chiaro.
	 *
	 * @param string $slug Slug dell'addon.
	 * @param string $key  Chiave.
	 * @return string|\WP_Error `not_found`, `undecryptable` (chiavi cambiate, valore alterato), `no_key`,
	 *                         `crypto_unavailable`.
	 */
	public static function get( string $slug, string $key ) {
		$stored = self::all()[ $slug ][ $key ] ?? null;

		if ( ! is_string( $stored ) || ! self::valid_names( $slug, $key ) ) {
			return new \WP_Error( 'not_found', 'Secret not found.' );
		}

		if ( ! self::crypto_available() ) {
			return new \WP_Error( 'crypto_unavailable', 'Encryption is not available on this server.' );
		}

		$parts          = explode( ':', $stored, 3 );
		$encryption_key = self::encryption_key();

		if ( null === $encryption_key ) {
			return new \WP_Error( 'no_key', 'No encryption key is defined in wp-config.php.' );
		}

		if ( 3 !== count( $parts ) || self::VERSION !== $parts[0] || ! hash_equals( self::key_id( $encryption_key ), $parts[1] ) ) {
			return new \WP_Error( 'undecryptable', 'The secret cannot be decrypted with the current keys.' );
		}

		$raw   = base64_decode( $parts[2], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- dato binario cifrato, non codice.
		$bytes = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

		if ( false === $raw || strlen( $raw ) <= $bytes ) {
			return new \WP_Error( 'undecryptable', 'The secret cannot be decrypted with the current keys.' );
		}

		try {
			$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, $bytes ), $slug . ':' . $key, substr( $raw, 0, $bytes ), $encryption_key );
		} catch ( \Throwable $e ) {
			$plain = false;
		}

		return is_string( $plain ) ? $plain : new \WP_Error( 'undecryptable', 'The secret cannot be decrypted with the current keys.' );
	}

	/**
	 * Esiste un segreto salvato (anche se non più decifrabile)?
	 *
	 * @param string $slug Slug dell'addon.
	 * @param string $key  Chiave.
	 * @return bool
	 */
	public static function has( string $slug, string $key ): bool {
		return is_string( self::all()[ $slug ][ $key ] ?? null );
	}

	/**
	 * Anteprima da mostrare: `••••` più al massimo gli ultimi 4 caratteri, solo per un segreto di almeno 12.
	 *
	 * @param string $slug Slug dell'addon.
	 * @param string $key  Chiave.
	 * @return string Stringa vuota se il segreto non c'è o non si decifra.
	 */
	public static function mask( string $slug, string $key ): string {
		$value = self::get( $slug, $key );

		if ( ! is_string( $value ) ) {
			return '';
		}

		return mb_strlen( $value ) >= 12 ? '••••' . mb_substr( $value, -4 ) : '••••';
	}

	/**
	 * Cancella un segreto.
	 *
	 * @param string $slug Slug dell'addon.
	 * @param string $key  Chiave.
	 * @return void
	 */
	public static function delete( string $slug, string $key ): void {
		$all = self::all();

		if ( ! isset( $all[ $slug ][ $key ] ) ) {
			return;
		}

		unset( $all[ $slug ][ $key ] );

		if ( array() === $all[ $slug ] ) {
			unset( $all[ $slug ] );
		}

		self::save( $all );
	}

	/**
	 * Cancella tutti i segreti di un addon (disinstallazione dell'addon).
	 *
	 * @param string $slug Slug dell'addon.
	 * @return void
	 */
	public static function delete_all( string $slug ): void {
		$all = self::all();

		if ( ! isset( $all[ $slug ] ) ) {
			return;
		}

		unset( $all[ $slug ] );
		self::save( $all );
	}

	/**
	 * @return array<string, array<string, string>>
	 */
	private static function all(): array {
		$all = get_option( self::OPTION_NAME, array() );

		return is_array( $all ) ? $all : array();
	}

	/**
	 * @param array<string, array<string, string>> $all Segreti.
	 * @return void
	 */
	private static function save( array $all ): void {
		if ( array() === $all ) {
			delete_option( self::OPTION_NAME );
			return;
		}

		update_option( self::OPTION_NAME, $all, false );
	}

	/**
	 * C'è materiale per la chiave in `wp-config.php` e la cifratura è disponibile? Falso → l'addon non salva
	 * credenziali e mostra un avviso con le istruzioni.
	 *
	 * @return bool
	 */
	public static function has_key_material(): bool {
		return self::crypto_available() && null !== self::current_key_material();
	}

	/**
	 * Chiave da 32 byte per un uso del core diverso dalla cifratura dei segreti (es. la firma dei link ai file, WD-C3),
	 * derivata con HKDF dallo stesso materiale di `wp-config.php`: usi diversi non condividono mai la chiave, e cambiare
	 * le costanti la revoca. `null` senza materiale.
	 *
	 * @internal Non fa parte del contratto per gli addon.
	 *
	 * @param string $context Uso della chiave (`entry-file-link`).
	 * @return string|null
	 */
	public static function derived_key( string $context ): ?string {
		$material = self::current_key_material();

		return null === $material || '' === $context ? null : hash_hkdf( 'sha256', $material, 32, 'logicoo-form:' . $context );
	}

	/**
	 * Chiave di cifratura da 32 byte, `null` senza materiale in `wp-config.php`.
	 *
	 * @return string|null
	 */
	private static function encryption_key(): ?string {
		$material = self::current_key_material();

		return null === $material ? null : hash_hmac( 'sha256', self::KEY_LABEL, $material, true );
	}

	/**
	 * @return string|null
	 */
	private static function current_key_material(): ?string {
		return self::key_material(
			defined( 'LOGICOO_FORM_SECRET_KEY' ) ? LOGICOO_FORM_SECRET_KEY : null,
			defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : null,
			defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : null
		);
	}

	/**
	 * Sceglie il materiale fra le costanti: la propria (≥ 32 caratteri), altrimenti la coppia dei salt di
	 * WordPress se entrambi sono veri valori.
	 *
	 * @param mixed $own  `LOGICOO_FORM_SECRET_KEY`.
	 * @param mixed $key  `SECURE_AUTH_KEY`.
	 * @param mixed $salt `SECURE_AUTH_SALT`.
	 * @return string|null
	 */
	private static function key_material( $own, $key, $salt ): ?string {
		if ( is_string( $own ) && strlen( $own ) >= 32 ) {
			return 'own:' . $own;
		}

		foreach ( array( $key, $salt ) as $value ) {
			if ( ! is_string( $value ) || strlen( $value ) < 32 || 'put your unique phrase here' === $value ) {
				return null;
			}
		}

		return 'wp:' . $key . $salt;
	}

	/**
	 * Identificativo corto della chiave, per riconoscere un cambio di salt senza tentare la decifratura.
	 *
	 * @param string $encryption_key Chiave.
	 * @return string
	 */
	private static function key_id( string $encryption_key ): string {
		return substr( hash( 'sha256', 'id:' . $encryption_key ), 0, 8 );
	}

	/**
	 * @return bool
	 */
	private static function crypto_available(): bool {
		return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) && defined( 'SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES' );
	}

	/**
	 * @param string $slug Slug dell'addon.
	 * @param string $key  Chiave.
	 * @return bool
	 */
	private static function valid_names( string $slug, string $key ): bool {
		return 1 === preg_match( '/^[a-z0-9-]{1,64}$/', $slug ) && 1 === preg_match( '/^[a-z0-9_:.-]{1,64}$/', $key );
	}
}
