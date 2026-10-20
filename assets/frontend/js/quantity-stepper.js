/**
 * Formulario frontend — enhancement pulsanti +/− per il campo quantità.
 *
 * L'`<input type="number">` nativo (`Fields\QuantityField::render()`) non è
 * mai `readonly` lato server (correzione di accessibilità REQ-T-05): resta
 * sempre modificabile direttamente da tastiera, con o senza questo
 * enhancement. I pulsanti aggiunti qui sono un ulteriore modo di interagire
 * con lo stesso input, mai un sostituto.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	var i18n = ( window.LogicooFormFrontendData && window.LogicooFormFrontendData.i18n ) || {};

	/**
	 * @param {HTMLInputElement} input Input `type="number"` nativo.
	 * @return {void}
	 */
	function enhance( input ) {
		if ( input.dataset.logicooFormEnhanced ) {
			return;
		}

		input.dataset.logicooFormEnhanced = '1';

		var wrapper = document.createElement( 'span' );
		wrapper.className = 'logicoo-form-quantity-stepper';
		input.insertAdjacentElement( 'beforebegin', wrapper );

		var decrease = makeButton( '−', i18n.quantityDecrease || 'Decrease' );
		var increase = makeButton( '+', i18n.quantityIncrease || 'Increase' );

		wrapper.appendChild( decrease );
		wrapper.appendChild( input );
		wrapper.appendChild( increase );

		decrease.addEventListener( 'click', function () {
			step( input, -1 );
		} );

		increase.addEventListener( 'click', function () {
			step( input, 1 );
		} );

		input.addEventListener( 'input', function () {
			updateButtons( input, decrease, increase );
		} );

		updateButtons( input, decrease, increase );
	}

	/**
	 * @param {string} label     Testo visibile del pulsante.
	 * @param {string} ariaLabel Etichetta accessibile.
	 * @return {HTMLButtonElement}
	 */
	function makeButton( label, ariaLabel ) {
		var button = document.createElement( 'button' );

		button.type = 'button';
		button.className = 'logicoo-form-quantity-stepper-btn';
		button.textContent = label;
		button.setAttribute( 'aria-label', ariaLabel );

		return button;
	}

	/**
	 * @param {HTMLInputElement} input     Input quantità.
	 * @param {number}           direction `1` o `-1`.
	 * @return {void}
	 */
	function step( input, direction ) {
		var stepValue = parseFloat( input.step ) || 1;
		var current   = parseFloat( input.value );

		if ( isNaN( current ) ) {
			current = 0;
		}

		var next = current + ( direction * stepValue );

		if ( '' !== input.min && next < parseFloat( input.min ) ) {
			next = parseFloat( input.min );
		}

		if ( '' !== input.max && next > parseFloat( input.max ) ) {
			next = parseFloat( input.max );
		}

		input.value = String( next );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	/**
	 * @param {HTMLInputElement}    input    Input quantità.
	 * @param {HTMLButtonElement}   decrease Pulsante "−".
	 * @param {HTMLButtonElement}   increase Pulsante "+".
	 * @return {void}
	 */
	function updateButtons( input, decrease, increase ) {
		var value = parseFloat( input.value );

		decrease.disabled = '' !== input.min && ! isNaN( value ) && value <= parseFloat( input.min );
		increase.disabled = '' !== input.max && ! isNaN( value ) && value >= parseFloat( input.max );
	}

	/**
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {void}
	 */
	function init( rootEl ) {
		rootEl.querySelectorAll( '.logicoo-form-quantity-input' ).forEach( enhance );
	}

	LFF.QuantityStepper = {
		init: init,
		initIn: init
	};
} )( window.LogicooFormFrontend );
