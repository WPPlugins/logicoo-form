/**
 * Costruttore di Formulario — editor "Campi sorgente" dei campi Totale
 * valore/i (LF-003/LF-007) e Totale quantità.
 *
 * Pattern "riepilogo con editor a comparsa" (docs/UX-SPECIFICATION.md §3.7): ogni
 * riga già configurata è un riepilogo di sola lettura (icona tipo campo +
 * etichetta + eventuale modalità); "Modifica" la trasforma in una riga
 * editor al posto del riepilogo, non in aggiunta.
 *
 * Un solo modulo per entrambi i tipi di campo Totale (non un secondo file
 * quasi identico): `render()` determina la modalità da `field.type` —
 * `'total_quantity' === field.type` sceglie l'elenco di campi ammissibili
 * (solo `quantity`, mai `radio`/`checkbox`/`select`) e semplifica la riga
 * editor a un solo `<select>` (nessun "Moltiplica per", concetto che non ha
 * senso quando il campo sorgente stesso È già il valore numerico). Solo
 * editing dei dati (`source_fields`): il calcolo vero e proprio è
 * `Calculation\TotalCalculator`/`Calculation\TotalQuantityCalculator`
 * (server) più la controparte JS in `assets/frontend/js/calculations.js`.
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB ) {
	'use strict';

	var esc = LFB.escapeHtml;
	var escAttr = LFB.escapeAttr;
	var CHOICE_TYPES = [ 'radio', 'checkbox', 'select' ];

	/*
	 * Persiste tra i re-render completi del pannello proprietà (fields.js
	 * ricostruisce sempre l'intero innerHTML a ogni modifica di stato via
	 * `LFB.State.notify()`) — una variabile di modulo, non parte dei dati
	 * del campo, sopravvive perché è nella closure di questo file, non nel
	 * DOM. Azzerata quando si passa a un campo diverso (mai per un semplice
	 * re-render dello stesso campo, altrimenti "Modifica" si richiuderebbe
	 * da solo ad ogni digitazione in un altro controllo del pannello).
	 */
	var editState = { fieldId: null, index: null };

	/**
	 * @param {Object} opt Riga opzione (forma oggetto, mai la forma legacy stringa).
	 * @return {boolean} Se ha un'opzione a scaglioni con fasce coerenti (SC-001–SC-007, docs/ARCHITECTURE.md §15).
	 */
	function optionHasCoherentTiers( opt ) {
		return 'tiered' === opt.pricing_mode && LFB.Options.tiersAreValid( Array.isArray( opt.tiers ) ? opt.tiers : [] ).valid;
	}

	/**
	 * QP-001/QP-003: un Quantità con prezzo proprio valido (unitario numerico, o scaglioni coerenti) è un campo sorgente autonomo del Totale valore/i.
	 *
	 * @param {Object} f Campo.
	 * @return {boolean}
	 */
	function isPricedQuantity( f ) {
		if ( ! f || 'quantity' !== f.type ) {
			return false;
		}

		if ( 'fixed' === f.qty_pricing_mode ) {
			return /^[+-]?(\d+(\.\d+)?|\.\d+)$/.test( String( f.qty_unit_price || '' ).trim() );
		}

		return 'tiered' === f.qty_pricing_mode && LFB.Options.tiersAreValid( Array.isArray( f.tiers ) ? f.tiers : [] ).valid;
	}

	/**
	 * @param {Object} f Campo.
	 * @return {boolean} Se ha almeno un'opzione con un valore numerico fisso (LF-001/LF-002) o a scaglioni validamente configurata (SC-001).
	 */
	function fieldHasNumericOption( f ) {
		return ( Array.isArray( f.options ) ? f.options : [] ).some( function ( opt ) {
			if ( ! opt || 'object' !== typeof opt ) {
				return false;
			}

			return ( null !== opt.value && undefined !== opt.value && '' !== String( opt.value ) ) || optionHasCoherentTiers( opt );
		} );
	}

	/**
	 * @param {Object} f Campo sorgente (Radio/Casella di controllo/Selezione).
	 * @return {?number} Il massimo tra i confini superiori (`max`) di tutte le fasce con overflow bloccante di tutte le opzioni del campo, o `null` se nessuna (§15.6, avviso "allinea qty_max").
	 */
	function highestBlockingTierMax( f ) {
		var highest = null;

		( Array.isArray( f.options ) ? f.options : [] ).forEach( function ( opt ) {
			if ( ! opt || 'object' !== typeof opt || 'tiered' !== opt.pricing_mode || 'block' !== opt.tier_overflow ) {
				return;
			}

			( Array.isArray( opt.tiers ) ? opt.tiers : [] ).forEach( function ( tier ) {
				var max = parseInt( tier.max, 10 );

				if ( ! isNaN( max ) && ( null === highest || max > highest ) ) {
					highest = max;
				}
			} );
		} );

		return highest;
	}

	/**
	 * @param {Object}  field         Campo Totale corrente (escluso dal proprio stesso elenco).
	 * @param {boolean} quantityMode  `true` per "Totale quantità" (solo campi Quantità), `false` per "Totale valore/i".
	 * @return {Object[]} Campi idonei come sorgente.
	 */
	function eligibleSourceFields( field, quantityMode ) {
		// RP-013 — anche i campi dentro un gruppo (sommati su tutte le righe); per il Totale quantità anche il gruppo,
		// che conta le sue righe.
		return LFB.State.getAllFieldsDeep()
			.map( function ( entry ) {
				return entry.field;
			} )
			.filter( function ( f ) {
				if ( f.id === field.id ) {
					return false;
				}

				if ( quantityMode ) {
					return 'quantity' === f.type || 'repeater' === f.type;
				}

				return isPricedQuantity( f ) || ( -1 !== CHOICE_TYPES.indexOf( f.type ) && fieldHasNumericOption( f ) );
			} );
	}

	/**
	 * Moltiplicatori possibili (RP-013): per una sorgente dentro un gruppo le Quantità della stessa riga e quelle
	 * esterne; per una sorgente esterna le Quantità esterne e il numero di righe di ogni gruppo. Senza sorgente, tutti
	 * (per ritrovare l'etichetta di una riga già salvata).
	 *
	 * @param {string} [sourceId] Id del campo sorgente della riga.
	 * @return {Object[]}
	 */
	function quantityFields( sourceId ) {
		var all = undefined === sourceId;
		var sourceGroup = all ? '' : LFB.State.groupIdOf( sourceId );

		return LFB.State.getAllFieldsDeep()
			.filter( function ( entry ) {
				var f = entry.field;

				if ( 'repeater' === f.type ) {
					return all || '' === sourceGroup;
				}

				if ( 'quantity' !== f.type || isPricedQuantity( f ) ) {
					return false;
				}

				return all || '' === entry.groupId || entry.groupId === sourceGroup;
			} )
			.map( function ( entry ) {
				return entry.field;
			} );
	}

	function fieldLabel( f ) {
		if ( ! f ) {
			return '';
		}

		// RP-013 — un gruppo vale il numero di righe; un campo dentro un gruppo porta il nome del gruppo.
		if ( 'repeater' === f.type ) {
			return ( LFB.cfg.i18n.numberOfItemsIn || '%s' ).replace( '%s', f.label || f.id );
		}

		var group = LFB.State.getField( LFB.State.groupIdOf( f.id ) );

		return ( group ? ( group.label || group.id ) + ' – ' : '' ) + ( f.label || f.id );
	}

	/**
	 * @param {Object}   i18n         Stringhe localizzate.
	 * @param {Object}   row          Riga `{field_id, quantity_field_id}`.
	 * @param {Object[]} quantityList Campi Quantità del formulario (già risolti).
	 * @return {string} "Somma diretta" o "× {etichetta Quantità}" — stesso fallback a somma diretta già applicato server-side per un `quantity_field_id` dangling (LF-007, tollerato).
	 */
	function modeText( i18n, row, quantityList ) {
		if ( ! row.quantity_field_id ) {
			return i18n.sourceFieldModeSum;
		}

		var quantityField = quantityList.filter( function ( f ) {
			return f.id === row.quantity_field_id;
		} )[ 0 ];

		return quantityField ? i18n.sourceFieldModeMultiply.replace( '%s', fieldLabel( quantityField ) ) : i18n.sourceFieldModeSum;
	}

	function summaryRowHtml( i18n, row, index, quantityMode ) {
		var sourceField = LFB.State.getField( row.field_id );
		var label = sourceField ? fieldLabel( sourceField ) : row.field_id;
		var type = sourceField ? sourceField.type : '';
		var modeHtml = quantityMode ? '' : '<span class="logicoo-form-source-field-row-mode">' + esc( isPricedQuantity( sourceField ) ? i18n.sourceFieldModeOwnPrice : modeText( i18n, row, quantityFields() ) ) + '</span>';

		/*
		 * SC-004/§15.6: avviso "allinea qty_max" — solo un suggerimento
		 * testuale (mai bloccante, il blocco vero e proprio è responsabilità
		 * server-side di `TotalField::validate()`/§15.4 e lato client di
		 * `form-core.js::updateTierOverflowValidity()`/§15.5), mostrato sulla
		 * riga di riepilogo (non nell'editor a comparsa: quest'ultimo si
		 * richiude subito ad ogni singola selezione, `onchange` sotto —
		 * mostrarlo lì sarebbe visibile solo per un istante) quando la riga è
		 * collegata a un campo Quantità e il campo sorgente scelto ha almeno
		 * un'opzione a scaglioni con overflow bloccante.
		 */
		var highestMax = ( ! quantityMode && sourceField && row.quantity_field_id ) ? highestBlockingTierMax( sourceField ) : null;
		var qtyMaxWarningHtml = ( null !== highestMax )
			? '<p class="logicoo-form-source-field-tier-warning">' + esc( i18n.sourceFieldTierQtyMaxWarning.replace( '%d', String( highestMax ) ) ) + '</p>'
			: '';

		return (
			'<div class="logicoo-form-source-field-row-wrap" data-index="' + index + '">' +
				'<div class="logicoo-form-source-field-row">' +
					'<span data-add-type="' + escAttr( type ) + '" aria-hidden="true"></span>' +
					'<div class="logicoo-form-source-field-row-info">' +
						'<span class="logicoo-form-source-field-row-label">' + esc( label ) + '</span>' +
						modeHtml +
					'</div>' +
					'<div class="logicoo-form-source-field-row-actions">' +
						'<button type="button" class="button" data-role="source-field-edit" data-index="' + index + '">' +
							'<span class="logicoo-form-icon" aria-hidden="true"></span>' +
							'<span class="screen-reader-text">' + esc( i18n.edit ) + '</span>' +
						'</button>' +
						'<button type="button" class="button-link-delete" data-role="source-field-remove" data-index="' + index + '">' +
							'<span class="logicoo-form-icon" aria-hidden="true"></span>' +
							'<span class="screen-reader-text">' + esc( i18n.sourceFieldRemove ) + '</span>' +
						'</button>' +
					'</div>' +
				'</div>' +
				qtyMaxWarningHtml +
			'</div>'
		);
	}

	/**
	 * @param {Object}      i18n         Stringhe localizzate.
	 * @param {Object|null} row          Riga esistente in modifica, o `null` per una nuova riga.
	 * @param {number}      index        Indice della riga (== `rows.length` per una nuova riga).
	 * @param {Object[]}    eligible     Campi idonei come sorgente.
	 * @param {boolean}     isNew        Se è la riga "+ Aggiungi campo sorgente" ancora vuota.
	 * @param {boolean}     quantityMode `true` per "Totale quantità" — un solo `<select>`, nessun "Moltiplica per".
	 * @return {string}
	 */
	function editorRowHtml( i18n, row, index, eligible, isNew, quantityMode ) {
		var currentId = row ? row.field_id : '';
		var options = eligible.slice();

		/*
		 * Il campo attualmente selezionato resta nel select anche se non è
		 * (più) idoneo secondo i criteri correnti (es. i suoi valori
		 * numerici sono stati rimossi dopo aver configurato questa riga) —
		 * mai farlo sparire silenziosamente dalla vista, stessa filosofia
		 * "tollerato, non nascosto" già applicata server-side.
		 */
		if ( currentId && ! options.some( function ( f ) { return f.id === currentId; } ) ) {
			var current = LFB.State.getField( currentId );

			if ( current ) {
				options = options.concat( [ current ] );
			}
		}

		var sourceOptionsHtml = '<option value="">' + esc( i18n.sourceFieldSelectPlaceholder ) + '</option>' +
			options.map( function ( f ) {
				return '<option value="' + escAttr( f.id ) + '"' + ( f.id === currentId ? ' selected' : '' ) + '>' + esc( fieldLabel( f ) ) + '</option>';
			} ).join( '' );

		var sourceFieldHtml = '<div><label>' + esc( i18n.sourceFieldSelectLabel ) + '</label>' +
			'<select data-role="source-field-select">' + sourceOptionsHtml + '</select></div>';

		if ( quantityMode ) {
			return (
				'<div class="logicoo-form-condition-row logicoo-form-source-field-editor' + ( isNew ? ' logicoo-form-source-field-editor--new' : '' ) + '" data-index="' + index + '">' +
					sourceFieldHtml +
				'</div>'
			);
		}

		var quantityOptionsHtml = '<option value="">' + esc( i18n.sourceFieldQuantityNone ) + '</option>' +
			quantityFields( currentId ).map( function ( f ) {
				var selected = row && f.id === row.quantity_field_id ? ' selected' : '';
				return '<option value="' + escAttr( f.id ) + '"' + selected + '>' + esc( fieldLabel( f ) ) + '</option>';
			} ).join( '' );

		return (
			'<div class="logicoo-form-condition-row logicoo-form-source-field-editor' + ( isNew ? ' logicoo-form-source-field-editor--new' : '' ) + '" data-index="' + index + '">' +
				'<div class="logicoo-form-condition-row-grid">' +
					sourceFieldHtml +
					'<div><label>' + esc( i18n.sourceFieldQuantityLabel ) + '</label>' +
						'<select data-role="source-field-quantity-select">' + quantityOptionsHtml + '</select></div>' +
				'</div>' +
			'</div>'
		);
	}

	function render( container, field ) {
		var i18n = LFB.cfg.i18n;
		var quantityMode = 'total_quantity' === field.type;

		if ( editState.fieldId !== field.id ) {
			editState.fieldId = field.id;
			editState.index = null;
		}

		var rows = Array.isArray( field.source_fields ) ? field.source_fields : [];
		var eligible = eligibleSourceFields( field, quantityMode );

		var rowsHtml = rows.map( function ( row, index ) {
			return index === editState.index ? editorRowHtml( i18n, row, index, eligible, false, quantityMode ) : summaryRowHtml( i18n, row, index, quantityMode );
		} ).join( '' );

		var trailingHtml;

		if ( 'new' === editState.index ) {
			trailingHtml = editorRowHtml( i18n, null, rows.length, eligible, true, quantityMode );
		} else if ( eligible.length > 0 ) {
			trailingHtml = '<button type="button" class="button" data-role="source-field-add">' + esc( i18n.addSourceField ) + '</button>';
		} else {
			trailingHtml = '<p class="logicoo-form-empty-page">' + esc( i18n.sourceFieldsEmpty ) + '</p>';
		}

		container.innerHTML = rowsHtml + trailingHtml;

		container.onclick = function ( event ) {
			var trigger = event.target.closest( '[data-role]' );
			var role = trigger ? trigger.getAttribute( 'data-role' ) : null;

			if ( 'source-field-edit' === role ) {
				editState.index = parseInt( trigger.getAttribute( 'data-index' ), 10 );
				render( container, field );
				return;
			}

			if ( 'source-field-remove' === role ) {
				var removeIndex = parseInt( trigger.getAttribute( 'data-index' ), 10 );
				var withoutRemoved = rows.slice();
				withoutRemoved.splice( removeIndex, 1 );
				editState.index = null;
				LFB.State.updateFieldProperty( field.id, 'source_fields', withoutRemoved );
				return;
			}

			if ( 'source-field-add' === role ) {
				editState.index = 'new';
				render( container, field );
			}
		};

		container.onchange = function ( event ) {
			var role = event.target.getAttribute( 'data-role' );

			if ( 'source-field-select' !== role && 'source-field-quantity-select' !== role ) {
				return;
			}

			var rowEl = event.target.closest( '[data-index]' );
			var index = parseInt( rowEl.getAttribute( 'data-index' ), 10 );
			var sourceSelect = rowEl.querySelector( '[data-role="source-field-select"]' );
			var quantitySelect = rowEl.querySelector( '[data-role="source-field-quantity-select"]' );
			var sourceValue = sourceSelect ? sourceSelect.value : '';

			// Nessun campo sorgente scelto: nessun effetto, mai una riga
			// incompleta salvata in stato (stesso principio "vuoto = nessuna
			// modifica" già applicato altrove nel builder).
			if ( '' === sourceValue ) {
				return;
			}

			var updatedRow = quantityMode
				? { field_id: sourceValue }
				: { field_id: sourceValue, quantity_field_id: ( quantitySelect && ! isPricedQuantity( LFB.State.getField( sourceValue ) ) ) ? quantitySelect.value : '' };
			var next = rows.slice();

			if ( index < rows.length ) {
				next[ index ] = updatedRow;
			} else {
				next.push( updatedRow );
			}

			editState.index = null;
			LFB.State.updateFieldProperty( field.id, 'source_fields', next );
		};
	}

	LFB.SourceFields = { render: render };
} )( window.LogicooFormBuilder );
