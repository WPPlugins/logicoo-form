<?php
/**
 * Testi nella pagina per i traduttori dell'HTML.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ML-007 (docs/ARCHITECTURE.md §62.6). GTranslate, TranslatePress, Weglot traducono il testo del documento, non il
 * contenuto di un `<template>` né le stringhe passate al JavaScript. Qui si scrivono, nascosti e con la regola di VE
 * (§60.1: un blocco per frase, nessuna parte variabile):
 *
 * - **testi della riga modello** di un gruppo ripetibile, nell'ordine in cui `repeater.js` li ritrova nella copia
 *   (`row_texts()`): nodi di testo non vuoti e attributi `placeholder`, `aria-label`, `title`, `alt`, in ordine di
 *   documento; il JavaScript li sostituisce nella riga clonata solo se il numero coincide;
 * - **titoli delle righe** per ogni posizione, quando il titolo ha soltanto il segnaposto `{n}` (`row_titles()`);
 * - **testi dell'interfaccia del JavaScript** senza parti variabili, una volta per pagina (`ui_texts()`); il JavaScript
 *   li legge al momento dell'uso, così vale anche la traduzione fatta dopo il caricamento;
 * - **frasi già composte** (M3c) per ciò che uno screen reader legge subito o che finisce in un attributo, dove un
 *   traduttore nel browser arriva tardi o non arriva: annunci dei gruppi per posizione (`row_notices()`), avanzamento
 *   "Page X of Y" (`form_texts()`). Il testo visibile scritto dal
 *   JavaScript non ne ha bisogno: GTranslate lo ritraduce da solo (prova del 2026-11-29).
 *
 * Sempre presenti (scelta dell'utente del 2026-11-29): un traduttore nel browser non si può rilevare. Nascosti a tutti
 * da `base.css`; nulla cambia per chi guarda il form.
 */
final class PageTexts {

	/**
	 * Attributi con testo, nell'ordine della visita (lo stesso di `repeater.js`).
	 */
	public const ATTRIBUTES = array( 'placeholder', 'aria-label', 'title', 'alt' );

	/**
	 * Pagine al massimo per le varianti dell'avanzamento (20 pagine = 210 frasi); oltre resta la frase del server.
	 */
	public const MAX_PROGRESS_PAGES = 20;

	/**
	 * Il catalogo dei testi dell'interfaccia è già nella pagina.
	 *
	 * @var bool
	 */
	private static $ui_printed = false;

	/**
	 * Testi della riga modello di un gruppo.
	 *
	 * @param string $group_id Id del gruppo.
	 * @param string $row_html HTML della riga modello (contenuto del `<template>`).
	 * @return string
	 */
	public static function row_texts( string $group_id, string $row_html ): string {
		$texts = self::texts_of( $row_html );

		if ( array() === $texts ) {
			return '';
		}

		return sprintf(
			'<div class="logicoo-form-page-texts" hidden data-lf-row-texts="%1$s" data-lf-count="%2$d">%3$s</div>',
			esc_attr( $group_id ),
			count( $texts ),
			implode(
				'',
				array_map(
					static function ( string $text ): string {
						return '<p>' . esc_html( $text ) . '</p>';
					},
					$texts
				)
			)
		);
	}

	/**
	 * Titolo di ogni posizione, solo se il titolo ha soltanto `{n}` come segnaposto.
	 *
	 * @param string $group_id Id del gruppo.
	 * @param string $title    Titolo con i segnaposto.
	 * @param int    $max      Righe al massimo.
	 * @return string
	 */
	public static function row_titles( string $group_id, string $title, int $max ): string {
		if ( $max < 1 || false === strpos( $title, '{n}' ) || 1 === preg_match( '/\{(?!n\})[^}]*\}/', $title ) ) {
			return '';
		}

		$html = '';

		for ( $position = 1; $position <= $max; $position++ ) {
			$html .= '<p>' . esc_html( trim( str_replace( '{n}', (string) $position, $title ) ) ) . '</p>';
		}

		return sprintf( '<div class="logicoo-form-page-texts" hidden data-lf-row-titles="%1$s">%2$s</div>', esc_attr( $group_id ), $html );
	}

	/**
	 * Annunci di un gruppo già composti per ogni posizione (M3c): un traduttore nel browser traduce il testo scritto
	 * nella regione live solo dopo che lo screen reader l'ha letto, quindi la frase deve essere già nella pagina.
	 * "Aggiunto" e "rimosso" solo con un titolo senza segnaposto dei campi (quello con i valori resta del server);
	 * "spostato" sempre, perché non contiene il titolo.
	 *
	 * @param string                $group_id Id del gruppo.
	 * @param string                $title    Titolo con i segnaposto.
	 * @param int                   $max      Righe al massimo.
	 * @param array<string, string> $strings  Testi per chiave (`Assets::ui_strings()`).
	 * @return string
	 */
	public static function row_notices( string $group_id, string $title, int $max, array $strings ): string {
		if ( $max < 1 ) {
			return '';
		}

		$titled = '' !== trim( $title ) && 1 !== preg_match( '/\{(?!n\})[^}]*\}/', $title );
		$html   = '';

		for ( $position = 1; $position <= $max; $position++ ) {
			$item = trim( str_replace( '{n}', (string) $position, $title ) );

			if ( $titled ) {
				$html .= self::variant( 'repeaterAdded', str_replace( '{item}', $item, (string) ( $strings['repeaterAdded'] ?? '' ) ), $position );
				$html .= self::variant( 'repeaterRemoved', str_replace( '{item}', $item, (string) ( $strings['repeaterRemoved'] ?? '' ) ), $position );
			}

			$html .= self::variant( 'repeaterMoved', str_replace( '{position}', (string) $position, (string) ( $strings['repeaterMoved'] ?? '' ) ), $position );
		}

		return '' === $html ? '' : sprintf( '<div class="logicoo-form-page-texts" hidden data-lf-row-notices="%1$s">%2$s</div>', esc_attr( $group_id ), $html );
	}

	/**
	 * `aria-valuetext` dell'avanzamento "Page X of Y" (M3c): un attributo, che nessun traduttore nel browser traduce; una
	 * frase per ogni coppia possibile fino a `MAX_PROGRESS_PAGES` pagine, solo con l'avanzamento a passi. Il messaggio di
	 * successo invece non sta mai nella pagina prima dell'invio (può contenere ciò che spetta solo a chi ha inviato):
	 * `form-core.js` aspetta la traduzione prima di dargli il fuoco (`LFF.whenTranslated()`).
	 *
	 * @param int                   $pages         Pagine del form.
	 * @param string                $progress_type `steps` o `percent`.
	 * @param array<string, string> $strings       Testi per chiave (`Assets::ui_strings()`).
	 * @return string
	 */
	public static function form_texts( int $pages, string $progress_type, array $strings ): string {
		$html     = '';
		$template = (string) ( $strings['progressText'] ?? '' );

		if ( 'steps' === $progress_type && $pages > 1 && $pages <= self::MAX_PROGRESS_PAGES && '' !== $template ) {
			for ( $total = 1; $total <= $pages; $total++ ) {
				for ( $current = 1; $current <= $total; $current++ ) {
					$text  = str_replace( array( '{current}', '{total}' ), array( (string) $current, (string) $total ), $template );
					$html .= self::variant( 'progressText', $text, $current, $total );
				}
			}
		}

		return '' === $html ? '' : '<div class="logicoo-form-page-texts" hidden data-lf-form-texts>' . $html . '</div>';
	}

	/**
	 * Una variante: frase completa per un numero (e un totale).
	 *
	 * @param string   $key   Chiave del testo.
	 * @param string   $text  Frase.
	 * @param int      $n     Numero.
	 * @param int|null $of    Totale.
	 * @return string
	 */
	private static function variant( string $key, string $text, int $n, ?int $of = null ): string {
		if ( '' === trim( $text ) ) {
			return '';
		}

		return sprintf(
			'<p data-lf-variant="%1$s" data-lf-n="%2$d"%3$s>%4$s</p>',
			esc_attr( $key ),
			$n,
			null === $of ? '' : sprintf( ' data-lf-of="%d"', $of ),
			esc_html( $text )
		);
	}

	/**
	 * Testi dell'interfaccia del JavaScript senza parti variabili, una volta per pagina.
	 *
	 * @param array<string, string> $strings Testi per chiave (`Assets::i18n_strings()`).
	 * @return string
	 */
	public static function ui_texts( array $strings ): string {
		if ( self::$ui_printed ) {
			return '';
		}

		self::$ui_printed = true;
		$html             = '';

		foreach ( $strings as $key => $text ) {
			if ( ! is_string( $text ) || '' === trim( $text ) || 1 === preg_match( '/[{%]/', $text ) ) {
				continue;
			}

			$html .= sprintf( '<p data-lf-ui="%1$s">%2$s</p>', esc_attr( (string) $key ), esc_html( $text ) );
		}

		return '' === $html ? '' : '<div class="logicoo-form-page-texts" hidden data-lf-ui-texts>' . $html . '</div>';
	}

	/**
	 * Solo per i test.
	 *
	 * @internal
	 * @return void
	 */
	public static function reset(): void {
		self::$ui_printed = false;
	}

	/**
	 * Testi di un frammento HTML nell'ordine della visita.
	 *
	 * @param string $html Frammento.
	 * @return string[]
	 */
	public static function texts_of( string $html ): array {
		if ( '' === trim( $html ) || ! class_exists( '\DOMDocument' ) ) {
			return array();
		}

		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $document->loadHTML( '<?xml encoding="utf-8" ?><div id="lf-root">' . $html . '</div>', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$root = $loaded ? $document->getElementById( 'lf-root' ) : null;

		if ( null === $root ) {
			return array();
		}

		$texts = array();
		self::walk( $root, $texts );

		return $texts;
	}

	/**
	 * Visita in ordine di documento.
	 *
	 * @param \DOMNode $node  Nodo.
	 * @param string[] $texts Testi raccolti.
	 * @return void
	 */
	private static function walk( \DOMNode $node, array &$texts ): void {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- proprietà di DOMNode.
		foreach ( $node->childNodes as $child ) {
			if ( XML_TEXT_NODE === $child->nodeType ) {
				$text = trim( (string) $child->nodeValue );

				if ( '' !== $text ) {
					$texts[] = $text;
				}

				continue;
			}

			if ( ! $child instanceof \DOMElement || in_array( strtolower( $child->tagName ), array( 'script', 'style', 'template' ), true ) ) {
				continue;
			}

			foreach ( self::ATTRIBUTES as $attribute ) {
				$value = trim( $child->getAttribute( $attribute ) );

				if ( '' !== $value ) {
					$texts[] = $value;
				}
			}

			self::walk( $child, $texts );
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}
}
