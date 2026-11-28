/**
 * Costruttore di Formulario — pannello proprietà del campo selezionato.
 *
 * Un'unica tabella dichiarativa (`TYPE_FIELDS`) invece di un file per tipo:
 * più facile da mantenere per tipi con molte proprietà in comune (stesso
 * principio di `Settings\SettingsSchema` lato PHP). Un addon aggiunge le
 * proprie righe con `registerTypeRows()` (in fondo al file).
 *
 * Eventi sempre su `change`, mai `input`: ogni modifica ri-renderizza
 * l'intero pannello, con `input` un campo di testo perderebbe il focus a
 * ogni carattere digitato.
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB ) {
	'use strict';

	var esc = LFB.escapeHtml;
	var escAttr = LFB.escapeAttr;

	/*
	 * "Data di riferimento" del limite periodo (`date_limit_value`, tipo
	 * `date` in `TYPE_FIELDS.datemanual`) — rispetta lo stesso
	 * `date_format` scelto per il campo, non il formato del browser/OS come
	 * un `<input type="date">` nativo mostrerebbe sempre (non
	 * personalizzabile via attributi). Lo stato resta sempre ISO
	 * `aaaa-mm-gg` (stessa convenzione già usata da `Validation\Rules\
	 * DateLimitRule`, indipendente da `date_format` — vedi il suo docblock):
	 * solo la VISUALIZZAZIONE nel builder cambia, con conversione bidirezionale
	 * qui. Stessa tabella `sizes`/`separator` di `assets/frontend/js/
	 * date-field.js` (duplicata deliberatamente: contesto admin separato,
	 * nessun bundler/import condiviso in questo progetto), con l'aggiunta di
	 * `order` per la conversione da/verso ISO.
	 */
	var DATE_LIMIT_FORMATS = {
		'd/m/Y': { order: [ 'd', 'm', 'Y' ], sizes: [ 2, 2, 4 ], separator: '/' },
		'm/d/Y': { order: [ 'm', 'd', 'Y' ], sizes: [ 2, 2, 4 ], separator: '/' },
		'Y-m-d': { order: [ 'Y', 'm', 'd' ], sizes: [ 4, 2, 2 ], separator: '-' }
	};

	function resolveDateLimitFormat( format ) {
		return DATE_LIMIT_FORMATS[ format ] || DATE_LIMIT_FORMATS[ 'd/m/Y' ];
	}

	function formatDateLimitDigits( digits, spec ) {
		var parts = [];
		var pos = 0;

		spec.sizes.forEach( function ( size ) {
			if ( digits.length > pos ) {
				parts.push( digits.substring( pos, pos + size ) );
				pos += size;
			}
		} );

		return parts.join( spec.separator );
	}

	/**
	 * @param {string} iso    Valore salvato in stato, sempre `aaaa-mm-gg` (o vuoto).
	 * @param {string} format `date_format` corrente del campo.
	 * @return {string} Stringa da mostrare nell'input, nel formato scelto.
	 */
	function isoToDateLimitDisplay( iso, format ) {
		var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec( iso || '' );

		if ( ! m ) {
			return '';
		}

		var parts = { Y: m[ 1 ], m: m[ 2 ], d: m[ 3 ] };
		var spec = resolveDateLimitFormat( format );

		return spec.order.map( function ( token ) {
			return parts[ token ];
		} ).join( spec.separator );
	}

	/**
	 * @param {string} display Testo digitato nell'input, nel formato scelto.
	 * @param {string} format  `date_format` corrente del campo.
	 * @return {string} `aaaa-mm-gg` da scrivere in stato, o stringa vuota se
	 *                   il testo non è una data completa/valida (mai
	 *                   scritta in stato — l'input resta com'è, non ancora
	 *                   committato, stesso principio non distruttivo di
	 *                   LF-002 per il valore numerico delle opzioni).
	 */
	function dateLimitDisplayToIso( display, format ) {
		var digits = ( display || '' ).replace( /\D/g, '' );

		if ( 8 !== digits.length ) {
			return '';
		}

		var spec = resolveDateLimitFormat( format );
		var pos = 0;
		var parts = {};

		spec.order.forEach( function ( token, idx ) {
			var size = spec.sizes[ idx ];
			parts[ token ] = digits.substring( pos, pos + size );
			pos += size;
		} );

		var year = parseInt( parts.Y, 10 );
		var month = parseInt( parts.m, 10 );
		var day = parseInt( parts.d, 10 );

		// Stessa verifica di validità calendario di `checkdate()` lato server.
		var testDate = new Date( year, month - 1, day );

		if ( testDate.getFullYear() !== year || testDate.getMonth() !== month - 1 || testDate.getDate() !== day ) {
			return '';
		}

		return parts.Y + '-' + parts.m + '-' + parts.d;
	}

	function inputTypeOptions() {
		return [
			[ 'any', 'inputTypeAny' ],
			[ 'letters', 'inputTypeLetters' ],
			[ 'numbers', 'inputTypeNumbers' ],
			[ 'alphanumeric', 'inputTypeAlphanumeric' ]
		];
	}

	/*
	 * Fonte: `LogicooFormBuilderData.phonePrefixes`, localizzato da
	 * `Admin\Assets::phone_prefix_options()` a partire da
	 * `Support\PhonePrefixes::all()` — stessa fonte di verità del menu a
	 * tendina reale nel frontend (`Fields\TelField`), nomi già tradotti
	 * server-side nella lingua dell'utente admin corrente: `renderRow()`
	 * mostra `i18n[o[1]] || o[1]`, quindi con `o[1]` già tradotto non serve
	 * alcuna voce i18n corrispondente.
	 */
	function phonePrefixOptions() {
		return ( window.LogicooFormBuilderData && window.LogicooFormBuilderData.phonePrefixes ) || [];
	}

	var TYPE_FIELDS = {
		text: [
			{ key: 'placeholder', type: 'text', label: 'placeholder' },
			{ key: 'minlength', type: 'number', label: 'minLength' },
			{ key: 'maxlength', type: 'number', label: 'maxLength' },
			{ key: 'input_type', type: 'select', label: 'inputType', options: inputTypeOptions() }
		],
		email: [
			{ key: 'placeholder', type: 'text', label: 'placeholder' }
		],
		url: [
			{ key: 'placeholder', type: 'text', label: 'placeholder' },
			{ key: 'default_value', type: 'text', label: 'urlDefaultValue' },
			{ key: 'strict_format_enabled', type: 'checkbox', label: 'urlStrictFormatEnabled' },
			{ key: 'minlength', type: 'number', label: 'minLength' },
			{ key: 'maxlength', type: 'number', label: 'maxLength' }
		],
		hidden: [
			{ key: 'default_value', type: 'text', label: 'hiddenDefaultValue', hint: 'hiddenDefaultValueHint' }
		],
		textarea: [
			{ key: 'placeholder', type: 'text', label: 'placeholder' },
			{ key: 'minlength', type: 'number', label: 'minLength' },
			{ key: 'maxlength', type: 'number', label: 'maxLength' },
			{ key: 'input_type', type: 'select', label: 'inputType', options: inputTypeOptions() },
			{ key: 'single_line', type: 'checkbox', label: 'singleLine' }
		],
		select: [
			{ key: 'options', type: 'options-list', label: 'options' },
			{ key: 'selection_mode', type: 'select', label: 'selectionMode', options: [ [ 'single', 'selectionSingle' ], [ 'multiple', 'selectionMultiple' ] ] },
			{ key: 'placeholder', type: 'text', label: 'selectPlaceholder' },
			{ key: 'searchable', type: 'checkbox', label: 'selectSearchable' },
			{ key: 'places_enabled', type: 'places', label: 'placesEnabled' }
		],
		checkbox: [
			{ key: 'options', type: 'options-list', label: 'options' },
			{ key: 'selection_mode', type: 'select', label: 'selectionMode', options: [ [ 'multiple', 'selectionMultiple' ], [ 'single', 'selectionSingle' ] ] },
			{ key: 'places_enabled', type: 'places', label: 'placesEnabled' }
		],
		radio: [
			{ key: 'options', type: 'options-list', label: 'options' },
			{ key: 'places_enabled', type: 'places', label: 'placesEnabled' }
		],
		section: [
			{ key: 'show_divider', type: 'checkbox', label: 'sectionShowDivider' }
		],
		html: [
			{ key: 'content', type: 'textarea-code', label: 'htmlContent' }
		],
		file: [
			{ key: 'file_extensions', type: 'text', label: 'fileExtensions' },
			{ key: 'file_max_count', type: 'number', label: 'fileMaxCount' },
			{ key: 'file_max_size', type: 'number', label: 'fileMaxSize' }
		],
		tel: [
			{ key: 'placeholder', type: 'text', label: 'placeholder' },
			{ key: 'prefix_enabled', type: 'checkbox', label: 'telPrefixEnabled' },
			{ key: 'prefix_restrict_enabled', type: 'checkbox', label: 'telPrefixRestrictEnabled' },
			{ key: 'prefix_restrict_value', type: 'select', label: 'telPrefixRestrictValue', options: phonePrefixOptions() },
			{ key: 'digits_exact_enabled', type: 'checkbox', label: 'telDigitsExactEnabled' },
			{ key: 'digits_exact_count', type: 'number', label: 'telDigitsExactCount' }
		],
		time: [
			{ key: 'time_format', type: 'select', label: 'timeFormat', options: [ [ '24', 'timeFormat24' ], [ '12', 'timeFormat12' ] ] },
			{ key: 'time_mode', type: 'select', label: 'timeMode', options: [ [ 'select', 'timeModeSelect' ], [ 'text', 'timeModeText' ] ] },
			{ key: 'minute_step', type: 'select', label: 'timeMinuteStep', options: [
				[ '1', 'timeStep1' ], [ '5', 'timeStep5' ], [ '10', 'timeStep10' ],
				[ '15', 'timeStep15' ], [ '20', 'timeStep20' ], [ '30', 'timeStep30' ]
			] }
		],
		datemanual: [
			{ key: 'placeholder', type: 'text', label: 'placeholder' },
			{ key: 'date_format', type: 'select', label: 'dateFormat', options: [ [ 'd/m/Y', 'dateFormatDMY' ], [ 'm/d/Y', 'dateFormatMDY' ], [ 'Y-m-d', 'dateFormatYMD' ] ] },
			{ key: 'date_check_valid', type: 'checkbox', label: 'dateCheckValid' },
			// BK-001: "Typed" o "Calendar"; con "Calendar" le regole del calendario (`date-calendar-editor.js`)
			// sostituiscono il limite di data, che resta salvato per un eventuale ritorno a "Typed".
			{ key: 'date_input', type: 'date-input', label: 'dateInput' },
			{ key: 'date_limit_enabled', type: 'checkbox', label: 'dateLimitEnabled', typedOnly: true },
			{ key: 'date_limit_type', type: 'select', label: 'dateLimitType', options: [ [ 'after', 'dateLimitAfter' ], [ 'before', 'dateLimitBefore' ] ], typedOnly: true },
			{ key: 'date_limit_value', type: 'date', label: 'dateLimitValue', typedOnly: true },
			// BK-022: posti per giorno (vuoto = nessun limite), con o senza calendario.
			{ key: 'day_places', type: 'day-places', label: 'dayPlaces' }
		],
		rating: [
			{ key: 'rating_mode', type: 'select', label: 'ratingMode', options: [ [ 'stars', 'ratingModeStars' ], [ 'slider', 'ratingModeSlider' ] ] },
			// Rilevante solo per `rating_mode: 'slider'` — sempre visibile
			// comunque, stesso trattamento già in uso per ogni altra
			// proprietà "condizionale" del pannello (es. `date_limit_type`/
			// `_value`, rilevanti solo se `date_limit_enabled` ma sempre
			// mostrati): questo pannello non ha visibilità condizionale tra
			// righe.
			{ key: 'rating_slider_default', type: 'number', label: 'ratingSliderDefault' }
		],
		quantity: [
			{ key: 'qty_min', type: 'number', label: 'qtyMin' },
			{ key: 'qty_max', type: 'number', label: 'qtyMax' },
			{ key: 'qty_default', type: 'number', label: 'qtyDefault' },
			{ key: 'qty_step', type: 'number', label: 'qtyStep' },
			{ key: 'qty_show_limits', type: 'checkbox', label: 'qtyShowLimits' },
			{ key: 'qty_manual_input', type: 'checkbox', label: 'qtyManualInput' },
			{ key: 'qty_pricing_mode', type: 'qty-pricing', label: 'qtyPricingMode' }
		],
		total: [
			{ key: 'display_mode', type: 'select', label: 'totalDisplayMode', options: [ [ 'number', 'totalDisplayModeNumber' ], [ 'currency', 'totalDisplayModeCurrency' ] ] },
			{ key: 'decimals', type: 'number', label: 'totalDecimals' },
			{ key: 'currency_symbol', type: 'text', label: 'totalCurrencySymbol' },
			{ key: 'currency_position', type: 'select', label: 'totalCurrencyPosition', options: [ [ 'before', 'totalCurrencyPositionBefore' ], [ 'after', 'totalCurrencyPositionAfter' ] ] },
			{ key: 'sum_all', type: 'checkbox', label: 'totalSumAll' },
			{ key: 'source_fields', type: 'field-picker-list', label: 'sourceFieldsTitle' }
		],
		/*
		 * "Totale quantità": stesse righe di `total` — le stringhe i18n
		 * `totalDisplayMode`/`totalDecimals`/ecc. sono abbastanza generiche da
		 * riusarle. `source_fields` riusa lo stesso control
		 * `field-picker-list`/lo stesso contenitore `LFB.SourceFields`, che
		 * sceglie da sé la variante "solo campi Quantità" in base a
		 * `field.type` (vedi `source-fields.js`).
		 */
		// RP-004 (docs/ARCHITECTURE.md §31.5): testi vuoti = default tradotti nel form ("Add", "Item {n}", "Remove").
		repeater: [
			{ key: 'min', type: 'number', label: 'repeaterMin' },
			{ key: 'max', type: 'number', label: 'repeaterMax' },
			{ key: 'add_label', type: 'text', label: 'repeaterAddLabel', placeholder: 'repeaterAddPlaceholder' },
			{ key: 'item_title', type: 'text', label: 'repeaterItemTitle', placeholder: 'repeaterItemPlaceholder', hint: 'repeaterItemTitleHint' },
			{ key: 'remove_label', type: 'text', label: 'repeaterRemoveLabel', placeholder: 'repeaterRemovePlaceholder' },
			// RP-030…033 — spente di default: il gruppo resta com'era. Un pulsante nascosto non si stampa nel form.
			{ key: 'add_full_width', type: 'checkbox', label: 'repeaterAddFullWidth' },
			{ key: 'hide_duplicate', type: 'checkbox', label: 'repeaterHideDuplicate' },
			{ key: 'hide_collapse', type: 'checkbox', label: 'repeaterHideCollapse' },
			{ key: 'hide_move', type: 'checkbox', label: 'repeaterHideMove' },
			// RP-014 — subtotale per riga, moltiplicato facoltativamente per una Quantità della riga.
			{ key: 'subtotal', type: 'checkbox', label: 'repeaterSubtotal' },
			{ key: 'subtotal_quantity_field_id', type: 'field-select', label: 'repeaterSubtotalQuantity', fieldTypes: [ 'quantity' ], groupChildren: true }
		],
		total_quantity: [
			{ key: 'display_mode', type: 'select', label: 'totalDisplayMode', options: [ [ 'number', 'totalDisplayModeNumber' ], [ 'currency', 'totalDisplayModeCurrency' ] ] },
			{ key: 'decimals', type: 'number', label: 'totalDecimals' },
			{ key: 'currency_symbol', type: 'text', label: 'totalCurrencySymbol' },
			{ key: 'currency_position', type: 'select', label: 'totalCurrencyPosition', options: [ [ 'before', 'totalCurrencyPositionBefore' ], [ 'after', 'totalCurrencyPositionAfter' ] ] },
			{ key: 'sum_all', type: 'checkbox', label: 'totalSumAll' },
			{ key: 'source_fields', type: 'field-picker-list', label: 'sourceFieldsTitle' }
		]
	};

	/**
	 * Vero se il form non salva le risposte ("Don't save entries"): senza risposte salvate nessun posto si prende.
	 *
	 * @return {boolean}
	 */
	function storageDisabled() {
		var input = document.querySelector( 'input[type="checkbox"][name$="disable_storage"]' );

		return !! ( input && input.checked );
	}

	/**
	 * BK-031 — accende "Track the status of entries" nelle impostazioni del form, se è spenta, e lo dice con un avviso
	 * del builder (QU-C3). Non la spegne mai: il gestore può farlo a mano.
	 *
	 * @param {Object} i18n Stringhe.
	 */
	function turnOnStatusTracking( i18n ) {
		var input = document.querySelector( 'input[type="checkbox"][name$="track_status"]' );

		if ( ! input || input.checked ) {
			return;
		}

		input.checked = true;
		input.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );

		if ( 'function' === typeof LFB.notify ) {
			LFB.notify( 'logicoo-form', { message: i18n.trackStatusOn, type: 'info' } );
		}
	}

	/**
	 * Impostazioni dei posti di un campo a scelta (BK-020…BK-024): interruttore, campo Data e campo Quantità collegati,
	 * regola "Show places left". I posti di ogni opzione stanno nella colonna "Places" dell'editor delle opzioni.
	 *
	 * @param {Object} i18n  Stringhe.
	 * @param {Object} field Campo.
	 * @return {string}
	 */
	function placesSettingsHtml( i18n, field ) {
		var p = 'logicoo-form-places-' + field.id;
		var on = true === field.places_enabled;
		var show = -1 !== [ 'always', 'below', 'never' ].indexOf( field.places_show ) ? field.places_show : 'below';
		var below = 'number' === typeof field.places_show_below ? field.places_show_below : 5;
		var html = '<div class="logicoo-form-settings-field"><label><input type="checkbox" data-key="places_enabled" aria-describedby="' + escAttr( p + '-hint' ) + '"' + ( on ? ' checked' : '' ) + '> ' + esc( i18n.placesEnabled ) + '</label>' +
			'<p class="description" id="' + escAttr( p + '-hint' ) + '">' + esc( i18n.placesEnabledHint ) + '</p>' +
			( on && storageDisabled() ? '<p class="logicoo-form-cross-validation-hint">' + esc( i18n.placesNoStorage ) + '</p>' : '' ) +
			'</div>';

		if ( ! on ) {
			return html;
		}

		function selectRow( suffix, key, labelText, optionsHtml, hint ) {
			var id = p + '-' + suffix;

			return '<div class="logicoo-form-settings-field"><label for="' + escAttr( id ) + '">' + esc( labelText ) + '</label>' +
				'<select id="' + escAttr( id ) + '" data-key="' + key + '"' + ( hint ? ' aria-describedby="' + escAttr( id + '-hint' ) + '"' : '' ) + '>' + optionsHtml + '</select>' +
				( hint ? '<p class="description" id="' + escAttr( id + '-hint' ) + '">' + esc( hint ) + '</p>' : '' ) + '</div>';
		}

		html += selectRow( 'date', 'places_date_field', i18n.placesDateField, fieldSelectOptions( i18n, { fieldTypes: [ 'datemanual' ] }, field.places_date_field, field ), i18n.placesDateFieldHint );
		html += selectRow( 'qty', 'places_quantity_field', i18n.placesQuantityField, fieldSelectOptions( i18n, { fieldTypes: [ 'quantity', 'text' ] }, field.places_quantity_field, field ), i18n.placesQuantityFieldHint );
		html += selectRow( 'show', 'places_show', i18n.placesShow, [ [ 'always', 'placesShowAlways' ], [ 'below', 'placesShowBelow' ], [ 'never', 'placesShowNever' ] ].map( function ( o ) {
			return '<option value="' + o[ 0 ] + '"' + ( o[ 0 ] === show ? ' selected' : '' ) + '>' + esc( i18n[ o[ 1 ] ] ) + '</option>';
		} ).join( '' ), '' );

		if ( 'below' === show ) {
			html += '<div class="logicoo-form-settings-field"><label for="' + escAttr( p + '-below' ) + '">' + esc( i18n.placesShowBelowValue ) + '</label>' +
				'<input type="number" min="1" step="1" id="' + escAttr( p + '-below' ) + '" data-key="places_show_below" value="' + escAttr( String( below ) ) + '"></div>';
		}

		return html;
	}

	function renderRow( i18n, spec, value, field ) {
		// Righe registrate da un addon (`registerTypeRows`): etichette già tradotte, mai chiavi i18n del core.
		var label = esc( spec.literal ? spec.label : ( i18n[ spec.label ] || spec.label ) );
		var key = spec.key;

		if ( 'checkbox' === spec.type ) {
			/*
			 * SC-005/§15.7: il checkbox "Somma automaticamente tutti i campi"
			 * del solo Totale **valore/i** (`total`, mai `total_quantity` —
			 * vedi `LFB.State.hasAnySumAllTotal()`) è disabilitato quando
			 * esiste già un'opzione a scaglioni nel form — **ma solo se non è
			 * già attivo su QUESTO campo**: un checkbox già selezionato resta
			 * sempre deselezionabile, altrimenti un form con la combinazione
			 * vietata già presente (JSON importato a mano, bypassando questo
			 * stesso controllo) resterebbe bloccato in un vicolo cieco — né
			 * questo checkbox né quello simmetrico su un'opzione (`LFB.Options`)
			 * sarebbero mai spuntabili/despuntabili. Stessa asimmetria
			 * "impedisci di attivare, mai di disattivare" applicata in
			 * `options-editor.js` per il controllo simmetrico.
			 */
			var sumAllDisabled = 'sum_all' === key && 'total' === field.type && ! value && LFB.State.hasAnyTieredOption();

			return '<div class="logicoo-form-settings-field"><label><input type="checkbox" data-key="' + key + '"' +
				( value ? ' checked' : '' ) + ( sumAllDisabled ? ' disabled' : '' ) + '> ' + label + '</label>' +
				( sumAllDisabled ? '<p class="logicoo-form-cross-validation-hint">' + esc( i18n.totalSumAllDisabledHint ) + '</p>' : '' ) +
			'</div>';
		}

		if ( 'field-select' === spec.type ) {
			return '<div class="logicoo-form-settings-field"><label>' + label + '</label><select data-key="' + key + '">' + fieldSelectOptions( i18n, spec, value, field ) + '</select></div>';
		}

		if ( 'select' === spec.type ) {
			var opts = spec.options.map( function ( o ) {
				var selected = o[ 0 ] === value ? ' selected' : '';
				return '<option value="' + escAttr( o[ 0 ] ) + '"' + selected + '>' + esc( spec.literal ? o[ 1 ] : ( i18n[ o[ 1 ] ] || o[ 1 ] ) ) + '</option>';
			} ).join( '' );

			return '<div class="logicoo-form-settings-field"><label>' + label + '</label><select data-key="' + key + '">' + opts + '</select></div>';
		}

		/*
		 * QP-001–QP-005/§24.4: blocco "Prezzo" del campo Quantità — selettore
		 * di modalità (`data-key`, gestito dal `container.onchange` generico),
		 * poi solo i controlli pertinenti alla modalità scelta. Il contenitore
		 * delle fasce è popolato da `renderPanel()` (`LFB.Options.renderFieldTiers`).
		 */
		if ( 'qty-pricing' === spec.type ) {
			var pricingMode = value || 'none';
			var modes = [ [ 'none', 'qtyPricingNone' ], [ 'fixed', 'qtyPricingFixed' ], [ 'tiered', 'qtyPricingTiered' ] ];
			var modeHtml = '<div class="logicoo-form-settings-field"><label>' + label + '</label><select data-key="' + key + '">' +
				modes.map( function ( m ) {
					return '<option value="' + m[ 0 ] + '"' + ( m[ 0 ] === pricingMode ? ' selected' : '' ) + '>' + esc( i18n[ m[ 1 ] ] ) + '</option>';
				} ).join( '' ) + '</select></div>';

			if ( 'fixed' === pricingMode ) {
				modeHtml += '<div class="logicoo-form-settings-field"><label>' + esc( i18n.qtyUnitPrice ) + '</label>' +
					'<input type="text" inputmode="decimal" data-key="qty_unit_price" value="' + escAttr( field.qty_unit_price || '' ) + '"></div>';
			}

			if ( 'tiered' === pricingMode ) {
				modeHtml += '<div class="logicoo-form-settings-field"><div id="logicoo-form-qty-tiers-container"></div></div>';
			}

			return modeHtml;
		}

		// BK-020…BK-024: posti limitati del campo a scelta (righe proprie, etichette collegate ai controlli).
		if ( 'places' === spec.type ) {
			return placesSettingsHtml( i18n, field );
		}

		// BK-022: posti per giorno del campo Data; vuoto resta vuoto (nessun limite), mai 0.
		if ( 'day-places' === spec.type ) {
			var dayId = 'logicoo-form-day-places-' + field.id;
			var dayValue = 'number' === typeof value ? value : '';

			return '<div class="logicoo-form-settings-field"><label for="' + escAttr( dayId ) + '">' + label + '</label>' +
				'<input type="number" min="0" step="1" id="' + escAttr( dayId ) + '" data-key="' + key + '" value="' + escAttr( String( dayValue ) ) + '" placeholder="' + escAttr( i18n.placesUnlimited ) + '" aria-describedby="' + escAttr( dayId + '-hint' ) + '">' +
				'<p class="description" id="' + escAttr( dayId + '-hint' ) + '">' + esc( i18n.dayPlacesHint ) + '</p>' +
				( '' !== dayValue && storageDisabled() ? '<p class="logicoo-form-cross-validation-hint">' + esc( i18n.placesNoStorage ) + '</p>' : '' ) +
				'</div>';
		}

		// BK-001: modalità del campo Data, più il contenitore delle regole popolato da `renderPanel()`.
		if ( 'date-input' === spec.type ) {
			var calendar = 'calendar' === value;
			var inputId = 'logicoo-form-date-input-' + field.id;

			return '<div class="logicoo-form-settings-field"><label for="' + escAttr( inputId ) + '">' + label + '</label><select id="' + escAttr( inputId ) + '" data-key="' + key + '">' +
				'<option value="typed"' + ( calendar ? '' : ' selected' ) + '>' + esc( i18n.dateInputTyped ) + '</option>' +
				'<option value="calendar"' + ( calendar ? ' selected' : '' ) + '>' + esc( i18n.dateInputCalendar ) + '</option>' +
				'</select></div>' +
				( calendar ? '<div id="logicoo-form-date-calendar-container"></div>' : '' );
		}

		if ( 'textarea' === spec.type ) {
			return '<div class="logicoo-form-settings-field"><label>' + label + '</label><textarea data-key="' + key + '" rows="3">' + esc( value || '' ) + '</textarea></div>';
		}

		if ( 'textarea-code' === spec.type ) {
			return '<div class="logicoo-form-settings-field"><label>' + label + '</label><textarea data-key="' + key + '" rows="6">' + esc( value || '' ) + '</textarea></div>';
		}

		if ( 'date' === spec.type ) {
			var dlFormat = ( field && field.date_format ) || 'd/m/Y';
			var dlDisplay = isoToDateLimitDisplay( value, dlFormat );
			var dlPlaceholderKey = 'm/d/Y' === dlFormat ? 'dateLimitPlaceholderMDY' : ( 'Y-m-d' === dlFormat ? 'dateLimitPlaceholderYMD' : 'dateLimitPlaceholderDMY' );

			return '<div class="logicoo-form-settings-field"><label>' + label + '</label><input type="text" inputmode="numeric" maxlength="10" autocomplete="off" data-key="' + key + '" data-date-limit-format="' + escAttr( dlFormat ) + '" value="' + escAttr( dlDisplay ) + '" placeholder="' + escAttr( i18n[ dlPlaceholderKey ] ) + '"></div>';
		}

		/*
		 * LF-001/SC-001–SC-007: editor delle opzioni (incluse le fasce di
		 * prezzo a scaglioni di quantità), logica propria in `LFB.Options`
		 * (`options-editor.js`, stesso schema di
		 * `#logicoo-form-source-fields-container` subito sotto). Qui solo il
		 * contenitore vuoto, popolato da
		 * `renderPanel()` dopo l'assemblaggio dell'HTML.
		 */
		if ( 'options-list' === spec.type ) {
			return '<div class="logicoo-form-settings-field"><label>' + label + '</label><div id="logicoo-form-options-container"></div></div>';
		}

		/*
		 * LF-003/LF-007: `source_fields` non è una lista di stringhe come
		 * `options-list` — riepilogo/editor a comparsa per riga, logica
		 * propria in `LFB.SourceFields` (mirror del pattern già usato per
		 * `LFB.Conditions`). Qui solo il contenitore vuoto: popolato da
		 * `renderPanel()` dopo l'assemblaggio dell'HTML, stesso schema già
		 * in uso per `#logicoo-form-conditions-container`.
		 */
		if ( 'field-picker-list' === spec.type ) {
			return '<div class="logicoo-form-settings-field"><label>' + label + '</label><div id="logicoo-form-source-fields-container"></div></div>';
		}

		var inputType = 'number' === spec.type ? 'number' : 'text';
		var safeValue = undefined === value || null === value ? '' : value;
		var placeholder = spec.placeholder ? ' placeholder="' + escAttr( i18n[ spec.placeholder ] || '' ) + '"' : '';
		var hint = spec.hint ? '<p class="description">' + esc( i18n[ spec.hint ] || '' ) + '</p>' : '';

		if ( 'repeaterMax' === spec.label ) {
			label = esc( ( i18n.repeaterMax || '' ).replace( '%d', String( LFB.cfg.repeaterCeiling || 20 ) ) );
		}

		return '<div class="logicoo-form-settings-field"><label>' + label + '</label><input type="' + inputType + '" data-key="' + key + '" value="' + escAttr( safeValue ) + '"' + placeholder + '>' + hint + '</div>';
	}

	/*
	 * Pulsante icona-soltanto (icona "copia", nessun testo visibile): stesso
	 * pattern dei pulsanti azione della riga campo in `render.js`
	 * (`<span class="logicoo-form-icon">` + `<span class="screen-reader-text">`,
	 * mai `font-size:0` — vedi il commento gemello in `builder.css`).
	 *
	 * `describedBy` (facoltativo): id del titolo del blocco di un sotto-campo
	 * `text2col`, così i due pulsanti con lo stesso nome si distinguono
	 * (PF-005, docs/ARCHITECTURE.md §33.3).
	 */
	function shortcodeRow( i18n, field, describedBy ) {
		var placeholder = '{' + field.id + '}';
		var describedByAttr = describedBy ? ' aria-describedby="' + escAttr( describedBy ) + '"' : '';

		return '<div class="logicoo-form-settings-field"><label>' + esc( i18n.shortcodeCopy ) + '</label>' +
			'<div class="logicoo-form-shortcode-field"><code>' + esc( placeholder ) + '</code>' +
			'<button type="button" class="button" data-role="copy-shortcode" data-value="' + escAttr( placeholder ) + '"' + describedByAttr + '>' +
				'<span class="logicoo-form-icon" aria-hidden="true"></span>' +
				'<span class="screen-reader-text">' + esc( i18n.shortcodeCopy ) + '</span>' +
			'</button></div></div>';
	}

	/*
	 * Riga `{G:1:C}` di un campo dentro un gruppo ripetibile (GI-001,
	 * docs/ARCHITECTURE.md §35.1): stesso markup e stesso pulsante di
	 * `shortcodeRow()`, più un aiuto collegato con `aria-describedby`
	 * (dopo l'eventuale titolo del sotto-campo `text2col`).
	 */
	function groupItemRow( i18n, groupId, field, describedBy ) {
		var placeholder = '{' + groupId + ':1:' + field.id + '}';
		var hintId = 'logicoo-form-group-item-hint-' + field.id;
		var describedByIds = ( describedBy ? describedBy + ' ' : '' ) + hintId;

		return '<div class="logicoo-form-settings-field"><label>' + esc( i18n.groupItemId ) + '</label>' +
			'<div class="logicoo-form-shortcode-field"><code>' + esc( placeholder ) + '</code>' +
			'<button type="button" class="button" data-role="copy-shortcode" data-value="' + escAttr( placeholder ) + '" aria-describedby="' + escAttr( describedByIds ) + '">' +
				'<span class="logicoo-form-icon" aria-hidden="true"></span>' +
				'<span class="screen-reader-text">' + esc( i18n.groupItemIdCopy ) + '</span>' +
			'</button></div>' +
			'<p class="description" id="' + escAttr( hintId ) + '">' + esc( i18n.groupItemIdHint ) + '</p></div>';
	}

	function commonTop( i18n, field ) {
		return '<div class="logicoo-form-settings-field"><label>' + esc( i18n.label ) + '</label>' +
			'<input type="text" data-key="label" value="' + escAttr( field.label || '' ) + '"></div>';
	}

	function commonRest( i18n, field ) {
		var html = '';

		// Un campo Nascosto non mostra la descrizione (WD-C2): niente barra né posizione.
		if ( 'hidden' !== field.type ) {
			// HD-006, HD-010: barra di formattazione, campo e aiuto (`description-toolbar.js`).
			html += LFB.DescriptionToolbar.html( i18n, field );

			html += '<div class="logicoo-form-settings-field"><label>' + esc( i18n.descriptionPosition ) + '</label>' +
				'<select data-key="desc_position">' +
					'<option value="after_label"' + ( 'after_field' !== field.desc_position ? ' selected' : '' ) + '>' + esc( i18n.descAfterLabel ) + '</option>' +
					'<option value="after_field"' + ( 'after_field' === field.desc_position ? ' selected' : '' ) + '>' + esc( i18n.descAfterField ) + '</option>' +
				'</select></div>';
		}

		// Un gruppo ripetibile non è "obbligatorio": lo dice il suo minimo di righe (RP-004); un campo Nascosto non lo è
		// mai (WD-C2).
		if ( 'repeater' !== field.type && 'hidden' !== field.type ) {
			html += '<div class="logicoo-form-settings-field"><label><input type="checkbox" data-key="required"' +
				( field.required ? ' checked' : '' ) + '> ' + esc( i18n.required ) + '</label></div>';
		}

		// UR-C1 — un valore sensibile è sempre escluso dai dati: nessuna casella da togliere.
		if ( ! ( LFB.cfg.fieldTypes[ field.type ] || {} ).sensitive ) {
			html += '<div class="logicoo-form-settings-field"><label><input type="checkbox" data-key="exclude_from_data"' +
				( field.exclude_from_data ? ' checked' : '' ) + '> ' + esc( i18n.excludeFromData ) + '</label></div>';
		}

		if ( Object.prototype.hasOwnProperty.call( field, 'col_width' ) ) {
			var widths = [ [ '1/1', 'width1_1' ], [ '1/2', 'width1_2' ], [ '1/3', 'width1_3' ] ];
			html += '<div class="logicoo-form-settings-field"><label>' + esc( i18n.columnWidth ) + '</label><select data-key="col_width">' +
				widths.map( function ( w ) {
					return '<option value="' + w[ 0 ] + '"' + ( w[ 0 ] === field.col_width ? ' selected' : '' ) + '>' + esc( i18n[ w[ 1 ] ] ) + '</option>';
				} ).join( '' ) +
				'</select></div>';
		}

		return html;
	}

	function textTwoColSubFields( i18n, field, groupId ) {
		var subs = Array.isArray( field.sub ) ? field.sub : [];

		return subs.map( function ( sub, idx ) {
			var titleKey = 0 === idx ? 'sub1Label' : 'sub2Label';
			var titleId = sub.id ? 'logicoo-form-subfield-title-' + sub.id : '';

			return '<div class="logicoo-form-property-subfield" data-sub-index="' + idx + '">' +
				'<div class="logicoo-form-property-subfield-title"' + ( titleId ? ' id="' + escAttr( titleId ) + '"' : '' ) + '>' + esc( i18n[ titleKey ] ) + '</div>' +
				( sub.id ? shortcodeRow( i18n, sub, titleId ) : '' ) +
				( sub.id && groupId ? groupItemRow( i18n, groupId, sub, titleId ) : '' ) +
				'<div class="logicoo-form-settings-field"><label>' + esc( i18n.label ) + '</label>' +
					'<input type="text" data-sub-key="label" value="' + escAttr( sub.label || '' ) + '"></div>' +
				'<div class="logicoo-form-settings-field"><label>' + esc( i18n.placeholder ) + '</label>' +
					'<input type="text" data-sub-key="placeholder" value="' + escAttr( sub.placeholder || '' ) + '"></div>' +
				'<div class="logicoo-form-settings-field"><label>' +
					'<input type="checkbox" data-sub-key="required"' + ( sub.required ? ' checked' : '' ) + '> ' + esc( i18n.required ) + '</label></div>' +
				'<div class="logicoo-form-settings-field"><label>' +
					'<input type="checkbox" data-sub-key="exclude_from_data"' + ( sub.exclude_from_data ? ' checked' : '' ) + '> ' + esc( i18n.excludeFromData ) + '</label></div>' +
			'</div>';
		} ).join( '' );
	}

	/*
	 * Il contenuto del pannello è raggruppato in riquadri `<fieldset
	 * class="logicoo-form-settings-group">` con `<legend>`, stessa
	 * struttura/stesse classi CSS (`logicoo-form-settings-field`, ecc.)
	 * già usate da `FormSettingsMetaBox::render_group()`/`render_field()`
	 * per "Configurazione form" — nessun CSS nuovo da scrivere per lo stile
	 * di base: `builder.css`/`form-settings.css` sono già entrambi caricati
	 * sulla stessa schermata (`Admin\Assets::maybe_enqueue_builder()`), le
	 * regole di `form-settings.css` si applicano quindi automaticamente
	 * anche qui.
	 */
	function renderPanel( container, field ) {
		var i18n = LFB.cfg.i18n;
		var typeInfo = LFB.cfg.fieldTypes[ field.type ] || { label: field.type };
		// GI-001: `''` al primo livello. Sezione e HTML non hanno valore da citare.
		var groupId = 'section' !== field.type && 'html' !== field.type ? LFB.State.groupIdOf( field.id ) : '';

		var html = '<h3 class="logicoo-form-properties-title">' + esc( i18n.propertiesTitle ) + '<br>' + esc( typeInfo.label ) + '</h3>';

		// AP-012: tipo di un addon non attivo.
		if ( ! LFB.cfg.fieldTypes[ field.type ] ) {
			html += '<div class="notice notice-warning inline"><p>' + esc( i18n.unregisteredFieldType ) + '</p></div>';
		}

		html += '<fieldset class="logicoo-form-settings-group"><legend>' + esc( i18n.propertiesGroupGeneral ) + '</legend>';

		if ( 'text2col' !== field.type ) {
			html += shortcodeRow( i18n, field );

			if ( groupId ) {
				html += groupItemRow( i18n, groupId, field );
			}
		}

		html += commonTop( i18n, field );

		if ( 'text2col' !== field.type ) {
			html += commonRest( i18n, field );
		}

		html += '</fieldset>';

		var fieldSettingsHtml = 'text2col' === field.type
			? textTwoColSubFields( i18n, field, groupId )
			: ( TYPE_FIELDS[ field.type ] || [] ).filter( function ( spec ) {
				// QC-003: righe legate a una funzione del form spenta non si mostrano.
				return ( ! spec.feature || LFB.Features.isEnabled( spec.feature ) ) && ! ( spec.typedOnly && 'calendar' === field.date_input );
			} ).map( function ( spec ) {
				return renderRow( i18n, spec, field[ spec.key ], field );
			} ).join( '' );

		if ( fieldSettingsHtml ) {
			html += '<fieldset class="logicoo-form-settings-group"><legend>' + esc( i18n.propertiesGroupField ) + '</legend>' + fieldSettingsHtml + '</fieldset>';
		}

		html += '<fieldset class="logicoo-form-settings-group"><legend>' + esc( i18n.conditionsTitle ) + '</legend><div id="logicoo-form-conditions-container"></div></fieldset>';

		container.innerHTML = html;

		wireEvents( container, field );

		var optionsContainer = container.querySelector( '#logicoo-form-options-container' );

		if ( optionsContainer ) {
			LFB.Options.render( optionsContainer, field, 'options' );
		}

		var qtyTiersContainer = container.querySelector( '#logicoo-form-qty-tiers-container' );

		if ( qtyTiersContainer ) {
			LFB.Options.renderFieldTiers( qtyTiersContainer, field );
		}

		var dateCalendarContainer = container.querySelector( '#logicoo-form-date-calendar-container' );

		if ( dateCalendarContainer ) {
			LFB.DateCalendarEditor.render( dateCalendarContainer, field );
		}

		var sourceFieldsContainer = container.querySelector( '#logicoo-form-source-fields-container' );

		if ( sourceFieldsContainer ) {
			LFB.SourceFields.render( sourceFieldsContainer, field );
		}

		var conditionsContainer = container.querySelector( '#logicoo-form-conditions-container' );

		if ( conditionsContainer ) {
			LFB.Conditions.render( conditionsContainer, field );
		}
	}

	function wireEvents( container, field ) {
		container.onchange = function ( event ) {
			var target = event.target;
			var key = target.getAttribute( 'data-key' );

			if ( key ) {
				var value = 'checkbox' === target.type ? target.checked : target.value;

				if ( 'number' === target.type ) {
					value = '' === target.value ? 0 : Number( target.value );
				}

				// BK-022/BK-024: vuoto = nessun limite per giorno; soglia vuota = quella predefinita.
				if ( 'day_places' === key && '' === target.value.trim() ) {
					value = '';
				}

				if ( 'places_show_below' === key && '' === target.value.trim() ) {
					value = 5;
				}

				if ( 'date_limit_value' === key ) {
					if ( '' === target.value.trim() ) {
						value = '';
					} else {
						var isoValue = dateLimitDisplayToIso( target.value, target.getAttribute( 'data-date-limit-format' ) );

						if ( '' === isoValue ) {
							return;
						}

						value = isoValue;
					}
				}

				// BK-007: il vecchio limite di data diventa prima data o orizzonte al passaggio a "Calendar".
				if ( 'date_input' === key && 'calendar' === value ) {
					var patch = LFB.DateCalendarEditor.legacyPatch( field );

					Object.keys( patch ).forEach( function ( patchKey ) {
						LFB.State.updateFieldProperty( field.id, patchKey, patch[ patchKey ] );
					} );
				}

				LFB.State.updateFieldProperty( field.id, key, value );

				// BK-031: accendere i posti accende anche gli stati delle risposte, con un avviso.
				if ( 'places_enabled' === key && true === value ) {
					turnOnStatusTracking( LFB.cfg.i18n );
				}

				return;
			}

			var subKey = target.getAttribute( 'data-sub-key' );

			if ( subKey ) {
				var subEl = target.closest( '[data-sub-index]' );
				var subIndex = parseInt( subEl.getAttribute( 'data-sub-index' ), 10 );
				var subValue = 'checkbox' === target.type ? target.checked : target.value;
				LFB.State.updateSubFieldProperty( field.id, subIndex, subKey, subValue );
				return;
			}

		};

		/*
		 * Auto-formattazione mentre si digita nel campo "Data di riferimento"
		 * (separatori inseriti automaticamente) — stesso pattern di
		 * `assets/frontend/js/date-field.js`, ma su `input` invece che
		 * delegato al `container.onchange` sopra: qui serve reagire ad ogni
		 * carattere, non solo al blur/commit in stato (che avviene comunque
		 * solo su `change`, quindi nessun conflitto con il re-render
		 * dell'intero pannello a ogni modifica di stato citato in cima al file).
		 */
		var dateLimitInput = container.querySelector( '[data-date-limit-format]' );

		if ( dateLimitInput ) {
			dateLimitInput.addEventListener( 'input', function () {
				var spec = resolveDateLimitFormat( dateLimitInput.getAttribute( 'data-date-limit-format' ) );
				var digits = dateLimitInput.value.replace( /\D/g, '' ).substring( 0, 8 );
				var atEnd = dateLimitInput.selectionStart === dateLimitInput.value.length;

				dateLimitInput.value = formatDateLimitDigits( digits, spec );

				if ( atEnd ) {
					dateLimitInput.setSelectionRange( dateLimitInput.value.length, dateLimitInput.value.length );
				}
			} );
		}

		// `closest()`: un clic sull'icona interna ha come `event.target` lo
		// `<span>`, non il pulsante (PF-004).
		container.onclick = function ( event ) {
			var button = event.target.closest( '[data-role="copy-shortcode"]' );

			if ( button ) {
				copyToClipboard( button.getAttribute( 'data-value' ), button );
			}
		};

		LFB.DescriptionToolbar.wire( container, field );
	}

	/*
	 * Il pulsante è icona-soltanto (nessun testo visibile): la conferma
	 * "Copiato!" non può sostituire il `textContent` del pulsante (lo
	 * svuoterebbe dell'icona) — diventa uno stato visivo temporaneo
	 * (`.is-copied`, icona a segno di spunta, vedi `builder.css`) più
	 * l'aggiornamento dello `.screen-reader-text` per chi usa una tecnologia
	 * assistiva.
	 */
	function copyToClipboard( value, buttonEl ) {
		var srEl = buttonEl.querySelector( '.screen-reader-text' );
		var originalText = srEl ? srEl.textContent : '';

		var done = function () {
			buttonEl.classList.add( 'is-copied' );

			if ( srEl ) {
				srEl.textContent = LFB.cfg.i18n.shortcodeCopied;
			}

			setTimeout( function () {
				buttonEl.classList.remove( 'is-copied' );

				if ( srEl ) {
					srEl.textContent = originalText;
				}
			}, 1500 );
		};

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( value ).then( done, function () {
				fallbackCopy( value, done );
			} );
		} else {
			fallbackCopy( value, done );
		}
	}

	/**
	 * Fallback per browser privi di Clipboard API
	 * (`document.execCommand('copy')`), usato qui solo come ripiego,
	 * mai come via primaria.
	 */
	function fallbackCopy( value, done ) {
		var temp = document.createElement( 'textarea' );
		temp.value = value;
		temp.setAttribute( 'readonly', '' );
		temp.style.position = 'absolute';
		temp.style.left = '-9999px';
		document.body.appendChild( temp );
		temp.select();

		try {
			document.execCommand( 'copy' );
		} catch ( error ) {
			// Nessuna azione: la copia semplicemente non riesce su browser molto datati.
		}

		document.body.removeChild( temp );
		done();
	}

	/*
	 * P-02 — API pubblica per le righe di proprietà di un tipo di campo, anche
	 * di un addon (docs/ARCHITECTURE.md §20, stabile per la serie 1.x):
	 *
	 *     LFB.Fields.registerTypeRows( 'my_type', [
	 *         { key: 'my_text', type: 'text', label: 'Testo già tradotto' },
	 *         { key: 'my_mode', type: 'select', label: '…', options: [ [ 'a', 'Opzione A' ] ] }
	 *     ] );
	 *
	 * `key` e `typeKey`: `/^[a-z0-9_]+$/`; `type`: text, number, textarea,
	 * select, checkbox, field-select (dal 1.1.0, AP-004: un campo del form,
	 * `fieldTypes: [ 'text', … ]` facoltativo; salva l'id come stringa). Una chiave già usata per quel tipo, o una delle chiavi
	 * comuni del pannello, è ignorata con un avviso in console. I valori
	 * finiscono nelle proprietà del campo (`data-key`, stesso meccanismo del
	 * core) e seguono salvataggio, esportazione e importazione. Uno script di
	 * addon dichiara come dipendenza `logicoo-form-builder-fields` e chiama
	 * l'API al caricamento.
	 */
	var ROW_TYPES = [ 'text', 'number', 'textarea', 'select', 'checkbox', 'field-select' ];

	/**
	 * AP-004: opzioni della riga `field-select`, costruite dai campi del form a ogni resa del pannello. Esclusi il
	 * campo stesso e i tipi senza un valore proprio (`section`, `html`; di `text2col` contano i sotto-campi, di tipo
	 * `text`). Un id salvato che non esiste più resta selezionato, così non si perde in silenzio.
	 *
	 * @param {Object} i18n  Stringhe del builder.
	 * @param {Object} spec  Riga registrata (`fieldTypes` facoltativo).
	 * @param {*}      value Id salvato.
	 * @param {Object} field Campo di cui si mostra il pannello.
	 * @return {string} HTML delle `<option>`.
	 */
	function fieldSelectOptions( i18n, spec, value, field ) {
		var current = 'string' === typeof value ? value : '';
		var choices = [];

		// RP-014 — `groupChildren`: solo i campi del gruppo di cui si mostra il pannello.
		var entries = spec.groupChildren
			? ( Array.isArray( field.fields ) ? field.fields : [] ).map( function ( child ) {
				return { field: child };
			} )
			: LFB.State.getAllFieldsFlat();

		entries.forEach( function ( entry ) {
			var f = entry.field;

			if ( 'text2col' === f.type ) {
				( Array.isArray( f.sub ) ? f.sub : [] ).forEach( function ( sub ) {
					choices.push( { id: sub.id, label: sub.label, type: 'text' } );
				} );
				return;
			}

			if ( f.id !== field.id && 'section' !== f.type && 'html' !== f.type && 'repeater' !== f.type && ! ( LFB.cfg.fieldTypes[ f.type ] || {} ).sensitive ) {
				choices.push( { id: f.id, label: f.label, type: f.type } );
			}
		} );

		if ( spec.fieldTypes ) {
			choices = choices.filter( function ( choice ) {
				return -1 !== spec.fieldTypes.indexOf( choice.type );
			} );
		}

		var found = false;
		var html = '<option value="">' + esc( i18n.fieldSelectNone ) + '</option>';

		choices.forEach( function ( choice ) {
			var selected = choice.id === current;

			found = found || selected;
			html += '<option value="' + escAttr( choice.id ) + '"' + ( selected ? ' selected' : '' ) + '>' +
				esc( ( choice.label || choice.id ) + ' (' + choice.id + ')' ) + '</option>';
		} );

		if ( '' !== current && ! found ) {
			html += '<option value="' + escAttr( current ) + '" selected>' + esc( i18n.fieldSelectDeleted.replace( '%s', current ) ) + '</option>';
		}

		return html;
	}
	var RESERVED_KEYS = [ 'id', 'type', 'label', 'description', 'desc_position', 'required', 'exclude_from_data', 'col_width', 'conditions', 'cond_logic', 'sub', 'options' ];
	var KEY_PATTERN = /^[a-z0-9_]+$/;

	function registerTypeRows( typeKey, rows, options ) {
		var feature = options && 'string' === typeof options.feature ? options.feature : '';

		if ( 'string' !== typeof typeKey || ! KEY_PATTERN.test( typeKey ) || ! Array.isArray( rows ) ) {
			window.console.warn( 'Logicoo Form: registerTypeRows() richiede un typeKey /^[a-z0-9_]+$/ e un array di righe.' );
			return false;
		}

		var specs = TYPE_FIELDS[ typeKey ] || ( TYPE_FIELDS[ typeKey ] = [] );

		rows.forEach( function ( row ) {
			var valid = row && 'string' === typeof row.key && KEY_PATTERN.test( row.key ) && -1 !== ROW_TYPES.indexOf( row.type );

			if ( ! valid || -1 !== RESERVED_KEYS.indexOf( row.key ) || specs.some( function ( spec ) {
				return spec.key === row.key;
			} ) ) {
				window.console.warn( 'Logicoo Form: riga ignorata per il tipo "' + typeKey + '":', row );
				return;
			}

			var spec = { key: row.key, type: row.type, label: String( row.label || row.key ), literal: true };

			// QC-003: `registerTypeRows( type, rows, { feature: 'slug' } )` mostra le righe solo con la funzione accesa.
			if ( '' !== feature ) {
				spec.feature = feature;
			}

			if ( 'field-select' === row.type && Array.isArray( row.fieldTypes ) ) {
				spec.fieldTypes = row.fieldTypes.map( String );
			}

			if ( 'select' === row.type ) {
				spec.options = ( Array.isArray( row.options ) ? row.options : [] ).filter( function ( option ) {
					return Array.isArray( option ) && option.length >= 2;
				} ).map( function ( option ) {
					return [ String( option[ 0 ] ), String( option[ 1 ] ) ];
				} );
			}

			specs.push( spec );
		} );

		return true;
	}

	// `renderPanel` resta esportato: un addon esistente (Payments & Shop) lo avvolge.
	LFB.Fields = { renderPanel: renderPanel, registerTypeRows: registerTypeRows };
} )( window.LogicooFormBuilder );
