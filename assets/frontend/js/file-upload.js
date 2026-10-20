/**
 * Formulario frontend — enhancement dropzone per i campi allegato.
 *
 * L'`<input type="file">` nativo (`Fields\FileField::render()`) resta sempre
 * presente e pienamente utilizzabile: questo modulo lo sposta **dentro**
 * un'area di trascinamento come overlay trasparente a piena dimensione
 * (`opacity:0`, mai `display:none`/`visibility:hidden` — correzione di
 * accessibilità REQ-T-05: l'input reale resta sempre visibile a tastiera/
 * screen reader e apribile direttamente, senza bisogno di un elemento
 * decorativo che lo sostituisca).
 * Cliccare in qualunque punto del riquadro attiva quindi l'input reale
 * direttamente (comportamento nativo del browser, nessun `role="button"` né
 * gestione tastiera sintetica necessaria: l'elemento realmente interattivo
 * per tastiera/screen reader resta l'`<input>` stesso, non una sua copia).
 *
 * Se JavaScript non è disponibile, questo modulo semplicemente non viene
 * eseguito: l'input nativo (più il testo informativo statico renderizzato
 * da PHP, `.logicoo-form-file-hint`) resta l'unico controllo, già
 * completamente funzionale da solo.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	var i18n = ( window.LogicooFormFrontendData && window.LogicooFormFrontendData.i18n ) || {};

	// Icona statica (nessun contenuto tradotto/dinamico all'interno): unico punto di questo file dove si usa `insertAdjacentHTML`.
	var UPLOAD_ICON_SVG = '<svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="M8 7l4-4 4 4"/><path d="M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg>';

	/**
	 * Costruisce "Trascina i file qui o {sfoglia}" senza mai passare da
	 * `innerHTML` per il testo tradotto (stesso principio già seguito da
	 * `form-core.js` per `progressText` — solo `textContent`/nodi DOM reali),
	 * con "sfoglia" isolato in uno `<span>` per lo stile a link.
	 *
	 * @param {HTMLElement} container Paragrafo da popolare.
	 * @return {void}
	 */
	function fillDropText( container ) {
		var template = i18n.dropHint || 'Drag your files here or %s';
		var parts = template.split( '%s' );

		container.appendChild( document.createTextNode( parts[ 0 ] || '' ) );

		var browse = document.createElement( 'span' );
		browse.className = 'logicoo-form-dropzone-browse';
		browse.textContent = i18n.dropBrowse || 'browse';
		container.appendChild( browse );

		container.appendChild( document.createTextNode( parts[ 1 ] || '' ) );
	}

	/**
	 * @param {HTMLInputElement} input Input `type="file"` nativo.
	 * @return {void}
	 */
	function enhance( input ) {
		if ( input.dataset.logicooFormEnhanced ) {
			return;
		}

		input.dataset.logicooFormEnhanced = '1';

		var fieldWrapper = input.closest( '.logicoo-form-file-field' );
		var hint = fieldWrapper ? fieldWrapper.querySelector( '.logicoo-form-file-hint' ) : null;

		var dropzone = document.createElement( 'div' );
		dropzone.className = 'logicoo-form-dropzone';

		var icon = document.createElement( 'span' );
		icon.className = 'logicoo-form-dropzone-icon';
		icon.insertAdjacentHTML( 'afterbegin', UPLOAD_ICON_SVG );

		var text = document.createElement( 'p' );
		text.className = 'logicoo-form-dropzone-text';
		fillDropText( text );

		var content = document.createElement( 'div' );
		// Decorativo: l'input reale sotto (overlay a piena dimensione) porta già il proprio nome accessibile — duplicarlo qui lo farebbe annunciare due volte.
		content.setAttribute( 'aria-hidden', 'true' );
		content.className = 'logicoo-form-dropzone-content';
		content.appendChild( icon );
		content.appendChild( text );

		input.insertAdjacentElement( 'beforebegin', dropzone );
		dropzone.appendChild( input );
		dropzone.appendChild( content );

		if ( hint ) {
			dropzone.appendChild( hint );
		}

		input.classList.add( 'logicoo-form-dropzone-input' );

		var list = document.createElement( 'ul' );
		list.className = 'logicoo-form-file-list';
		dropzone.insertAdjacentElement( 'afterend', list );

		[ 'dragenter', 'dragover' ].forEach( function ( eventName ) {
			dropzone.addEventListener( eventName, function ( event ) {
				event.preventDefault();
				dropzone.classList.add( 'logicoo-form-dropzone--dragover' );
			} );
		} );

		[ 'dragleave', 'dragend', 'drop' ].forEach( function ( eventName ) {
			dropzone.addEventListener( eventName, function ( event ) {
				event.preventDefault();
				dropzone.classList.remove( 'logicoo-form-dropzone--dragover' );
			} );
		} );

		dropzone.addEventListener( 'drop', function ( event ) {
			var files = event.dataTransfer ? event.dataTransfer.files : null;

			if ( files && files.length ) {
				setFiles( input, mergeFiles( input, files, input.multiple ) );
			}
		} );

		input.addEventListener( 'change', function () {
			renderList( input, list );
		} );

		renderList( input, list );
	}

	/**
	 * Combina i file già presenti (se `multiple`) con quelli appena
	 * trascinati, in un `FileList` compatibile con `input.files`.
	 *
	 * @param {HTMLInputElement} input    Input file.
	 * @param {FileList}         newFiles File appena trascinati.
	 * @param {boolean}          multiple Se l'input accetta più file.
	 * @return {DataTransfer}
	 */
	function mergeFiles( input, newFiles, multiple ) {
		var transfer = new DataTransfer();

		if ( multiple ) {
			Array.prototype.forEach.call( input.files || [], function ( file ) {
				transfer.items.add( file );
			} );
		}

		Array.prototype.forEach.call( newFiles, function ( file ) {
			transfer.items.add( file );
		} );

		return transfer;
	}

	/**
	 * @param {HTMLInputElement} input    Input file.
	 * @param {DataTransfer}     transfer File da assegnare.
	 * @return {void}
	 */
	function setFiles( input, transfer ) {
		input.files = transfer.files;
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	/**
	 * @param {HTMLInputElement} input Input file.
	 * @param {HTMLUListElement} list  Elenco da popolare.
	 * @return {void}
	 */
	function renderList( input, list ) {
		list.textContent = '';

		Array.prototype.forEach.call( input.files || [], function ( file, index ) {
			var item = document.createElement( 'li' );

			var name = document.createElement( 'span' );
			name.textContent = file.name;
			item.appendChild( name );

			var remove = document.createElement( 'button' );
			remove.type = 'button';
			remove.className = 'logicoo-form-file-remove';
			remove.textContent = '✕';
			remove.setAttribute( 'aria-label', ( i18n.removeFile || 'Remove' ) + ': ' + file.name );

			remove.addEventListener( 'click', function () {
				var transfer = new DataTransfer();

				Array.prototype.forEach.call( input.files || [], function ( otherFile, otherIndex ) {
					if ( otherIndex !== index ) {
						transfer.items.add( otherFile );
					}
				} );

				setFiles( input, transfer );
			} );

			item.appendChild( remove );
			list.appendChild( item );
		} );
	}

	/**
	 * Inizializza l'enhancement per tutti i campi allegato in un formulario.
	 *
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {void}
	 */
	function init( rootEl ) {
		if ( 'undefined' === typeof DataTransfer ) {
			return;
		}

		rootEl.querySelectorAll( '.logicoo-form-file-input' ).forEach( enhance );
	}

	LFF.FileUpload = {
		init: init,
		initIn: init
	};
} )( window.LogicooFormFrontend );
