<?php
/**
 * Versione di solo testo del corpo HTML di una notifica.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Email;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * NB-007 (docs/ARCHITECTURE.md §61.2, passo 7): converte il corpo HTML di una notifica, già ripulito da
 * `wp_kses_post()`, nel testo della parte `text/plain`. Espressioni regolari sul markup ripulito, senza dipendere
 * dall'estensione `dom`: link con l'indirizzo tra parentesi, elenchi con trattini o numeri, immagini con il testo
 * alternativo, citazioni con `> `, al massimo una riga vuota di fila. Interna al core.
 */
final class PlainText {

	/**
	 * Segno temporaneo di un a capo (non può comparire in un HTML ripulito).
	 */
	private const LINE = "\x1E";

	/**
	 * Segno temporaneo di una riga vuota (fine di un blocco).
	 */
	private const PARA = "\x1D";

	/**
	 * Testo dal corpo HTML.
	 *
	 * @param string $html Corpo HTML (frammento, senza documento).
	 * @return string
	 */
	public static function from_html( string $html ): string {
		$text = self::convert( str_replace( array( self::LINE, self::PARA ), '', $html ) );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return self::finish( $text );
	}

	/**
	 * Conversione senza decodificare le entità (così un `&lt;` del testo non diventa mai un tag da togliere).
	 *
	 * @param string $html Frammento HTML.
	 * @return string Testo con i segni `LINE`/`PARA`, entità ancora codificate.
	 */
	private static function convert( string $html ): string {
		$html = (string) preg_replace( '#<(script|style|head|title)\b[^>]*>.*?</\1\s*>#is', '', $html );
		$html = (string) preg_replace( '#<br\s*/?>#i', self::LINE, $html );
		$html = (string) preg_replace( '/[ \t\r\n]+/', ' ', $html );

		// Citazioni prima di tutto il resto: il contenuto si converte a parte e ogni riga riceve `> `.
		$html = (string) preg_replace_callback(
			'#<blockquote\b[^>]*>(.*?)</blockquote\s*>#is',
			static function ( array $m ): string {
				$inner = self::finish( self::convert( $m[1] ) );
				$lines = array_map(
					static function ( string $line ): string {
						return '' === $line ? '>' : '> ' . $line;
					},
					explode( "\n", $inner )
				);

				return self::PARA . implode( self::LINE, $lines ) . self::PARA;
			},
			$html
		);

		$html = (string) preg_replace_callback(
			'#<img\b[^>]*>#i',
			static function ( array $m ): string {
				$alt = self::attribute( $m[0], 'alt' );

				return '' !== trim( $alt ) ? '[' . trim( $alt ) . ']' : '';
			},
			$html
		);

		$html = (string) preg_replace_callback(
			'#<a\b([^>]*)>(.*?)</a\s*>#is',
			static function ( array $m ): string {
				$href = trim( self::attribute( '<a' . $m[1] . '>', 'href' ) );
				$text = wp_strip_all_tags( $m[2] );

				if ( '' === $href || 0 === strpos( $href, '#' ) ) {
					return $m[2];
				}

				$plain_href = preg_replace( '#^(mailto|tel):#i', '', $href );

				if ( '' === $text ) {
					return $href;
				}

				return $text === $href || $text === $plain_href ? $m[2] : $m[2] . ' (' . $href . ')';
			},
			$html
		);

		$html = (string) preg_replace_callback(
			'#<ol\b[^>]*>(.*?)</ol\s*>#is',
			static function ( array $m ): string {
				$number = 0;

				return self::PARA . (string) preg_replace_callback(
					'#<li\b[^>]*>#i',
					static function () use ( &$number ): string {
						++$number;

						return self::LINE . $number . '. ';
					},
					$m[1]
				) . self::PARA;
			},
			$html
		);

		$html = (string) preg_replace( '#<li\b[^>]*>#i', self::LINE . '- ', $html );
		$html = (string) preg_replace( '#<hr\b[^>]*>#i', self::PARA . '----' . self::PARA, $html );
		$html = (string) preg_replace( '#</?(p|h[1-6]|div|table|ul|ol|pre|figure|figcaption)\b[^>]*>#i', self::PARA, $html );
		$html = (string) preg_replace( '#</tr\s*>#i', self::LINE, $html );
		$html = (string) preg_replace( '#</t[dh]\s*>#i', ' ', $html );

		return wp_strip_all_tags( $html );
	}

	/**
	 * Righe finali: segni in a capo, spazi ai bordi delle righe tolti, al massimo una riga vuota di fila.
	 *
	 * @param string $text Testo con i segni.
	 * @return string
	 */
	private static function finish( string $text ): string {
		// Un elemento di elenco che inizia con un paragrafo (`<li><p>…`): il testo resta sulla riga del trattino o del numero.
		$text  = (string) preg_replace( '/(' . self::LINE . '(?:- |\d+\. ))[ ]*[' . self::PARA . self::LINE . ' ]+/', '$1', $text );
		$text  = str_replace( array( self::PARA, self::LINE ), array( "\n\n", "\n" ), $text );
		$lines = array_map( 'trim', explode( "\n", str_replace( "\r", '', $text ) ) );
		$text  = implode( "\n", $lines );

		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", $text ) );
	}

	/**
	 * Valore di un attributo fra virgolette doppie o semplici (markup ripulito da `wp_kses_post()`).
	 *
	 * @param string $tag  Tag di apertura.
	 * @param string $name Nome dell'attributo.
	 * @return string
	 */
	private static function attribute( string $tag, string $name ): string {
		if ( 1 === preg_match( '#\s' . preg_quote( $name, '#' ) . '\s*=\s*("([^"]*)"|\'([^\']*)\')#i', $tag, $m ) ) {
			return isset( $m[3] ) && '' !== $m[3] ? $m[3] : $m[2];
		}

		return '';
	}
}
