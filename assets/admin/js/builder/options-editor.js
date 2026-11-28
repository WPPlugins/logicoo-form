/**
 * Costruttore di Formulario — editor delle opzioni di Selezione/Casella di
 * controllo/Pulsante radio, incluso l'editor delle fasce di prezzo a
 * scaglioni di quantità per opzione (SC-001 – SC-007, docs/ARCHITECTURE.md
 * §15.6).
 *
 * Modulo separato da `fields.js` per la sua dimensione. Stesso pattern
 * "riepilogo con editor a comparsa" di LF-007/`source-fields.js` e LI-XXX,
 * qui per RIGA OPZIONE invece che per riga dell'intero campo.
 *
 * Validazione bloccante delle fasce (§15.2, Livello 1) eseguita solo alla
 * chiusura dell'editor a comparsa (pulsante "Fatto", o l'apertura
 * dell'editor di un'altra opzione — trattata come una chiusura implicita),
 * mai ad ogni tasto premuto: un editor con fasce ancora incoerenti resta
 * semplicemente aperto con un messaggio d'errore, non blocca nient'altro nel
 * pannello. Disattivare la modalità a scaglioni (checkbox) resta sempre
 * possibile indipendentemente dalla validità corrente — si sta scartando la
 * configurazione, non salvandola, nessuna coerenza da richiedere.
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB ) {
	'use strict';

	var esc = LFB.escapeHtml;
	var escAttr = LFB.escapeAttr;

	// LF-002: stesso pattern accettato server-side da
	// `Sanitization\NumericValueSanitizer::sanitize_optional()` — vuoto
	// sempre valido, riusato qui anche per il prezzo di fascia (SC-001).
	var NUMERIC_VALUE_PATTERN = /^[+-]?(\d+(\.\d+)?|\.\d+)$/;

	function isValidNumericValue( raw ) {
		return '' === raw || NUMERIC_VALUE_PATTERN.test( raw );
	}

	var TIER_CALC_MODES = [
		[ 'unit', 'tierCalcModeUnit' ],
		[ 'progressive', 'tierCalcModeProgressive' ],
		[ 'package', 'tierCalcModePackage' ]
	];

	var TIER_OVERFLOW_MODES = [
		[ 'block', 'tierOverflowBlock' ],
		[ 'extend', 'tierOverflowExtend' ]
	];

	/*
	 * Persiste tra i re-render completi del pannello (ogni modifica di stato
	 * ricostruisce l'intero `innerHTML`, `fields.js`) — stessa tecnica di
	 * `editState` in `source-fields.js`: una variabile di modulo, azzerata
	 * solo al cambio di campo selezionato, mai per un semplice re-render
	 * dello stesso campo.
	 */
	var editState = { fieldId: null, index: null, error: null };

	/*
	 * QC-002: colonne degli addon nell'editor delle opzioni. Ogni addon registra una funzione che, dato il campo,
	 * restituisce le sue colonne (es. una colonna di punti per ogni scala del quiz); i valori finiscono in
	 * `options[i].addons[addon][key]`, solo scalari.
	 */
	var COLUMN_TYPES = [ 'number', 'checkbox', 'text', 'select' ];
	var ADDON_PATTERN = /^[a-z0-9-]{1,64}$/;
	var COLUMN_KEY_PATTERN = /^[a-z0-9_]{1,32}$/;
	var OPTION_ID_PATTERN = /^[a-z0-9]{8}$/;
	var MAX_TEXT_LENGTH = 200;
	var columnProviders = [];

	/*
	 * QU-C1 (core 1.8.0, docs/ARCHITECTURE.md §56.8): controlli del core che un addon dichiara inutili nei form con la
	 * sua funzione accesa. Elenco chiuso, per ora solo la casella dei prezzi a scaglioni (`tiered`).
	 */
	var HIDEABLE_CONTROLS = [ 'tiered' ];
	var hiddenControls = [];

	/**
	 * @param {string}        addon    Slug dell'addon.
	 * @param {Array<string>} controls Controlli da nascondere, fra `HIDEABLE_CONTROLS`; gli altri sono ignorati.
	 * @param {Object}        [config] `{ feature }`: vale solo con quella funzione accesa.
	 * @return {boolean} `true` se almeno un controllo è stato registrato.
	 */
	function hideControls( addon, controls, config ) {
		if ( 'string' !== typeof addon || ! ADDON_PATTERN.test( addon ) || ! Array.isArray( controls ) ) {
			window.console.warn( 'Logicoo Form: hideControls() richiede uno slug /^[a-z0-9-]{1,64}$/ e un elenco di controlli.' );
			return false;
		}

		var known = controls.filter( function ( control ) {
			var ok = -1 !== HIDEABLE_CONTROLS.indexOf( control );

			if ( ! ok ) {
				window.console.warn( 'Logicoo Form: controllo non nascondibile ignorato:', control );
			}

			return ok;
		} );

		if ( ! known.length ) {
			return false;
		}

		hiddenControls.push( { addon: addon, controls: known, feature: config && 'string' === typeof config.feature ? config.feature : '' } );

		return true;
	}

	/**
	 * @param {string} control Controllo.
	 * @return {boolean} Un addon con la funzione accesa lo nasconde.
	 */
	function controlHidden( control ) {
		return hiddenControls.some( function ( entry ) {
			return -1 !== entry.controls.indexOf( control ) && ( '' === entry.feature || LFB.Features.isEnabled( entry.feature ) );
		} );
	}

	/**
	 * @param {string}   addon    Slug dell'addon (id della sua funzione, QC-001).
	 * @param {Function} provider `( field ) => [ { key, type, label, options? } ]`; `type` fra number, checkbox, text,
	 *                            select (`options: [ [ valore, etichetta ], … ]`).
	 * @param {Object}   [config] `{ feature }`: colonne mostrate solo con quella funzione accesa (QC-003).
	 * @return {boolean} `true` se la registrazione è valida.
	 */
	function registerColumns( addon, provider, config ) {
		if ( 'string' !== typeof addon || ! ADDON_PATTERN.test( addon ) || 'function' !== typeof provider ) {
			window.console.warn( 'Logicoo Form: registerColumns() richiede uno slug /^[a-z0-9-]{1,64}$/ e una funzione.' );
			return false;
		}

		columnProviders.push( { addon: addon, provider: provider, feature: config && 'string' === typeof config.feature ? config.feature : '' } );

		return true;
	}

	/**
	 * Colonne valide per questo campo, nell'ordine di registrazione.
	 *
	 * @param {Object} field Campo corrente.
	 * @return {Array<Object>}
	 */
	function addonColumns( field ) {
		var columns = [];

		columnProviders.forEach( function ( entry ) {
			if ( '' !== entry.feature && ! LFB.Features.isEnabled( entry.feature ) ) {
				return;
			}

			var declared;

			try {
				declared = entry.provider( field );
			} catch ( error ) {
				window.console.warn( 'Logicoo Form: colonne non disponibili per l\'addon "' + entry.addon + '".', error );
				return;
			}

			( Array.isArray( declared ) ? declared : [] ).forEach( function ( column ) {
				if ( ! column || 'string' !== typeof column.key || ! COLUMN_KEY_PATTERN.test( column.key ) || -1 === COLUMN_TYPES.indexOf( column.type ) ) {
					window.console.warn( 'Logicoo Form: colonna ignorata per l\'addon "' + entry.addon + '":', column );
					return;
				}

				columns.push( {
					addon: entry.addon,
					key: column.key,
					type: column.type,
					label: String( column.label || column.key ),
					options: 'select' === column.type && Array.isArray( column.options ) ? column.options.filter( function ( option ) {
						return Array.isArray( option ) && option.length >= 2;
					} ) : []
				} );
			} );
		} );

		return columns;
	}

	function addonValue( opt, column ) {
		var data = opt.addons && opt.addons[ column.addon ];
		var value = data ? data[ column.key ] : undefined;

		return undefined === value || null === value ? '' : String( value );
	}

	function addonColumnsHtml( opt, idx, columns ) {
		if ( ! columns.length ) {
			return '';
		}

		return '<div class="logicoo-form-option-addon-row">' + columns.map( function ( column ) {
			var value = addonValue( opt, column );
			var attrs = ' data-role="option-addon" data-index="' + idx + '" data-addon="' + escAttr( column.addon ) + '" data-key="' + escAttr( column.key ) + '" data-type="' + escAttr( column.type ) + '"';
			var control;

			if ( 'checkbox' === column.type ) {
				return '<label class="logicoo-form-property-row-checkbox"><input type="checkbox"' + attrs + ( '' !== value && '0' !== value ? ' checked' : '' ) + '> ' + esc( column.label ) + '</label>';
			}

			if ( 'select' === column.type ) {
				control = '<select' + attrs + '>' + column.options.map( function ( option ) {
					return '<option value="' + escAttr( String( option[ 0 ] ) ) + '"' + ( String( option[ 0 ] ) === value ? ' selected' : '' ) + '>' + esc( String( option[ 1 ] ) ) + '</option>';
				} ).join( '' ) + '</select>';
			} else {
				control = '<input type="text"' + ( 'number' === column.type ? ' inputmode="decimal"' : ' maxlength="' + MAX_TEXT_LENGTH + '"' ) + attrs + ' value="' + escAttr( value ) + '">';
			}

			return '<label class="logicoo-form-option-addon-field"><span>' + esc( column.label ) + '</span>' + control + '</label>';
		} ).join( '' ) + '</div>';
	}

	/**
	 * Opzione con il valore di una colonna aggiornato; un valore vuoto toglie la chiave (e l'oggetto rimasto vuoto).
	 *
	 * @param {Object} opt   Opzione.
	 * @param {string} addon Slug.
	 * @param {string} key   Chiave.
	 * @param {string} value Valore ('' = assente).
	 * @return {Object}
	 */
	function withAddonValue( opt, addon, key, value ) {
		var addons = Object.assign( {}, opt.addons || {} );
		var data = Object.assign( {}, addons[ addon ] || {} );

		if ( '' === value ) {
			delete data[ key ];
		} else {
			data[ key ] = value;
		}

		if ( Object.keys( data ).length ) {
			addons[ addon ] = data;
		} else {
			delete addons[ addon ];
		}

		var next = Object.assign( {}, opt );

		if ( Object.keys( addons ).length ) {
			next.addons = addons;
		} else {
			delete next.addons;
		}

		return next;
	}

	/**
	 * Normalizza una riga `options[]` (forma semplice stringa, o `{label, value}`
	 * LF-001, o con le 4 chiavi a scaglioni SC-001) in un oggetto per
	 * l'editor — mai riscritta in forma semplice. Le chiavi a scaglioni
	 * sono preservate solo se `pricing_mode: 'tiered'` è già presente
	 * (nessuna chiave spuria aggiunta a un'opzione a prezzo fisso).
	 *
	 * @param {Array} options Righe grezze di `options[]`.
	 * @return {Array<Object>}
	 */
	function normalize( options ) {
		return options.map( function ( opt ) {
			if ( opt && 'object' === typeof opt ) {
				var row = { label: opt.label || '', value: ( undefined === opt.value || null === opt.value ) ? null : opt.value };

				// QM-C2: l'id stabile assegnato dal core al salvataggio segue l'opzione in ogni modifica e spostamento.
				if ( 'string' === typeof opt.id && OPTION_ID_PATTERN.test( opt.id ) ) {
					row.id = opt.id;
				}

				if ( 'tiered' === opt.pricing_mode ) {
					row.pricing_mode = 'tiered';
					row.tiers = Array.isArray( opt.tiers ) ? opt.tiers : [];
					row.tier_calc_mode = opt.tier_calc_mode || 'unit';
					row.tier_overflow = opt.tier_overflow || 'block';
				}

				// BK-020: i posti dell'opzione restano anche con "Limited places" spento (il campo li conserva).
				if ( undefined !== opt.places && null !== opt.places ) {
					row.places = opt.places;
				}

				// QC-002: i dati degli addon restano sull'opzione anche se nessun addon li mostra (addon spento).
				if ( opt.addons && 'object' === typeof opt.addons && ! Array.isArray( opt.addons ) ) {
					row.addons = opt.addons;
				}

				return row;
			}

			return { label: opt, value: null };
		} );
	}

	/**
	 * Validazione bloccante di coerenza tra fasce (§15.2, Livello 1) —
	 * esportata (`LFB.Options.tiersAreValid`) perché riusata anche da
	 * `source-fields.js::fieldHasNumericOption()` per decidere se
	 * un'opzione a scaglioni rende il proprio campo eleggibile come sorgente
	 * del Totale.
	 *
	 * @param {Array} tiers Righe `{min, max, price}` grezze.
	 * @return {{valid: boolean, reason: (string|null)}} `reason` è uno tra
	 *         `'empty'`/`'row'`/`'overlap'`/`'gap'`, `null` se `valid` è `true`.
	 */
	function tiersAreValid( tiers ) {
		var list = Array.isArray( tiers ) ? tiers : [];

		if ( 0 === list.length ) {
			return { valid: false, reason: 'empty' };
		}

		var parsed = [];

		for ( var i = 0; i < list.length; i++ ) {
			var min = parseTierBound( list[ i ].min );
			var max = parseTierBound( list[ i ].max );

			if ( null === min || null === max || min > max ) {
				return { valid: false, reason: 'row' };
			}

			parsed.push( { min: min, max: max } );
		}

		parsed.sort( function ( a, b ) {
			return a.min - b.min;
		} );

		for ( var j = 0; j < parsed.length - 1; j++ ) {
			if ( parsed[ j ].max >= parsed[ j + 1 ].min ) {
				return { valid: false, reason: 'overlap' };
			}

			if ( parsed[ j ].max + 1 !== parsed[ j + 1 ].min ) {
				return { valid: false, reason: 'gap' };
			}
		}

		return { valid: true, reason: null };
	}

	/**
	 * @param {*} raw Valore grezzo di `min`/`max` di una fascia.
	 * @return {?number} L'intero corrispondente, o `null` se `raw` non è un intero (SPECIFICATION §18, confini sempre interi).
	 */
	function parseTierBound( raw ) {
		var trimmed = String( ( undefined === raw || null === raw ) ? '' : raw ).trim();

		if ( '' === trimmed || ! /^-?\d+$/.test( trimmed ) ) {
			return null;
		}

		return parseInt( trimmed, 10 );
	}

	function errorMessage( i18n, reason ) {
		if ( 'empty' === reason ) {
			return i18n.tiersErrorEmpty;
		}

		if ( 'overlap' === reason ) {
			return i18n.tiersErrorOverlap;
		}

		if ( 'gap' === reason ) {
			return i18n.tiersErrorGap;
		}

		return i18n.tiersErrorRow;
	}

	function tierRowHtml( i18n, tier, tIdx ) {
		var min = ( undefined === tier.min || null === tier.min ) ? '' : tier.min;
		var max = ( undefined === tier.max || null === tier.max ) ? '' : tier.max;
		var price = ( undefined === tier.price || null === tier.price ) ? '' : tier.price;

		return '<div class="logicoo-form-tier-row" data-tier-index="' + tIdx + '">' +
			'<input type="number" step="1" data-role="tier-min" data-tier-index="' + tIdx + '" value="' + escAttr( min ) + '" placeholder="' + escAttr( i18n.tierMinPlaceholder ) + '" aria-label="' + escAttr( i18n.tierMinPlaceholder ) + '">' +
			'<input type="number" step="1" data-role="tier-max" data-tier-index="' + tIdx + '" value="' + escAttr( max ) + '" placeholder="' + escAttr( i18n.tierMaxPlaceholder ) + '" aria-label="' + escAttr( i18n.tierMaxPlaceholder ) + '">' +
			'<input type="text" class="logicoo-form-option-value" inputmode="decimal" data-role="tier-price" data-tier-index="' + tIdx + '" value="' + escAttr( price ) + '" placeholder="' + escAttr( i18n.optionValueLabel ) + '" aria-label="' + escAttr( i18n.optionValueLabel ) + '">' +
			'<button type="button" class="button-link-delete" data-role="tier-remove" data-tier-index="' + tIdx + '">' +
				'<span class="logicoo-form-icon" aria-hidden="true"></span>' +
				'<span class="screen-reader-text">' + esc( i18n.tierRemove ) + '</span>' +
			'</button>' +
		'</div>';
	}

	function tiersEditorHtml( i18n, opt, optIdx, error ) {
		var tiers = Array.isArray( opt.tiers ) ? opt.tiers : [];
		var rowsHtml = tiers.map( function ( t, tIdx ) {
			return tierRowHtml( i18n, t, tIdx );
		} ).join( '' );

		var calcModeHtml = '<div><label>' + esc( i18n.tierCalcModeLabel ) + '</label><select data-role="tier-calc-mode">' +
			TIER_CALC_MODES.map( function ( m ) {
				return '<option value="' + m[ 0 ] + '"' + ( m[ 0 ] === ( opt.tier_calc_mode || 'unit' ) ? ' selected' : '' ) + '>' + esc( i18n[ m[ 1 ] ] ) + '</option>';
			} ).join( '' ) + '</select></div>';

		var overflowHtml = '<div><label>' + esc( i18n.tierOverflowLabel ) + '</label><select data-role="tier-overflow">' +
			TIER_OVERFLOW_MODES.map( function ( m ) {
				return '<option value="' + m[ 0 ] + '"' + ( m[ 0 ] === ( opt.tier_overflow || 'block' ) ? ' selected' : '' ) + '>' + esc( i18n[ m[ 1 ] ] ) + '</option>';
			} ).join( '' ) + '</select></div>';

		return '<div class="logicoo-form-tiers-editor" data-option-index="' + optIdx + '">' +
			rowsHtml +
			'<button type="button" class="button" data-role="tier-add" data-index="' + optIdx + '">' + esc( i18n.addTier ) + '</button>' +
			'<div class="logicoo-form-tiers-editor-grid">' + calcModeHtml + overflowHtml + '</div>' +
			( error ? '<p class="logicoo-form-tiers-editor-error">' + esc( errorMessage( i18n, error ) ) + '</p>' : '' ) +
			'<button type="button" class="button button-primary" data-role="tiers-editor-done" data-index="' + optIdx + '">' + esc( i18n.tiersDone ) + '</button>' +
		'</div>';
	}

	function tiersCountText( i18n, count ) {
		return 1 === count ? i18n.tiersCountOne.replace( '%d', '1' ) : i18n.tiersCountOther.replace( '%d', String( count ) );
	}

	/**
	 * BK-020: colonna "Places" sotto l'opzione, solo con "Limited places" acceso. Vuoto = illimitati.
	 *
	 * @param {Object} i18n Stringhe.
	 * @param {Object} opt  Opzione normalizzata.
	 * @param {number} idx  Indice.
	 * @return {string}
	 */
	function placesRowHtml( i18n, opt, idx ) {
		var id = 'logicoo-form-option-places-' + idx;
		var value = ( undefined === opt.places || null === opt.places ) ? '' : opt.places;

		return '<div class="logicoo-form-option-places-row">' +
			'<label for="' + escAttr( id ) + '">' + esc( i18n.placesColumn ) + '<span class="screen-reader-text"> ' + esc( ( i18n.placesOptionLabel || '%s' ).replace( '%s', opt.label ) ) + '</span></label>' +
			'<input type="number" min="0" step="1" id="' + escAttr( id ) + '" data-role="option-places" data-index="' + idx + '" value="' + escAttr( value ) + '" placeholder="' + escAttr( i18n.placesUnlimited ) + '">' +
			'</div>';
	}

	function optionRowHtml( i18n, opt, idx, isEditingTiers, error, columns, places ) {
		var numValue = null === opt.value || undefined === opt.value ? '' : opt.value;
		var isTiered = 'tiered' === opt.pricing_mode;

		var mainRow = '<div class="logicoo-form-option-row' + ( isTiered ? ' is-tiered' : '' ) + '">' +
			'<input type="text" data-role="option-value" data-index="' + idx + '" value="' + escAttr( opt.label ) + '" aria-label="' + escAttr( i18n.newOptionLabel.replace( '%d', String( idx + 1 ) ) ) + '">' +
			'<input type="text" class="logicoo-form-option-value" inputmode="decimal" data-role="option-num-value" data-index="' + idx + '" value="' + escAttr( numValue ) + '" placeholder="' + escAttr( i18n.optionValueLabel ) + '" aria-label="' + escAttr( i18n.optionValueLabel ) + '">' +
			'<button type="button" class="button-link-delete" data-role="option-remove" data-index="' + idx + '">' +
				'<span class="logicoo-form-icon" aria-hidden="true"></span>' +
				'<span class="screen-reader-text">' + esc( i18n.removeOption ) + '</span>' +
			'</button></div>';

		/*
		 * SC-005/§15.7: controllo simmetrico al checkbox "sum_all" di
		 * `fields.js` — disabilitato quando un Totale valore/i del form ha
		 * già `sum_all` attivo, **ma solo se questa opzione non è già a
		 * scaglioni**: stessa asimmetria "impedisci di attivare, mai di
		 * disattivare" per non creare un vicolo cieco reciproco (vedi
		 * commento gemello in `fields.js::renderRow()`).
		 */
		var tieredDisabled = ! isTiered && LFB.State.hasAnySumAllTotal();
		// QU-C1: un addon dichiara inutile la casella; un'opzione già a scaglioni la conserva, con una riga che lo dice.
		var tieredHidden = controlHidden( 'tiered' );

		if ( tieredHidden && ! isTiered ) {
			return '<div class="logicoo-form-option-item" data-option-index="' + idx + '">' + mainRow + ( places ? placesRowHtml( i18n, opt, idx ) : '' ) + addonColumnsHtml( opt, idx, columns || [] ) + '</div>';
		}

		var toggleRow = '<div class="logicoo-form-option-tiered-row">' +
			'<label class="logicoo-form-property-row-checkbox"><input type="checkbox" data-role="option-tiered-toggle" data-index="' + idx + '"' + ( isTiered ? ' checked' : '' ) + ( tieredDisabled ? ' disabled' : '' ) + '> ' + esc( i18n.tieredPricingLabel ) + '</label>' +
			( isTiered
				? '<span class="logicoo-form-option-tiers-summary">' + esc( tiersCountText( i18n, Array.isArray( opt.tiers ) ? opt.tiers.length : 0 ) ) + '</span>' +
					'<button type="button" class="button-link" data-role="option-tiers-edit" data-index="' + idx + '">' + esc( isEditingTiers ? i18n.tiersHide : i18n.tiersConfigure ) + '</button>'
				: '' ) +
		'</div>' +
		( tieredDisabled ? '<p class="logicoo-form-cross-validation-hint">' + esc( i18n.tieredPricingDisabledHint ) + '</p>' : '' ) +
		( tieredHidden ? '<p class="logicoo-form-cross-validation-hint">' + esc( i18n.tieredPricingNotNeeded ) + '</p>' : '' );

		return '<div class="logicoo-form-option-item" data-option-index="' + idx + '">' + mainRow + ( places ? placesRowHtml( i18n, opt, idx ) : '' ) + addonColumnsHtml( opt, idx, columns || [] ) + toggleRow +
			( isEditingTiers ? tiersEditorHtml( i18n, opt, idx, error ) : '' ) +
		'</div>';
	}

	/**
	 * Tenta di chiudere l'editor delle fasce eventualmente aperto,
	 * validandolo (§15.2, Livello 1). Chiamata sia dal pulsante "Fatto" sia
	 * prima di aprire l'editor di un'altra opzione — stesso trattamento in
	 * entrambi i casi, mai una via per chiudere un editor con fasce
	 * incoerenti senza passare da qui.
	 *
	 * @param {Object}   field   Campo corrente.
	 * @param {string}   key     Chiave della proprietà opzioni (sempre `'options'`).
	 * @param {Object[]} options Opzioni normalizzate correnti.
	 * @return {boolean} `true` se non c'era nulla da chiudere o la chiusura è riuscita; `false` se bloccata da fasce incoerenti (editState aggiornato con l'errore).
	 */
	function attemptCloseEditor( field, key, options ) {
		if ( null === editState.index ) {
			return true;
		}

		var opt = options[ editState.index ];
		var result = tiersAreValid( opt && Array.isArray( opt.tiers ) ? opt.tiers : [] );

		if ( ! result.valid ) {
			editState.error = result.reason;
			return false;
		}

		editState.index = null;
		editState.error = null;
		return true;
	}

	function render( container, field, key ) {
		var i18n = LFB.cfg.i18n;

		if ( editState.fieldId !== field.id ) {
			editState.fieldId = field.id;
			editState.index = null;
			editState.error = null;
		}

		var options = normalize( Array.isArray( field[ key ] ) ? field[ key ] : [] );
		var columns = addonColumns( field );

		var rowsHtml = options.map( function ( opt, idx ) {
			return optionRowHtml( i18n, opt, idx, idx === editState.index, idx === editState.index ? editState.error : null, columns, true === field.places_enabled );
		} ).join( '' );

		container.innerHTML = rowsHtml + '<button type="button" class="button" data-role="option-add">' + esc( i18n.addOption ) + '</button>';

		function writeOptions( next ) {
			LFB.State.updateFieldProperty( field.id, key, next );
		}

		/*
		 * Le opzioni si rileggono dal campo a ogni scrittura: il ridisegno del pannello è rinviato a dopo il `click`
		 * (P-14, `render.js`), quindi un secondo cambiamento subito dopo il primo (valore digitato, poi una casella
		 * cliccata) troverebbe in `options` la copia di prima e cancellerebbe il primo.
		 */
		function currentOptions() {
			return normalize( Array.isArray( field[ key ] ) ? field[ key ] : [] );
		}

		function cloneOptions() {
			return currentOptions().map( function ( opt ) {
				return Object.assign( {}, opt );
			} );
		}

		container.onclick = function ( event ) {
			var trigger = event.target.closest( '[data-role]' );
			var role = trigger ? trigger.getAttribute( 'data-role' ) : null;

			if ( ! role ) {
				return;
			}

			if ( 'option-add' === role ) {
				if ( ! attemptCloseEditor( field, key, currentOptions() ) ) {
					render( container, field, key );
					return;
				}

				var withNew = cloneOptions();
				withNew.push( { label: i18n.newOptionLabel.replace( '%d', String( withNew.length + 1 ) ), value: null } );
				writeOptions( withNew );
				return;
			}

			if ( 'option-remove' === role ) {
				var removeIdx = parseInt( trigger.getAttribute( 'data-index' ), 10 );
				var withoutRemoved = cloneOptions();
				withoutRemoved.splice( removeIdx, 1 );

				if ( editState.index === removeIdx ) {
					editState.index = null;
					editState.error = null;
				}

				writeOptions( withoutRemoved );
				return;
			}

			if ( 'option-tiers-edit' === role ) {
				var editIdx = parseInt( trigger.getAttribute( 'data-index' ), 10 );

				if ( editState.index === editIdx ) {
					attemptCloseEditor( field, key, currentOptions() );
					render( container, field, key );
					return;
				}

				if ( ! attemptCloseEditor( field, key, currentOptions() ) ) {
					render( container, field, key );
					return;
				}

				editState.index = editIdx;
				editState.error = null;
				render( container, field, key );
				return;
			}

			if ( 'tiers-editor-done' === role ) {
				if ( ! attemptCloseEditor( field, key, currentOptions() ) ) {
					render( container, field, key );
					return;
				}

				render( container, field, key );
				return;
			}

			if ( 'tier-add' === role ) {
				var addOptIdx = parseInt( trigger.getAttribute( 'data-index' ), 10 );
				var withNewTier = cloneOptions();
				var tiers = Array.isArray( withNewTier[ addOptIdx ].tiers ) ? withNewTier[ addOptIdx ].tiers.slice() : [];
				tiers.push( { min: '', max: '', price: null } );
				withNewTier[ addOptIdx ] = Object.assign( {}, withNewTier[ addOptIdx ], { tiers: tiers } );
				writeOptions( withNewTier );
				return;
			}

			if ( 'tier-remove' === role ) {
				var tierOptIdx = editState.index;
				var tierIdx = parseInt( trigger.getAttribute( 'data-tier-index' ), 10 );
				var withoutTier = cloneOptions();
				var remainingTiers = ( Array.isArray( withoutTier[ tierOptIdx ].tiers ) ? withoutTier[ tierOptIdx ].tiers.slice() : [] );
				remainingTiers.splice( tierIdx, 1 );
				withoutTier[ tierOptIdx ] = Object.assign( {}, withoutTier[ tierOptIdx ], { tiers: remainingTiers } );
				editState.error = null;
				writeOptions( withoutTier );
			}
		};

		container.onchange = function ( event ) {
			var target = event.target;
			var role = target.getAttribute( 'data-role' );

			if ( 'option-addon' === role ) {
				var addonIdx = parseInt( target.getAttribute( 'data-index' ), 10 );
				var columnType = target.getAttribute( 'data-type' );
				var addonRaw = 'checkbox' === columnType ? ( target.checked ? '1' : '' ) : target.value.trim();

				if ( 'number' === columnType && ! isValidNumericValue( addonRaw ) ) {
					target.classList.add( 'logicoo-form-input-error' );
					target.setCustomValidity( i18n.optionValueInvalid );
					target.reportValidity();
					return;
				}

				target.classList.remove( 'logicoo-form-input-error' );
				target.setCustomValidity( '' );

				var withAddon = cloneOptions();
				withAddon[ addonIdx ] = withAddonValue( withAddon[ addonIdx ], target.getAttribute( 'data-addon' ), target.getAttribute( 'data-key' ), addonRaw.slice( 0, MAX_TEXT_LENGTH ) );
				writeOptions( withAddon );
				return;
			}

			if ( 'option-value' === role ) {
				var labelIdx = parseInt( target.getAttribute( 'data-index' ), 10 );
				var withLabel = cloneOptions();
				withLabel[ labelIdx ] = Object.assign( {}, withLabel[ labelIdx ], { label: target.value } );
				writeOptions( withLabel );
				return;
			}

			/*
			 * LF-002: rifiutato e segnalato (bordo rosso + tooltip nativo del
			 * browser via `setCustomValidity()`), mai troncato/azzerato in
			 * silenzio — stesso pattern per il prezzo di fascia (SC-001).
			 */
			if ( 'option-num-value' === role || 'tier-price' === role ) {
				var raw = target.value.trim();

				if ( ! isValidNumericValue( raw ) ) {
					target.classList.add( 'logicoo-form-input-error' );
					target.setCustomValidity( i18n.optionValueInvalid );
					target.reportValidity();
					return;
				}

				target.classList.remove( 'logicoo-form-input-error' );
				target.setCustomValidity( '' );

				if ( 'option-num-value' === role ) {
					var numIdx = parseInt( target.getAttribute( 'data-index' ), 10 );
					var withNum = cloneOptions();
					withNum[ numIdx ] = Object.assign( {}, withNum[ numIdx ], { value: '' === raw ? null : raw } );
					writeOptions( withNum );
					return;
				}

				var priceOptIdx = editState.index;
				var priceTierIdx = parseInt( target.getAttribute( 'data-tier-index' ), 10 );
				var withPrice = cloneOptions();
				var priceTiers = ( Array.isArray( withPrice[ priceOptIdx ].tiers ) ? withPrice[ priceOptIdx ].tiers.slice() : [] );
				priceTiers[ priceTierIdx ] = Object.assign( {}, priceTiers[ priceTierIdx ], { price: '' === raw ? null : raw } );
				withPrice[ priceOptIdx ] = Object.assign( {}, withPrice[ priceOptIdx ], { tiers: priceTiers } );
				editState.error = null;
				writeOptions( withPrice );
				return;
			}

			// BK-020: posti dell'opzione, intero ≥ 0; vuoto = illimitati (il server normalizza comunque).
			if ( 'option-places' === role ) {
				var placesRaw = target.value.trim();
				var placesIdx = parseInt( target.getAttribute( 'data-index' ), 10 );
				var withPlaces = cloneOptions();

				if ( '' !== placesRaw && ! /^\d+$/.test( placesRaw ) ) {
					target.setCustomValidity( i18n.placesInvalid );
					target.reportValidity();
					return;
				}

				target.setCustomValidity( '' );
				withPlaces[ placesIdx ] = Object.assign( {}, withPlaces[ placesIdx ] );

				if ( '' === placesRaw ) {
					delete withPlaces[ placesIdx ].places;
				} else {
					withPlaces[ placesIdx ].places = parseInt( placesRaw, 10 );
				}

				writeOptions( withPlaces );
				return;
			}

			if ( 'tier-min' === role || 'tier-max' === role ) {
				var boundOptIdx = editState.index;
				var boundTierIdx = parseInt( target.getAttribute( 'data-tier-index' ), 10 );
				var withBound = cloneOptions();
				var boundTiers = ( Array.isArray( withBound[ boundOptIdx ].tiers ) ? withBound[ boundOptIdx ].tiers.slice() : [] );
				var boundKey = 'tier-min' === role ? 'min' : 'max';
				boundTiers[ boundTierIdx ] = Object.assign( {}, boundTiers[ boundTierIdx ], boundKey === 'min' ? { min: target.value } : { max: target.value } );
				withBound[ boundOptIdx ] = Object.assign( {}, withBound[ boundOptIdx ], { tiers: boundTiers } );
				editState.error = null;
				writeOptions( withBound );
				return;
			}

			if ( 'tier-calc-mode' === role || 'tier-overflow' === role ) {
				var modeOptIdx = editState.index;
				var withMode = cloneOptions();
				var modeKey = 'tier-calc-mode' === role ? 'tier_calc_mode' : 'tier_overflow';
				var patch = {};
				patch[ modeKey ] = target.value;
				withMode[ modeOptIdx ] = Object.assign( {}, withMode[ modeOptIdx ], patch );
				writeOptions( withMode );
				return;
			}

			if ( 'option-tiered-toggle' === role ) {
				var toggleIdx = parseInt( target.getAttribute( 'data-index' ), 10 );
				var withToggle = cloneOptions();

				if ( target.checked ) {
					withToggle[ toggleIdx ] = Object.assign( {}, withToggle[ toggleIdx ], {
						pricing_mode: 'tiered',
						tiers: [ { min: '', max: '', price: null } ],
						tier_calc_mode: 'unit',
						tier_overflow: 'block'
					} );
					editState.index = toggleIdx;
					editState.error = null;
				} else {
					var revertedOpt = Object.assign( {}, withToggle[ toggleIdx ] );
					delete revertedOpt.pricing_mode;
					delete revertedOpt.tiers;
					delete revertedOpt.tier_calc_mode;
					delete revertedOpt.tier_overflow;
					withToggle[ toggleIdx ] = revertedOpt;

					if ( editState.index === toggleIdx ) {
						editState.index = null;
						editState.error = null;
					}
				}

				writeOptions( withToggle );
			}
		};
	}


	/**
	 * QP-002/§24.4: editor delle fasce per il campo Quantità con prezzo
	 * proprio — stessa grafica e stessi controlli dell'editor per opzione
	 * (`tierRowHtml()`, modalità di calcolo/overflow), ma sulle proprietà
	 * `tiers`/`tier_calc_mode`/`tier_overflow` del campo stesso. Sempre
	 * aperto (nessun "Fatto"); l'incoerenza tra fasce è mostrata in linea,
	 * mai bloccante (il server degrada a "nessun prezzo", §24.3).
	 *
	 * @param {Element} container Contenitore vuoto nel pannello proprietà.
	 * @param {Object}  field     Campo Quantità corrente.
	 */
	function renderFieldTiers( container, field ) {
		var i18n = LFB.cfg.i18n;
		var tiers = Array.isArray( field.tiers ) ? field.tiers : [];
		var validity = tiersAreValid( tiers );

		var rowsHtml = tiers.map( function ( t, tIdx ) {
			return tierRowHtml( i18n, t, tIdx );
		} ).join( '' );

		function selectHtml( role, labelKey, modes, current ) {
			return '<div><label>' + esc( i18n[ labelKey ] ) + '</label><select data-role="' + role + '">' +
				modes.map( function ( m ) {
					return '<option value="' + m[ 0 ] + '"' + ( m[ 0 ] === current ? ' selected' : '' ) + '>' + esc( i18n[ m[ 1 ] ] ) + '</option>';
				} ).join( '' ) + '</select></div>';
		}

		container.innerHTML = '<div class="logicoo-form-tiers-editor">' + rowsHtml +
			'<button type="button" class="button" data-role="tier-add">' + esc( i18n.addTier ) + '</button>' +
			'<div class="logicoo-form-tiers-editor-grid">' +
				selectHtml( 'tier-calc-mode', 'tierCalcModeLabel', TIER_CALC_MODES, field.tier_calc_mode || 'unit' ) +
				selectHtml( 'tier-overflow', 'tierOverflowLabel', TIER_OVERFLOW_MODES, field.tier_overflow || 'block' ) +
			'</div>' +
			( validity.valid ? '' : '<p class="logicoo-form-tiers-editor-error">' + esc( errorMessage( i18n, validity.reason ) ) + '</p>' ) +
		'</div>';

		function write( patch ) {
			var key = Object.keys( patch )[ 0 ];

			LFB.State.updateFieldProperty( field.id, key, patch[ key ] );
		}

		container.onclick = function ( event ) {
			var trigger = event.target.closest( '[data-role]' );
			var role = trigger ? trigger.getAttribute( 'data-role' ) : null;

			if ( 'tier-add' === role ) {
				write( { tiers: tiers.concat( [ { min: '', max: '', price: null } ] ) } );
				return;
			}

			if ( 'tier-remove' === role ) {
				var next = tiers.slice();
				next.splice( parseInt( trigger.getAttribute( 'data-tier-index' ), 10 ), 1 );
				write( { tiers: next } );
			}
		};

		container.onchange = function ( event ) {
			var target = event.target;
			var role = target.getAttribute( 'data-role' );
			var tIdx = parseInt( target.getAttribute( 'data-tier-index' ), 10 );
			var updated = tiers.slice();

			if ( 'tier-calc-mode' === role ) {
				write( { tier_calc_mode: target.value } );
				return;
			}

			if ( 'tier-overflow' === role ) {
				write( { tier_overflow: target.value } );
				return;
			}

			if ( 'tier-price' === role ) {
				var raw = target.value.trim();

				if ( ! isValidNumericValue( raw ) ) {
					target.classList.add( 'logicoo-form-input-error' );
					target.setCustomValidity( i18n.optionValueInvalid );
					target.reportValidity();
					return;
				}

				updated[ tIdx ] = Object.assign( {}, updated[ tIdx ], { price: '' === raw ? null : raw } );
				write( { tiers: updated } );
				return;
			}

			if ( 'tier-min' === role || 'tier-max' === role ) {
				var patch = {};
				patch[ 'tier-min' === role ? 'min' : 'max' ] = target.value;
				updated[ tIdx ] = Object.assign( {}, updated[ tIdx ], patch );
				write( { tiers: updated } );
			}
		};
	}

	LFB.Options = { render: render, normalize: normalize, tiersAreValid: tiersAreValid, renderFieldTiers: renderFieldTiers, registerColumns: registerColumns, hideControls: hideControls };
} )( window.LogicooFormBuilder );
