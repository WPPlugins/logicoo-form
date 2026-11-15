<?php
/**
 * Link firmato a scadenza per un file di una risposta (WD-C3).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Security\SecretStore;
use LogicooForm\Storage\ProtectedFileStorage;
use LogicooForm\Support\EntryFileStream;

/**
 * Un addon (per esempio un webhook in uscita) passa a un servizio esterno l'indirizzo di un file caricato in una
 * risposta, senza sessione di WordPress (docs/ARCHITECTURE.md §52.4).
 *
 * - Token senza stato: `base64url( JSON { e, f, i, g, r, x } ) . '.' . base64url( HMAC-SHA256 )`, con la chiave
 *   `SecretStore::derived_key( 'entry-file-link' )`. Senza materiale in `wp-config.php` non si crea nessun link.
 * - URL `home_url( '/?logicoo_form_file=<token>' )`, gestito su `init` prima di qualunque output.
 * - Ogni problema (firma alterata, scaduto, risposta o file non più presenti) dà lo stesso 404; la firma si confronta
 *   con `hash_equals()` prima di leggere il contenuto. Il file si scarica sempre come allegato.
 * - Revoca: cancellare la risposta (o il file), oppure cambiare le costanti da cui deriva la chiave.
 *
 * Nessun controllo di accesso in `create()`: lo chiama solo codice lato server di un addon, che decide a chi darlo.
 */
final class EntryFileLink {

	/**
	 * Parametro dell'URL.
	 */
	public const QUERY_ARG = 'logicoo_form_file';

	/**
	 * Durata predefinita: 3 giorni.
	 */
	public const DEFAULT_TTL = 259200;

	/**
	 * Durata minima, in secondi.
	 */
	public const MIN_TTL = 60;

	/**
	 * Durata massima: 30 giorni.
	 */
	public const MAX_TTL = 2592000;

	/**
	 * Uso della chiave derivata.
	 */
	private const KEY_CONTEXT = 'entry-file-link';

	/**
	 * Lunghezza massima di un token accettato.
	 */
	private const MAX_TOKEN_LENGTH = 1024;

	/**
	 * Aggancia la gestione dell'URL.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'maybe_handle' ), 1 );
	}

	/**
	 * URL firmato per un file di un campo "File upload" di una risposta.
	 *
	 * @since 1.7.0
	 *
	 * @param int    $entry_id   Id della risposta.
	 * @param string $field_id   Id del campo `file` (il figlio, senza riga, se sta in un gruppo).
	 * @param int    $file_index Posizione del file nel campo.
	 * @param int    $ttl        Durata in secondi (da 60 a 30 giorni, 3 giorni se non indicata).
	 * @param string $group      Id del gruppo ripetibile, vuoto per un campo di primo livello.
	 * @param int    $row        Posizione della riga nel gruppo.
	 * @return string|null URL non escapato; `null` senza chiave, o se la risposta o il file non esistono.
	 */
	public static function create( int $entry_id, string $field_id, int $file_index = 0, int $ttl = self::DEFAULT_TTL, string $group = '', int $row = 0 ): ?string {
		$key = SecretStore::derived_key( self::KEY_CONTEXT );

		if ( null === $key || $entry_id <= 0 || '' === $field_id || $file_index < 0 || $row < 0 ) {
			return null;
		}

		$entry = ( new EntryRepository() )->find( $entry_id );

		if ( null === $entry || null === EntryFileStream::resolve_file( $entry, $field_id, $file_index, $group, $row ) ) {
			return null;
		}

		$payload = self::base64url(
			(string) wp_json_encode(
				array(
					'e' => $entry_id,
					'f' => $field_id,
					'i' => $file_index,
					'g' => $group,
					'r' => $row,
					'x' => time() + max( self::MIN_TTL, min( self::MAX_TTL, $ttl ) ),
				)
			)
		);

		return add_query_arg( self::QUERY_ARG, $payload . '.' . self::base64url( hash_hmac( 'sha256', $payload, $key, true ) ), home_url( '/' ) );
	}

	/**
	 * File di un token valido, `null` per qualunque problema (sempre lo stesso esito verso l'esterno).
	 *
	 * @param string $token Token dall'URL.
	 * @return array{path: string, name: string, type: string}|null Percorso assoluto già controllato, nome e tipo.
	 */
	public static function resolve( string $token ): ?array {
		$key = SecretStore::derived_key( self::KEY_CONTEXT );

		if ( null === $key || strlen( $token ) > self::MAX_TOKEN_LENGTH || 1 !== preg_match( '/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/', $token, $parts ) ) {
			return null;
		}

		// La firma prima di tutto: nessun contenuto letto da un token non firmato da questo sito.
		if ( ! hash_equals( self::base64url( hash_hmac( 'sha256', $parts[1], $key, true ) ), $parts[2] ) ) {
			return null;
		}

		$data = json_decode( (string) self::base64url_decode( $parts[1] ), true );
		$data = self::sanitize_payload( $data );

		if ( null === $data || $data['x'] < time() ) {
			return null;
		}

		$entry = ( new EntryRepository() )->find( $data['e'] );
		$file  = null !== $entry ? EntryFileStream::resolve_file( $entry, $data['f'], $data['i'], $data['g'], $data['r'] ) : null;
		$path  = null !== $file ? ProtectedFileStorage::absolute_path( $file['path'] ) : null;

		if ( null === $path ) {
			return null;
		}

		$file['path'] = $path;

		return $file;
	}

	/**
	 * Trasmette il file di un link firmato, oppure il 404 unico. Non fa nulla senza il parametro.
	 *
	 * @return void
	 */
	public static function maybe_handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- l'autorizzazione è la firma HMAC del token, verificata in resolve().
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- token controllato carattere per carattere (base64url) in resolve().
		$token = is_string( $_GET[ self::QUERY_ARG ] ) ? wp_unslash( $_GET[ self::QUERY_ARG ] ) : '';
		$file  = self::resolve( (string) $token );

		if ( null === $file ) {
			self::not_found();
		}

		// Un file di un visitatore si scarica sempre, mai mostrato nel browser.
		EntryFileStream::send(
			$file['path'],
			'' !== $file['type'] ? $file['type'] : 'application/octet-stream',
			'' !== $file['name'] ? $file['name'] : 'attachment',
			'attachment',
			array(
				'Cache-Control' => 'private, no-store, max-age=0',
				'X-Robots-Tag'  => 'noindex, nofollow',
			)
		);
	}

	/**
	 * Valori del token, ripuliti subito dopo la decodifica anche se già firmati (SA170-1, `SECURITY.md` §35): numeri
	 * interi non negativi con `absint()`, id con `sanitize_text_field()`. Un id che la pulizia cambierebbe non può venire
	 * da `create()`, quindi il token si rifiuta invece di cercare un altro campo.
	 *
	 * @param mixed $data JSON decodificato.
	 * @return array{e: int, f: string, i: int, g: string, r: int, x: int}|null
	 */
	private static function sanitize_payload( $data ): ?array {
		if ( ! is_array( $data ) ) {
			return null;
		}

		$clean = array();

		foreach ( array( 'e', 'i', 'r', 'x' ) as $name ) {
			if ( ! is_int( $data[ $name ] ?? null ) || $data[ $name ] < 0 ) {
				return null;
			}

			$clean[ $name ] = absint( $data[ $name ] );
		}

		foreach ( array( 'f', 'g' ) as $name ) {
			if ( ! is_string( $data[ $name ] ?? null ) ) {
				return null;
			}

			$clean[ $name ] = sanitize_text_field( $data[ $name ] );

			if ( $clean[ $name ] !== $data[ $name ] ) {
				return null;
			}
		}

		return '' === $clean['f'] || 0 === $clean['e'] ? null : $clean;
	}

	/**
	 * 404 identico per ogni problema, senza pagina del tema né dettagli.
	 *
	 * @return void
	 */
	private static function not_found(): void {
		status_header( 404 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo esc_html__( 'File not found.', 'logicoo-form' );
		exit;
	}

	/**
	 * @param string $bytes Dati.
	 * @return string
	 */
	private static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- codifica del token, non offuscamento.
	}

	/**
	 * @param string $text Testo base64url.
	 * @return string|false
	 */
	private static function base64url_decode( string $text ) {
		return base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodifica del token già firmato.
	}
}
