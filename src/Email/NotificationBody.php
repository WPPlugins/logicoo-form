<?php
/**
 * Corpo di una notifica email: HTML completo e versione di solo testo.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Email;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Traccia NB (docs/ARCHITECTURE.md §61.2, §61.3). Il corpo è salvato nel formato dell'editor classico di WordPress
 * (a capo, senza `<p>`) e si rende con `wpautop()`; gli a capo del modello si tolgono prima della sostituzione, così
 * `nl2br()` tocca solo quelli dei valori (Testo lungo, `{all_fields}`) e dopo i blocchi HTML non nascono righe vuote.
 * I blocchi condizionali `{if:nome}` entrano come voci in più della mappa di `PlaceholderReplacer::replace()`, nello
 * stesso unico passaggio di `strtr()` (QC-SEC-1): un valore che contiene `{if:…}` o `{campo}` resta testo.
 * Interna al core.
 */
final class NotificationBody {

	/**
	 * Blocchi condizionali al massimo per notifica.
	 */
	public const MAX_BLOCKS = 20;

	/**
	 * Nome di un blocco.
	 */
	public const BLOCK_NAME_PATTERN = '[a-z0-9_-]{1,40}';

	/**
	 * Tag di blocco: un valore che li contiene non va dentro un `<p>`.
	 */
	private const BLOCK_TAGS = '#<(?:table|ul|ol|div|p|h[1-6]|blockquote|pre|figure|hr)\b#i';

	/**
	 * Suffisso interno di un blocco usato dentro una frase (il nome di un blocco non può contenere `|`).
	 */
	private const INLINE = '|inline';

	/**
	 * Corpo della notifica, già con i valori della risposta.
	 *
	 * @param array<string, mixed>                $notification Notifica normalizzata (`body`, `blocks`).
	 * @param string                              $subject      Oggetto già risolto (titolo del documento).
	 * @param array<string, array<string, mixed>> $context      Valori (`PlaceholderReplacer::build_context()`).
	 * @param string                              $reference    Numero di riferimento.
	 * @param array<string, string>               $addon        Segnaposto degli addon (`addon_replacements()`).
	 * @param callable                            $condition    `function ( array $block ): bool`, condizioni del blocco.
	 * @return array{html: string, text: string} Documento HTML e versione di solo testo.
	 */
	public static function render( array $notification, string $subject, array $context, string $reference, array $addon, callable $condition ): array {
		$replacer = new PlaceholderReplacer();
		$body     = (string) ( $notification['body'] ?? '' );
		$blocks   = array();

		foreach ( (array) ( $notification['blocks'] ?? array() ) as $block ) {
			if ( ! is_array( $block ) || ! isset( $block['name'] ) ) {
				continue;
			}

			$key = '{if:' . $block['name'] . '}';

			// Un blocco non citato nel corpo non si valuta nemmeno.
			if ( isset( $blocks[ $key ] ) || false === strpos( $body, $key ) ) {
				continue;
			}

			$content        = (bool) $condition( $block ) ? (string) ( $block['body'] ?? '' ) : (string) ( $block['else'] ?? '' );
			$html           = '' !== trim( $content ) ? self::fragment( $content, $context, $reference, $addon, $replacer, array() ) : '';
			$blocks[ $key ] = $html;
			$blocks[ '{if:' . $block['name'] . self::INLINE . '}' ] = self::unwrap_single_paragraph( $html );
		}

		$html = self::finish_media( self::fragment( $body, $context, $reference, $addon, $replacer, $blocks ) );
		// Sorgente leggibile (e righe sotto il limite SMTP): un a capo dopo ogni fine di blocco e ogni `<br>`.
		$html = (string) preg_replace( '#(</(?:p|li|h[1-6]|ul|ol|blockquote|div|table|tr|pre|figure)>|<br\s*/?>|<hr\b[^>]*>)#i', "$1\n", $html );

		return array(
			'html' => self::document( $html, $subject ),
			'text' => PlainText::from_html( $html ),
		);
	}

	/**
	 * Un frammento (corpo o blocco) reso: modello preparato, segnaposto sostituiti, a capo dei valori.
	 *
	 * @param string                              $template  Testo dell'amministratore.
	 * @param array<string, array<string, mixed>> $context   Valori.
	 * @param string                              $reference Riferimento.
	 * @param array<string, string>               $addon     Segnaposto degli addon.
	 * @param PlaceholderReplacer                 $replacer  Sostituzione.
	 * @param array<string, string>               $blocks    Blocchi resi (`{if:nome}` => HTML); vuoto dentro un blocco.
	 * @return string
	 */
	private static function fragment( string $template, array $context, string $reference, array $addon, PlaceholderReplacer $replacer, array $blocks ): string {
		$template = self::prepare( $template, $addon, $blocks );

		// Gli a capo dei valori diventano `<br>` e poi spariscono: un blocco reso, inserito nel corpo, non li riconverte.
		return str_replace( array( "\r", "\n" ), '', nl2br( $replacer->replace( $template, $context, $reference, true, array_merge( $addon, $blocks ) ), false ) );
	}

	/**
	 * Modello pronto per la sostituzione (§61.2, passi 1–3).
	 *
	 * @param string                $template Testo dell'amministratore.
	 * @param array<string, string> $addon    Segnaposto degli addon.
	 * @param array<string, string> $blocks   Blocchi resi.
	 * @return string
	 */
	public static function prepare( string $template, array $addon = array(), array $blocks = array() ): string {
		$template = str_replace( array( "\r\n", "\r" ), "\n", $template );
		$template = self::captions( $template );
		$template = self::media_shortcodes( $template );
		$template = wpautop( $template );

		// A capo dentro `<pre>` come entità, tutti gli altri come spazio: in HTML non contano.
		$template = (string) preg_replace_callback(
			'#<pre\b[^>]*>.*?</pre\s*>#is',
			static function ( array $m ): string {
				return str_replace( "\n", '&#10;', $m[0] );
			},
			$template
		);
		$template = trim( str_replace( "\n", ' ', $template ) );
		// Nessuno spazio attorno ai tag di blocco (non si vede, e un segnaposto da solo resta riconoscibile).
		$template = (string) preg_replace( '#\s*(</?(?:p|div|ul|ol|li|h[1-6]|blockquote|table|thead|tbody|tr|td|th|figure|figcaption|hr|pre)\b[^>]*>|<br\s*/?>)\s*#i', '$1', $template );

		// Segnaposto da soli in un paragrafo: blocchi e valori HTML di blocco degli addon escono dal `<p>`.
		$standalone = array_keys( $blocks );

		foreach ( $addon as $key => $value ) {
			if ( 1 === preg_match( self::BLOCK_TAGS, (string) $value ) ) {
				$standalone[] = (string) $key;
			}
		}

		foreach ( $standalone as $key ) {
			$template = (string) preg_replace( '#<p>\s*' . preg_quote( $key, '#' ) . '\s*</p>#', $key, $template );
		}

		// Un blocco rimasto dentro una frase usa la versione senza il `<p>` esterno; uno sconosciuto (o dentro un
		// blocco: nessun annidamento) diventa vuoto. Solo sul modello dell'amministratore, mai sui valori.
		return (string) preg_replace_callback(
			'#\{if:' . self::BLOCK_NAME_PATTERN . '\}#',
			static function ( array $m ) use ( $blocks ): string {
				return isset( $blocks[ $m[0] ] ) ? $m[0] : '';
			},
			self::inline_pass( $template, $blocks )
		);
	}

	/**
	 * Dà la forma "in una frase" a ogni `{if:nome}` noto che non sta da solo fra due tag di blocco.
	 *
	 * @param string                $template Modello (senza a capo).
	 * @param array<string, string> $blocks   Blocchi resi.
	 * @return string
	 */
	private static function inline_pass( string $template, array $blocks ): string {
		if ( array() === $blocks ) {
			return $template;
		}

		$edge  = '</?(?:p|div|ul|ol|li|h[1-6]|blockquote|table|tr|td|th|figure|hr|pre)\b[^>]*>';
		$parts = preg_split( '#(\{if:' . self::BLOCK_NAME_PATTERN . '\})#', $template, -1, PREG_SPLIT_DELIM_CAPTURE );

		if ( ! is_array( $parts ) ) {
			return $template;
		}

		$count = count( $parts );

		for ( $i = 1; $i < $count; $i += 2 ) {
			if ( ! isset( $blocks[ $parts[ $i ] ] ) ) {
				continue;
			}

			// Un pezzo vuoto è l'inizio o la fine del corpo, o un altro blocco accanto.
			$before = rtrim( (string) $parts[ $i - 1 ] );
			$after  = ltrim( (string) ( $parts[ $i + 1 ] ?? '' ) );
			$alone  = ( '' === $before || 1 === preg_match( '#' . $edge . '$#i', $before ) )
				&& ( '' === $after || 1 === preg_match( '#^' . $edge . '#i', $after ) );

			if ( ! $alone ) {
				$parts[ $i ] = substr( $parts[ $i ], 0, -1 ) . self::INLINE . '}';
			}
		}

		return implode( '', $parts );
	}

	/**
	 * Toglie il `<p>` esterno se il blocco è un solo paragrafo (blocco usato dentro una frase).
	 *
	 * @param string $html Blocco reso.
	 * @return string
	 */
	private static function unwrap_single_paragraph( string $html ): string {
		if ( 1 === preg_match( '#^\s*<p>(.*)</p>\s*$#s', $html, $m ) && false === stripos( $m[1], '<p' ) ) {
			return $m[1];
		}

		return $html;
	}

	/**
	 * Didascalie della Libreria (`[caption …]<img …> testo[/caption]`): immagine e paragrafo del testo, senza
	 * eseguire shortcode.
	 *
	 * @param string $template Testo dell'amministratore.
	 * @return string
	 */
	private static function captions( string $template ): string {
		return (string) preg_replace_callback(
			'#\[caption\b[^\]]*\](.*?)\[/caption\]#is',
			static function ( array $m ): string {
				if ( 1 === preg_match( '#^(\s*(?:<a\b[^>]*>\s*)?<img\b[^>]*>(?:\s*</a>)?)(.*)$#is', $m[1], $parts ) ) {
					$caption = trim( $parts[2] );

					return trim( $parts[1] ) . ( '' !== $caption ? "\n\n" . $caption : '' );
				}

				return $m[1];
			},
			$template
		);
	}

	/**
	 * Gallerie, playlist, audio e video della Libreria (shortcode che un'email non può eseguire): tolti, così il codice
	 * non arriva al lettore; di `[embed]indirizzo[/embed]` resta l'indirizzo. Il builder avvisa (NB-002).
	 *
	 * @param string $template Testo dell'amministratore.
	 * @return string
	 */
	private static function media_shortcodes( string $template ): string {
		return (string) preg_replace_callback(
			'#\[(gallery|playlist|audio|video|embed)\b[^\]]*\](?:(.*?)\[/\1\])?#is',
			static function ( array $m ): string {
				return 'embed' === strtolower( $m[1] ) ? trim( (string) ( $m[2] ?? '' ) ) : '';
			},
			$template
		);
	}

	/**
	 * Immagini e link (§61.2, passo 5): indirizzi relativi resi assoluti, immagini non `http(s)` tolte, larghezza
	 * massima delle immagini.
	 *
	 * @param string $html HTML ripulito.
	 * @return string
	 */
	public static function finish_media( string $html ): string {
		$html = (string) preg_replace_callback(
			'#<a\b[^>]*>#i',
			static function ( array $m ): string {
				return (string) preg_replace_callback(
					'#(\shref\s*=\s*")(/(?!/)[^"]*)"#i',
					static function ( array $a ): string {
						return $a[1] . self::absolute( $a[2] ) . '"';
					},
					$m[0]
				);
			},
			$html
		);

		return (string) preg_replace_callback(
			'#<img\b[^>]*>#i',
			static function ( array $m ): string {
				$tag = $m[0];

				if ( 1 !== preg_match( '#\ssrc\s*=\s*"([^"]*)"#i', $tag, $src ) ) {
					return '';
				}

				$url = trim( html_entity_decode( $src[1], ENT_QUOTES, 'UTF-8' ) );

				if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
					$url = self::absolute( $url );
				}

				if ( 1 !== preg_match( '#^https?://#i', $url ) ) {
					return '';
				}

				$tag = str_replace( $src[0], ' src="' . esc_url( $url ) . '"', $tag );

				if ( 1 === preg_match( '#\sstyle\s*=\s*"([^"]*)"#i', $tag, $style ) ) {
					return str_replace( $style[0], ' style="max-width:100%;height:auto;' . $style[1] . '"', $tag );
				}

				return (string) preg_replace( '#^<img\b#i', '<img style="max-width:100%;height:auto"', $tag );
			},
			$html
		);
	}

	/**
	 * Indirizzo assoluto di un percorso del sito (`/wp-content/…`): schema, host e porta dell'indirizzo del sito.
	 *
	 * @param string $path Percorso che inizia con `/`.
	 * @return string
	 */
	private static function absolute( string $path ): string {
		$home = wp_parse_url( home_url() );

		if ( ! is_array( $home ) || empty( $home['host'] ) ) {
			return $path;
		}

		$origin = ( $home['scheme'] ?? 'https' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );

		return $origin . $path;
	}

	/**
	 * Documento HTML minimo attorno al corpo (NB-006): nessuno stile.
	 *
	 * @param string $html    Corpo.
	 * @param string $subject Oggetto (titolo).
	 * @return string
	 */
	public static function document( string $html, string $subject ): string {
		// ML-006 (M4) — lingua della notifica (`Locale::run_in()`), altrimenti quella del sito.
		$composing = \LogicooForm\I18n\Locale::composing();
		$lang      = '' !== $composing ? str_replace( '_', '-', $composing ) : (string) get_bloginfo( 'language' );

		return '<!DOCTYPE html>' . "\n"
			. '<html lang="' . esc_attr( $lang ) . '" dir="' . ( is_rtl() ? 'rtl' : 'ltr' ) . '">' . "\n"
			. '<head>' . "\n"
			. '<meta charset="UTF-8">' . "\n"
			. '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
			. '<title>' . esc_html( $subject ) . '</title>' . "\n"
			. '</head>' . "\n"
			. '<body>' . "\n" . $html . "\n" . '</body>' . "\n"
			. '</html>' . "\n";
	}
}
