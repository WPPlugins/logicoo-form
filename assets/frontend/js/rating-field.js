/**
 * Formulario frontend — enhancement JS del campo "Valutazione", modalità
 * "Sistema voto" (slider).
 *
 * La modalità "Sistema a stelle" non ha bisogno di alcun JS (interamente
 * CSS-driven, vedi `assets/frontend/css/base.css`) — questo file esiste solo
 * per la modalità slider: `Fields\RatingField::render_slider()` rende
 * l'`<output>` col valore numerico già `hidden`, mai un numero mostrato
 * senza essere tenuto sincronizzato (più onesto nessun numero che uno
 * sbagliato mentre l'utente trascina lo slider senza che nulla lo aggiorni).
 * Qui lo si rivela e lo si tiene sincronizzato a ogni movimento. Lo slider
 * nativo resta comunque interamente funzionante — valore inviato incluso —
 * anche se questo script non viene eseguito.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	/**
	 * @param {HTMLElement} wrapper Contenitore `.logicoo-form-rating--slider`.
	 * @return {void}
	 */
	function enhance( wrapper ) {
		var input  = wrapper.querySelector( '.logicoo-form-rating-slider-input' );
		var output = wrapper.querySelector( '.logicoo-form-rating-slider-value' );

		if ( ! input || ! output || input.dataset.lfReady ) {
			return;
		}

		input.dataset.lfReady = '1';

		output.hidden = false;
		output.textContent = input.value;

		input.addEventListener( 'input', function () {
			output.textContent = input.value;
		} );
	}

	/**
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {void}
	 */
	function init( rootEl ) {
		rootEl.querySelectorAll( '.logicoo-form-rating--slider' ).forEach( enhance );
	}

	LFF.RatingField = {
		init: init,
		initIn: init
	};
} )( window.LogicooFormFrontend );
