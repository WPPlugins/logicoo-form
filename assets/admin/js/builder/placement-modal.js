/**
 * Costruttore di Formulario — modale di posizionamento di un nuovo campo.
 *
 * Mostrata solo quando il formulario ha più di una pagina (con una
 * sola pagina il campo viene aggiunto direttamente in coda, nessuna
 * interruzione del flusso — vedi `render.js`).
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB ) {
	'use strict';

	function open( onPlace ) {
		var i18n = LFB.cfg.i18n;

		var overlay = document.createElement( 'div' );
		overlay.className = 'logicoo-form-modal-overlay';

		var modal = document.createElement( 'div' );
		modal.className = 'logicoo-form-modal';
		modal.setAttribute( 'role', 'dialog' );
		modal.setAttribute( 'aria-modal', 'true' );
		modal.setAttribute( 'aria-label', i18n.placementTitle );

		var title = document.createElement( 'h2' );
		title.textContent = i18n.placementTitle;
		modal.appendChild( title );

		function close() {
			document.removeEventListener( 'keydown', onKeydown, true );
			overlay.removeEventListener( 'click', onOverlayClick );

			if ( overlay.parentNode ) {
				overlay.parentNode.removeChild( overlay );
			}
		}

		function onKeydown( event ) {
			if ( 'Escape' === event.key ) {
				close();
			}
		}

		function onOverlayClick( event ) {
			if ( event.target === overlay ) {
				close();
			}
		}

		function makeOption( text, pageIndex, afterFieldId, boundary ) {
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'logicoo-form-modal-option';
			if ( boundary ) {
				button.setAttribute( 'data-boundary', boundary );
			}
			button.textContent = text;
			button.addEventListener( 'click', function () {
				onPlace( pageIndex, afterFieldId );
				close();
			} );
			return button;
		}

		function appendPair( firstButton, secondButton ) {
			var row = document.createElement( 'div' );
			row.className = 'logicoo-form-modal-option-pair';
			row.appendChild( firstButton );
			row.appendChild( secondButton );
			modal.appendChild( row );
		}

		/*
		 * "Inizio"/"Fine" sono opzioni gemelle quando non c'è nessuna opzione
		 * "Dopo: campo" tra loro — capita in 2 casi: la stessa pagina è vuota
		 * (Inizio X / Fine X consecutivi), oppure due pagine consecutive sono
		 * entrambe non vuote e quindi "Fine pagina N" è seguita subito da
		 * "Inizio pagina N+1". L'accoppiamento intra-pagina ha sempre la
		 * precedenza: `pendingEnd` porta avanti la "Fine" di una pagina non
		 * vuota solo finché non trova un'"Inizio" libera con cui accoppiarsi
		 * (di una pagina anch'essa non vuota) — se la pagina successiva è
		 * vuota, la sua "Inizio" è già impegnata nel proprio accoppiamento
		 * interno, quindi la "Fine" in sospeso resta da sola.
		 */
		var pendingEnd = null;

		function flushPendingEnd() {
			if ( pendingEnd ) {
				modal.appendChild( pendingEnd );
				pendingEnd = null;
			}
		}

		LFB.State.data.pages.forEach( function ( page, pageIndex ) {
			var pageLabel   = page.title || ( i18n.pageNumber || 'Page {n}' ).replace( '{n}', String( pageIndex + 1 ) );
			var startButton = makeOption( i18n.placementPageStart.replace( '%s', pageLabel ), pageIndex, LFB.State.PLACE_AT_START, 'start' );
			var endButton   = makeOption( i18n.placementPageEnd.replace( '%s', pageLabel ), pageIndex, null, 'end' );

			if ( 0 === page.fields.length ) {
				flushPendingEnd();
				appendPair( startButton, endButton );
				return;
			}

			if ( pendingEnd ) {
				appendPair( pendingEnd, startButton );
				pendingEnd = null;
			} else {
				modal.appendChild( startButton );
			}

			page.fields.forEach( function ( field ) {
				modal.appendChild( makeOption( i18n.placementAfterField.replace( '%s', field.label || field.id ), pageIndex, field.id, null ) );
			} );

			pendingEnd = endButton;
		} );

		flushPendingEnd();

		var actions = document.createElement( 'div' );
		actions.className = 'logicoo-form-modal-actions';

		var cancelButton = document.createElement( 'button' );
		cancelButton.type = 'button';
		cancelButton.className = 'button';
		cancelButton.textContent = i18n.cancel;
		cancelButton.addEventListener( 'click', close );
		actions.appendChild( cancelButton );
		modal.appendChild( actions );

		overlay.appendChild( modal );
		document.body.appendChild( overlay );

		document.addEventListener( 'keydown', onKeydown, true );
		overlay.addEventListener( 'click', onOverlayClick );

		cancelButton.focus();
	}

	LFB.PlacementModal = { open: open };
} )( window.LogicooFormBuilder );
