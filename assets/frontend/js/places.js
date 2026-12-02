/**
 * Posti rimasti nella pagina (BK-023, BK-024; docs/ARCHITECTURE.md §56.4).
 *
 * Per ogni campo a scelta di primo livello con "Limited places" (`fieldConfigs[].places`, da
 * `FormRenderer::client_field_config()`): chiede al server i posti rimasti (`Places\Availability`) al caricamento e
 * a ogni cambio del campo Data collegato, poi
 *
 * - scrive accanto all'opzione "N places left" secondo "Show places left" (sempre, sotto una soglia, mai);
 * - un'opzione esaurita mostra "Full" e si disattiva, ma resta visibile e si legge come non disponibile; se era già
 *   scelta resta attiva con un messaggio di validità, così il valore non sparisce in silenzio dall'invio;
 * - il campo Quantità collegato non può superare i posti rimasti (opzioni scelte e posti della data): messaggio di
 *   validità prima dell'invio.
 *
 * Nessun numero è stampato nella pagina (cache delle pagine); il server resta l'unico giudice all'invio.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	var data = window.LogicooFormFrontendData || {};
	var i18n = data.i18n || {};

	function leftText( left ) {
		return 1 === left ? ( i18n.placesLeftOne || '1 place left' ) : ( i18n.placesLeftMany || '{n} places left' ).replace( '{n}', String( left ) );
	}

	/**
	 * Testo accanto a un'opzione: "Full" se esaurita, i posti rimasti secondo la regola di visualizzazione, altrimenti
	 * niente.
	 *
	 * @param {Object}      cfg  Impostazioni `places` del campo.
	 * @param {number|null} left Posti rimasti (`null` = illimitati).
	 * @return {string}
	 */
	function optionText( cfg, left ) {
		if ( null === left || undefined === left ) {
			return '';
		}

		if ( 0 === left ) {
			return i18n.placesFull || 'Full';
		}

		if ( 'always' === cfg.show || ( 'below' === cfg.show && left < ( +cfg.show_below || 0 ) ) ) {
			return leftText( left );
		}

		return '';
	}

	/**
	 * Massimo della quantità: il minimo dei posti rimasti delle opzioni scelte e dei posti della data.
	 *
	 * @param {number[]}    lefts   Posti rimasti delle opzioni scelte (limitate).
	 * @param {number|null} dayLeft Posti rimasti della data.
	 * @return {number|null} `null` = nessun limite noto.
	 */
	function quantityMax( lefts, dayLeft ) {
		var values = lefts.slice();

		if ( null !== dayLeft && undefined !== dayLeft ) {
			values.push( dayLeft );
		}

		return values.length ? Math.min.apply( Math, values ) : null;
	}

	function Field( root, cfg ) {
		this.root = root;
		this.cfg = cfg;
		this.places = cfg.places;
		this.wrapper = root.querySelector( '[data-logicoo-form-field="' + cfg.id + '"]' );
		this.dateInput = this.places.date_field ? root.querySelector( '[name="field_' + this.places.date_field + '"]' ) : null;
		this.qtyInput = this.places.quantity_field ? root.querySelector( '[name="field_' + this.places.quantity_field + '"]' ) : null;
		this.lefts = {};
		this.dayLeft = null;
		this.request = 0;

		if ( ! this.wrapper ) {
			return;
		}

		var self = this;

		if ( this.dateInput ) {
			this.dateInput.addEventListener( 'change', function () {
				self.load();
			} );
		}

		this.wrapper.addEventListener( 'change', function () {
			self.apply();
		} );

		if ( this.qtyInput ) {
			[ 'input', 'change' ].forEach( function ( type ) {
				self.qtyInput.addEventListener( type, function () {
					self.checkQuantity();
				} );
			} );
		}

		this.load();
	}

	Field.prototype.controls = function () {
		return Array.prototype.slice.call( this.wrapper.querySelectorAll( 'input.logicoo-form-choice-input, select option' ) ).filter( function ( el ) {
			return '' !== el.value;
		} );
	};

	Field.prototype.load = function () {
		var formId = this.root.getAttribute( 'data-form-id' );
		var date = this.dateInput ? this.dateInput.value : '';
		var self = this;
		var ticket = ++this.request;

		if ( ! formId || ! data.ajaxUrl || ! data.availabilityAction || 'function' !== typeof window.fetch ) {
			return;
		}

		var url = data.ajaxUrl + ( -1 === data.ajaxUrl.indexOf( '?' ) ? '?' : '&' ) + 'action=' + encodeURIComponent( data.availabilityAction ) +
			'&form_id=' + encodeURIComponent( formId ) + '&field=' + encodeURIComponent( this.cfg.id ) + '&date=' + encodeURIComponent( date );

		// ML-003 — lingua della pagina, se il form la riporta.
		var localeField = this.root.querySelector( 'input[name="logicoo_form_locale"]' );

		if ( localeField ) {
			url += '&logicoo_form_locale=' + encodeURIComponent( localeField.value );
		}

		window.fetch( url, { credentials: 'same-origin', cache: 'no-store' } ).then( function ( response ) {
			return response.ok ? response.json() : null;
		} ).then( function ( json ) {
			// Una risposta superata da una richiesta più recente (data cambiata di nuovo) non si applica.
			if ( ticket !== self.request || ! json || ! json.success || ! json.data ) {
				return;
			}

			self.lefts = {};
			( json.data.options || [] ).forEach( function ( option ) {
				self.lefts[ option.label ] = 'number' === typeof option.left ? option.left : null;
			} );
			self.dayLeft = 'number' === typeof json.data.day_left ? json.data.day_left : null;
			self.apply();
		} ).catch( function () {
			// Nessuna risposta: la pagina resta senza numeri, il server decide all'invio.
		} );
	};

	Field.prototype.apply = function () {
		var self = this;

		this.controls().forEach( function ( control ) {
			var left = Object.prototype.hasOwnProperty.call( self.lefts, control.value ) ? self.lefts[ control.value ] : null;
			var text = optionText( self.places, left );
			var chosen = 'OPTION' === control.tagName ? control.selected : control.checked;
			var full = 0 === left;

			self.decorate( control, text );

			// Disattivata solo da qui: un'opzione disattivata da altro (opzioni dinamiche) non si riattiva.
			if ( full && ! chosen ) {
				if ( ! control.disabled ) {
					control.disabled = true;
					control.setAttribute( 'data-lf-places-disabled', '' );
				}
			} else if ( control.hasAttribute( 'data-lf-places-disabled' ) ) {
				control.disabled = false;
				control.removeAttribute( 'data-lf-places-disabled' );
			}

			var target = 'OPTION' === control.tagName ? control.parentNode : control;

			if ( chosen && 'function' === typeof target.setCustomValidity ) {
				target.setCustomValidity( full ? ( ( LFF.ErrorTexts && LFF.ErrorTexts.text( target, 'places_full' ) ) || ( i18n.placesChosenFull || '{option}' ).replace( '{option}', control.value ) ) : '' );
			} else if ( ! chosen && 'OPTION' !== control.tagName && 'function' === typeof control.setCustomValidity ) {
				control.setCustomValidity( '' );
			}
		} );

		this.checkQuantity();
	};

	/**
	 * Testo dei posti accanto all'opzione: uno span nell'etichetta (letto con il nome dell'opzione), oppure tra
	 * parentesi nel testo di un'opzione di Select.
	 *
	 * @param {HTMLElement} control Input o option.
	 * @param {string}      text    Testo, vuoto per toglierlo.
	 * @return {void}
	 */
	Field.prototype.decorate = function ( control, text ) {
		if ( 'OPTION' === control.tagName ) {
			if ( ! control.hasAttribute( 'data-lf-places-label' ) ) {
				control.setAttribute( 'data-lf-places-label', control.textContent );
			}

			control.textContent = control.getAttribute( 'data-lf-places-label' ) + ( text ? ' (' + text + ')' : '' );

			return;
		}

		var label = control.closest( 'label' );
		var span = label ? label.querySelector( '.logicoo-form-places-left' ) : null;

		if ( ! label ) {
			return;
		}

		if ( ! span ) {
			span = document.createElement( 'span' );
			span.className = 'logicoo-form-places-left';
			label.appendChild( span );
		}

		span.textContent = text;
		span.hidden = '' === text;
		span.classList.toggle( 'is-full', text === ( i18n.placesFull || 'Full' ) );
	};

	Field.prototype.checkQuantity = function () {
		if ( ! this.qtyInput || 'function' !== typeof this.qtyInput.setCustomValidity ) {
			return;
		}

		var self = this;
		var lefts = [];
		var anyChosen = false;

		this.controls().forEach( function ( control ) {
			var chosen = 'OPTION' === control.tagName ? control.selected : control.checked;
			var left = self.lefts[ control.value ];

			anyChosen = anyChosen || chosen;

			if ( chosen && 'number' === typeof left ) {
				lefts.push( left );
			}
		} );

		// Senza una scelta la quantità non prende posti (come `Places\Demand` sul server).
		var max = anyChosen ? quantityMax( lefts, this.dayLeft ) : null;
		var value = parseInt( this.qtyInput.value, 10 );
		var message = '';

		if ( null !== max && max > 0 && ! isNaN( value ) && value > max ) {
			message = ( LFF.ErrorTexts && LFF.ErrorTexts.text( this.qtyInput, 'places_qty' ) ) ||
				( 1 === max ? ( i18n.placesQuantityMaxOne || '' ) : ( i18n.placesQuantityMax || '{n}' ).replace( '{n}', String( max ) ) );
		}

		this.qtyInput.setCustomValidity( message );
	};

	/**
	 * @param {HTMLElement} root    Form.
	 * @param {Object[]}    configs Configurazione dei campi di primo livello.
	 * @return {void}
	 */
	function init( root, configs ) {
		( configs || [] ).forEach( function ( cfg ) {
			if ( cfg && cfg.places ) {
				new Field( root, cfg ); // eslint-disable-line no-new
			}
		} );
	}

	LFF.Places = {
		init: init,
		logic: {
			optionText: optionText,
			quantityMax: quantityMax
		}
	};
} )( window.LogicooFormFrontend );
