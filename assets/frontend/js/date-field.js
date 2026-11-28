/**
 * Formulario frontend — auto-formattazione del campo data manuale
 * e validazione client di "data reale"/"limite di data".
 *
 * Inserisce automaticamente i separatori mentre l'utente digita in un campo
 * `Fields\DateManualField`, nel formato configurato sul campo (`date_format`
 * — CD-001: gg/mm/aaaa di default, mm/gg/aaaa,
 * aaaa-mm-gg — letto da `data-logicoo-form-date-format` sull'input,
 * scritto da `Fields\DateManualField::render()`).
 *
 * **Mirror JS di `Validation\Rules\RealDateRule`/`DateLimitRule`** (via
 * `setCustomValidity()`, stesso principio già in uso per il blocco lato
 * client dell'overflow a scaglioni — `form-core.js::updateTierOverflowValidity()`,
 * SC-004): il `pattern` HTML nativo controlla solo il formato
 * (separatori/cifre); "è una data di calendario reale" (rifiuta es.
 * 31/02/2026) e "rispetta il limite prima/dopo configurato" si calcolano
 * qui con lo stesso esito del server. `validation.js::validateScope()`,
 * invocata a ogni cambio pagina oltre che all'invio, considera un
 * `customValidity` non vuoto come non valido: su un formulario
 * multi-pagina l'errore compare sulla pagina del campo, non solo su
 * "Invia". La validazione server-side resta autorevole.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	var i18n = ( window.LogicooFormFrontendData && window.LogicooFormFrontendData.i18n ) || {};

	/**
	 * Stesso elenco di formati di `Validation\Rules\DateFormatSupport`
	 * lato PHP — `sizes` sono i gruppi di cifre nell'ordine di digitazione,
	 * sempre 8 cifre totali per tutti e 3 i formati supportati.
	 */
	var FORMATS = {
		'd/m/Y': { sizes: [ 2, 2, 4 ], separator: '/' },
		'm/d/Y': { sizes: [ 2, 2, 4 ], separator: '/' },
		'Y-m-d': { sizes: [ 4, 2, 2 ], separator: '-' }
	};

	/**
	 * @param {string} format Valore grezzo di `data-logicoo-form-date-format`/`field.date_format`.
	 * @return {{sizes: number[], separator: string}}
	 */
	function resolveFormat( format ) {
		return FORMATS[ format ] || FORMATS[ 'd/m/Y' ];
	}

	/**
	 * @param {string} digits Sequenza di sole cifre (già troncata a 8).
	 * @param {{sizes: number[], separator: string}} spec Formato risolto.
	 * @return {string}
	 */
	function formatDigits( digits, spec ) {
		var parts = [];
		var pos   = 0;

		spec.sizes.forEach( function ( size ) {
			if ( digits.length > pos ) {
				parts.push( digits.substring( pos, pos + size ) );
				pos += size;
			}
		} );

		return parts.join( spec.separator );
	}

	/**
	 * Stessa identica regex di `Validation\Rules\DateFormatSupport::regex()`
	 * lato PHP (senza gli ancoraggi `^…$`, già impliciti in un `test()` su
	 * tutto il valore).
	 *
	 * @param {string} format Uno dei 3 formati supportati.
	 * @return {RegExp}
	 */
	function formatRegex( format ) {
		return 'Y-m-d' === format ? /^\d{4}-\d{2}-\d{2}$/ : /^\d{2}\/\d{2}\/\d{4}$/;
	}

	/**
	 * Equivalente JS di `checkdate()` (PHP) — nessuna libreria data
	 * disponibile lato frontend, e usare il costruttore `Date` nativo
	 * "correggerebbe" silenziosamente un giorno fuori range (es. 31 febbraio
	 * diventa 3 marzo) invece di segnalarlo come non valido.
	 *
	 * @param {number} day   Giorno (1-31).
	 * @param {number} month Mese (1-12).
	 * @param {number} year  Anno a 4 cifre.
	 * @return {boolean}
	 */
	function isRealDate( day, month, year ) {
		if ( ! month || month < 1 || month > 12 || ! day || day < 1 ) {
			return false;
		}

		var leap = ( 0 === year % 4 && 0 !== year % 100 ) || 0 === year % 400;
		var days = [ 31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];

		return day <= days[ month - 1 ];
	}

	/**
	 * Stessa identica logica posizionale di `Validation\Rules\DateFormatSupport::extract()`.
	 *
	 * @param {string} value  Valore testuale, già conforme a `formatRegex( format )`.
	 * @param {string} format Uno dei 3 formati supportati.
	 * @param {{separator: string}} spec Formato risolto (per il separatore).
	 * @return {{day: number, month: number, year: number}}
	 */
	function extractParts( value, format, spec ) {
		var raw = value.split( spec.separator ).map( function ( part ) {
			return parseInt( part, 10 );
		} );

		if ( 'm/d/Y' === format ) {
			return { day: raw[ 1 ], month: raw[ 0 ], year: raw[ 2 ] };
		}

		if ( 'Y-m-d' === format ) {
			return { day: raw[ 2 ], month: raw[ 1 ], year: raw[ 0 ] };
		}

		return { day: raw[ 0 ], month: raw[ 1 ], year: raw[ 2 ] };
	}

	/**
	 * @param {number} n Numero a 1 o 2 cifre.
	 * @return {string}
	 */
	function pad2( n ) {
		return ( '0' + n ).slice( -2 );
	}

	/**
	 * VE — testo del catalogo nella pagina per l'input (`error-texts.js`), `''` se assente: si usa allora la stringa
	 * passata al JavaScript, come prima.
	 *
	 * @param {HTMLInputElement} input Input del campo data.
	 * @param {string}           code  Codice.
	 * @return {string}
	 */
	function catalogueText( input, code ) {
		return LFF.ErrorTexts ? LFF.ErrorTexts.text( input, code ) : '';
	}

	/**
	 * Ricalcola `setCustomValidity()` sull'input in base allo stato corrente
	 * del suo valore — va richiamata ad ogni digitazione (`customValidity` è
	 * sticky, non si annulla da sola, stesso principio già documentato per
	 * `updateTierOverflowValidity()` in `form-core.js`).
	 *
	 * @param {HTMLInputElement} input Input del campo data.
	 * @param {Object}           field Voce `fieldConfigs` per questo campo (`FormRenderer::render_field_config()`).
	 * @return {void}
	 */
	function updateValidity( input, field ) {
		var value = input.value.trim();

		if ( '' === value ) {
			input.setCustomValidity( '' );
			return;
		}

		// BK-008: un intervallo lo controlla per intero il calendario (formato delle due date compreso).
		if ( field.calendar && field.calendar.range && LFF.DateCalendar ) {
			input.setCustomValidity( LFF.DateCalendar.validity( input, field ) );
			return;
		}

		var format = field.date_format;

		if ( ! formatRegex( format ).test( value ) ) {
			// Formato non ancora valido: già segnalato dal `pattern` HTML
			// nativo dell'input (CD-001) — nessun messaggio
			// duplicato qui, e nessun controllo "data reale"/"limite"
			// possibile su un valore che non si può ancora interpretare.
			input.setCustomValidity( '' );
			return;
		}

		var spec  = resolveFormat( format );
		var parts = extractParts( value, format, spec );

		if ( field.date_check_valid && ! isRealDate( parts.day, parts.month, parts.year ) ) {
			input.setCustomValidity(
				catalogueText( input, 'real_date' ) ||
				( i18n.dateInvalidReal || 'The field "{field}" must contain a real, valid date.' ).replace( '{field}', field.label || '' )
			);

			return;
		}

		if ( field.date_limit_enabled ) {
			var limitRaw = String( field.date_limit_value || '' ).split( '-' ).map( function ( part ) {
				return parseInt( part, 10 );
			} );

			if ( 3 === limitRaw.length && isRealDate( limitRaw[ 2 ], limitRaw[ 1 ], limitRaw[ 0 ] ) ) {
				var enteredTs = Date.UTC( parts.year, parts.month - 1, parts.day );
				var limitTs   = Date.UTC( limitRaw[ 0 ], limitRaw[ 1 ] - 1, limitRaw[ 2 ] );
				// Sempre gg/mm/aaaa nel messaggio, indipendentemente da
				// `date_format` — stessa scelta di `DateLimitRule::check()`
				// lato PHP (`date_i18n( 'd/m/Y', $limit_ts )`).
				var limitDisplay = pad2( limitRaw[ 2 ] ) + '/' + pad2( limitRaw[ 1 ] ) + '/' + limitRaw[ 0 ];

				if ( 'before' === field.date_limit_type && enteredTs > limitTs ) {
					input.setCustomValidity(
						catalogueText( input, 'date_limit' ) ||
						( i18n.dateLimitBefore || 'The field "{field}" must contain a date earlier than {date}.' )
							.replace( '{field}', field.label || '' )
							.replace( '{date}', limitDisplay )
					);

					return;
				}

				if ( 'after' === field.date_limit_type && enteredTs < limitTs ) {
					input.setCustomValidity(
						catalogueText( input, 'date_limit' ) ||
						( i18n.dateLimitAfter || 'The field "{field}" must contain a date later than {date}.' )
							.replace( '{field}', field.label || '' )
							.replace( '{date}', limitDisplay )
					);

					return;
				}
			}
		}

		// BK-010: in modalità "Calendar" le regole del calendario sostituiscono il limite di data.
		if ( field.calendar && LFF.DateCalendar ) {
			input.setCustomValidity( LFF.DateCalendar.validity( input, field ) );
			return;
		}

		input.setCustomValidity( '' );
	}

	/**
	 * Intervallo (BK-008): le prime 8 cifre fanno la data di inizio, le altre 8 quella di fine, separate da " – ".
	 *
	 * @param {string} digits Sole cifre digitate (al massimo 16).
	 * @param {Object} spec   Formato (`resolveFormat()`).
	 * @return {string}
	 */
	function formatRangeDigits( digits, spec ) {
		var start = formatDigits( digits.substring( 0, 8 ), spec );

		return digits.length > 8 ? start + ' – ' + formatDigits( digits.substring( 8, 16 ), spec ) : start;
	}

	/**
	 * @param {HTMLInputElement} input Input del campo data.
	 * @param {Object|undefined} field Voce `fieldConfigs` corrispondente, se trovata.
	 * @return {void}
	 */
	function enhance( input, field ) {
		if ( input.dataset.logicooFormEnhanced ) {
			return;
		}

		input.dataset.logicooFormEnhanced = '1';

		var spec  = resolveFormat( input.dataset.logicooFormDateFormat );
		var range = 'range' === input.dataset.logicooFormDateInput;

		input.addEventListener( 'input', function () {
			var digits   = input.value.replace( /\D/g, '' ).substring( 0, range ? 16 : 8 );
			var atEnd    = input.selectionStart === input.value.length;
			input.value  = range ? formatRangeDigits( digits, spec ) : formatDigits( digits, spec );

			if ( atEnd ) {
				input.setSelectionRange( input.value.length, input.value.length );
			}

			if ( field ) {
				updateValidity( input, field );
			}
		} );
	}

	/**
	 * @param {HTMLElement} rootEl       Contenitore `.logicoo-form`.
	 * @param {Object[]}    fieldConfigs Configurazione dei campi (`FormRenderer::render_field_config()`), per i controlli "data reale"/"limite".
	 * @return {void}
	 */
	function init( rootEl, fieldConfigs ) {
		var byId = {};

		( fieldConfigs || [] ).forEach( function ( field ) {
			if ( 'datemanual' === field.type ) {
				byId[ field.id ] = field;
			}
		} );

		rootEl.querySelectorAll( '.logicoo-form-field--datemanual .logicoo-form-input' ).forEach( function ( input ) {
			var wrapper = input.closest( '[data-logicoo-form-field]' );
			var fieldId = wrapper ? wrapper.getAttribute( 'data-logicoo-form-field' ) : '';
			var field   = byId[ fieldId ];

			enhance( input, field );

			// BK-002/BK-012: pulsante e calendario, anche nelle righe aggiunte ai gruppi.
			if ( field && field.calendar && LFF.DateCalendar ) {
				LFF.DateCalendar.attach( input, field );
			}

			if ( field ) {
				updateValidity( input, field );
			}
		} );
	}

	LFF.DateField = {
		init: init,
		initIn: init
	};
} )( window.LogicooFormFrontend );
