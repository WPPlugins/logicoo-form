/**
 * Formulario frontend — forma espansa dei gruppi ripetibili (gemello JS di `Form\RepeaterExpander::expand()`).
 *
 * Ogni figlio `C` di ogni riga `k` di un gruppo `G` diventa una voce di primo livello con id `C__r{k}`, subito dopo
 * il gruppo, con le condizioni riscritte (RP-012: bersaglio nella stessa riga → `T__r{k}`; in un altro gruppo →
 * nessun bersaglio; esterno → invariato) e `_lf_parent`/`_lf_child`/`_lf_row`/`_lf_position`. Così `conditions.js`,
 * `calculations.js` e `validation.js` lavorano su campi normali. Vettori condivisi con il PHP in
 * `tests/fixtures/parity/repeater.json` (docs/ARCHITECTURE.md §31.1).
 *
 * Nessuna dipendenza da altri moduli.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	/**
	 * @param {string}        childId Id del figlio.
	 * @param {number|string} key     Chiave della riga.
	 * @return {string}
	 */
	function virtualId( childId, key ) {
		return String( childId ) + '__r' + String( key );
	}

	/**
	 * @param {Object} value Oggetto semplice.
	 * @return {Object} Copia superficiale.
	 */
	function copy( value ) {
		var out = {};

		Object.keys( value ).forEach( function ( name ) {
			out[ name ] = value[ name ];
		} );

		return out;
	}

	/**
	 * @param {Object[]} fieldConfigs Configurazione dei campi (`FormRenderer::client_field_config()`).
	 * @return {Object} Id del figlio → id del gruppo.
	 */
	function childGroups( fieldConfigs ) {
		var map = {};

		fieldConfigs.forEach( function ( field ) {
			if ( 'repeater' === field.type ) {
				( field.children || [] ).forEach( function ( child ) {
					map[ child.id ] = field.id;
				} );
			}
		} );

		return map;
	}

	/**
	 * @param {Object}        child   Configurazione del figlio.
	 * @param {string}        groupId Id del gruppo.
	 * @param {number|string} key     Chiave della riga.
	 * @param {Object}        groupOf Id del figlio → id del gruppo.
	 * @return {Object}
	 */
	function virtualChild( child, groupId, key, groupOf ) {
		var virtual = copy( child );

		virtual.id = virtualId( child.id, key );

		if ( Array.isArray( child.sub ) ) {
			virtual.sub = child.sub.map( function ( sub ) {
				var subCopy = copy( sub );

				subCopy.id = virtualId( sub.id, key );

				return subCopy;
			} );
		}

		virtual.conditions = ( child.conditions || [] ).map( function ( condition ) {
			var rewritten = copy( condition );

			if ( Object.prototype.hasOwnProperty.call( groupOf, condition.target ) ) {
				rewritten.target = groupOf[ condition.target ] === groupId ? virtualId( condition.target, key ) : '';
			}

			return rewritten;
		} );

		return virtual;
	}

	/**
	 * Sorgenti di un Totale o Totale quantità con una sorgente per riga (RP-013, mirror di
	 * `RepeaterExpander::rewrite_sources()`).
	 *
	 * @param {Object[]} sources     Righe `{field_id, quantity_field_id}`.
	 * @param {Object}   groupOf     Id del figlio → id del gruppo.
	 * @param {Object}   rowsByGroup Id del gruppo → chiavi delle righe.
	 * @return {Object[]}
	 */
	function rewriteSources( sources, groupOf, rowsByGroup ) {
		var out = [];

		sources.forEach( function ( source ) {
			var sourceId = source && 'object' === typeof source ? String( source.field_id || '' ) : '';

			if ( ! Object.prototype.hasOwnProperty.call( groupOf, sourceId ) ) {
				out.push( source );

				return;
			}

			var group      = groupOf[ sourceId ];
			var quantityId = String( source.quantity_field_id || '' );

			( rowsByGroup[ group ] || [] ).forEach( function ( key ) {
				var rowSource = copy( source );

				rowSource.field_id = virtualId( sourceId, key );

				if ( Object.prototype.hasOwnProperty.call( groupOf, quantityId ) ) {
					rowSource.quantity_field_id = groupOf[ quantityId ] === group ? virtualId( quantityId, key ) : '';
				} else if ( quantityId === group ) {
					rowSource.quantity_field_id = '';
				}

				out.push( rowSource );
			} );
		} );

		return out;
	}

	/**
	 * Forma espansa della configurazione per le righe presenti.
	 *
	 * @param {Object[]} fieldConfigs Configurazione dei campi di primo livello.
	 * @param {Object}   rowsByGroup  Id del gruppo → chiavi delle righe nell'ordine (`[ 3, 0, 7 ]`).
	 * @return {Object[]}
	 */
	function expand( fieldConfigs, rowsByGroup ) {
		var groupOf = childGroups( fieldConfigs );
		var out     = [];

		fieldConfigs.forEach( function ( field ) {
			if ( 'repeater' !== field.type ) {
				if ( ( 'total' === field.type || 'total_quantity' === field.type ) && Array.isArray( field.source_fields ) && Object.keys( groupOf ).length ) {
					field = copy( field );
					field.source_fields = rewriteSources( field.source_fields, groupOf, rowsByGroup || {} );
				}

				out.push( field );

				return;
			}

			var keys  = ( rowsByGroup && rowsByGroup[ field.id ] ) || [];
			var group = copy( field );

			group._lf_rows = keys.slice();
			out.push( group );

			keys.forEach( function ( key, index ) {
				( field.children || [] ).forEach( function ( child ) {
					var virtual = virtualChild( child, field.id, key, groupOf );

					virtual._lf_parent   = field.id;
					virtual._lf_child    = child.id;
					virtual._lf_row      = Number( key );
					virtual._lf_position = index + 1;

					out.push( virtual );
				} );
			} );
		} );

		return out;
	}

	/**
	 * Chiavi delle righe valide (`Form\RepeaterExpander::parse_row_keys()`): interi 0…999, senza duplicati.
	 *
	 * @param {string} raw Valore di `lf_rows_{id}`.
	 * @return {number[]}
	 */
	function parseRowKeys( raw ) {
		var keys = [];

		String( raw || '' ).split( ',' ).forEach( function ( part ) {
			part = part.trim();

			if ( /^\d{1,3}$/.test( part ) && -1 === keys.indexOf( Number( part ) ) ) {
				keys.push( Number( part ) );
			}
		} );

		return keys;
	}

	/**
	 * Se la configurazione ha gruppi non ancora espansi (configurazione di base, come `data-lf-fields`).
	 *
	 * @param {Object[]} fieldConfigs Configurazione dei campi.
	 * @return {boolean}
	 */
	function needsExpansion( fieldConfigs ) {
		var hasGroups = false;

		for ( var i = 0; i < fieldConfigs.length; i++ ) {
			if ( undefined !== fieldConfigs[ i ]._lf_parent || undefined !== fieldConfigs[ i ]._lf_rows ) {
				return false;
			}

			hasGroups = hasGroups || 'repeater' === fieldConfigs[ i ].type;
		}

		return hasGroups;
	}

	/**
	 * Chiavi delle righe dai valori in forma espansa (`C__r{k}`), nell'ordine in cui compaiono; righe vuote in più se
	 * il numero del gruppo è maggiore. Gemello di `RepeaterExpander::rows_from_expanded_values()`.
	 *
	 * @param {Object[]} fieldConfigs Configurazione di base.
	 * @param {Object}   values       Valori per id.
	 * @return {Object} Id del gruppo → chiavi delle righe.
	 */
	function rowsFromValues( fieldConfigs, values ) {
		var rowsByGroup = {};

		fieldConfigs.forEach( function ( field ) {
			if ( 'repeater' !== field.type ) {
				return;
			}

			var childIds = ( field.children || [] ).map( function ( child ) {
				return String( child.id );
			} );
			var keys = [];

			Object.keys( values || {} ).forEach( function ( name ) {
				var match = /^(.+)__r(\d{1,3})$/.exec( name );

				if ( match && -1 !== childIds.indexOf( match[ 1 ] ) && -1 === keys.indexOf( Number( match[ 2 ] ) ) ) {
					keys.push( Number( match[ 2 ] ) );
				}
			} );

			// Righe senza campi di dati (solo File, Sezione, HTML): conta il numero del gruppo.
			if ( ! keys.length ) {
				var count = Math.min( parseInt( ( values || {} )[ field.id ], 10 ) || 0, 100 );

				for ( var key = 0; key < count; key++ ) {
					keys.push( key );
				}
			}

			rowsByGroup[ field.id ] = keys;
		} );

		return rowsByGroup;
	}

	/**
	 * Configurazione espansa per chi riceve i campi di base e i valori in forma espansa (un addon che chiama
	 * `LFF.Calculations.compute()`), gemello di `RepeaterExpander::ensure_expanded()`. Il campo `field` è sostituito
	 * dalla sua versione espansa (sorgenti per riga).
	 *
	 * @param {Object} field      Campo che chiede il calcolo.
	 * @param {Object} fieldsById Id → configurazione.
	 * @param {Object} values     Valori per id.
	 * @return {Array} `[ field, fieldsById ]`.
	 */
	function ensureExpanded( field, fieldsById, values ) {
		var configs = Object.keys( fieldsById || {} ).map( function ( id ) {
			return fieldsById[ id ];
		} );

		if ( ! needsExpansion( configs ) ) {
			return [ field, fieldsById ];
		}

		var expandedById = {};

		expand( configs, rowsFromValues( configs, values ) ).forEach( function ( config ) {
			expandedById[ config.id ] = config;
		} );

		return [ ( field && expandedById[ field.id ] ) || field, expandedById ];
	}

	/**
	 * Gemello di `RepeaterExpander::is_pristine()`: vuoto, oppure il valore che il controllo invia senza essere toccato
	 * (`untouched` nella configurazione del figlio).
	 *
	 * @param {Object} child Configurazione del figlio.
	 * @param {*}      value Valore raccolto (`Validation.collectValues()`).
	 * @return {boolean}
	 */
	function isPristine( child, value ) {
		if ( value && 'object' === typeof value ) {
			return Object.keys( value ).every( function ( name ) {
				var item = value[ name ];

				return ( 'string' === typeof item || 'number' === typeof item ) && '' === String( item ).trim();
			} );
		}

		value = String( null === value || undefined === value ? '' : value ).trim();

		if ( '' === value ) {
			return true;
		}

		if ( undefined === child.untouched || null === child.untouched ) {
			return false;
		}

		var untouched = String( child.untouched );
		var numeric   = /^\s*-?(\d+\.?\d*|\.\d+)\s*$/;

		return numeric.test( untouched ) && numeric.test( value ) ? parseFloat( untouched ) === parseFloat( value ) : untouched === value;
	}

	/**
	 * RP-010 nei calcoli: come `RepeaterExpander::drop_empty_rows()` all'invio, le righe vuote oltre il minimo (dalla
	 * fine) non contano. Toglie dalla configurazione espansa i campi di quelle righe e aggiorna il numero di righe del
	 * gruppo nei valori, così anteprima e importo coincidono con quanto il server ricalcola. Un File caricato in una riga
	 * altrimenti vuota non si vede qui (il valore di un File è vuoto): limite noto della sola anteprima.
	 *
	 * @param {Object} fieldsById Configurazione espansa, id → campo.
	 * @param {Object} values     Valori per id.
	 * @return {Array} `[ fieldsById, values ]`, gli stessi oggetti se nessuna riga è tolta.
	 */
	function withoutEmptyRows( fieldsById, values ) {
		var dropped = {};
		var changed = false;

		Object.keys( fieldsById || {} ).forEach( function ( id ) {
			var group = fieldsById[ id ];

			if ( ! group || 'repeater' !== group.type || ! Array.isArray( group._lf_rows ) ) {
				return;
			}

			var min  = Math.max( 0, parseInt( group.min, 10 ) || 0 );
			var kept = group._lf_rows.slice();

			for ( var i = kept.length - 1; i >= 0 && kept.length > min; i-- ) {
				var key   = kept[ i ];
				var empty = ( group.children || [] ).every( function ( child ) {
					if ( -1 !== [ 'file', 'section', 'html', 'hidden' ].indexOf( child.type ) ) {
						return true;
					}

					return isPristine( child, ( values || {} )[ virtualId( child.id, key ) ] );
				} );

				if ( empty ) {
					dropped[ id + ':' + key ] = true;
					kept.splice( i, 1 );
				}
			}

			if ( kept.length !== group._lf_rows.length ) {
				changed = true;
				dropped[ id ] = kept;
			}
		} );

		if ( ! changed ) {
			return [ fieldsById, values ];
		}

		var outFields = {};
		var outValues = copy( values || {} );

		Object.keys( fieldsById ).forEach( function ( id ) {
			var field = fieldsById[ id ];

			if ( undefined !== field._lf_parent && dropped[ field._lf_parent + ':' + field._lf_row ] ) {
				delete outValues[ id ];

				return;
			}

			if ( Array.isArray( dropped[ id ] ) ) {
				field = copy( field );
				field._lf_rows = dropped[ id ];
				outValues[ id ] = dropped[ id ].length ? String( dropped[ id ].length ) : '';
			}

			outFields[ id ] = field;
		} );

		return [ outFields, outValues ];
	}

	LFF.RepeaterExpand = {
		virtualId: virtualId,
		expand: expand,
		parseRowKeys: parseRowKeys,
		needsExpansion: needsExpansion,
		ensureExpanded: ensureExpanded,
		withoutEmptyRows: withoutEmptyRows
	};
} )( window.LogicooFormFrontend );
