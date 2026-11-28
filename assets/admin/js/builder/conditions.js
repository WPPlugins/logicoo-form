/**
 * Costruttore di Formulario — editor della logica condizionale di un campo o di una pagina (PC-002).
 *
 * Solo editing dei dati (`cond_logic`/`conditions`, stesso formato per
 * tutti i campi e per le pagine): la valutazione vera e propria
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
	 * Vero per un campo di un tipo con un valore sensibile (UR-C1): mai bersaglio di una condizione.
	 *
	 * @param {Object} field Campo.
	 * @return {boolean}
	 */
	function isSensitive( field ) {
		var info = LFB.cfg.fieldTypes ? LFB.cfg.fieldTypes[ field.type ] : null;

		return !! ( info && info.sensitive );
	}

	/**
	 * Bersagli possibili (RP-012): per un campo dentro un gruppo i campi esterni e i fratelli della stessa riga; per un
	 * campo esterno o un gruppo i campi esterni e il numero di righe degli altri gruppi, mai un campo di una riga
	 * (ambiguo) né un campo sensibile (UR-C1).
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

				if ( f.id === field.id || isSensitive( f ) ) {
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

	/**
	 * PC-002 — destinazioni di una condizione di pagina: campi di primo livello e gruppi ("Number of items in…") delle
	 * pagine precedenti, mai i figli di un gruppo né i campi della pagina stessa o di quelle dopo.
	 *
	 * @param {number} pageIndex Indice della pagina.
	 * @return {Object[]} Voci `{ id, label }`.
	 */
	function pageTargetOptions( pageIndex ) {
		var i18n = LFB.cfg.i18n;

		return LFB.State.getAllFieldsFlat()
			.filter( function ( entry ) {
				return entry.pageIndex < pageIndex && ! isSensitive( entry.field );
			} )
			.map( function ( entry ) {
				var f = entry.field;

				return {
					id: f.id,
					label: 'repeater' === f.type ? ( i18n.numberOfItemsIn || '%s' ).replace( '%s', f.label || f.id ) : f.label
				};
			} );
	}

	/**
	 * PC-003 — vero se una condizione della pagina punta a un campo che non è tra le sue destinazioni (stessa pagina,
	 * pagina successiva, figlio di un gruppo o campo eliminato), di solito dopo un riordino. Il builder lo segnala e
	 * non cambia nulla da sé.
	 *
	 * @param {number} pageIndex Indice della pagina.
	 * @return {boolean}
	 */
	function pageHasInvalidTarget( pageIndex ) {
		var page       = LFB.State.data.pages[ pageIndex ];
		var conditions = page && Array.isArray( page.conditions ) ? page.conditions : [];
		var allowed    = {};

		pageTargetOptions( pageIndex ).forEach( function ( option ) {
			allowed[ option.id ] = true;
		} );

		return conditions.some( function ( condition ) {
			return ! condition || ! allowed[ condition.target ];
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

	/**
	 * Editor di una lista di condizioni, per un campo o per una pagina.
	 *
	 * @param {HTMLElement} container Contenitore dell'editor.
	 * @param {Object}      owner     `{ conditions, cond_logic, options, logicName, empty, update( key, value ) }`:
	 *                                `logicName` è il `name` dei radio AND/OR (unico nella schermata), `empty` un
	 *                                testo da mostrare senza destinazioni (facoltativo).
	 */
	function renderEditor( container, owner ) {
		var i18n = LFB.cfg.i18n;
		var conditions = Array.isArray( owner.conditions ) ? owner.conditions : [];
		var options = owner.options;
		var logicName = escAttr( owner.logicName );

		var logicHtml = conditions.length >= 2
			? (
				'<label class="logicoo-form-property-row-checkbox"><input type="radio" name="' + logicName + '" value="and" data-role="cond-logic"' +
					( 'or' !== owner.cond_logic ? ' checked' : '' ) + '> ' + esc( i18n.conditionsLogicAnd ) + '</label>' +
				'<label class="logicoo-form-property-row-checkbox"><input type="radio" name="' + logicName + '" value="or" data-role="cond-logic"' +
					( 'or' === owner.cond_logic ? ' checked' : '' ) + '> ' + esc( i18n.conditionsLogicOr ) + '</label>'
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
				return renderConditionRow( i18n, c, i, withCurrentTarget( options, c ) );
			} ).join( '' ) +
			( owner.empty && ! options.length ? '<p class="description">' + esc( owner.empty ) + '</p>' : '' ) +
			'<button type="button" class="button" data-role="condition-add">' + esc( i18n.addCondition ) + '</button>';

		container.onclick = function ( event ) {
			var role = event.target.getAttribute( 'data-role' );

			if ( 'condition-add' === role ) {
				var next = conditions.slice();
				next.push( { target: options.length ? options[ 0 ].id : '', type: 'any', val: '' } );
				owner.update( 'conditions', next );
				return;
			}

			if ( 'condition-remove' === role ) {
				var row = event.target.closest( '[data-condition-index]' );
				var idx = parseInt( row.getAttribute( 'data-condition-index' ), 10 );
				var withoutRemoved = conditions.slice();
				withoutRemoved.splice( idx, 1 );
				owner.update( 'conditions', withoutRemoved );
			}
		};

		container.onchange = function ( event ) {
			var role = event.target.getAttribute( 'data-role' );

			if ( 'cond-logic' === role ) {
				owner.update( 'cond_logic', event.target.value );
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

			owner.update( 'conditions', updated );
		};
	}

	/**
	 * PC-003 — una destinazione che non è (più) tra quelle proposte resta selezionata e visibile, invece di mostrare
	 * la prima voce come se fosse scelta: l'etichetta del campo se esiste ancora, altrimenti il suo id.
	 *
	 * @param {Object[]} options   Destinazioni proposte.
	 * @param {Object}   condition Condizione della riga.
	 * @return {Object[]}
	 */
	function withCurrentTarget( options, condition ) {
		var target = condition && condition.target ? String( condition.target ) : '';

		if ( '' === target || options.some( function ( option ) {
			return option.id === target;
		} ) ) {
			return options;
		}

		var field = LFB.State.getField( target );

		return [ { id: target, label: field && field.label ? field.label : target } ].concat( options );
	}

	/**
	 * Condizioni di un campo (pannello delle proprietà).
	 *
	 * @param {HTMLElement} container Contenitore dell'editor.
	 * @param {Object}      field     Campo.
	 */
	function render( container, field ) {
		renderEditor( container, {
			conditions: field.conditions,
			cond_logic: field.cond_logic,
			options: otherFieldOptions( field ),
			logicName: 'lf-cond-logic',
			update: function ( key, value ) {
				LFB.State.updateFieldProperty( field.id, key, value );
			}
		} );
	}

	/**
	 * PC-002 — condizioni di una pagina (riquadro sotto la sua intestazione).
	 *
	 * @param {HTMLElement} container Contenitore dell'editor.
	 * @param {number}      pageIndex Indice della pagina.
	 */
	function renderForPage( container, pageIndex ) {
		var page = LFB.State.data.pages[ pageIndex ];

		if ( ! page ) {
			return;
		}

		renderEditor( container, {
			conditions: page.conditions,
			cond_logic: page.cond_logic,
			options: pageTargetOptions( pageIndex ),
			logicName: 'lf-page-cond-logic-' + pageIndex,
			empty: LFB.cfg.i18n.pageConditionsNoTargets,
			update: function ( key, value ) {
				if ( 'cond_logic' === key ) {
					LFB.State.setPageCondLogic( pageIndex, value );
				} else {
					LFB.State.setPageConditions( pageIndex, value );
				}
			}
		} );
	}

	LFB.Conditions = {
		render: render,
		renderForPage: renderForPage,
		pageTargetOptions: pageTargetOptions,
		pageHasInvalidTarget: pageHasInvalidTarget
	};
} )( window.LogicooFormBuilder );
