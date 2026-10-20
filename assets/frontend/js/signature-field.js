/**
 * Formulario frontend — enhancement JS del campo "Firma digitale" (SG-002).
 *
 * A differenza di ogni altro modulo di questo file (sempre un enhancement di
 * un percorso già funzionante senza JavaScript), qui JS è **strettamente
 * necessario**: un'area di disegno interattiva non ha equivalente HTML
 * nativo — eccezione dichiarata, stesso trattamento già riservato al
 * reCAPTCHA (docs/ARCHITECTURE.md §17.2.1).
 *
 * Pointer Events (`pointerdown`/`pointermove`/`pointerup`/`pointercancel`)
 * unificano mouse, touch e penna/stylus con un solo set di listener. Il
 * canvas viene dimensionato internamente a `larghezza-CSS × devicePixelRatio`
 * (con un tetto massimo) per un'acquisizione nitida anche su schermi ad alta
 * densità (SG-003) — `Fields\SignatureField::render()` fornisce solo un
 * `width`/`height` di fallback per browser senza JavaScript.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	var MAX_DEVICE_PIXEL_RATIO = 3;

	// Stessi valori di `SignatureField::MAX_WIDTH`/`MAX_HEIGHT`.
	var MAX_WIDTH  = 4096;
	var MAX_HEIGHT = 1200;

	// AP-016: una firma ripristinata deve poter passare dal server (`SignatureField::DATA_URL_PREFIX`, `MAX_BYTES` = 1 MiB
	// di PNG, cioè al massimo 4 × ceil( 1 MiB / 3 ) caratteri base64).
	var DATA_URL_PREFIX     = 'data:image/png;base64,';
	var MAX_DATA_URL_LENGTH = DATA_URL_PREFIX.length + ( 4 * Math.ceil( ( 1024 * 1024 ) / 3 ) );
	var BASE64_PATTERN      = /^[A-Za-z0-9+/]+={0,2}$/;

	/**
	 * @param {*} value Valore da ripristinare.
	 * @return {boolean} Se è un data URL PNG che il server può accettare.
	 */
	function isRestorableDataUrl( value ) {
		return 'string' === typeof value &&
			value.length > DATA_URL_PREFIX.length &&
			value.length <= MAX_DATA_URL_LENGTH &&
			0 === value.indexOf( DATA_URL_PREFIX ) &&
			BASE64_PATTERN.test( value.slice( DATA_URL_PREFIX.length ) );
	}

	/**
	 * @param {HTMLElement} wrapper Contenitore `.logicoo-form-signature`.
	 * @return {void}
	 */
	function enhance( wrapper ) {
		var canvas   = wrapper.querySelector( '.logicoo-form-signature-canvas' );
		var input    = wrapper.querySelector( '.logicoo-form-signature-input' );
		var clearBtn = wrapper.querySelector( '.logicoo-form-signature-clear' );

		// Già avviato (avvio ripetuto su una riga di un gruppo): `logicooFormSignatureSync` esiste solo dopo.
		if ( ! canvas || ! input || ! clearBtn || ! canvas.getContext || 'function' === typeof wrapper.logicooFormSignatureSync ) {
			return;
		}

		var ctx      = canvas.getContext( '2d' );
		var drawing  = false;
		var hasInk   = false;
		var lastX    = 0;
		var lastY    = 0;
		// AP-016: firma ripristinata non ancora disegnata nel canvas (l'immagine si carica in modo asincrono).
		var pending  = null;
		var cssWidth  = 0;
		var cssHeight = 0;

		/**
		 * Dimensiona il backing store del canvas alla densità di pixel reale
		 * dello schermo — chiamato **una sola volta**, prima di qualunque
		 * tratto: impostare `canvas.width`/`height` azzera sempre il
		 * contenuto già disegnato (comportamento nativo della spec canvas),
		 * mai accettabile a metà di una firma già iniziata.
		 *
		 * @return {void}
		 */
		function setupCanvas() {
			var rect     = canvas.getBoundingClientRect();
			var width    = rect.width || canvas.clientWidth || 300;
			var height   = canvas.clientHeight || parseInt( canvas.getAttribute( 'height' ), 10 ) || 150;
			// Il server rifiuta un'immagine oltre MAX_WIDTH × MAX_HEIGHT pixel (`SignatureField`, M-08): su un'area
			// molto larga la densità scende quanto basta per restarci dentro.
			var ratio    = Math.min( window.devicePixelRatio || 1, MAX_DEVICE_PIXEL_RATIO, MAX_WIDTH / width, MAX_HEIGHT / height );
			var computed = getComputedStyle( canvas );

			canvas.width  = Math.round( width * ratio );
			canvas.height = Math.round( height * ratio );
			cssWidth      = width;
			cssHeight     = height;
			ctx.scale( ratio, ratio );
			ctx.lineCap     = 'round';
			ctx.lineJoin    = 'round';
			// `--lf-signature-pen-width`/`-pen-color` ("Stile globale dei form" →
			// "Campo Firma digitale") — valore grezzo della custom property, mai risolto/calcolato dal
			// browser (a differenza di una proprietà CSS nativa): `parseFloat()` estrae il numero da un
			// valore tipo "2px", `trim()` rimuove lo spazio che alcuni browser anteppongono al valore.
			ctx.lineWidth   = parseFloat( computed.getPropertyValue( '--lf-signature-pen-width' ) ) || 2;
			ctx.strokeStyle = computed.getPropertyValue( '--lf-signature-pen-color' ).trim() || '#000000';
		}

		/**
		 * @param {PointerEvent} event Evento pointer corrente.
		 * @return {{x: number, y: number}}
		 */
		function pointerPos( event ) {
			var rect = canvas.getBoundingClientRect();

			return {
				x: event.clientX - rect.left,
				y: event.clientY - rect.top
			};
		}

		function start( event ) {
			drawing = true;
			hasInk  = true;

			var pos = pointerPos( event );
			lastX = pos.x;
			lastY = pos.y;

			// Un solo punto (click senza trascinamento) deve comunque lasciare un segno visibile.
			ctx.beginPath();
			ctx.arc( pos.x, pos.y, ctx.lineWidth / 2, 0, 2 * Math.PI );
			ctx.fillStyle = ctx.strokeStyle;
			ctx.fill();

			if ( canvas.setPointerCapture ) {
				canvas.setPointerCapture( event.pointerId );
			}

			event.preventDefault();
		}

		function move( event ) {
			if ( ! drawing ) {
				return;
			}

			var pos = pointerPos( event );

			ctx.beginPath();
			ctx.moveTo( lastX, lastY );
			ctx.lineTo( pos.x, pos.y );
			ctx.stroke();

			lastX = pos.x;
			lastY = pos.y;

			event.preventDefault();
		}

		function stop() {
			drawing = false;
		}

		function clear() {
			ctx.clearRect( 0, 0, canvas.width, canvas.height );
			hasInk      = false;
			pending     = null;
			input.value = '';
			canvas.focus();
		}

		/**
		 * AP-016: rimette una firma salvata da `getState( rootEl, { signature: true } )`. Il valore vale subito per
		 * l'invio (`pending`); il disegno arriva quando l'immagine è caricata, sotto a un eventuale tratto nuovo
		 * (`destination-over`), proporzionato all'area attuale.
		 *
		 * @param {string} dataUrl Data URL PNG.
		 * @return {boolean} Se il valore è stato accettato.
		 */
		function restore( dataUrl ) {
			if ( ! isRestorableDataUrl( dataUrl ) ) {
				return false;
			}

			ctx.clearRect( 0, 0, canvas.width, canvas.height );
			hasInk  = true;
			pending = dataUrl;

			var image = new window.Image();

			image.onload = function () {
				if ( pending !== dataUrl ) {
					return; // Cancellata o sostituita nel frattempo.
				}

				var scale = Math.min( cssWidth / ( image.naturalWidth || cssWidth ), cssHeight / ( image.naturalHeight || cssHeight ) );
				var drawW = ( image.naturalWidth || cssWidth ) * scale;
				var drawH = ( image.naturalHeight || cssHeight ) * scale;

				ctx.save();
				ctx.globalCompositeOperation = 'destination-over';
				ctx.drawImage( image, ( cssWidth - drawW ) / 2, ( cssHeight - drawH ) / 2, drawW, drawH );
				ctx.restore();
				pending = null;
			};
			image.onerror = function () {
				if ( pending === dataUrl ) {
					clear();
				}
			};
			image.src = dataUrl;

			return true;
		}

		setupCanvas();

		canvas.addEventListener( 'pointerdown', start );
		canvas.addEventListener( 'pointermove', move );
		canvas.addEventListener( 'pointerup', stop );
		canvas.addEventListener( 'pointercancel', stop );
		clearBtn.addEventListener( 'click', clear );

		// Esposto sul wrapper (non su una mappa esterna) così `sync()` può raggiungere ogni
		// istanza senza dover ricostruire lo stato `hasInk` dall'esterno.
		wrapper.logicooFormSignatureSync = function () {
			input.value = hasInk ? ( pending || canvas.toDataURL( 'image/png' ) ) : '';
		};
		wrapper.logicooFormSignatureRestore = restore;
	}

	/**
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {void}
	 */
	function init( rootEl ) {
		rootEl.querySelectorAll( '.logicoo-form-signature' ).forEach( enhance );
	}

	/**
	 * Scrive il data URL PNG del canvas nel proprio hidden input, per ogni
	 * campo firma presente nel form — chiamato da
	 * `form-core.js::Controller.prototype.onSubmit()` prima di qualunque
	 * validazione/serializzazione, così il valore è sempre aggiornato
	 * indipendentemente da quale pagina del wizard contiene il campo (una
	 * firma su una pagina intermedia deve risultare valorizzata anche
	 * quando l'utente preme "Avanti", non solo sull'invio finale).
	 *
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {void}
	 */
	function sync( rootEl ) {
		rootEl.querySelectorAll( '.logicoo-form-signature' ).forEach( function ( wrapper ) {
			if ( 'function' === typeof wrapper.logicooFormSignatureSync ) {
				wrapper.logicooFormSignatureSync();
			}
		} );
	}

	/**
	 * AP-016: ripristina la firma di un campo del form.
	 *
	 * @param {HTMLElement} rootEl  Contenitore del form.
	 * @param {string}      fieldId Id del campo firma.
	 * @param {string}      dataUrl Data URL PNG salvato.
	 * @return {boolean} Se la firma è stata accettata (area avviata e valore valido).
	 */
	function restore( rootEl, fieldId, dataUrl ) {
		if ( ! /^[A-Za-z0-9_-]+$/.test( String( fieldId ) ) ) {
			return false;
		}

		var holder  = rootEl.querySelector( '[data-logicoo-form-field="' + fieldId + '"]' );
		var wrapper = holder ? holder.querySelector( '.logicoo-form-signature' ) : null;

		return !! ( wrapper && 'function' === typeof wrapper.logicooFormSignatureRestore && wrapper.logicooFormSignatureRestore( dataUrl ) );
	}

	LFF.SignatureField = {
		init: init,
		initIn: init,
		sync: sync,
		restore: restore,
		isRestorableDataUrl: isRestorableDataUrl
	};
} )( window.LogicooFormFrontend );
