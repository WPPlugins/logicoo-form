/**
 * Costruttore di Formulario — barra di formattazione della descrizione del campo (HD-006, HD-010,
 * docs/ARCHITECTURE.md §38.3).
 *
 * Tre pulsanti (grassetto, corsivo, link) che racchiudono la selezione della `textarea[data-key="description"]`
 * nei tag ammessi dal server (`Fields\FieldDescription`). Il salvataggio passa dal `container.onchange` di
 * `fields.js`, come per il testo digitato (vedi `apply()`).
 *
 * Il pannello si ridisegna a ogni `change` (`render.js`, P-14) e rimette fuoco e selezione sul controllo attivo.
 * Per questo:
 * - col mouse i pulsanti non prendono il fuoco (`mousedown` annullato): la selezione resta quella viva del campo;
 * - da tastiera il fuoco passa sul pulsante e il campo può essere ridisegnato: si usa l'ultima selezione ricordata
 *   all'uscita dal campo (`lastSelection`, per id del campo);
 * - la riga del link aperta è uno stato del modulo (`linkOpen`), così un ridisegno non la chiude sotto le mani.
 *
 * `wrap()`, `linkTag()` e `html()` sono funzioni pure, provate in Node.
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB ) {
	'use strict';

	var lastSelection = null;
	var linkOpen = null;

	/**
	 * @param {string} value  Testo del campo.
	 * @param {number} start  Inizio della selezione.
	 * @param {number} end    Fine della selezione.
	 * @param {string} before Tag di apertura.
	 * @param {string} after  Tag di chiusura.
	 * @return {{ value: string, start: number, end: number, text: string }} Testo nuovo, selezione sul testo racchiuso
	 *         (cursore fra i due tag se non c'era selezione) e testo inserito al posto della selezione.
	 */
	function wrap( value, start, end, before, after ) {
		value = String( value );
		start = Math.max( 0, Math.min( start, value.length ) );
		end = Math.max( start, Math.min( end, value.length ) );

		var selected = value.slice( start, end );
		var text = before + selected + after;

		return {
			value: value.slice( 0, start ) + text + value.slice( end ),
			start: start + before.length,
			end: start + before.length + selected.length,
			text: text
		};
	}

	/**
	 * @param {string} url Indirizzo scritto da chi modifica il form.
	 * @return {string} Tag di apertura del link (il server filtra comunque protocolli e attributi).
	 */
	function linkTag( url ) {
		return '<a href="' + LFB.escapeAttr( String( url ).trim() ) + '">';
	}

	/**
	 * Barra, riga del link e campo della descrizione con l'aiuto sotto.
	 *
	 * @param {Object} i18n  Stringhe del builder.
	 * @param {Object} field Campo selezionato.
	 * @return {string} HTML.
	 */
	function html( i18n, field ) {
		var esc = LFB.escapeHtml;
		var escAttr = LFB.escapeAttr;
		var base = 'logicoo-form-desc-' + String( field.id );
		var open = linkOpen === field.id;

		function button( format, text, extra ) {
			return '<button type="button" class="button" data-role="desc-format" data-format="' + format + '"' + ( extra || '' ) + '>' +
				'<span class="logicoo-form-icon" aria-hidden="true"></span><span class="screen-reader-text">' + esc( text ) + '</span></button>';
		}

		return '<div class="logicoo-form-settings-field"><label for="' + escAttr( base ) + '">' + esc( i18n.description ) + '</label>' +
			'<div class="logicoo-form-desc-toolbar" role="group" aria-label="' + escAttr( i18n.descFormatting ) + '">' +
				button( 'bold', i18n.descBold ) +
				button( 'italic', i18n.descItalic ) +
				button( 'link', i18n.descLink, ' aria-expanded="' + ( open ? 'true' : 'false' ) + '" aria-controls="' + escAttr( base + '-link' ) + '"' ) +
			'</div>' +
			'<div class="logicoo-form-desc-link" id="' + escAttr( base + '-link' ) + '"' + ( open ? '' : ' hidden' ) + '>' +
				'<label for="' + escAttr( base + '-url' ) + '">' + esc( i18n.descLinkUrl ) + '</label>' +
				'<input type="url" id="' + escAttr( base + '-url' ) + '" data-role="desc-link-url" placeholder="https://">' +
				'<button type="button" class="button" data-role="desc-link-insert">' + esc( i18n.descLinkInsert ) + '</button>' +
				'<button type="button" class="button-link" data-role="desc-link-cancel">' + esc( i18n.cancel ) + '</button>' +
			'</div>' +
			'<textarea id="' + escAttr( base ) + '" data-key="description" rows="2" aria-describedby="' + escAttr( base + '-hint' ) + '">' + esc( field.description || '' ) + '</textarea>' +
			'<p class="description" id="' + escAttr( base + '-hint' ) + '">' + esc( i18n.descFormatHint ) + '</p></div>';
	}

	/**
	 * @param {HTMLTextAreaElement} textarea Campo della descrizione.
	 * @param {string}              fieldId  Id del campo.
	 * @return {{ start: number, end: number }} Selezione viva se il campo ha il fuoco, altrimenti l'ultima ricordata.
	 */
	function selectionOf( textarea, fieldId ) {
		if ( textarea.ownerDocument.activeElement === textarea ) {
			return { start: textarea.selectionStart, end: textarea.selectionEnd };
		}

		if ( lastSelection && lastSelection.fieldId === fieldId && lastSelection.value === textarea.value ) {
			return { start: lastSelection.start, end: lastSelection.end };
		}

		return { start: textarea.value.length, end: textarea.value.length };
	}

	/**
	 * Applica il risultato di `wrap()` al campo, come se l'avesse digitato chi scrive.
	 *
	 * Con `insertText` la modifica entra nella cronologia di Ctrl+Z e il browser segna il campo come modificato: il
	 * `change` vero arriva all'uscita dal campo, come per il testo digitato (salvataggio nello stato, avviso di
	 * modifiche non salvate). Un `change` lanciato subito ridisegnerebbe il pannello (perdendo Ctrl+Z) e ne
	 * seguirebbe comunque un secondo. Se il browser non esegue `insertText` si scrive il valore, che non segna il
	 * campo: lì il `change` lo lancia la barra.
	 *
	 * @param {HTMLTextAreaElement} textarea Campo.
	 * @param {{ start: number, end: number }} range Selezione da sostituire.
	 * @param {Object} result Risultato di `wrap()`.
	 */
	function apply( textarea, range, result ) {
		var doc = textarea.ownerDocument;
		var inserted = false;

		textarea.focus();
		textarea.setSelectionRange( range.start, range.end );

		try {
			inserted = doc.execCommand( 'insertText', false, result.text );
		} catch ( error ) {
			inserted = false;
		}

		var written = ! inserted || textarea.value !== result.value;

		if ( written ) {
			textarea.value = result.value;
		}

		textarea.setSelectionRange( result.start, result.end );

		if ( written ) {
			textarea.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	/**
	 * Collega barra e riga del link del pannello appena disegnato (elementi nuovi a ogni ridisegno: nessun
	 * ascoltatore si accumula).
	 *
	 * @param {HTMLElement} container Pannello Proprietà.
	 * @param {Object}      field     Campo selezionato.
	 */
	function wire( container, field ) {
		var textarea = container.querySelector( 'textarea[data-key="description"]' );
		var toolbar = container.querySelector( '.logicoo-form-desc-toolbar' );
		var row = container.querySelector( '.logicoo-form-desc-link' );

		if ( ! textarea || ! toolbar || ! row ) {
			return;
		}

		var urlInput = row.querySelector( '[data-role="desc-link-url"]' );
		var linkButton = toolbar.querySelector( '[data-format="link"]' );

		function remember() {
			lastSelection = { fieldId: field.id, value: textarea.value, start: textarea.selectionStart, end: textarea.selectionEnd };
		}

		function closeLink( restore ) {
			linkOpen = null;
			row.hidden = true;
			linkButton.setAttribute( 'aria-expanded', 'false' );

			if ( restore && lastSelection && lastSelection.fieldId === field.id ) {
				textarea.focus();
				textarea.setSelectionRange( lastSelection.start, lastSelection.end );
			}
		}

		function insertLink() {
			var url = urlInput.value.trim();

			if ( '' === url ) {
				urlInput.focus();
				return;
			}

			var range = selectionOf( textarea, field.id );
			closeLink( false );
			apply( textarea, range, wrap( textarea.value, range.start, range.end, linkTag( url ), '</a>' ) );
		}

		textarea.addEventListener( 'blur', remember );

		toolbar.addEventListener( 'mousedown', function ( event ) {
			if ( event.target.closest( 'button' ) ) {
				event.preventDefault();
			}
		} );

		toolbar.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-role="desc-format"]' );

			if ( ! button ) {
				return;
			}

			var format = button.getAttribute( 'data-format' );
			var range = selectionOf( textarea, field.id );

			if ( 'link' === format ) {
				lastSelection = { fieldId: field.id, value: textarea.value, start: range.start, end: range.end };
				linkOpen = field.id;
				row.hidden = false;
				button.setAttribute( 'aria-expanded', 'true' );
				urlInput.focus();
				return;
			}

			var tag = 'bold' === format ? 'strong' : 'em';
			apply( textarea, range, wrap( textarea.value, range.start, range.end, '<' + tag + '>', '</' + tag + '>' ) );
		} );

		row.addEventListener( 'click', function ( event ) {
			if ( event.target.closest( '[data-role="desc-link-insert"]' ) ) {
				insertLink();
			} else if ( event.target.closest( '[data-role="desc-link-cancel"]' ) ) {
				closeLink( true );
			}
		} );

		// Invio non deve inviare il modulo di modifica del post; Esc chiude senza cambiare nulla.
		urlInput.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				insertLink();
			} else if ( 'Escape' === event.key ) {
				event.preventDefault();
				closeLink( true );
			}
		} );
	}

	LFB.DescriptionToolbar = {
		wrap: wrap,
		linkTag: linkTag,
		html: html,
		wire: wire
	};
}( window.LogicooFormBuilder ) );
