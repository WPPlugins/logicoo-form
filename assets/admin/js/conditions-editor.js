/**
 * Editor delle condizioni comune a notifiche e addon (QC-026, docs/ARCHITECTURE.md §48.5).
 *
 * Valore: `{ logic: 'and' | 'or', conditions: [ { target, type, val } ] }`, la stessa forma salvata dalle notifiche e
 * valutata sul server da `Conditions\EntryConditions`. Tre livelli:
 *
 * - `html( value, options )`: markup dell'editor (stringa), con i `data-role` letti da `reduce()`;
 * - `reduce( value, event, options )`: nuovo valore dopo un `click` o un `change` dentro l'editor, `null` se l'evento
 *   non lo riguarda (il chiamante ridisegna);
 * - `mount( container, value, options )`: editor autonomo per il pannello di un addon (ridisegno, fuoco preservato,
 *   `options.onChange( value )`).
 *
 * Opzioni: `name` (gruppo dei radio AND/OR, unico nella pagina), `targets` (`[ { id, label } ]`; di default i bersagli
 * delle notifiche: campi del form salvato e risultati degli addon), `i18n` (stringhe; di default quelle delle notifiche,
 * con `noConditions` vuoto = nessun suggerimento). Eventi `change`, mai `input`, come nel resto dell'admin.
 */
window.LogicooFormConditionsEditor = window.LogicooFormConditionsEditor || {};

( function ( API, data ) {
	'use strict';

	var OPERATORS = [
		[ 'any', 'conditionTypeAny' ],
		[ 'specific', 'conditionTypeSpecific' ],
		[ 'not', 'conditionTypeNot' ],
		[ 'greater', 'conditionTypeGreater' ],
		[ 'gte', 'conditionTypeGte' ],
		[ 'less', 'conditionTypeLess' ]
	];

	// A-03: escape unico dell'admin (`escape.js`, dipendenza dichiarata di questo script).
	var escapeHtml = window.LogicooFormEscape.html;
	var escapeAttr = window.LogicooFormEscape.attr;

	function settings( options ) {
		options = options || {};

		return {
			name: options.name || 'lf-conditions',
			targets: options.targets || data.targets || [],
			i18n: Object.assign( {}, data.i18n || {}, options.i18n || {} )
		};
	}

	function normalize( value ) {
		value = value || {};

		return {
			logic: 'or' === value.logic ? 'or' : 'and',
			conditions: Array.isArray( value.conditions )
				? value.conditions.map( function ( condition ) {
					return {
						target: String( ( condition && condition.target ) || '' ),
						type: String( ( condition && condition.type ) || 'any' ),
						val: String( ( condition && condition.val ) || '' )
					};
				} )
				: []
		};
	}

	function targetOptionsHtml( targets, selectedId ) {
		return targets
			.map( function ( target ) {
				var selected = target.id === selectedId ? ' selected' : '';
				return '<option value="' + escapeAttr( target.id ) + '"' + selected + '>' + escapeHtml( target.label || target.id ) + '</option>';
			} )
			.join( '' );
	}

	function rowHtml( condition, index, opts ) {
		var i18n = opts.i18n;
		var operatorsHtml = OPERATORS
			.map( function ( op ) {
				var selected = op[ 0 ] === condition.type ? ' selected' : '';
				return '<option value="' + op[ 0 ] + '"' + selected + '>' + escapeHtml( i18n[ op[ 1 ] ] ) + '</option>';
			} )
			.join( '' );

		var showValue = 'any' !== condition.type;

		return (
			'<div class="logicoo-form-notification-condition-row" data-condition-index="' + index + '">' +
				'<label>' + escapeHtml( i18n.conditionTargetLabel ) + '</label>' +
				'<select data-role="condition-target" aria-label="' + escapeAttr( i18n.conditionTargetLabel ) + '">' + targetOptionsHtml( opts.targets, condition.target ) + '</select>' +
				'<select data-role="condition-type" aria-label="' + escapeAttr( i18n.conditionTypeLabel ) + '">' + operatorsHtml + '</select>' +
				( showValue
					? '<input type="text" data-role="condition-value" value="' + escapeAttr( condition.val || '' ) + '" placeholder="' + escapeAttr( i18n.conditionValuePlaceholder ) + '" aria-label="' + escapeAttr( i18n.conditionValuePlaceholder ) + '">'
					: '<span></span>' ) +
				'<button type="button" class="button-link button-link-delete" data-role="condition-remove">' + escapeHtml( i18n.removeCondition ) + '</button>' +
			'</div>'
		);
	}

	function html( value, options ) {
		var opts = settings( options );
		var i18n = opts.i18n;
		var current = normalize( value );
		var conditions = current.conditions;

		var logicHtml = conditions.length >= 2
			? (
				'<label class="logicoo-form-notification-radio"><input type="radio" name="' + escapeHtml( opts.name ) + '" value="and" data-role="cond-logic"' +
					( 'or' !== current.logic ? ' checked' : '' ) + '> ' + escapeHtml( i18n.conditionsLogicAnd ) + '</label>' +
				'<label class="logicoo-form-notification-radio"><input type="radio" name="' + escapeHtml( opts.name ) + '" value="or" data-role="cond-logic"' +
					( 'or' === current.logic ? ' checked' : '' ) + '> ' + escapeHtml( i18n.conditionsLogicOr ) + '</label>'
			)
			: '';

		var hint = i18n.noConditions ? '<p class="logicoo-form-notification-hint">' + escapeHtml( i18n.noConditions ) + '</p>' : '';

		var rowsHtml = conditions.length
			? conditions.map( function ( condition, index ) {
				return rowHtml( condition, index, opts );
			} ).join( '' )
			: hint;

		return (
			'<fieldset class="logicoo-form-notification-conditions">' +
				'<legend>' + escapeHtml( i18n.conditionsTitle ) + '</legend>' +
				logicHtml +
				rowsHtml +
				'<button type="button" class="button" data-role="condition-add">' + escapeHtml( i18n.addCondition ) + '</button>' +
			'</fieldset>'
		);
	}

	function reduce( value, event, options ) {
		var target = event && event.target;
		var role = target && target.getAttribute ? target.getAttribute( 'data-role' ) : null;
		var current = normalize( value );
		var opts = settings( options );
		var row;
		var index;

		if ( 'click' === event.type ) {
			if ( 'condition-add' === role ) {
				current.conditions.push( { target: opts.targets[ 0 ] ? opts.targets[ 0 ].id : '', type: 'any', val: '' } );
				return current;
			}

			if ( 'condition-remove' === role ) {
				row = target.closest( '[data-condition-index]' );
				current.conditions.splice( parseInt( row.getAttribute( 'data-condition-index' ), 10 ), 1 );
				return current;
			}

			return null;
		}

		if ( 'change' !== event.type ) {
			return null;
		}

		if ( 'cond-logic' === role ) {
			current.logic = 'or' === target.value ? 'or' : 'and';
			return current;
		}

		if ( 'condition-target' !== role && 'condition-type' !== role && 'condition-value' !== role ) {
			return null;
		}

		row = target.closest( '[data-condition-index]' );

		if ( ! row ) {
			return null;
		}

		index = parseInt( row.getAttribute( 'data-condition-index' ), 10 );

		if ( ! current.conditions[ index ] ) {
			return null;
		}

		if ( 'condition-target' === role ) {
			current.conditions[ index ].target = target.value;
		} else if ( 'condition-type' === role ) {
			current.conditions[ index ].type = target.value;
		} else {
			current.conditions[ index ].val = target.value;
		}

		return current;
	}

	function mount( container, value, options ) {
		var current = normalize( value );
		var opts = options || {};
		var keeper = null;

		function paint() {
			container.innerHTML = html( current, opts );
		}

		function render() {
			if ( keeper ) {
				keeper.render();
				return;
			}

			paint();
		}

		function handle( event ) {
			var next = reduce( current, event, opts );

			if ( null === next ) {
				return;
			}

			current = next;
			render();

			if ( 'function' === typeof opts.onChange ) {
				opts.onChange( normalize( current ) );
			}
		}

		if ( window.LogicooFormPreserveFocus ) {
			keeper = window.LogicooFormPreserveFocus.create( container, paint );
		}

		paint();
		container.addEventListener( 'click', handle );
		container.addEventListener( 'change', handle );

		return {
			get: function () {
				return normalize( current );
			},
			// Chiamate dal codice: ridisegno immediato (il rinvio dell'helper del fuoco serve solo agli eventi).
			set: function ( next ) {
				current = normalize( next );
				paint();
			},
			setTargets: function ( targets ) {
				opts = Object.assign( {}, opts, { targets: targets } );
				paint();
			},
			destroy: function () {
				container.removeEventListener( 'click', handle );
				container.removeEventListener( 'change', handle );
				container.innerHTML = '';
			}
		};
	}

	API.OPERATORS = OPERATORS.map( function ( op ) {
		return op[ 0 ];
	} );
	API.html = html;
	API.reduce = reduce;
	API.mount = mount;
} )( window.LogicooFormConditionsEditor, window.LogicooFormConditionsEditorData || { targets: [], i18n: {} } );
