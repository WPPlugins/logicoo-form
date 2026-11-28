/**
 * Ridisegno di un pannello admin senza perdere fuoco, clic e testo digitato (P-18).
 *
 * I pannelli Notifiche e Limiti ridisegnano l'elenco per intero (`innerHTML`) a ogni modifica. Senza precauzioni:
 *
 * 1. un `change` scatta mentre il fuoco lascia il controllo (Tab, clic su un altro controllo): ridisegnare in quel
 *    momento distrugge anche il controllo di destinazione, il fuoco finisce su `<body>`, il clic perde il bersaglio
 *    e il testo digitato subito dopo va perso. Il ridisegno causato da un `change` aspetta quindi la fine dello
 *    spostamento del fuoco (e, con il pulsante del mouse premuto, il `click`);
 * 2. dopo il ridisegno il controllo che aveva il fuoco non esiste più: si ritrova il suo equivalente (stessi
 *    attributi identificativi, stessa scheda e riga, stesso ordine) e gli si restituisce il fuoco, con la selezione e
 *    il testo non ancora confermato.
 *
 * Stessa tecnica del builder (`builder/render.js`, P-14).
 *
 * @package LogicooForm
 */

( function ( window, document ) {
	'use strict';

	var FOCUSABLE_SELECTOR = 'input:not([type="hidden"]), select, textarea, button, [tabindex]:not([tabindex="-1"])';
	var OWN_ATTRS = [ 'id', 'data-role', 'data-key', 'data-action', 'name', 'type', 'value' ];
	var ROW_ATTRS = [ 'data-notification-id', 'data-block-key', 'data-limit-id', 'data-condition-index', 'data-index' ];

	function signature( el, region ) {
		var parts = [ el.tagName ];

		OWN_ATTRS.forEach( function ( attr ) {
			// `value` solo per radio e checkbox di uno stesso gruppo; negli altri controlli cambia mentre si scrive.
			if ( 'value' !== attr || 'radio' === el.type || 'checkbox' === el.type ) {
				parts.push( el.getAttribute( attr ) || '' );
			}
		} );

		for ( var node = el; node && node !== region; node = node.parentElement ) {
			ROW_ATTRS.forEach( function ( attr ) {
				if ( node.hasAttribute( attr ) ) {
					parts.push( attr + '=' + node.getAttribute( attr ) );
				}
			} );
		}

		return parts.join( '|' );
	}

	function focusables( region ) {
		return Array.prototype.filter.call( region.querySelectorAll( FOCUSABLE_SELECTOR ), function ( el ) {
			return ! el.disabled;
		} );
	}

	function isTextControl( el ) {
		return 'TEXTAREA' === el.tagName || ( 'INPUT' === el.tagName && -1 !== [ 'text', 'search', 'url', 'tel', 'email', 'password', 'number' ].indexOf( el.type ) );
	}

	/**
	 * @param {HTMLElement} region Contenitore del pannello (resta nel documento durante il ridisegno).
	 * @param {Function}    render Funzione che ridisegna il contenuto del pannello.
	 * @return {{ render: Function }} `render()` da chiamare al posto di quello originale.
	 */
	function create( region, render ) {
		var changeInProgress = false;
		var lastChangeTarget = null;
		var pointerDown = false;
		var pending = false;

		function capture() {
			var active = document.activeElement;

			if ( ! active || active === region || ! region.contains( active ) ) {
				return null;
			}

			var all = focusables( region );
			var sig = signature( active, region );
			var state = {
				signature: sig,
				ordinal: all.filter( function ( el ) {
					return signature( el, region ) === sig;
				} ).indexOf( active ),
				index: all.indexOf( active ),
				value: null,
				selection: null
			};

			// Quanto digitato in un controllo diverso da quello appena confermato non è ancora nello stato.
			if ( isTextControl( active ) && active !== lastChangeTarget ) {
				state.value = active.value;
			}

			try {
				if ( isTextControl( active ) && null !== active.selectionStart ) {
					state.selection = [ active.selectionStart, active.selectionEnd, active.selectionDirection ];
				}
			} catch ( error ) {
				// `type="number"` e `email` non espongono la selezione in tutti i browser.
			}

			return state;
		}

		function restore( state ) {
			if ( ! state ) {
				return;
			}

			var all = focusables( region );
			var matches = all.filter( function ( el ) {
				return signature( el, region ) === state.signature;
			} );
			var target = matches[ Math.min( Math.max( state.ordinal, 0 ), matches.length - 1 ) ];

			// Il controllo non esiste più (scheda o riga eliminata): il fuoco resta nello stesso punto del pannello.
			if ( ! target && all.length && state.index >= 0 ) {
				target = all[ Math.min( state.index, all.length - 1 ) ];
			}

			if ( ! target ) {
				return;
			}

			if ( null !== state.value && isTextControl( target ) && target.value !== state.value ) {
				target.value = state.value;
			}

			target.focus( { preventScroll: true } );

			if ( state.selection ) {
				try {
					target.setSelectionRange( state.selection[ 0 ], state.selection[ 1 ], state.selection[ 2 ] );
				} catch ( error ) {
					// Vedi `capture()`.
				}
			}
		}

		function renderNow() {
			pending = false;

			var state = capture();

			render();
			restore( state );
			lastChangeTarget = null;
		}

		function flush() {
			if ( ! pending ) {
				return;
			}

			// Pulsante del mouse ancora premuto: si attende il `click`, ma mai più di un secondo (menu di una `<select>`).
			if ( pointerDown ) {
				setTimeout( function () {
					pointerDown = false;
					flush();
				}, 1000 );
				return;
			}

			renderNow();
		}

		region.addEventListener( 'change', function ( event ) {
			changeInProgress = true;
			lastChangeTarget = event.target;
			setTimeout( function () {
				changeInProgress = false;
			}, 0 );
		}, true );

		document.addEventListener( 'pointerdown', function () {
			pointerDown = true;
		}, true );

		[ 'pointerup', 'pointercancel' ].forEach( function ( type ) {
			document.addEventListener( type, function () {
				pointerDown = false;

				// Dopo il `click` che segue questo `pointerup` nello stesso evento d'ingresso.
				setTimeout( flush, 0 );
			}, true );
		} );

		return {
			render: function () {
				if ( changeInProgress || pending ) {
					if ( ! pending ) {
						pending = true;
						setTimeout( flush, 0 );
					}
					return;
				}

				renderNow();
			}
		};
	}

	window.LogicooFormPreserveFocus = { create: create };
} )( window, document );
