<?php
/**
 * Descrizione di un campo: HTML ristretto.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Descrizione del campo con un HTML ristretto: link, grassetto, corsivo, a capo
 * (`docs/SPECIFICATION.md` §38, `docs/ARCHITECTURE.md` §38.1).
 *
 * API pubblica per gli addon (`docs/ecosystem/CONTRATTO-ADDON.md` §1.1): un tipo
 * di campo che non usa `AbstractField::render_wrapper()` stampa la descrizione con
 * `to_html()` e ottiene lo stesso risultato dei tipi del core.
 *
 * - `to_html()` è il confine di sicurezza e si usa a ogni stampa: le descrizioni
 *   salvate prima di questa versione non sono mai passate da `sanitize()`;
 * - `sanitize()` è la pulizia al salvataggio (`Form\StructureSanitizer`): toglie
 *   i tag non ammessi ma lascia `&`, `<` e `>` come sono stati scritti, perché il
 *   builder rimostra il testo salvato.
 */
final class FieldDescription {

	/**
	 * Protocolli ammessi nell'`href` di un link.
	 */
	public const PROTOCOLS = array( 'http', 'https', 'mailto', 'tel' );

	/**
	 * Tag e attributi ammessi (HD-001).
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		return array(
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'strong' => array(),
			'b'      => array(),
			'em'     => array(),
			'i'      => array(),
			'br'     => array(),
		);
	}

	/**
	 * HTML della descrizione, pronto da stampare dentro il `<p>` della descrizione.
	 *
	 * @param string $text Descrizione salvata.
	 * @return string
	 */
	public static function to_html( string $text ): string {
		if ( '' === trim( $text ) ) {
			return '';
		}

		$html = nl2br( force_balance_tags( self::filter( $text ) ) );
		$html = self::rebuild_links( $html );

		// Ultimo passaggio, dopo ogni trasformazione: solo i tag ammessi più l'avviso dei link in nuova scheda.
		$allowed         = self::allowed_html();
		$allowed['span'] = array( 'class' => true );

		return wp_kses( $html, $allowed, self::PROTOCOLS );
	}

	/**
	 * HD-004 — ogni `<a>` ricostruito dai valori letti con `wp_kses_hair()`, mai riscritto come testo.
	 *
	 * Gli attributi tra apici singoli lasciati da `wp_kses()` possono contenere `"`:
	 * una sostituzione sul testo del tag potrebbe far uscire un valore dalle virgolette.
	 * Qui il tag si rifà da capo (`href` con `esc_url()`, `target` con `esc_attr()`, `rel`
	 * fisso per `_blank`) e l'avviso per i lettori di schermo va prima del `</a>` che
	 * chiude un link in nuova scheda (tag già bilanciati da `force_balance_tags()`).
	 * Un tag non contiene `>`: `wp_kses_split()` lo chiude al primo.
	 *
	 * @param string $html HTML già filtrato.
	 * @return string
	 */
	private static function rebuild_links( string $html ): string {
		$parts = preg_split( '#(<a\b[^>]*>|</a\s*>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE );

		if ( ! is_array( $parts ) ) {
			return '';
		}

		$open = array();
		$out  = '';

		foreach ( $parts as $part ) {
			if ( preg_match( '#^</a#i', $part ) ) {
				$out .= array_pop( $open ) ? '<span class="logicoo-form-visually-hidden"> ' . esc_html__( '(opens in a new tab)', 'logicoo-form' ) . '</span></a>' : '</a>';
				continue;
			}

			if ( ! preg_match( '#^<a\b([^>]*)>$#i', $part, $matches ) ) {
				$out .= $part;
				continue;
			}

			$attributes = wp_kses_hair( rtrim( $matches[1], '/ ' ), self::PROTOCOLS );
			$href       = isset( $attributes['href'] ) ? esc_url( wp_specialchars_decode( $attributes['href']['value'], ENT_QUOTES ), self::PROTOCOLS ) : '';
			$target     = isset( $attributes['target'] ) ? trim( wp_specialchars_decode( $attributes['target']['value'], ENT_QUOTES ) ) : '';
			// Solo `_blank`: un nome di finestra (`target="x"`) aprirebbe anch'esso una finestra nuova, ma con
			// `window.opener` e senza avviso; `_self`/`_parent`/`_top` non servono in una descrizione.
			$blank = '_blank' === strtolower( $target );

			$tag = '<a';
			if ( '' !== $href ) {
				$tag .= ' href="' . $href . '"';
			}
			if ( $blank ) {
				$tag .= ' target="_blank" rel="noopener noreferrer"';
			}

			$out   .= $tag . '>';
			$open[] = $blank;
		}

		return $out;
	}

	/**
	 * Descrizione da salvare: senza tag né attributi non ammessi, con il testo scritto intatto.
	 *
	 * @param string $text Descrizione ricevuta.
	 * @return string
	 */
	public static function sanitize( string $text ): string {
		// `wp_kses()` normalizza `&` in `&amp;` e il `<` protetto resta `&lt;`: si riportano come sono stati scritti.
		return str_replace( array( '&lt;', '&gt;', '&amp;' ), array( '<', '>', '&' ), self::filter( $text ) );
	}

	/**
	 * `wp_kses()` con la lista di HD-001, dopo aver protetto i `<` che non aprono un tag completo.
	 *
	 * Senza la protezione `wp_kses()` leggerebbe `<3 mele`, `a < b` o `x<y` come un
	 * tag malformato e toglierebbe il testo fino alla fine (HD-005). Un `<` è un tag
	 * solo se seguito da un nome (o `/` e un nome) e chiuso da `>` prima di un altro `<`.
	 *
	 * @param string $text Testo.
	 * @return string
	 */
	private static function filter( string $text ): string {
		$text = (string) preg_replace( '#<(?!/?[a-zA-Z][^<>]*>)#', '&lt;', $text );

		return wp_kses( $text, self::allowed_html(), self::PROTOCOLS );
	}
}
