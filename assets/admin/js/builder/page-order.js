/**
 * Costruttore di Formulario — riordino delle pagine (RO-001…RO-004, docs/ARCHITECTURE.md §37).
 *
 * Solo funzioni pure, senza DOM: posizioni delle pagine dopo uno spostamento o un'eliminazione (lo stato
 * "compressa" è salvato per indice e deve seguire la pagina) e controlli dell'intestazione. Le usa `render.js`; i test
 * le caricano in Node.
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB ) {
	'use strict';

	/**
	 * @param {number} index Indice di una pagina prima dello spostamento.
	 * @param {number} from  Indice della pagina spostata.
	 * @param {number} to    Indice finale della pagina spostata.
	 * @return {number} Indice della stessa pagina dopo lo spostamento.
	 */
	function indexAfterMove( index, from, to ) {
		if ( index === from ) {
			return to;
		}

		if ( from < to && index > from && index <= to ) {
			return index - 1;
		}

		if ( from > to && index >= to && index < from ) {
			return index + 1;
		}

		return index;
	}

	/**
	 * @param {number} index   Indice di una pagina prima dell'eliminazione.
	 * @param {number} removed Indice della pagina eliminata.
	 * @return {number} Indice della stessa pagina dopo l'eliminazione, `-1` per quella eliminata.
	 */
	function indexAfterRemove( index, removed ) {
		if ( index === removed ) {
			return -1;
		}

		return index > removed ? index - 1 : index;
	}

	/**
	 * @param {number[]} indexes Indici (es. pagine compresse).
	 * @param {Function} mapFn   `( index ) => nuovo indice` o `-1`.
	 * @return {number[]} Indici rimappati, senza `-1`, valori non interi né doppioni, in ordine crescente.
	 */
	function remapIndexes( indexes, mapFn ) {
		var seen = {};
		var result = [];

		indexes.forEach( function ( index ) {
			if ( 'number' !== typeof index || index < 0 || index !== Math.floor( index ) ) {
				return;
			}

			var mapped = mapFn( index );

			if ( mapped >= 0 && ! seen[ mapped ] ) {
				seen[ mapped ] = true;
				result.push( mapped );
			}
		} );

		return result.sort( function ( a, b ) {
			return a - b;
		} );
	}

	/**
	 * Nome di una pagina nei nomi accessibili dei suoi controlli: "2" oppure "2 (Details)".
	 *
	 * @param {Object} i18n  Stringhe del builder.
	 * @param {number} index Indice della pagina.
	 * @param {string} title Titolo della pagina (anche vuoto).
	 * @return {string}
	 */
	function pageLabel( i18n, index, title ) {
		var number = String( index + 1 );
		var trimmed = String( title || '' ).trim();

		// Sostituzioni con una funzione: un titolo con `$&` o `$1` resterebbe altrimenti alterato da `replace()`.
		return '' !== trimmed ? i18n.pageLabelTitled.replace( '%1$d', number ).replace( '%2$s', function () {
			return trimmed;
		} ) : number;
	}

	/**
	 * Maniglia e pulsanti "su"/"giù" dell'intestazione (RO-001, RO-002), con gli stessi elementi della riga di un
	 * campo. Il pulsante che non serve (su della prima, giù dell'ultima) resta, con `aria-disabled="true"`, come nei
	 * pulsanti di spostamento dei blocchi dell'editor di WordPress: l'intestazione non cambia larghezza e il fuoco
	 * resta sul pulsante premuto anche quando la pagina diventa prima o ultima. Con una sola pagina nessun controllo.
	 *
	 * @param {Object} i18n  Stringhe del builder.
	 * @param {number} index Indice della pagina.
	 * @param {number} count Numero di pagine.
	 * @param {string} title Titolo della pagina (anche vuoto).
	 * @return {string} HTML.
	 */
	function controlsHtml( i18n, index, count, title ) {
		if ( count < 2 ) {
			return '';
		}

		var label = pageLabel( i18n, index, title );

		function button( action, text, unavailable ) {
			return '<button type="button" class="button" data-action="' + action + '"' + ( unavailable ? ' aria-disabled="true"' : '' ) + '><span class="logicoo-form-icon" aria-hidden="true"></span>' +
				'<span class="screen-reader-text">' + LFB.escapeHtml( text.replace( '%s', function () {
					return label;
				} ) ) + '</span></button>';
		}

		return '<span class="logicoo-form-page-move">' +
			'<span class="logicoo-form-page-drag-handle" data-action="page-drag-handle" aria-hidden="true"><span class="logicoo-form-icon" aria-hidden="true"></span></span>' +
			button( 'page-move-up', i18n.movePageUp, 0 === index ) +
			button( 'page-move-down', i18n.movePageDown, count - 1 === index ) +
			'</span>';
	}

	LFB.PageOrder = {
		indexAfterMove: indexAfterMove,
		indexAfterRemove: indexAfterRemove,
		remapIndexes: remapIndexes,
		pageLabel: pageLabel,
		controlsHtml: controlsHtml
	};
}( window.LogicooFormBuilder ) );
