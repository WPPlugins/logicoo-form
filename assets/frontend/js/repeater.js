/**
 * Formulario frontend — gruppi ripetibili: azioni sulle righe (RP-004, RP-007, RP-008; docs/ARCHITECTURE.md §31.4).
 *
 * Il server rende le righe iniziali e una riga modello (`<template data-lf-row-template>`, chiave `x`). Senza
 * JavaScript "Aggiungi" e "Rimuovi" sono pulsanti di invio gestiti dal server (RP-009); qui diventano pulsanti
 * normali e compaiono le altre azioni (Su, Giù, Duplica, Comprimi). Ogni riga nuova riceve una chiave mai usata
 * nella pagina: riordinare o rimuovere non rinomina gli input, quindi nessun valore si perde (RP-010). L'ordine
 * delle righe viaggia nel campo nascosto `lf_rows_{id}`.
 *
 * Eventi sul contenitore del form (RP-019): `logicoo-form:row-added`, `row-removed`, `row-moved`, `row-duplicated`,
 * con `detail: { group, key, row }`.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF, data ) {
	'use strict';

	var i18n = ( data && data.i18n ) || {};

	var FOCUSABLE = 'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), canvas[tabindex], button:not([hidden]):not([disabled])';

	/**
	 * @param {HTMLElement} groupEl Contenitore `[data-lf-repeater]`.
	 * @return {HTMLElement[]} Righe nell'ordine del DOM.
	 */
	function rowsOf( groupEl ) {
		var list = groupEl.querySelector( '[data-lf-repeater-rows]' );

		return list ? Array.prototype.filter.call( list.children, function ( el ) {
			return el.hasAttribute( 'data-lf-row' );
		} ) : [];
	}

	/**
	 * @param {HTMLElement} row Riga.
	 * @return {number}
	 */
	function keyOf( row ) {
		return Number( row.getAttribute( 'data-lf-row' ) );
	}

	/**
	 * @param {HTMLElement} el     Elemento a cui inviare l'evento.
	 * @param {string}      name   Nome dell'evento.
	 * @param {Object}      detail Dati dell'evento.
	 * @return {void}
	 */
	function emit( el, name, detail ) {
		if ( 'function' === typeof window.CustomEvent ) {
			el.dispatchEvent( new window.CustomEvent( name, { bubbles: true, detail: detail } ) );
		}
	}

	/**
	 * @param {*} value Valore di un campo (stringa, array, oggetto per le Due colonne).
	 * @return {string}
	 */
	function valueText( value ) {
		if ( Array.isArray( value ) ) {
			return value.join( ', ' );
		}

		if ( value && 'object' === typeof value ) {
			return Object.keys( value ).map( function ( name ) {
				return String( value[ name ] );
			} ).filter( function ( item ) {
				return '' !== item.trim();
			} ).join( ' ' );
		}

		return String( null === value || undefined === value ? '' : value ).trim();
	}

	/**
	 * Primo controllo visibile di una riga: nel corpo, oppure, se la riga è compressa o i suoi campi sono nascosti dalle
	 * condizioni, tra i pulsanti dell'intestazione, prima "Expand"/"Collapse" (dice anche che la riga è compressa).
	 *
	 * @param {HTMLElement} row Riga.
	 * @return {HTMLElement|null}
	 */
	function firstControl( row ) {
		var body    = row.querySelector( '[data-lf-row-body]' );
		var visible = function ( control ) {
			return ! control.closest( '[hidden]' );
		};
		var found   = body ? Array.prototype.filter.call( body.querySelectorAll( FOCUSABLE ), visible )[ 0 ] : null;
		var buttons = Array.prototype.filter.call( row.querySelectorAll( '[data-lf-row-action]' ), function ( button ) {
			return visible( button ) && ! button.disabled;
		} );
		var toggle  = buttons.filter( function ( button ) {
			return 'collapse' === button.getAttribute( 'data-lf-row-action' );
		} )[ 0 ];

		return found || toggle || buttons[ 0 ] || null;
	}

	/**
	 * Al massimo raggiunto il messaggio di aggiunta prosegue con il testo dell'avviso, che a video non è una regione
	 * live (RP-037).
	 *
	 * @param {string}           message  Messaggio di aggiunta.
	 * @param {number}           count    Righe presenti.
	 * @param {number}           max      Massimo del gruppo.
	 * @param {HTMLElement|null} statusEl Avviso `[data-lf-repeater-status]`.
	 * @return {string}
	 */
	function withLimitNotice( message, count, max, statusEl ) {
		var notice = statusEl ? String( statusEl.textContent || '' ).trim() : '';

		return count >= max && '' !== notice ? message + ' ' + notice : message;
	}

	/**
	 * @param {string} list Valore di un attributo a lista di id (`aria-describedby`).
	 * @param {string} id   Id da togliere.
	 * @return {string}
	 */
	function withoutToken( list, id ) {
		return String( list || '' ).split( /\s+/ ).filter( function ( token ) {
			return '' !== token && token !== id;
		} ).join( ' ' );
	}

	/**
	 * Sposta il focus su un controllo e fa leggere `message` come sua descrizione, nello stesso enunciato di nome ed
	 * etichetta (RP-034, RP-035; docs/ARCHITECTURE.md §32.6): un aggiornamento della regione live subito dopo un cambio di
	 * focus viene perso da NVDA. Al primo `blur` si toglie solo il proprio id, così gli id di aiuto ed errore restano.
	 *
	 * @param {HTMLElement} control Controllo che riceve il focus.
	 * @param {HTMLElement} holder  Elemento in cui mettere il testo (la riga).
	 * @param {string}      message Testo da leggere.
	 * @return {void}
	 */
	function focusWithMessage( control, holder, message, fromPage ) {
		var id   = ( holder.id || 'lf-row' ) + '-status';
		var note = holder.ownerDocument.getElementById( id );

		if ( note && note.parentNode ) {
			note.parentNode.removeChild( note );
		}

		note             = holder.ownerDocument.createElement( 'span' );
		note.id          = id;
		note.className   = 'logicoo-form-visually-hidden';
		note.textContent = message;

		if ( LFF.keepTranslated ) {
			LFF.keepTranslated( note, !! fromPage );
		}

		holder.appendChild( note );

		var before = withoutToken( control.getAttribute( 'aria-describedby' ), id );

		control.setAttribute( 'aria-describedby', ( before + ' ' + id ).trim() );

		control.addEventListener( 'blur', function () {
			var rest = withoutToken( control.getAttribute( 'aria-describedby' ), id );

			if ( '' === rest ) {
				control.removeAttribute( 'aria-describedby' );
			} else {
				control.setAttribute( 'aria-describedby', rest );
			}

			if ( note.parentNode ) {
				note.parentNode.removeChild( note );
			}
		}, { once: true } );

		control.focus();
	}

	/**
	 * Testi di una riga nell'ordine della visita di `Frontend\PageTexts::texts_of()`: nodi di testo non vuoti e
	 * attributi `placeholder`, `aria-label`, `title`, `alt`, in ordine di documento.
	 *
	 * @param {Node} root Riga.
	 * @return {Array<{el: Node, attribute: string}>}
	 */
	function textSlots( root ) {
		var slots      = [];
		var attributes = [ 'placeholder', 'aria-label', 'title', 'alt' ];

		( function walk( node ) {
			Array.prototype.forEach.call( node.childNodes, function ( child ) {
				if ( 3 === child.nodeType ) {
					if ( '' !== child.nodeValue.trim() ) {
						slots.push( { el: child, attribute: '' } );
					}

					return;
				}

				if ( 1 !== child.nodeType || -1 !== [ 'SCRIPT', 'STYLE', 'TEMPLATE' ].indexOf( child.tagName.toUpperCase() ) ) {
					return;
				}

				attributes.forEach( function ( name ) {
					var value = child.getAttribute( name );

					if ( null !== value && '' !== value.trim() ) {
						slots.push( { el: child, attribute: name } );
					}
				} );

				walk( child );
			} );
		} )( root );

		return slots;
	}

	/**
	 * Copia i testi del catalogo nella riga, solo se il numero coincide con quello dei testi della riga.
	 *
	 * @param {Node}             row     Riga clonata.
	 * @param {HTMLElement|null} catalog Catalogo `[data-lf-row-texts]`.
	 * @return {boolean} I testi sono stati copiati.
	 */
	function applyRowTexts( row, catalog ) {
		if ( ! catalog ) {
			return false;
		}

		var texts = Array.prototype.map.call( catalog.children, function ( el ) {
			return el.textContent.trim();
		} );
		var slots = textSlots( row );

		if ( slots.length !== texts.length || slots.length !== parseInt( catalog.getAttribute( 'data-lf-count' ), 10 ) ) {
			return false;
		}

		slots.forEach( function ( slot, index ) {
			var text = texts[ index ];

			if ( '' === text ) {
				return;
			}

			if ( slot.attribute ) {
				slot.el.setAttribute( slot.attribute, text );
			} else {
				var raw = slot.el.nodeValue;
				slot.el.nodeValue = raw.match( /^\s*/ )[ 0 ] + text + raw.match( /\s*$/ )[ 0 ];
			}
		} );

		return true;
	}

	/**
	 * Un gruppo del form.
	 *
	 * @param {Object}      controller Controller del form (`form-core.js`).
	 * @param {HTMLElement} groupEl    Contenitore `[data-lf-repeater]`.
	 * @constructor
	 */
	function Group( controller, groupEl ) {
		this.controller = controller;
		this.el         = groupEl;
		this.id         = groupEl.getAttribute( 'data-lf-repeater' );
		this.min        = parseInt( groupEl.getAttribute( 'data-min' ), 10 ) || 0;
		this.max        = parseInt( groupEl.getAttribute( 'data-max' ), 10 ) || 1;
		this.title      = groupEl.getAttribute( 'data-item-title' ) || '';
		this.input      = groupEl.querySelector( '[data-lf-rows]' );
		this.list       = groupEl.querySelector( '[data-lf-repeater-rows]' );
		this.template   = groupEl.querySelector( 'template[data-lf-row-template]' );
		this.addButton  = groupEl.querySelector( '[data-lf-repeater-add]' );
		this.status     = groupEl.querySelector( '[data-lf-repeater-status]' );
		this.live       = groupEl.querySelector( '[data-lf-repeater-live]' );
		this.children   = this.childConfigs();
		this.nextKey    = 0;

		rowsOf( groupEl ).forEach( function ( row ) {
			this.nextKey = Math.max( this.nextKey, keyOf( row ) + 1 );
			this.enhanceRow( row );
		}, this );

		if ( this.addButton ) {
			this.addButton.type = 'button';
			this.addButton.removeAttribute( 'name' );
		}

		groupEl.addEventListener( 'click', this.onClick.bind( this ) );
		groupEl.addEventListener( 'input', this.updateTitles.bind( this ) );
		groupEl.addEventListener( 'change', this.updateTitles.bind( this ) );

		// Un controllo non valido in una riga compressa: la riga si riapre, così il browser può mostrare il messaggio.
		groupEl.addEventListener( 'invalid', function ( event ) {
			var row = event.target.closest ? event.target.closest( '[data-lf-row]' ) : null;

			if ( row && row.classList.contains( 'logicoo-form-repeater-row--collapsed' ) ) {
				this.setCollapsed( row, false );
			}
		}.bind( this ), true );

		this.sync();
	}

	/**
	 * @return {Object[]} Configurazione dei figli (`FormRenderer::client_field_config()`).
	 */
	Group.prototype.childConfigs = function () {
		var id = this.id;
		var children = [];

		( this.controller.baseFieldConfigs || [] ).forEach( function ( field ) {
			if ( field.id === id && Array.isArray( field.children ) ) {
				children = field.children;
			}
		} );

		return children;
	};

	/**
	 * Pulsanti di una riga: azioni solo JavaScript visibili, Rimuovi da pulsante di invio a pulsante normale.
	 *
	 * @param {HTMLElement} row Riga.
	 * @return {void}
	 */
	Group.prototype.enhanceRow = function ( row ) {
		Array.prototype.forEach.call( row.querySelectorAll( '[data-lf-row-action]' ), function ( button ) {
			if ( 'remove' === button.getAttribute( 'data-lf-row-action' ) ) {
				button.type = 'button';
				button.removeAttribute( 'name' );
			} else {
				button.hidden = false;
			}
		} );
	};

	/**
	 * @param {MouseEvent} event Click nel gruppo.
	 * @return {void}
	 */
	Group.prototype.onClick = function ( event ) {
		var button = event.target.closest ? event.target.closest( 'button' ) : null;

		if ( ! button || ! this.el.contains( button ) ) {
			return;
		}

		if ( button === this.addButton ) {
			event.preventDefault();
			this.add( null, null );

			return;
		}

		var action = button.getAttribute( 'data-lf-row-action' );
		var row    = button.closest( '[data-lf-row]' );

		if ( ! action || ! row || row.parentNode !== this.list ) {
			return;
		}

		event.preventDefault();

		if ( 'remove' === action ) {
			this.remove( row );
		} else if ( 'duplicate' === action ) {
			this.add( row, row );
		} else if ( 'up' === action || 'down' === action ) {
			this.move( row, 'up' === action ? -1 : 1, action );
		} else if ( 'collapse' === action ) {
			this.setCollapsed( row, ! row.classList.contains( 'logicoo-form-repeater-row--collapsed' ) );
		}
	};

	/**
	 * Chiave per una riga nuova, mai usata in questa pagina finché ce ne sono (al massimo 999).
	 *
	 * @return {number}
	 */
	Group.prototype.newKey = function () {
		var used = rowsOf( this.el ).map( keyOf );

		if ( this.nextKey <= 999 ) {
			return this.nextKey++;
		}

		for ( var key = 0; key <= 999; key++ ) {
			if ( -1 === used.indexOf( key ) ) {
				return key;
			}
		}

		return -1;
	};

	/**
	 * Clona la riga modello con la chiave `key` negli attributi (`__rx` → `__r{key}`, `-row-x` → `-row-{key}`).
	 *
	 * @param {number} key Chiave della riga.
	 * @return {HTMLElement|null}
	 */
	Group.prototype.cloneTemplate = function ( key ) {
		if ( ! this.template || ! this.template.content ) {
			return null;
		}

		var fragment = this.template.content.cloneNode( true );
		var row      = fragment.querySelector( '[data-lf-row]' );
		var removeValue = this.id + ':x';

		if ( ! row ) {
			return null;
		}

		[ row ].concat( Array.prototype.slice.call( row.querySelectorAll( '*' ) ) ).forEach( function ( el ) {
			Array.prototype.slice.call( el.attributes ).forEach( function ( attr ) {
				var value = attr.value;
				var next  = value;

				if ( 'data-lf-row' === attr.name && 'x' === value ) {
					next = String( key );
				} else if ( 'value' === attr.name ) {
					next = removeValue === value ? this.id + ':' + key : value;
				} else {
					next = value.replace( /__rx(?![A-Za-z0-9])/g, '__r' + key ).replace( /-row-x(?![A-Za-z0-9])/g, '-row-' + key );
				}

				if ( next !== value ) {
					el.setAttribute( attr.name, next );
				}
			}, this );
		}, this );

		this.translateRow( row );

		return row;
	};

	/**
	 * ML-007 — la copia del `<template>` ha i testi della lingua del sito: un traduttore della pagina non vede il
	 * contenuto di un `<template>`. Il server scrive gli stessi testi, nello stesso ordine, in un catalogo nascosto nel
	 * documento (`[data-lf-row-texts]`, `Frontend\PageTexts`), che il traduttore traduce: qui si copiano nella riga,
	 * solo se il numero dei testi coincide (altrimenti la riga resta com'è).
	 *
	 * @param {HTMLElement} row Riga appena clonata.
	 * @return {void}
	 */
	Group.prototype.translateRow = function ( row ) {
		applyRowTexts( row, this.el.querySelector( '[data-lf-row-texts="' + this.id + '"]' ) );
	};

	/**
	 * Aggiunge una riga (in fondo, o dopo `after`), copiando i valori di `source` per Duplica (mai File e Firma).
	 *
	 * @param {HTMLElement|null} after  Riga dopo cui inserire, `null` per la fine.
	 * @param {HTMLElement|null} source Riga da copiare, `null` per una riga vuota.
	 * @return {HTMLElement|null}
	 */
	Group.prototype.add = function ( after, source ) {
		if ( rowsOf( this.el ).length >= this.max ) {
			return null;
		}

		var key = this.newKey();
		var row = key >= 0 ? this.cloneTemplate( key ) : null;

		if ( ! row ) {
			return null;
		}

		if ( after && after.nextSibling ) {
			this.list.insertBefore( row, after.nextSibling );
		} else {
			this.list.appendChild( row );
		}

		this.enhanceRow( row );
		this.sync();
		// Titoli prima del ridisegno del riepilogo, che li legge dal DOM (RP-038).
		this.updateTitles();
		this.controller.onRowsChanged( row );

		if ( source ) {
			this.copyValues( source, row );
		}

		this.updateTitles();

		var added       = this.notice( 'repeaterAdded', rowsOf( this.el ).indexOf( row ) + 1, function ( group ) {
			return ( i18n.repeaterAdded || '{item} added.' ).replace( '{item}', group.rowTitle( row ) );
		} );
		var message     = withLimitNotice(
			added.text,
			rowsOf( this.el ).length,
			this.max,
			this.status
		);
		var focusTarget = firstControl( row );

		if ( focusTarget ) {
			focusWithMessage( focusTarget, row, message, added.fromPage );
		} else {
			this.announce( message, added.fromPage );
		}

		emit( this.controller.root, source ? 'logicoo-form:row-duplicated' : 'logicoo-form:row-added', { group: this.id, key: key, row: row } );

		return row;
	};

	/**
	 * Duplica: copia i valori dei controlli con un nome, tranne File e Firma (RP-007).
	 *
	 * @param {HTMLElement} source Riga di partenza.
	 * @param {HTMLElement} target Riga nuova.
	 * @return {void}
	 */
	Group.prototype.copyValues = function ( source, target ) {
		var pattern   = new RegExp( '__r' + keyOf( source ) + '(?![0-9])' );
		var targetKey = '__r' + keyOf( target );
		var changed   = [];

		Array.prototype.forEach.call( source.querySelectorAll( '[name]' ), function ( control ) {
			if ( 'file' === control.type || 'BUTTON' === control.tagName || control.closest( '.logicoo-form-signature' ) ) {
				return;
			}

			var name = control.getAttribute( 'name' ).replace( pattern, targetKey );

			Array.prototype.forEach.call( target.querySelectorAll( '[name]' ), function ( other ) {
				if ( other.getAttribute( 'name' ) !== name ) {
					return;
				}

				if ( 'checkbox' === other.type || 'radio' === other.type ) {
					if ( other.value === control.value ) {
						other.checked = control.checked;
						changed.push( other );
					}
				} else if ( 'SELECT' === other.tagName && other.multiple ) {
					Array.prototype.forEach.call( other.options, function ( option, index ) {
						option.selected = !! ( control.options[ index ] && control.options[ index ].selected );
					} );
					changed.push( other );
				} else {
					other.value = control.value;
					changed.push( other );
				}
			} );
		} );

		changed.forEach( function ( control ) {
			control.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
		} );
	};

	/**
	 * Se una riga contiene dati inseriti dal visitatore (rimozione con conferma, RP-007).
	 *
	 * @param {HTMLElement} row Riga.
	 * @return {boolean}
	 */
	Group.prototype.hasData = function ( row ) {
		return Array.prototype.some.call( row.querySelectorAll( 'input, select, textarea' ), function ( control ) {
			if ( 'file' === control.type ) {
				return !! ( control.files && control.files.length );
			}

			if ( 'checkbox' === control.type || 'radio' === control.type ) {
				return control.checked !== control.defaultChecked;
			}

			if ( 'SELECT' === control.tagName ) {
				if ( control.multiple ) {
					return Array.prototype.some.call( control.options, function ( option ) {
						return option.selected !== option.defaultSelected;
					} );
				}

				// Senza un'opzione preselezionata il browser mostra la prima: è il valore iniziale.
				var initial = Array.prototype.filter.call( control.options, function ( option ) {
					return option.defaultSelected;
				} )[ 0 ] || control.options[ 0 ];

				return !! initial && control.value !== initial.value;
			}

			return '' !== control.value.trim() && control.value !== control.defaultValue;
		} );
	};

	/**
	 * @param {HTMLElement} row Riga da togliere.
	 * @return {void}
	 */
	Group.prototype.remove = function ( row ) {
		var rows = rowsOf( this.el );

		if ( rows.length <= this.min ) {
			return;
		}

		if ( this.hasData( row ) && ! window.confirm( i18n.repeaterConfirmRemove || 'Remove this item and the data entered in it?' ) ) {
			return;
		}

		var index = rows.indexOf( row );
		var title = this.rowTitle( row );
		var removed = this.notice( 'repeaterRemoved', index + 1, function () {
			return ( i18n.repeaterRemoved || '{item} removed.' ).replace( '{item}', title );
		} );
		var key   = keyOf( row );
		var next  = rows[ index + 1 ] || rows[ index - 1 ] || null;

		this.list.removeChild( row );
		this.sync();
		this.updateTitles();
		this.controller.onRowsChanged( null );

		var message     = removed.text;
		var focusTarget = next ? firstControl( next ) : null;

		if ( focusTarget ) {
			focusWithMessage( focusTarget, next, message, removed.fromPage );
		} else {
			if ( this.addButton && ! this.addButton.hidden ) {
				this.addButton.focus();
			}

			this.announce( message, removed.fromPage );
		}
		emit( this.controller.root, 'logicoo-form:row-removed', { group: this.id, key: key, row: row } );
	};

	/**
	 * @param {HTMLElement} row       Riga da spostare.
	 * @param {number}      direction -1 su, 1 giù.
	 * @param {string}      action    Azione premuta (`up`/`down`), per ridare il focus al pulsante.
	 * @return {void}
	 */
	Group.prototype.move = function ( row, direction, action ) {
		var rows  = rowsOf( this.el );
		var index = rows.indexOf( row );
		var other = rows[ index + direction ];

		if ( ! other ) {
			return;
		}

		if ( direction < 0 ) {
			this.list.insertBefore( row, other );
		} else {
			this.list.insertBefore( other, row );
		}

		this.sync();
		this.updateTitles();
		this.controller.onRowsChanged( null );

		var button = row.querySelector( '[data-lf-row-action="' + action + '"]' );

		if ( ! button || button.hidden ) {
			button = row.querySelector( '[data-lf-row-action="' + ( 'up' === action ? 'down' : 'up' ) + '"]' );
		}

		if ( button && ! button.hidden ) {
			button.focus();
		}

		var position = rowsOf( this.el ).indexOf( row ) + 1;
		var moved    = this.notice( 'repeaterMoved', position, function () {
			return ( i18n.repeaterMoved || 'Moved to position {position}.' ).replace( '{position}', String( position ) );
		} );

		this.announce( moved.text, moved.fromPage );
		emit( this.controller.root, 'logicoo-form:row-moved', { group: this.id, key: keyOf( row ), row: row } );
	};

	/**
	 * @param {HTMLElement} row       Riga.
	 * @param {boolean}     collapsed Se comprimerla.
	 * @return {void}
	 */
	Group.prototype.setCollapsed = function ( row, collapsed ) {
		var body   = row.querySelector( '[data-lf-row-body]' );
		var button = row.querySelector( '[data-lf-row-action="collapse"]' );

		row.classList.toggle( 'logicoo-form-repeater-row--collapsed', collapsed );

		if ( body ) {
			body.hidden = collapsed;
		}

		if ( button ) {
			button.setAttribute( 'aria-expanded', collapsed ? 'false' : 'true' );
			button.textContent = collapsed ? ( i18n.repeaterExpand || 'Expand' ) : ( i18n.repeaterCollapse || 'Collapse' );
		}
	};

	/**
	 * Campo nascosto con l'ordine, pulsanti al minimo/massimo, primo/ultimo, messaggio del massimo.
	 *
	 * @return {void}
	 */
	Group.prototype.sync = function () {
		var rows  = rowsOf( this.el );
		var count = rows.length;

		if ( this.input ) {
			this.input.value = rows.map( keyOf ).join( ',' );
		}

		rows.forEach( function ( row, index ) {
			var remove = row.querySelector( '[data-lf-row-action="remove"]' );
			var up     = row.querySelector( '[data-lf-row-action="up"]' );
			var down   = row.querySelector( '[data-lf-row-action="down"]' );
			var dup    = row.querySelector( '[data-lf-row-action="duplicate"]' );

			if ( remove ) {
				remove.hidden = count <= this.min;
			}

			if ( up ) {
				up.hidden = 0 === index;
			}

			if ( down ) {
				down.hidden = index === count - 1;
			}

			if ( dup ) {
				dup.disabled = count >= this.max;
			}
		}, this );

		if ( this.addButton ) {
			this.addButton.disabled = count >= this.max;
		}

		if ( this.status ) {
			this.status.hidden = count < this.max;
		}
	};

	/**
	 * Titolo di una riga (RP-007): `{n}` = posizione, `{id_figlio}` = valore del figlio nella riga.
	 *
	 * @param {HTMLElement} row Riga.
	 * @return {string}
	 */
	Group.prototype.rowTitle = function ( row ) {
		var position = rowsOf( this.el ).indexOf( row ) + 1;
		var key      = keyOf( row );
		var form     = this.controller.form;
		var fields   = this.controller.fieldsById;
		var title    = this.title.split( '{n}' ).join( String( position > 0 ? position : '' ) );
		// ML-007 — titolo con il solo numero: quello della posizione nel catalogo della pagina (tradotto con la pagina).
		var titles   = this.el.querySelector( '[data-lf-row-titles="' + this.id + '"]' );

		if ( titles && position > 0 && titles.children[ position - 1 ] && '' !== titles.children[ position - 1 ].textContent.trim() ) {
			return titles.children[ position - 1 ].textContent.trim();
		}

		this.children.forEach( function ( child ) {
			var token = '{' + child.id + '}';

			if ( -1 === title.indexOf( token ) ) {
				return;
			}

			var config = fields[ LFF.RepeaterExpand.virtualId( child.id, key ) ];
			var value  = config && LFF.Validation ? valueText( LFF.Validation.getFieldValue( form, config ) ) : '';

			title = title.split( token ).join( value );
		} );

		return title.trim();
	};

	/**
	 * @return {void}
	 */
	Group.prototype.updateTitles = function () {
		rowsOf( this.el ).forEach( function ( row ) {
			var titleEl = row.querySelector( '[data-lf-row-title]' );

			if ( titleEl ) {
				titleEl.textContent = this.rowTitle( row );
			}
		}, this );
	};

	/**
	 * Annuncio per gli screen reader (RP-008).
	 *
	 * @param {string} message Testo.
	 * @return {void}
	 */
	/**
	 * M3c — annuncio già composto nel catalogo del gruppo (`Frontend\PageTexts::row_notices()`), tradotto con la pagina
	 * anche da un traduttore nel browser; altrimenti la frase del server.
	 *
	 * @param {string}   key      Chiave del testo.
	 * @param {number}   position Posizione della riga (da 1).
	 * @param {Function} fallback Frase del server, riceve il gruppo.
	 * @return {{text: string, fromPage: boolean}}
	 */
	Group.prototype.notice = function ( key, position, fallback ) {
		var catalogue = this.el.querySelector( '[data-lf-row-notices="' + this.id + '"]' );
		var text      = catalogue && LFF.pageVariant ? LFF.pageVariant( catalogue, key, position ) : '';

		return '' !== text ? { text: text, fromPage: true } : { text: fallback( this ), fromPage: false };
	};

	/**
	 * @param {string}  message  Testo da annunciare.
	 * @param {boolean} fromPage Testo preso dalla pagina (già tradotto).
	 * @return {void}
	 */
	Group.prototype.announce = function ( message, fromPage ) {
		var live = this.live;

		if ( ! live ) {
			return;
		}

		live.textContent = '';

		if ( LFF.keepTranslated ) {
			LFF.keepTranslated( live, !! fromPage );
		}

		window.setTimeout( function () {
			live.textContent = message;
		}, 50 );
	};

	/**
	 * Avvia i gruppi di un form.
	 *
	 * @param {Object} controller Controller del form (`form-core.js`).
	 * @return {void}
	 */
	function init( controller ) {
		if ( ! LFF.RepeaterExpand ) {
			return;
		}

		controller.repeaterGroups = Array.prototype.map.call( controller.root.querySelectorAll( '[data-lf-repeater]' ), function ( groupEl ) {
			return new Group( controller, groupEl );
		} );
	}

	/**
	 * Porta un gruppo a `count` righe (entro minimo e massimo) senza focus, annunci né conferme: per ripristinare una
	 * bozza o una fotografia (RP-018). Le righe in più si tolgono dal fondo, quelle mancanti si aggiungono in fondo vuote.
	 *
	 * @param {Object} controller Controller del form.
	 * @param {string} groupId    Id del gruppo.
	 * @param {number} count      Numero di righe voluto.
	 * @return {number[]|null} Chiavi delle righe in ordine, `null` se il gruppo non c'è.
	 */
	function setRowCount( controller, groupId, count ) {
		var group = ( controller.repeaterGroups || [] ).filter( function ( item ) {
			return item.id === String( groupId );
		} )[ 0 ];

		if ( ! group ) {
			return null;
		}

		var target  = Math.max( group.min, Math.min( group.max, Math.max( 0, parseInt( count, 10 ) || 0 ) ) );
		var rows    = rowsOf( group.el );
		var added   = [];
		var changed = false;

		while ( rows.length > target ) {
			group.list.removeChild( rows.pop() );
			changed = true;
		}

		while ( rows.length < target ) {
			var key = group.newKey();
			var row = key >= 0 ? group.cloneTemplate( key ) : null;

			if ( ! row ) {
				break;
			}

			group.list.appendChild( row );
			group.enhanceRow( row );
			controller.initFieldModules( row );
			rows.push( row );
			added.push( row );
			changed = true;
		}

		if ( changed ) {
			group.sync();
			group.updateTitles();
			controller.onRowsChanged( null );
		}

		added.forEach( function ( row ) {
			emit( controller.root, 'logicoo-form:row-added', { group: group.id, key: keyOf( row ), row: row } );
		} );

		return rows.map( keyOf );
	}

	LFF.Repeater = {
		init: init,
		setRowCount: setRowCount,
		// Interni, esposti solo per i test (non fanno parte del contratto con gli addon).
		firstControl: firstControl,
		focusWithMessage: focusWithMessage,
		withLimitNotice: withLimitNotice,
		applyRowTexts: applyRowTexts,
		Group: Group
	};
} )( window.LogicooFormFrontend, window.LogicooFormFrontendData );
