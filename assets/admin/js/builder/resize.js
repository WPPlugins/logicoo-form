/**
 * Costruttore di Formulario — ridimensionamento trascinabile del confine
 * Struttura campi ↔ Proprietà del campo.
 *
 * Solo questo confine: il pannello "Aggiungi campo" ha già un proprio
 * meccanismo di minimizzazione separato (pulsante, non trascinamento), non
 * toccato qui. La larghezza trascinata vive nella custom property CSS
 * `--lf-builder-properties-width` (impostata inline su `.logicoo-form-
 * builder-columns`, letta da `grid-template-columns` in `builder.css`).
 *
 * Vincolo minimo/massimo: MIN_WIDTH/MAX_WIDTH sono il range assoluto del
 * pannello Proprietà; CANVAS_MIN_PX è quanto deve restare al pannello
 * centrale — calcolato **dinamicamente** ad ogni inizio trascinamento in
 * base allo spazio realmente disponibile (`columnsEl` può essere più o meno
 * largo a seconda della finestra e se la palette è minimizzata), non un
 * `min-width` CSS statico sul pannello centrale: su un riquadro non
 * larghissimo (comune, con la barra laterale "Pubblica" della schermata di
 * modifica) un `min-width` fisso spingerebbe il contenuto della griglia
 * oltre il contenitore anche alla larghezza di default (il "grid-blowout"
 * che `min-width: 0` su tutti e 3 i pannelli evita). Il pannello centrale resta quindi
 * sempre libero di restringersi oltre CANVAS_MIN_PX quando lo spazio reale
 * lo richiede (restringimento della finestra, non un trascinamento
 * dell'utente) — il vincolo qui protegge solo l'interazione di
 * trascinamento stessa, non ogni possibile larghezza di viewport.
 *
 * Persistenza in `localStorage` (non `sessionStorage` come il resto del
 * builder — collapse pagine/palette, in `render.js`): la larghezza
 * preferita sopravvive alla chiusura del browser. Non per-form (stessa chiave per
 * ogni formulario, a differenza del collapse-state): la larghezza preferita
 * di un amministratore è una preferenza personale di editing, non legata al
 * contenuto di un formulario specifico. Una larghezza salvata più larga di
 * quanto una finestra futura possa ospitare non causa un blowout per lo
 * stesso motivo del paragrafo sopra: `min-width: 0` lascia comunque
 * restringere il pannello centrale quanto serve.
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB ) {
	'use strict';

	var MIN_WIDTH = 260;
	var MAX_WIDTH = 600;
	var CANVAS_MIN_PX = 240;
	var STEP = 10;
	var VAR_NAME = '--lf-builder-properties-width';
	var STORAGE_KEY = 'logicoo_form_builder_properties_width';

	function clamp( width, maxWidth ) {
		return Math.min( maxWidth, Math.max( MIN_WIDTH, width ) );
	}

	function loadWidth() {
		try {
			var raw = localStorage.getItem( STORAGE_KEY );
			var parsed = raw ? parseInt( raw, 10 ) : NaN;
			return isNaN( parsed ) ? null : Math.min( MAX_WIDTH, Math.max( MIN_WIDTH, parsed ) );
		} catch ( error ) {
			return null;
		}
	}

	function saveWidth( width ) {
		try {
			localStorage.setItem( STORAGE_KEY, String( width ) );
		} catch ( error ) {
			// localStorage non disponibile: la larghezza non persiste, nessun impatto funzionale.
		}
	}

	function init() {
		var divider = document.getElementById( 'logicoo-form-builder-divider' );
		var propertiesEl = document.getElementById( 'logicoo-form-builder-properties' );
		var paletteEl = document.getElementById( 'logicoo-form-builder-palette' );
		var columnsEl = divider ? divider.parentElement : null;

		if ( ! divider || ! propertiesEl || ! paletteEl || ! columnsEl ) {
			return;
		}

		var currentWidth = null;

		/*
		 * `role="separator"` con il fuoco è un controllo con un valore (WAI-ARIA): larghezza del pannello
		 * Proprietà in pixel, con i suoi limiti.
		 */
		function updateAria( width ) {
			divider.setAttribute( 'aria-valuemin', String( MIN_WIDTH ) );
			divider.setAttribute( 'aria-valuemax', String( MAX_WIDTH ) );
			divider.setAttribute( 'aria-valuenow', String( Math.round( width ) ) );
		}

		function applyWidth( width ) {
			currentWidth = width;
			columnsEl.style.setProperty( VAR_NAME, width + 'px' );
			updateAria( width );
		}

		var savedWidth = loadWidth();

		if ( null !== savedWidth ) {
			applyWidth( savedWidth );
		}

		/**
		 * @return {number} Larghezza massima concessa al pannello Proprietà
		 *                   in questo istante, tale da lasciare almeno
		 *                   `CANVAS_MIN_PX` al pannello centrale nello
		 *                   spazio realmente disponibile ora.
		 */
		function dynamicMaxWidth() {
			var gap = parseFloat( getComputedStyle( columnsEl ).columnGap ) || 0;
			var available = columnsEl.getBoundingClientRect().width
				- paletteEl.getBoundingClientRect().width
				- divider.getBoundingClientRect().width
				- ( gap * 3 )
				- CANVAS_MIN_PX;

			return Math.min( MAX_WIDTH, Math.max( MIN_WIDTH, available ) );
		}

		if ( null === currentWidth ) {
			updateAria( propertiesEl.getBoundingClientRect().width );
		}

		var dragging = false;
		var startX = 0;
		var startWidth = 0;
		var dragMaxWidth = MAX_WIDTH;

		function onPointerMove( event ) {
			if ( ! dragging ) {
				return;
			}

			// Trascinare verso sinistra allarga Proprietà (il pannello sta a destra): il delta va sottratto, non sommato.
			applyWidth( clamp( startWidth + ( startX - event.clientX ), dragMaxWidth ) );
		}

		function stopDragging() {
			if ( ! dragging ) {
				return;
			}

			dragging = false;
			divider.classList.remove( 'logicoo-form-builder-divider--active' );
			document.body.classList.remove( 'logicoo-form-builder-resizing' );
			document.removeEventListener( 'pointermove', onPointerMove );
			document.removeEventListener( 'pointerup', stopDragging );

			if ( null !== currentWidth ) {
				saveWidth( currentWidth );
			}
		}

		divider.addEventListener( 'pointerdown', function ( event ) {
			dragging = true;
			startX = event.clientX;
			startWidth = null !== currentWidth ? currentWidth : propertiesEl.getBoundingClientRect().width;
			dragMaxWidth = dynamicMaxWidth();
			divider.classList.add( 'logicoo-form-builder-divider--active' );
			document.body.classList.add( 'logicoo-form-builder-resizing' );
			document.addEventListener( 'pointermove', onPointerMove );
			document.addEventListener( 'pointerup', stopDragging );
			event.preventDefault();
		} );

		// Accessibilità da tastiera (REQ-T-05): frecce sinistra/destra, stesso passo per entrambe le direzioni di ogni altro controllo numerico del builder.
		divider.addEventListener( 'keydown', function ( event ) {
			var base = null !== currentWidth ? currentWidth : propertiesEl.getBoundingClientRect().width;
			var next = null;

			if ( 'ArrowLeft' === event.key ) {
				next = clamp( base + STEP, dynamicMaxWidth() );
			} else if ( 'ArrowRight' === event.key ) {
				next = clamp( base - STEP, MAX_WIDTH );
			}

			if ( null === next ) {
				return;
			}

			event.preventDefault();
			applyWidth( next );
			saveWidth( next );
		} );
	}

	LFB.Resize = {
		init: init
	};
} )( window.LogicooFormBuilder );
