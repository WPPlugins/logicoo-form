/**
 * Costruttore di Formulario — editor della logica condizionale di un campo.
 *
 * Solo editing dei dati (`cond_logic`/`conditions`, stesso formato per
 * tutti i campi): la valutazione vera e propria
 * (nascondere/mostrare campi in base alle condizioni) è compito di
 * `Conditions\ConditionEvaluator` (server) e di `assets/frontend/js/conditions.js`
 * (client pubblico).
 *
 * Nota sugli eventi: usa sempre `change` (mai `input`), perché ogni
 * modifica ri-renderizza l'intero pannello leggendo lo stato aggiornato —
 * con `input` un textarea/testo perderebbe il focus a ogni carattere
 * digitato.
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB ) {
	'use strict';

	var esc = LFB.escapeHtml;
	var escAttr = LFB.escapeAttr;

	var OPERATORS = [
		[ 'any', 'conditionTypeAny' ],
		[ 'specific', 'conditionTypeSpecific' ],
		[ 'not', 'conditionTypeNot' ],
		[ 'greater', 'conditionTypeGreater' ],
		[ 'gte', 'conditionTypeGte' ],
		[ 'less', 'conditionTypeLess' ]
	];

	/**
	 * Bersagli possibili (RP-012): per un campo dentro un gruppo i campi esterni e i fratelli della stessa riga; per un
	 * campo esterno o un gruppo i campi esterni e il numero di righe degli altri gruppi, mai un campo di una riga
	 * (ambiguo).
	 *
	 * @param {Object} field Campo di cui si modificano le condizioni.
	 * @return {Object[]} Voci `{ id, label }`.
	 */
	function otherFieldOptions( field ) {
		var ownGroup = LFB.State.groupIdOf( field.id );
		var i18n     = LFB.cfg.i18n;

		return LFB.State.getAllFieldsDeep()
			.filter( function ( entry ) {
				var f = entry.field;

				if ( f.id === field.id ) {
					return false;
				}

				if ( 'repeater' === f.type ) {
					return '' === ownGroup;
				}

				return '' === entry.groupId || ( '' !== ownGroup && entry.groupId === ownGroup );
			} )
			.map( function ( entry ) {
				var f = entry.field;

				return {
					id: f.id,
					label: 'repeater' === f.type ? ( i18n.numberOfItemsIn || '%s' ).replace( '%s', f.label || f.id ) : f.label
				};
			} );
	}

	function renderConditionRow( i18n, condition, index, options ) {
		var optionsHtml = options
			.map( function ( f ) {
				var selected = f.id === condition.target ? ' selected' : '';
				return '<option value="' + escAttr( f.id ) + '"' + selected + '>' + esc( f.label || f.id ) + '</option>';
			} )
			.join( '' );

		var operatorsHtml = OPERATORS
			.map( function ( op ) {
				var selected = op[ 0 ] === condition.type ? ' selected' : '';
				return '<option value="' + op[ 0 ] + '"' + selected + '>' + esc( i18n[ op[ 1 ] ] ) + '</option>';
			} )
			.join( '' );

		var showValue = 'any' !== condition.type;

		return (
			'<div class="logicoo-form-condition-row" data-condition-index="' + index + '">' +
				'<div class="logicoo-form-condition-row-grid">' +
					'<div><label>' + esc( i18n.conditionTargetLabel ) + '</label>' +
					'<select data-role="condition-target">' + optionsHtml + '</select></div>' +
					'<div><label>&nbsp;</label><select data-role="condition-type" aria-label="' + escAttr( i18n.conditionTypeLabel ) + '">' + operatorsHtml + '</select></div>' +
				'</div>' +
				( showValue
					? '<input type="text" data-role="condition-value" value="' + escAttr( condition.val || '' ) + '" placeholder="' + escAttr( i18n.conditionValuePlaceholder ) + '" aria-label="' + escAttr( i18n.conditionValuePlaceholder ) + '">'
					: '' ) +
				'<button type="button" class="button-link-delete" data-role="condition-remove">' + esc( i18n.removeCondition ) + '</button>' +
			'</div>'
		);
	}

	function render( container, field ) {
		var i18n = LFB.cfg.i18n;
		var conditions = Array.isArray( field.conditions ) ? field.conditions : [];
		var options = otherFieldOptions( field );

		var logicHtml = conditions.length >= 2
			? (
				'<label class="logicoo-form-property-row-checkbox"><input type="radio" name="lf-cond-logic" value="and" data-role="cond-logic"' +
					( 'or' !== field.cond_logic ? ' checked' : '' ) + '> ' + esc( i18n.conditionsLogicAnd ) + '</label>' +
				'<label class="logicoo-form-property-row-checkbox"><input type="radio" name="lf-cond-logic" value="or" data-role="cond-logic"' +
					( 'or' === field.cond_logic ? ' checked' : '' ) + '> ' + esc( i18n.conditionsLogicOr ) + '</label>'
			)
			: '';

		/*
		 * Nessun `<h4>` proprio: il titolo della sezione (`i18n.conditionsTitle`)
		 * è la `<legend>` del riquadro `logicoo-form-settings-group` che
		 * `fields.js::renderPanel()` disegna attorno a questo contenitore —
		 * evita un titolo duplicato.
		 */
		container.innerHTML =
			logicHtml +
			conditions.map( function ( c, i ) {
				return renderConditionRow( i18n, c, i, options );
			} ).join( '' ) +
			'<button type="button" class="button" data-role="condition-add">' + esc( i18n.addCondition ) + '</button>';

		container.onclick = function ( event ) {
			var role = event.target.getAttribute( 'data-role' );

			if ( 'condition-add' === role ) {
				var next = conditions.slice();
				next.push( { target: options.length ? options[ 0 ].id : '', type: 'any', val: '' } );
				LFB.State.updateFieldProperty( field.id, 'conditions', next );
				return;
			}

			if ( 'condition-remove' === role ) {
				var row = event.target.closest( '[data-condition-index]' );
				var idx = parseInt( row.getAttribute( 'data-condition-index' ), 10 );
				var withoutRemoved = conditions.slice();
				withoutRemoved.splice( idx, 1 );
				LFB.State.updateFieldProperty( field.id, 'conditions', withoutRemoved );
			}
		};

		container.onchange = function ( event ) {
			var role = event.target.getAttribute( 'data-role' );

			if ( 'cond-logic' === role ) {
				LFB.State.updateFieldProperty( field.id, 'cond_logic', event.target.value );
				return;
			}

			var row = event.target.closest( '[data-condition-index]' );

			if ( ! row ) {
				return;
			}

			var idx = parseInt( row.getAttribute( 'data-condition-index' ), 10 );
			var updated = conditions.map( function ( c ) {
				return Object.assign( {}, c );
			} );

			if ( 'condition-target' === role ) {
				updated[ idx ].target = event.target.value;
			} else if ( 'condition-type' === role ) {
				updated[ idx ].type = event.target.value;
			} else if ( 'condition-value' === role ) {
				updated[ idx ].val = event.target.value;
			}

			LFB.State.updateFieldProperty( field.id, 'conditions', updated );
		};
	}

	LFB.Conditions = { render: render };
} )( window.LogicooFormBuilder );
