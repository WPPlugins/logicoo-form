/**
 * Riquadro "Category" della modifica del form: creazione rapida di una categoria (FC-003, docs/ARCHITECTURE.md §54.2).
 *
 * Senza JavaScript il pulsante e il pannello restano `hidden`: si vedono la tendina e il link alla gestione.
 */
( function () {
	'use strict';

	var data = window.LogicooFormCategoryData || {};

	/**
	 * Inserisce l'opzione nuova al suo posto in ordine alfabetico, dopo "No category".
	 *
	 * @param {HTMLSelectElement} select Tendina.
	 * @param {HTMLOptionElement} option Opzione nuova.
	 */
	function insertSorted( select, option ) {
		var label = option.textContent;
		var i;

		for ( i = 1; i < select.options.length; i++ ) {
			if ( select.options[ i ].textContent.localeCompare( label, undefined, { sensitivity: 'base' } ) > 0 ) {
				select.insertBefore( option, select.options[ i ] );
				return;
			}
		}

		select.appendChild( option );
	}

	function init( box ) {
		var select = box.querySelector( 'select' );
		var toggleWrap = box.querySelector( '[data-role="category-toggle-wrap"]' );
		var toggle = box.querySelector( '[data-role="category-toggle"]' );
		var panel = box.querySelector( '[data-role="category-panel"]' );
		var input = box.querySelector( '[data-role="category-name"]' );
		var addButton = box.querySelector( '[data-role="category-add"]' );
		var error = box.querySelector( '[data-role="category-error"]' );
		var status = box.querySelector( '[data-role="category-status"]' );
		var busy = false;

		if ( ! select || ! toggleWrap || ! toggle || ! panel || ! input || ! addButton || ! error || ! status || ! window.fetch || ! window.FormData ) {
			return;
		}

		toggleWrap.hidden = false;

		function setError( message ) {
			error.textContent = message;

			if ( message ) {
				input.setAttribute( 'aria-invalid', 'true' );
				error.setAttribute( 'role', 'alert' );
			} else {
				input.removeAttribute( 'aria-invalid' );
				error.removeAttribute( 'role' );
			}
		}

		function open( state ) {
			panel.hidden = ! state;
			toggle.setAttribute( 'aria-expanded', state ? 'true' : 'false' );

			if ( state ) {
				input.focus();
			}
		}

		toggle.addEventListener( 'click', function () {
			open( panel.hidden );
		} );

		function submit() {
			var body;

			if ( busy ) {
				return;
			}

			if ( '' === input.value.trim() ) {
				setError( data.emptyName || '' );
				input.focus();
				return;
			}

			busy = true;
			addButton.disabled = true;
			setError( '' );

			body = new window.FormData();
			body.append( 'action', data.action || '' );
			body.append( 'nonce', data.nonce || '' );
			body.append( 'name', input.value );

			window.fetch( data.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( json ) {
					var option;

					if ( ! json || ! json.success || ! json.data ) {
						setError( json && json.data && json.data.message ? json.data.message : ( data.genericError || '' ) );
						input.focus();
						return;
					}

					option = document.createElement( 'option' );
					option.value = String( json.data.term_id );
					option.textContent = json.data.name;
					insertSorted( select, option );
					select.value = option.value;
					select.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );

					input.value = '';
					open( false );
					status.textContent = ( data.created || '%s' ).replace( '%s', json.data.name );
					select.focus();
				} )
				.catch( function () {
					setError( data.genericError || '' );
					input.focus();
				} )
				.then( function () {
					busy = false;
					addButton.disabled = false;
				} );
		}

		addButton.addEventListener( 'click', submit );

		// Invio nel campo crea la categoria invece di inviare il form del post.
		input.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				submit();
			}
		} );
	}

	document.querySelectorAll( '[data-role="category-box"]' ).forEach( init );
}() );
