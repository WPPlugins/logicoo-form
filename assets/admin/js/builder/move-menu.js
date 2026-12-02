/**
 * Costruttore di Formulario — popover "Sposta" per un campo.
 *
 * Realizzato come popover accessibile standard invece di un portal DOM
 * posizionato manualmente via JS: apribile/chiudibile da tastiera
 * (`aria-expanded`, chiusura su Escape), non solo su click esterno —
 * decisione presa in `docs/UX-SPECIFICATION.md` §3.3.
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB ) {
	'use strict';

	var openMenu = null;
	var openTrigger = null;

	function close() {
		if ( openMenu && openMenu.parentNode ) {
			openMenu.parentNode.removeChild( openMenu );
		}

		if ( openTrigger ) {
			openTrigger.setAttribute( 'aria-expanded', 'false' );
			openTrigger.focus();
		}

		openMenu = null;
		openTrigger = null;

		document.removeEventListener( 'click', onDocumentClick, true );
		document.removeEventListener( 'keydown', onKeydown, true );
	}

	function onDocumentClick( event ) {
		/*
		 * Un click sul trigger **o su un suo discendente** (`contains()`,
		 * per esempio lo `<span class="logicoo-form-icon">`) non conta come
		 * "fuori dal menu": questo handler gira in fase di "capturing", prima
		 * della logica toggle-chiudi di `render.js::wireCanvasEvents()`, e
		 * chiudendo qui il popover quella logica lo riaprirebbe subito.
		 */
		if ( openMenu && ! openMenu.contains( event.target ) && ! ( openTrigger && openTrigger.contains( event.target ) ) ) {
			close();
		}
	}

	function onKeydown( event ) {
		if ( 'Escape' === event.key ) {
			close();
		}
	}

	function addSectionTitle( menu, text ) {
		var title = document.createElement( 'div' );
		title.className = 'logicoo-form-move-menu-section-title';
		title.textContent = text;
		menu.appendChild( title );
	}

	/**
	 * @param {HTMLElement} menu      Contenitore del popover.
	 * @param {string}      text      Etichetta della voce.
	 * @param {Function}    onSelect  Callback all'attivazione.
	 * @param {string}      [fieldType] Tipo di campo (es. `text`, `checkbox`) — se presente, la voce
	 *                                  riceve la stessa icona del pulsante corrispondente nel riquadro
	 *                                  "Aggiungi campo": stesso attributo `data-add-type` letto da
	 *                                  `builder.css`, riusato qui solo per l'icona — nessun conflitto
	 *                                  con il click-to-add della palette, il cui handler resta scoped
	 *                                  al solo contenitore della palette (`render.js`). Assente per le
	 *                                  voci "Fine pagina" (non un campo, nessuna icona di tipo).
	 * @return {void}
	 */
	function addMenuItem( menu, text, onSelect, fieldType ) {
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.setAttribute( 'role', 'menuitem' );

		if ( fieldType ) {
			button.setAttribute( 'data-add-type', fieldType );
		}

		button.textContent = text;
		button.addEventListener( 'click', function () {
			onSelect();
			close();
		} );
		menu.appendChild( button );
	}

	function buildMenu( i18n, fieldId ) {
		var menu = document.createElement( 'div' );
		menu.className = 'logicoo-form-move-menu';
		menu.setAttribute( 'role', 'menu' );

		addSectionTitle( menu, i18n.moveToPageEnd );
		LFB.State.data.pages.forEach( function ( page, pageIndex ) {
			var label = ( i18n.pageNumber || 'Page {n}' ).replace( '{n}', String( pageIndex + 1 ) ) + ( page.title ? ' — ' + page.title : '' );
			addMenuItem( menu, label, function () {
				LFB.State.moveFieldToPageEnd( fieldId, pageIndex );
			} );
		} );

		var moving = LFB.State.getField( fieldId );
		var loc = LFB.State.locate( fieldId );
		var nestable = !! moving && LFB.State.canNest( moving.type );

		// RP-002: i figli dei gruppi compaiono (rientrati) solo per i tipi che possono entrare in un gruppo.
		var others = LFB.State.getAllFieldsDeep().filter( function ( entry ) {
			return entry.field.id !== fieldId && entry.groupId !== fieldId && ( ! entry.groupId || nestable );
		} );

		function itemLabel( entry ) {
			return ( entry.groupId ? '↳ ' : '' ) + ( entry.field.label || entry.field.id );
		}

		var groups = nestable ? LFB.State.getAllFieldsFlat().filter( function ( entry ) {
			return LFB.State.isGroup( entry.field ) && ( ! loc || loc.groupId !== entry.field.id );
		} ) : [];

		if ( groups.length ) {
			addSectionTitle( menu, i18n.moveIntoGroup );
			groups.forEach( function ( entry ) {
				addMenuItem( menu, entry.field.label || entry.field.id, function () {
					LFB.State.moveIntoGroup( fieldId, entry.field.id );
				}, entry.field.type );
			} );
		}

		addSectionTitle( menu, i18n.moveBefore );
		others.forEach( function ( entry ) {
			addMenuItem( menu, itemLabel( entry ), function () {
				LFB.State.moveFieldBefore( fieldId, entry.field.id );
			}, entry.field.type );
		} );

		addSectionTitle( menu, i18n.moveAfter );
		others.forEach( function ( entry ) {
			addMenuItem( menu, itemLabel( entry ), function () {
				LFB.State.moveFieldAfter( fieldId, entry.field.id );
			}, entry.field.type );
		} );

		return menu;
	}

	function toggle( triggerEl, fieldId ) {
		if ( openMenu && openTrigger === triggerEl ) {
			close();
			return;
		}

		close();

		var menu = buildMenu( LFB.cfg.i18n, fieldId );
		var host = triggerEl.closest( '.logicoo-form-field-row-actions' );

		if ( ! host ) {
			return;
		}

		host.appendChild( menu );

		openMenu = menu;
		openTrigger = triggerEl;
		triggerEl.setAttribute( 'aria-expanded', 'true' );

		var firstButton = menu.querySelector( 'button' );

		if ( firstButton ) {
			firstButton.focus();
		}

		document.addEventListener( 'click', onDocumentClick, true );
		document.addEventListener( 'keydown', onKeydown, true );
	}

	LFB.MoveMenu = { toggle: toggle, close: close };
} )( window.LogicooFormBuilder );
