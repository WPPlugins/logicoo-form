/**
 * Formulario frontend — testi d'errore dal catalogo nella pagina (traccia VE, docs/ARCHITECTURE.md §60).
 *
 * Il JavaScript non contiene testi d'errore: il server scrive in ogni colonna di campo un catalogo nascosto
 * (`Frontend\ErrorTexts`, `.logicoo-form-error-texts`, un `<p data-lf-error="codice">` per messaggio) con gli
 * stessi testi della validazione del server. Qui si sceglie il codice giusto per un controllo non valido e se ne copia
 * il testo, che uno strumento di traduzione della pagina (nel browser o sul server) ha già tradotto. I figli di un
 * gruppo ripetibile usano il catalogo del gruppo per il loro sotto-campo (`data-lf-error-texts="{id}"`), perché la
 * riga modello è un `<template>` che i traduttori non vedono.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	/**
	 * Codici candidati per ogni stato di `ValidityState`, nell'ordine: vale il primo presente nel catalogo del campo
	 * (un campo ha solo i codici delle sue regole). `valueMissing` è gestito a parte (sotto-campi a due colonne).
	 */
	var CANDIDATES = {
		typeMismatch: [ 'email', 'url' ],
		patternMismatch: [ 'pattern', 'email', 'url', 'tel_digits', 'date_format', 'time' ],
		tooShort: [ 'too_short' ],
		tooLong: [ 'too_long' ],
		rangeUnderflow: [ 'range', 'rating_range', 'date_limit' ],
		rangeOverflow: [ 'range', 'rating_range', 'date_limit' ],
		stepMismatch: [ 'step', 'minutes' ],
		badInput: [ 'number', 'date_format', 'time' ]
	};

	var ROW_SUFFIX = /__r(?:\d+|x)$/;

	/**
	 * @param {HTMLElement} col   Colonna `[data-logicoo-form-field]`.
	 * @param {string}      owner Valore di `data-lf-error-texts` cercato.
	 * @return {HTMLElement|null}
	 */
	function directCatalogue( col, owner ) {
		for ( var i = 0; i < col.children.length; i++ ) {
			var child = col.children[ i ];

			if ( child.hasAttribute( 'data-lf-error-texts' ) && owner === child.getAttribute( 'data-lf-error-texts' ) ) {
				return child;
			}
		}

		return null;
	}

	/**
	 * Catalogo del campo a cui appartiene un elemento: quello della sua colonna o, per un figlio di una riga, quello
	 * del gruppo per il sotto-campo.
	 *
	 * @param {Element} el Controllo o colonna.
	 * @return {HTMLElement|null}
	 */
	function catalogueFor( el ) {
		var col = el && el.closest ? el.closest( '[data-logicoo-form-field]' ) : null;

		if ( ! col ) {
			return null;
		}

		var key = String( col.getAttribute( 'data-logicoo-form-field' ) || '' );

		if ( ROW_SUFFIX.test( key ) ) {
			var groupCol = col.parentElement ? col.parentElement.closest( '[data-logicoo-form-field]' ) : null;

			return groupCol ? directCatalogue( groupCol, key.replace( ROW_SUFFIX, '' ) ) : null;
		}

		return directCatalogue( col, '' );
	}

	/**
	 * @param {HTMLElement|null} catalogue Catalogo.
	 * @param {string}           code      Codice.
	 * @return {string} Testo, `''` se il codice non c'è.
	 */
	function lookup( catalogue, code ) {
		if ( ! catalogue || ! code ) {
			return '';
		}

		for ( var i = 0; i < catalogue.children.length; i++ ) {
			if ( code === catalogue.children[ i ].getAttribute( 'data-lf-error' ) ) {
				return String( catalogue.children[ i ].textContent || '' ).replace( /\s+/g, ' ' ).trim();
			}
		}

		return '';
	}

	/**
	 * Testo di un codice per il campo dell'elemento (A2, dichiarato stabile in M4): `''` se il catalogo non ce l'ha.
	 *
	 * @param {Element} el   Controllo o colonna del campo.
	 * @param {string}  code Codice (`Fields\ClientErrorTextsInterface`).
	 * @return {string}
	 */
	function text( el, code ) {
		return lookup( catalogueFor( el ), String( code || '' ) );
	}

	/**
	 * Codice per lo stato di validità nativo di un controllo, `''` se è valido o se l'errore è un messaggio
	 * personalizzato (`customError`, già un testo del catalogo o di un addon).
	 *
	 * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} control Controllo.
	 * @return {string}
	 */
	function codeOf( control ) {
		var validity = control && control.validity;

		if ( ! validity || validity.valid || validity.customError ) {
			return '';
		}

		var catalogue = catalogueFor( control );

		if ( validity.valueMissing ) {
			var sub = 'required__' + String( control.name || '' ).replace( /^field_/, '' ).replace( ROW_SUFFIX, '' );

			return lookup( catalogue, sub ) ? sub : 'required';
		}

		for ( var state in CANDIDATES ) {
			if ( Object.prototype.hasOwnProperty.call( CANDIDATES, state ) && validity[ state ] ) {
				for ( var i = 0; i < CANDIDATES[ state ].length; i++ ) {
					if ( lookup( catalogue, CANDIDATES[ state ][ i ] ) ) {
						return CANDIDATES[ state ][ i ];
					}
				}

				return 'invalid';
			}
		}

		return 'invalid';
	}

	/**
	 * Messaggio da mostrare per un controllo non valido: il testo personalizzato impostato con `setCustomValidity()`
	 * (dal core sempre preso dal catalogo), altrimenti il testo del codice, altrimenti `invalid` del campo, altrimenti
	 * il testo generico del form. Mai il messaggio scritto dal browser.
	 *
	 * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} control Controllo.
	 * @param {string}                                                 [fallback] Testo se il campo non ha catalogo.
	 * @return {string}
	 */
	function messageFor( control, fallback ) {
		if ( control.validity && control.validity.customError ) {
			return String( control.validationMessage || '' ).trim() || text( control, 'invalid' ) || String( fallback || '' );
		}

		return text( control, codeOf( control ) ) || text( control, 'invalid' ) || String( fallback || '' );
	}

	LFF.ErrorTexts = {
		text: text,
		codeOf: codeOf,
		messageFor: messageFor,
		catalogueFor: catalogueFor
	};
} )( window.LogicooFormFrontend );
