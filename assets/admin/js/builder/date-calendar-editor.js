/**
 * Costruttore di Formulario — regole del calendario del campo Data (BK-001…BK-008, docs/ARCHITECTURE.md §56.2).
 *
 * Editor proprio, come quello degli scaglioni (`options-editor.js`): `fields.js` stampa il contenitore
 * `#logicoo-form-date-calendar-container` quando "Input" è "Calendar" e chiama `render()`. Ogni modifica va nello
 * stato con `LFB.State.updateFieldProperty()`; il pannello si ridisegna e `render.js` rimette il fuoco sul controllo
 * (firma da `data-role` e `data-index`). Le date restano ISO `aaaa-mm-gg` (`<input type="date">`), come le legge
 * `Validation\Rules\DateCalendarRules` sul server, che normalizza comunque tutto.
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB ) {
	'use strict';

	var esc = LFB.escapeHtml;
	var escAttr = LFB.escapeAttr;
	var MAX_EXCLUSIONS = 200;
	var MAX_DAYS = 3660;
	var ISO = /^\d{4}-\d{2}-\d{2}$/;

	function flag( value ) {
		return true === value || 'true' === value || 1 === value || '1' === value;
	}

	function iso( value ) {
		return ISO.test( value || '' ) ? value : '';
	}

	function days( value ) {
		var n = parseInt( value, 10 );

		return isNaN( n ) ? 0 : Math.max( 0, Math.min( MAX_DAYS, n ) );
	}

	/**
	 * BK-007: passando a "Calendar", il vecchio limite "dopo/prima di una data" diventa prima data o orizzonte fisso.
	 * Solo se le regole nuove non sono mai state salvate; il limite resta per un eventuale ritorno a "Typed".
	 *
	 * @param {Object} field Campo Data.
	 * @return {Object} Proprietà da scrivere nello stato (vuoto se non c'è nulla da convertire).
	 */
	function legacyPatch( field ) {
		if ( Object.prototype.hasOwnProperty.call( field, 'date_horizon_type' ) || Object.prototype.hasOwnProperty.call( field, 'date_start' ) ) {
			return {};
		}

		var limit = iso( field.date_limit_value );

		if ( ! flag( field.date_limit_enabled ) || ! limit ) {
			return {};
		}

		return 'before' === field.date_limit_type
			? { date_horizon_type: 'date', date_horizon_value: limit }
			: { date_start: limit };
	}

	function weekdayNames() {
		var names = LFB.cfg.i18n.calWeekdays || [];
		var first = parseInt( LFB.cfg.startOfWeek, 10 ) || 0;
		var out = [];

		for ( var i = 0; i < 7; i++ ) {
			var day = ( first + i ) % 7;

			out.push( [ day, names[ day ] || String( day ) ] );
		}

		return out;
	}

	function numberInput( id, role, value, labelText, hint ) {
		return '<div class="logicoo-form-settings-field"><label for="' + escAttr( id ) + '">' + esc( labelText ) + '</label>' +
			'<input type="number" min="0" max="' + MAX_DAYS + '" step="1" id="' + escAttr( id ) + '" data-role="' + role + '" value="' + escAttr( String( value ) ) + '"' +
			( hint ? ' aria-describedby="' + escAttr( id + '-hint' ) + '"' : '' ) + '>' +
			( hint ? '<p class="description" id="' + escAttr( id + '-hint' ) + '">' + esc( hint ) + '</p>' : '' ) + '</div>';
	}

	function dateInput( id, role, value, labelText ) {
		return '<div class="logicoo-form-settings-field"><label for="' + escAttr( id ) + '">' + esc( labelText ) + '</label>' +
			'<input type="date" id="' + escAttr( id ) + '" data-role="' + role + '" value="' + escAttr( iso( value ) ) + '"></div>';
	}

	function html( field ) {
		var i18n = LFB.cfg.i18n;
		var p = 'logicoo-form-cal-' + field.id;
		var off = ( field.date_weekdays_off || [] ).map( Number );
		var exclusions = Array.isArray( field.date_exclusions ) ? field.date_exclusions : [];
		var horizonType = -1 !== [ 'days', 'date' ].indexOf( field.date_horizon_type ) ? field.date_horizon_type : 'none';
		var range = flag( field.date_range );
		var out = '';

		// BK-004 — giorni della settimana esclusi, dal primo giorno della settimana del sito.
		out += '<fieldset class="logicoo-form-settings-field logicoo-form-cal-weekdays"><legend>' + esc( i18n.calWeekdaysOff ) + '</legend>';

		weekdayNames().forEach( function ( pair ) {
			out += '<label><input type="checkbox" data-role="cal-weekday" value="' + pair[ 0 ] + '"' + ( -1 !== off.indexOf( pair[ 0 ] ) ? ' checked' : '' ) + '> ' + esc( pair[ 1 ] ) + '</label> ';
		} );

		out += '</fieldset>';

		// BK-006 — preavviso e ora limite.
		out += numberInput( p + '-notice', 'cal-notice-days', days( field.date_notice_days ), i18n.calNoticeDays, i18n.calNoticeDaysHint );
		out += '<div class="logicoo-form-settings-field"><label for="' + escAttr( p + '-cutoff' ) + '">' + esc( i18n.calCutoff ) + '</label>' +
			'<input type="time" id="' + escAttr( p + '-cutoff' ) + '" data-role="cal-cutoff" value="' + escAttr( /^\d{2}:\d{2}$/.test( field.date_notice_cutoff || '' ) ? field.date_notice_cutoff : '' ) + '" aria-describedby="' + escAttr( p + '-cutoff-hint' ) + '">' +
			'<p class="description" id="' + escAttr( p + '-cutoff-hint' ) + '">' + esc( i18n.calCutoffHint ) + '</p></div>';

		// BK-007 — prima data e orizzonte.
		out += dateInput( p + '-start', 'cal-start', field.date_start, i18n.calStart );
		out += '<div class="logicoo-form-settings-field"><label for="' + escAttr( p + '-horizon' ) + '">' + esc( i18n.calHorizon ) + '</label>' +
			'<select id="' + escAttr( p + '-horizon' ) + '" data-role="cal-horizon-type">' +
			[ [ 'none', i18n.calHorizonNone ], [ 'days', i18n.calHorizonDays ], [ 'date', i18n.calHorizonDate ] ].map( function ( o ) {
				return '<option value="' + o[ 0 ] + '"' + ( o[ 0 ] === horizonType ? ' selected' : '' ) + '>' + esc( o[ 1 ] ) + '</option>';
			} ).join( '' ) + '</select></div>';

		if ( 'days' === horizonType ) {
			out += numberInput( p + '-horizon-days', 'cal-horizon-days', days( field.date_horizon_value ), i18n.calHorizonDaysValue, '' );
		} else if ( 'date' === horizonType ) {
			out += dateInput( p + '-horizon-date', 'cal-horizon-date', field.date_horizon_value, i18n.calHorizonDateValue );
		}

		// BK-005 — date escluse, singole o intervalli, facoltativamente ogni anno.
		out += '<fieldset class="logicoo-form-settings-field logicoo-form-cal-exclusions"><legend>' + esc( i18n.calExclusions ) + '</legend>';

		exclusions.forEach( function ( row, index ) {
			var n = index + 1;
			var rowId = p + '-exc-' + index;

			out += '<div class="logicoo-form-cal-exclusion" data-index="' + index + '" role="group" aria-label="' + escAttr( i18n.calExclusionN.replace( '%d', n ) ) + '">' +
				'<label for="' + escAttr( rowId + '-from' ) + '">' + esc( i18n.calExclusionFrom ) + '</label>' +
				'<input type="date" id="' + escAttr( rowId + '-from' ) + '" data-role="cal-exc-from" value="' + escAttr( iso( row && row.from ) ) + '">' +
				'<label for="' + escAttr( rowId + '-to' ) + '">' + esc( i18n.calExclusionTo ) + '</label>' +
				'<input type="date" id="' + escAttr( rowId + '-to' ) + '" data-role="cal-exc-to" value="' + escAttr( iso( row && row.to ) ) + '">' +
				'<label><input type="checkbox" data-role="cal-exc-yearly"' + ( row && flag( row.yearly ) ? ' checked' : '' ) + '> ' + esc( i18n.calExclusionYearly ) + '</label> ' +
				'<button type="button" class="button-link button-link-delete" data-role="cal-exc-remove">' + esc( i18n.calExclusionRemove ) +
				'<span class="screen-reader-text"> ' + esc( i18n.calExclusionN.replace( '%d', n ) ) + '</span></button>' +
				'</div>';
		} );

		var full = exclusions.length >= MAX_EXCLUSIONS;

		out += '<p class="description" id="' + escAttr( p + '-exc-count' ) + '">' + esc( i18n.calExclusionsCount.replace( '%1$d', exclusions.length ).replace( '%2$d', MAX_EXCLUSIONS ) ) + '</p>' +
			'<button type="button" class="button" data-role="cal-exc-add" aria-describedby="' + escAttr( p + '-exc-count' ) + '"' + ( full ? ' aria-disabled="true"' : '' ) + '>' + esc( i18n.calExclusionAdd ) + '</button>' +
			'</fieldset>';

		// BK-008 — intervallo di date.
		out += '<div class="logicoo-form-settings-field"><label><input type="checkbox" data-role="cal-range"' + ( range ? ' checked' : '' ) + '> ' + esc( i18n.calRange ) + '</label></div>';

		if ( range ) {
			var unit = 'days' === field.date_range_unit ? 'days' : 'nights';

			out += '<div class="logicoo-form-settings-field"><label for="' + escAttr( p + '-unit' ) + '">' + esc( i18n.calRangeUnit ) + '</label>' +
				'<select id="' + escAttr( p + '-unit' ) + '" data-role="cal-range-unit">' +
				'<option value="nights"' + ( 'nights' === unit ? ' selected' : '' ) + '>' + esc( i18n.calRangeNights ) + '</option>' +
				'<option value="days"' + ( 'days' === unit ? ' selected' : '' ) + '>' + esc( i18n.calRangeDays ) + '</option>' +
				'</select></div>';
			out += numberInput( p + '-min', 'cal-range-min', days( field.date_range_min ), i18n.calRangeMin, i18n.calRangeZeroHint );
			out += numberInput( p + '-max', 'cal-range-max', days( field.date_range_max ), i18n.calRangeMax, i18n.calRangeZeroHint );

			if ( 'nights' === unit ) {
				out += '<div class="logicoo-form-settings-field"><label><input type="checkbox" data-role="cal-range-checkout"' + ( flag( field.date_range_checkout_on_excluded ) ? ' checked' : '' ) + '> ' + esc( i18n.calRangeCheckout ) + '</label></div>';
			}
		}

		return out;
	}

	// Riga appena aggiunta: dopo il ridisegno il fuoco va al suo "From" (dopo il ripristino generico di `render.js`).
	var focusNewRow = null;

	function render( container, field ) {
		container.innerHTML = html( field );

		if ( focusNewRow && focusNewRow.field === field.id ) {
			var newFrom = container.querySelector( '[data-index="' + focusNewRow.index + '"] [data-role="cal-exc-from"]' );

			focusNewRow = null;

			if ( newFrom ) {
				setTimeout( function () {
					newFrom.focus();
				}, 0 );
			}
		}

		var set = function ( key, value ) {
			LFB.State.updateFieldProperty( field.id, key, value );
		};

		var exclusions = function () {
			return ( Array.isArray( field.date_exclusions ) ? field.date_exclusions : [] ).map( function ( row ) {
				return { from: iso( row && row.from ), to: iso( row && row.to ), yearly: !! ( row && flag( row.yearly ) ) };
			} );
		};

		container.addEventListener( 'change', function ( event ) {
			var target = event.target;
			var role = target.getAttribute( 'data-role' );
			var rowEl = target.closest( '[data-index]' );
			var index = rowEl ? parseInt( rowEl.getAttribute( 'data-index' ), 10 ) : -1;
			var rows;

			switch ( role ) {
				case 'cal-weekday':
					set( 'date_weekdays_off', Array.prototype.filter.call( container.querySelectorAll( '[data-role="cal-weekday"]' ), function ( box ) {
						return box.checked;
					} ).map( function ( box ) {
						return parseInt( box.value, 10 );
					} ).sort() );
					break;
				case 'cal-notice-days':
					set( 'date_notice_days', days( target.value ) );
					break;
				case 'cal-cutoff':
					set( 'date_notice_cutoff', /^\d{2}:\d{2}$/.test( target.value ) ? target.value : '' );
					break;
				case 'cal-start':
					set( 'date_start', iso( target.value ) );
					break;
				case 'cal-horizon-type':
					set( 'date_horizon_type', target.value );
					set( 'date_horizon_value', '' );
					break;
				case 'cal-horizon-days':
					set( 'date_horizon_value', String( days( target.value ) ) );
					break;
				case 'cal-horizon-date':
					set( 'date_horizon_value', iso( target.value ) );
					break;
				case 'cal-exc-from':
				case 'cal-exc-to':
				case 'cal-exc-yearly':
					rows = exclusions();

					if ( rows[ index ] ) {
						rows[ index ][ { 'cal-exc-from': 'from', 'cal-exc-to': 'to', 'cal-exc-yearly': 'yearly' }[ role ] ] = 'cal-exc-yearly' === role ? target.checked : iso( target.value );
						set( 'date_exclusions', rows );
					}
					break;
				case 'cal-range':
					set( 'date_range', target.checked );
					break;
				case 'cal-range-unit':
					set( 'date_range_unit', 'days' === target.value ? 'days' : 'nights' );
					break;
				case 'cal-range-min':
					set( 'date_range_min', days( target.value ) );
					break;
				case 'cal-range-max':
					set( 'date_range_max', days( target.value ) );
					break;
				case 'cal-range-checkout':
					set( 'date_range_checkout_on_excluded', target.checked );
					break;
			}
		} );

		container.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-role="cal-exc-add"], [data-role="cal-exc-remove"]' );

			if ( ! button ) {
				return;
			}

			var rows = exclusions();

			if ( 'cal-exc-add' === button.getAttribute( 'data-role' ) ) {
				if ( rows.length >= MAX_EXCLUSIONS ) {
					return;
				}

				rows.push( { from: '', to: '', yearly: false } );
				focusNewRow = { field: field.id, index: rows.length - 1 };
			} else {
				rows.splice( parseInt( button.closest( '[data-index]' ).getAttribute( 'data-index' ), 10 ), 1 );
			}

			set( 'date_exclusions', rows );
		} );
	}

	LFB.DateCalendarEditor = {
		render: render,
		legacyPatch: legacyPatch,
		html: html
	};
} )( window.LogicooFormBuilder );
