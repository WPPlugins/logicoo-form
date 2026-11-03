/**
 * Formulario frontend — logica condizionale (porting JS di Conditions\ConditionEvaluator).
 *
 * Stesso contratto dati (`cond_logic`/`conditions[]`, ciascuna con
 * `target`/`type`/`val`) e stessi 6 operatori del lato PHP
 * (`src/Conditions/ConditionEvaluator.php`): nessun modo pratico di
 * condividere codice eseguibile tra i due lati in un plugin WordPress
 * classico (docs/ARCHITECTURE.md §4.8), quindi i vettori condivisi di
 * `tests/fixtures/parity/` verificano che diano gli stessi esiti (M-06).
 *
 * Nessuna dipendenza da altri moduli: usato sia da `validation.js` (per
 * saltare i campi nascosti) sia da `form-core.js` (per mostrare/nascondere i
 * campi ad ogni cambiamento di valore).
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	/**
	 * @param {*} value Valore (stringa, array, o oggetto sub_id => valore per text2col).
	 * @return {boolean}
	 */
	function isFilled( value ) {
		if ( Array.isArray( value ) ) {
			return value.some( function ( item ) {
				return '' !== String( item ).trim();
			} );
		}

		if ( value && 'object' === typeof value ) {
			return Object.keys( value ).some( function ( key ) {
				return '' !== String( value[ key ] ).trim();
			} );
		}

		return '' !== String( null === value || undefined === value ? '' : value ).trim();
	}

	/**
	 * @param {*} value Valore (stringa, array, o oggetto).
	 * @return {string[]}
	 */
	function toHaystacks( value ) {
		if ( Array.isArray( value ) ) {
			return value.map( function ( item ) {
				return String( item ).trim();
			} );
		}

		if ( value && 'object' === typeof value ) {
			return Object.keys( value ).map( function ( key ) {
				return String( value[ key ] ).trim();
			} );
		}

		return [ String( null === value || undefined === value ? '' : value ).trim() ];
	}

	/**
	 * @param {*}      value    Valore inviato.
	 * @param {string} rawList  Lista di valori ammessi, separati da virgola.
	 * @return {boolean}
	 */
	function valueInList( value, rawList ) {
		var needles = String( rawList || '' )
			.split( ',' )
			.map( function ( item ) {
				return item.trim();
			} )
			.filter( function ( item ) {
				return '' !== item;
			} );

		if ( 0 === needles.length ) {
			return false;
		}

		var haystacks = toHaystacks( value );

		for ( var i = 0; i < haystacks.length; i++ ) {
			if ( '' !== haystacks[ i ] && -1 !== needles.indexOf( haystacks[ i ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * M-06, D-12 — copia esatta di `Support\NumberNormalizer::parse()` (stessi vettori di prova in
	 * `tests/fixtures/parity/numbers.json`): spazi tolti; con `,` e `.` l'ultimo è il decimale;
	 * con uno solo, è il decimale e compare una volta; unità ed esponenziali non sono numeri.
	 *
	 * @param {*} raw Valore inviato.
	 * @return {number|null}
	 */
	function parseNumber( raw ) {
		if ( 'number' === typeof raw ) {
			return isFinite( raw ) ? raw : null;
		}

		if ( 'string' !== typeof raw ) {
			return null;
		}

		var value = raw.replace( /[\s  ]+/g, '' );

		if ( ! /^[+-]?[0-9.,]*[0-9][0-9.,]*$/.test( value ) ) {
			return null;
		}

		var lastComma = value.lastIndexOf( ',' );
		var lastDot = value.lastIndexOf( '.' );
		var decimal;

		if ( -1 !== lastComma && -1 !== lastDot ) {
			decimal = lastComma > lastDot ? ',' : '.';
			value = value.split( ',' === decimal ? '.' : ',' ).join( '' );
		} else {
			decimal = -1 !== lastComma ? ',' : '.';
		}

		if ( value.split( decimal ).length - 1 > 1 ) {
			return null;
		}

		value = value.replace( decimal, '.' );

		if ( ! /^[+-]?([0-9]+(\.[0-9]*)?|\.[0-9]+)$/.test( value ) ) {
			return null;
		}

		return parseFloat( value );
	}

	/**
	 * Copia di `Support\NumberNormalizer::round_half_up()`: mezzo lontano da zero, passando dalla forma
	 * decimale a 15 cifre significative (`toExponential( 14 )`), così `1.005` arrotonda a `1.01` e
	 * `1101.995` a `1102` come in PHP.
	 *
	 * @param {number} number   Numero.
	 * @param {number} decimals Cifre decimali (0–10).
	 * @return {number}
	 */
	function roundHalfUp( number, decimals ) {
		decimals = Math.max( 0, Math.min( 10, decimals ) );

		var parts = Math.abs( number ).toExponential( 14 ).split( 'e' );
		var scaled = parseFloat( parts[ 0 ] + 'e' + ( parseInt( parts[ 1 ], 10 ) + decimals ) );
		var rounded = Math.floor( scaled + 0.5 ) / Math.pow( 10, decimals );

		// Mai `-0`: un valore negativo che arrotonda a zero è zero.
		return number < 0 && rounded > 0 ? -rounded : rounded;
	}

	/**
	 * @param {*} value Valore inviato (il primo elemento è usato per array/oggetto).
	 * @return {number}
	 */
	function toFloat( value ) {
		if ( Array.isArray( value ) ) {
			value = value.length ? value[ 0 ] : '';
		} else if ( value && 'object' === typeof value ) {
			var keys = Object.keys( value );
			value = keys.length ? value[ keys[ 0 ] ] : '';
		}

		var num = parseNumber( value );

		return null === num ? 0 : num;
	}

	/**
	 * @param {Object} condition        Una singola condizione (`target`/`type`/`val`).
	 * @param {Object} fieldsById       Tutti i campi di primo livello, indicizzati per id.
	 * @param {Object} submittedValues  Valori correnti, indicizzati per id di campo.
	 * @param {Object} visiting         Guardia anti-ciclo.
	 * @return {boolean}
	 */
	function evaluateCondition( condition, fieldsById, submittedValues, visiting ) {
		var targetId = String( condition.target || '' );

		if ( '' === targetId || ! fieldsById[ targetId ] ) {
			return false;
		}

		if ( ! fieldVisible( fieldsById[ targetId ], fieldsById, submittedValues, visiting ) ) {
			return false;
		}

		var value = Object.prototype.hasOwnProperty.call( submittedValues, targetId ) ? submittedValues[ targetId ] : '';
		var type  = condition.type || 'any';
		var raw   = condition.val || '';

		// RP-012 (d) — un gruppo ripetibile vale il numero di righe (mirror di `ConditionEvaluator::evaluate_condition()`).
		if ( 'repeater' === fieldsById[ targetId ].type ) {
			var count = Array.isArray( value ) ? value.length : Math.max( 0, parseInt( value, 10 ) || 0 );

			value = 'any' === type ? ( count > 0 ? '1' : '' ) : String( count );
		}

		switch ( type ) {
			case 'any':
				return isFilled( value );

			case 'specific':
				return valueInList( value, raw );

			case 'not':
				return ! valueInList( value, raw );

			case 'greater':
				return toFloat( value ) > toFloat( raw );

			case 'gte':
				return toFloat( value ) >= toFloat( raw );

			case 'less':
				return toFloat( value ) < toFloat( raw );

			default:
				return false;
		}
	}

	/*
	 * PC-SEC-1 — esiti già calcolati durante una valutazione (per id di campo), `null` fuori da una valutazione, e volte
	 * in cui la guardia anti-ciclo ha risposto: un esito si ricorda solo se il suo calcolo non l'ha mai attivata (stessa
	 * regola di `ConditionEvaluator::field_visible()`). Senza memoria il costo raddoppia a ogni anello di una catena.
	 */
	var memo = null;
	var guardHits = 0;

	/**
	 * Esegue `fn` dentro una valutazione: apre la memoria se è la chiamata dall'esterno, la chiude alla fine.
	 *
	 * @param {Function} fn Valutazione.
	 * @return {boolean}
	 */
	function withMemo( fn ) {
		if ( null !== memo ) {
			return fn();
		}

		memo = {};
		guardHits = 0;

		try {
			return fn();
		} finally {
			memo = null;
		}
	}

	/**
	 * @param {Object} field            Configurazione del campo (`id`/`cond_logic`/`conditions`).
	 * @param {Object} fieldsById       Tutti i campi di primo livello, indicizzati per id.
	 * @param {Object} submittedValues  Valori correnti, indicizzati per id di campo.
	 * @param {Object} [visiting]       Uso interno (guardia anti-ciclo) — non passare dall'esterno.
	 * @return {boolean}
	 */
	function isFieldVisible( field, fieldsById, submittedValues, visiting ) {
		return withMemo( function () {
			return fieldVisible( field, fieldsById, submittedValues, visiting || {} );
		} );
	}

	function fieldVisible( field, fieldsById, submittedValues, visiting ) {
		var fieldId = String( field.id || '' );

		if ( '' !== fieldId && Object.prototype.hasOwnProperty.call( memo, fieldId ) ) {
			return memo[ fieldId ];
		}

		if ( '' !== fieldId && visiting[ fieldId ] ) {
			guardHits++;

			return true;
		}

		var hitsBefore = guardHits;
		var visible    = computeVisibility( field, fieldId, fieldsById, submittedValues, visiting );

		if ( '' !== fieldId && hitsBefore === guardHits ) {
			memo[ fieldId ] = visible;
		}

		return visible;
	}

	function computeVisibility( field, fieldId, fieldsById, submittedValues, visiting ) {

		// RP-012 — un campo di una riga è nascosto se il suo gruppo è nascosto (`repeater-expand.js`).
		var parentId = String( field._lf_parent || '' );

		if ( '' !== parentId && fieldsById[ parentId ] && ! fieldVisible( fieldsById[ parentId ], fieldsById, submittedValues, visiting ) ) {
			return false;
		}

		// PC-002 — un campo di una pagina nascosta è nascosto: stesso cancello del server (`_lf_page`).
		if ( ! pageVisible( field._lf_page, fieldsById, submittedValues, visiting ) ) {
			return false;
		}

		var conditions = Array.isArray( field.conditions ) ? field.conditions : [];

		if ( 0 === conditions.length ) {
			return true;
		}

		var nextVisiting = copyVisiting( visiting );

		if ( '' !== fieldId ) {
			nextVisiting[ fieldId ] = true;
		}

		return conditionsHold( conditions, field.cond_logic, fieldsById, submittedValues, nextVisiting );
	}

	/**
	 * PC-002/PC-004 — se una pagina è visibile: `gate` è `_lf_page` dei suoi campi o `data-lf-page-conditions` della
	 * sua `<section>` (`{ index, cond_logic, conditions }`); senza condizioni la pagina è visibile. Una pagina già in
	 * valutazione (condizione che punta alla stessa pagina) vale come visibile, come in PHP.
	 *
	 * @param {Object|null} gate            Cancello della pagina.
	 * @param {Object}      fieldsById      Tutti i campi di primo livello, indicizzati per id.
	 * @param {Object}      submittedValues Valori correnti, indicizzati per id di campo.
	 * @param {Object}      [visiting]      Uso interno (guardia anti-ciclo).
	 * @return {boolean}
	 */
	function isPageVisible( gate, fieldsById, submittedValues, visiting ) {
		return withMemo( function () {
			return pageVisible( gate, fieldsById, submittedValues, visiting || {} );
		} );
	}

	function pageVisible( gate, fieldsById, submittedValues, visiting ) {
		var conditions = gate && Array.isArray( gate.conditions ) ? gate.conditions : [];

		if ( 0 === conditions.length ) {
			return true;
		}

		var key = '_lf_page:' + ( parseInt( gate.index, 10 ) || 0 );

		if ( visiting[ key ] ) {
			guardHits++;

			return true;
		}

		var nextVisiting = copyVisiting( visiting );

		nextVisiting[ key ] = true;

		return conditionsHold( conditions, gate.cond_logic, fieldsById, submittedValues, nextVisiting );
	}

	function copyVisiting( visiting ) {
		var copy = {};

		for ( var key in visiting ) {
			if ( Object.prototype.hasOwnProperty.call( visiting, key ) ) {
				copy[ key ] = visiting[ key ];
			}
		}

		return copy;
	}

	/**
	 * Se un elenco di condizioni (di un campo o di una pagina) è soddisfatto, combinato con `and`/`or`.
	 *
	 * @param {Object[]} conditions      Condizioni (`target`/`type`/`val`).
	 * @param {string}   logic           `or`, altrimenti `and`.
	 * @param {Object}   fieldsById      Tutti i campi di primo livello, indicizzati per id.
	 * @param {Object}   submittedValues Valori correnti, indicizzati per id di campo.
	 * @param {Object}   visiting        Guardia anti-ciclo.
	 * @return {boolean}
	 */
	function conditionsHold( conditions, logic, fieldsById, submittedValues, visiting ) {
		var results = conditions.map( function ( condition ) {
			return evaluateCondition( condition, fieldsById, submittedValues, visiting );
		} );

		if ( 0 === results.length ) {
			return true;
		}

		return 'or' === logic ? -1 !== results.indexOf( true ) : -1 === results.indexOf( false );
	}

	LFF.Conditions = {
		isFieldVisible: isFieldVisible,
		isPageVisible: isPageVisible
	};

	LFF.Numbers = {
		parse: parseNumber,
		roundHalfUp: roundHalfUp
	};
} )( window.LogicooFormFrontend );
