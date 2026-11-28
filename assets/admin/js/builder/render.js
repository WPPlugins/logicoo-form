/**
 * Costruttore di Formulario — rendering del layout a 3 colonne e punto di
 * avvio del builder.
 *
 * Eliminazione di un campo o di una pagina sempre con conferma nativa
 * (`confirm()`), in modo coerente tra le due azioni: `confirm()` nativo
 * su tutte le azioni distruttive del builder, scelto per semplicità e
 * accessibilità nativa da tastiera/screen reader.
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB ) {
	'use strict';

	var esc = LFB.escapeHtml;
	var escAttr = LFB.escapeAttr;
	var paletteEl, canvasEl, propertiesEl;

	/*
	 * Id del campo attualmente trascinato (trascinamento nativo HTML5, non
	 * uno stato in `LFB.State`: puramente un dettaglio di interazione, mai
	 * salvato/serializzato) — `event.dataTransfer.getData()` non è leggibile
	 * in modo affidabile durante `dragover` in tutti i browser, una
	 * variabile di modulo evita quel limite.
	 */
	var draggedFieldId = null;

	/*
	 * RO-001: indice della pagina trascinata dalla sua maniglia; esclude `draggedFieldId` (un trascinamento alla volta).
	 */
	var draggedPageIndex = null;

	/*
	 * PC-002: pagine con il riquadro delle condizioni aperto. Legato all'oggetto pagina, non all'indice: segue la
	 * pagina in un riordino e sparisce con lei. Solo in memoria, come la scelta del campo attivo.
	 */
	var openPageConditions = new WeakSet();

	function collapsedStorageKey() {
		return 'logicoo_form_collapsed_pages_' + LFB.State.formId;
	}

	function getCollapsedSet() {
		try {
			var raw = sessionStorage.getItem( collapsedStorageKey() );
			return raw ? new Set( JSON.parse( raw ) ) : new Set();
		} catch ( error ) {
			return new Set();
		}
	}

	function saveCollapsedSet( set ) {
		try {
			sessionStorage.setItem( collapsedStorageKey(), JSON.stringify( Array.from( set ) ) );
		} catch ( error ) {
			// sessionStorage non disponibile: la compressione non persiste, nessun impatto funzionale.
		}
	}

	/*
	 * RO-004: lo stato "compressa" è salvato per indice; prima di spostare o eliminare una pagina si rimappa, così
	 * segue la pagina e nessun indice orfano resta nel salvataggio. Va fatto prima della modifica di stato, che ridisegna.
	 */
	function remapCollapsedSet( mapFn ) {
		saveCollapsedSet( new Set( LFB.PageOrder.remapIndexes( Array.from( getCollapsedSet() ), mapFn ) ) );
	}

	/**
	 * Pulsante da mettere a fuoco al prossimo ridisegno (RO-002): la firma di P-14 contiene `data-page-index`, quindi
	 * dopo uno spostamento ritroverebbe il pulsante nella vecchia posizione, su un'altra pagina.
	 *
	 * @type {?{pageIndex: number, action: string}}
	 */
	var focusRequest = null;

	/**
	 * Attesa prima dell'annuncio di uno spostamento (RO-003), in ms: oltre il ridisegno e il ritorno del fuoco, anche
	 * quando il ridisegno è rinviato a dopo un `change` (P-14, `setTimeout( 0 )`).
	 *
	 * @type {number}
	 */
	var ANNOUNCE_DELAY = 400;

	/**
	 * RO-001…RO-004: sposta una pagina, con lo stato "compressa" che la segue, e lo annuncia ai lettori di schermo.
	 *
	 * @param {number}  from        Indice attuale.
	 * @param {number}  to          Indice finale.
	 * @param {?string} focusAction Pulsante usato da tastiera o clic (`page-move-up`/`page-move-down`), `null` col
	 *                              trascinamento.
	 */
	function movePage( from, to, focusAction ) {
		var count = LFB.State.data.pages.length;

		if ( from === to || from < 0 || to < 0 || from >= count || to >= count ) {
			return;
		}

		remapCollapsedSet( function ( index ) {
			return LFB.PageOrder.indexAfterMove( index, from, to );
		} );

		focusRequest = focusAction ? { pageIndex: to, action: focusAction } : null;

		if ( ! LFB.State.movePage( from, to ) || ! window.wp || ! window.wp.a11y || 'function' !== typeof window.wp.a11y.speak ) {
			return;
		}

		/*
		 * L'annuncio parte dopo il ritorno del fuoco sul pulsante (ridisegno, `focusRequest`): NVDA interrompe ciò che
		 * sta dicendo quando il fuoco cambia, quindi un annuncio fatto prima resterebbe tagliato dopo poche sillabe
		 * (verificato col log di NVDA, RO-M3); fatto dopo, si accoda al nome del pulsante.
		 */
		var message = LFB.cfg.i18n.pageMoved.replace( '%1$d', String( to + 1 ) ).replace( '%2$d', String( count ) );

		setTimeout( function () {
			window.wp.a11y.speak( message, 'polite' );
		}, ANNOUNCE_DELAY );
	}

	function paletteStorageKey() {
		return 'logicoo_form_palette_collapsed_' + LFB.State.formId;
	}

	function getPaletteCollapsed() {
		try {
			return '1' === sessionStorage.getItem( paletteStorageKey() );
		} catch ( error ) {
			return false;
		}
	}

	function savePaletteCollapsed( collapsed ) {
		try {
			sessionStorage.setItem( paletteStorageKey(), collapsed ? '1' : '0' );
		} catch ( error ) {
			// sessionStorage non disponibile: lo stato non persiste, nessun impatto funzionale.
		}
	}

	function applyPaletteCollapsedState( collapsed ) {
		var i18n = LFB.cfg.i18n;
		var columnsEl = paletteEl.parentElement;
		var toggleBtn = paletteEl.querySelector( '[data-action="toggle-palette"]' );

		paletteEl.classList.toggle( 'logicoo-form-builder-palette--collapsed', collapsed );

		if ( columnsEl ) {
			columnsEl.classList.toggle( 'logicoo-form-builder-columns--palette-collapsed', collapsed );
		}

		if ( toggleBtn ) {
			toggleBtn.setAttribute( 'aria-expanded', String( ! collapsed ) );
			toggleBtn.setAttribute( 'aria-label', collapsed ? i18n.expandPalette : i18n.collapsePalette );
			// Icona "+" per espandere, "«" per comprimere.
			toggleBtn.innerHTML = collapsed ? '+' : '&laquo;';
		}
	}

	function renderPalette() {
		var i18n = LFB.cfg.i18n;
		var typeKeys = Object.keys( LFB.cfg.fieldTypes );

		var buttons = typeKeys.map( function ( key ) {
			var info = LFB.cfg.fieldTypes[ key ];
			return '<button type="button" class="logicoo-form-palette-button" data-add-type="' + escAttr( key ) + '"' + ( LFB.Features.isTypeAvailable( key ) ? '' : ' hidden' ) + '>' + esc( info.label ) + '</button>';
		} ).join( '' );

		paletteEl.innerHTML =
			'<div class="logicoo-form-palette-header">' +
				'<h3 class="logicoo-form-palette-title">' + esc( i18n.paletteTitle ) + '</h3>' +
				'<button type="button" class="logicoo-form-palette-toggle" data-action="toggle-palette" aria-expanded="true">&laquo;</button>' +
			'</div>' +
			'<div class="logicoo-form-palette-body">' +
				buttons +
				'<button type="button" class="logicoo-form-palette-button logicoo-form-palette-add-page" data-action="add-page">' + esc( i18n.addPage ) + '</button>' +
			'</div>';

		applyPaletteCollapsedState( getPaletteCollapsed() );

		paletteEl.addEventListener( 'click', function ( event ) {
			var action = event.target.getAttribute( 'data-action' );

			if ( 'toggle-palette' === action ) {
				var collapsed = ! paletteEl.classList.contains( 'logicoo-form-builder-palette--collapsed' );
				applyPaletteCollapsedState( collapsed );
				savePaletteCollapsed( collapsed );
				return;
			}

			var addType = event.target.getAttribute( 'data-add-type' );

			if ( addType ) {
				handleQuickAdd( addType );
				return;
			}

			if ( 'add-page' === action ) {
				LFB.State.addPage();
			}
		} );
	}

	// QC-003: le voci di tavolozza legate a una funzione seguono subito l'interruttore della meta box.
	function applyPaletteGates() {
		paletteEl.querySelectorAll( '[data-add-type]' ).forEach( function ( button ) {
			button.hidden = ! LFB.Features.isTypeAvailable( button.getAttribute( 'data-add-type' ) );
		} );
	}

	function handleQuickAdd( typeKey ) {
		var pages = LFB.State.data.pages;

		if ( pages.length <= 1 ) {
			LFB.State.quickAddField( typeKey, 0, null );
			return;
		}

		LFB.PlacementModal.open( function ( pageIndex, afterFieldId ) {
			LFB.State.quickAddField( typeKey, pageIndex, afterFieldId );
		} );
	}

	var WIDTH_LABEL_KEYS = { '1/1': 'width1_1', '1/2': 'width1_2', '1/3': 'width1_3' };

	/**
	 * Badge compatto con la larghezza colonna del campo (1/1, 1/2, 1/3),
	 * per riconoscerla a colpo d'occhio nella lista campi senza dover aprire
	 * il pannello proprietà. Assente per `text2col`, l'unico tipo privo di
	 * `col_width` (ha un proprio layout fisso a 2 colonne, già segnalato dal
	 * suo badge tipo "Testo doppio (2 colonne)" — vedi `AbstractField`/
	 * `TextTwoColField`).
	 *
	 * @param {Object} i18n  Stringhe localizzate.
	 * @param {Object} field Campo.
	 * @return {string}
	 */
	function fieldWidthBadgeHtml( i18n, field ) {
		if ( ! Object.prototype.hasOwnProperty.call( field, 'col_width' ) ) {
			return '';
		}

		var width = field.col_width || '1/1';
		var labelKey = WIDTH_LABEL_KEYS[ width ] || WIDTH_LABEL_KEYS[ '1/1' ];

		return '<span class="logicoo-form-field-row-width" title="' + escAttr( i18n[ labelKey ] || width ) + '">' + esc( width ) + '</span>';
	}

	function fieldRowHtml( field, featureOff ) {
		var i18n = LFB.cfg.i18n;
		var isActive = field.id === LFB.State.activeFieldId;
		var typeLabel = ( LFB.cfg.fieldTypes[ field.type ] || {} ).label || field.type;
		// AP-012: tipo di un addon non attivo. Il campo resta (inerte nel sito); la riga lo segnala.
		var unregistered = ! LFB.cfg.fieldTypes[ field.type ];

		/*
		 * Prefisso "* " quando il campo è obbligatorio: stessa pillola del badge tipo, nessun nuovo elemento
		 * o colore — l'unico modo per capire a colpo d'occhio se un campo è
		 * obbligatorio senza aprire il pannello proprietà.
		 */
		// Un campo Nascosto non è mai obbligatorio (WD-C2), anche se lo dice un form importato.
		if ( field.required && 'hidden' !== field.type ) {
			typeLabel = '* ' + typeLabel;
		}

		/*
		 * `data-action="edit-field"` anche sulla riga stessa, non solo sul
		 * `<button>` dell'etichetta: nell'intervallo 1101–1600px l'etichetta è
		 * nascosta (`display: none` in `builder.css`, per lo spazio dei badge
		 * + icone azione), e senza questo non ci sarebbe nulla da cliccare
		 * per selezionare il campo. `closest('[data-action]')`
		 * nel gestore del click (sotto) risale al più vicino antenato con
		 * l'attributo: un click su un pulsante azione (sposta/elimina) risolve
		 * comunque prima al pulsante stesso (più vicino), mai a questo
		 * fallback sulla riga — nessun conflitto con le azioni esistenti.
		 *
		 * `draggable="true"`: l'intera riga è un sorgente di trascinamento
		 * nativo HTML5, ma solo se il gesto parte dalla maniglia dedicata
		 * (`data-action="drag-handle"`, icona a 6 puntini) — il gestore
		 * `dragstart` (`wireCanvasEvents()`) annulla il trascinamento se
		 * `event.target` non è dentro la maniglia, così un trascinamento
		 * accidentale iniziato altrove sulla riga (es. per selezionare del
		 * testo) non riordina nulla. Stessa primitiva di stato già usata dal
		 * popover "Sposta" (`LFB.State.moveFieldBefore()`/`moveFieldAfter()`),
		 * nessuna nuova logica di riordino.
		 *
		 * La maniglia è uno `<span>` non interattivo, non un `<button>`: un
		 * trascinamento reale del mouse che parte su un `<button>` nativo non
		 * genera `dragstart` in modo affidabile (il controllo intercetta il
		 * gesto per il proprio stato `:active`/focus). `aria-hidden="true"`,
		 * senza `screen-reader-text`: il percorso da tastiera/screen reader
		 * per riordinare resta comunque garantito da "Sposta su"/"Sposta
		 * giù"/il popover "Sposta" accanto, sempre pienamente accessibili —
		 * la maniglia è un miglioramento mouse/touch aggiuntivo, non l'unico
		 * modo di riordinare).
		 */
		return '<div class="logicoo-form-field-row' + ( isActive ? ' logicoo-form-field-row--active' : '' ) + ( unregistered ? ' logicoo-form-field-row--unregistered' : '' ) + '" data-field-id="' + escAttr( field.id ) + '" data-action="edit-field" draggable="true">' +
			'<span class="logicoo-form-field-row-type"' + ( unregistered ? ' title="' + escAttr( i18n.unregisteredFieldType ) + '"' : '' ) + '>' + esc( typeLabel ) +
				( unregistered ? '<span class="screen-reader-text"> ' + esc( i18n.unregisteredFieldType ) + '</span>' : '' ) + '</span>' +
			fieldWidthBadgeHtml( i18n, field ) +
			( featureOff ? '<span class="logicoo-form-page-badge">' + esc( i18n.featureDisabled ) + '</span>' : '' ) +
			'<button type="button" class="logicoo-form-field-row-label" data-action="edit-field">' + esc( field.label || field.id ) + '</button>' +
			'<div class="logicoo-form-field-row-actions">' +
				'<span class="logicoo-form-field-row-drag-handle" data-action="drag-handle" aria-hidden="true"><span class="logicoo-form-icon" aria-hidden="true"></span></span>' +
				'<button type="button" class="button" data-action="move-up"><span class="logicoo-form-icon" aria-hidden="true"></span><span class="screen-reader-text">' + esc( i18n.moveUp ) + '</span></button>' +
				'<button type="button" class="button" data-action="move-down"><span class="logicoo-form-icon" aria-hidden="true"></span><span class="screen-reader-text">' + esc( i18n.moveDown ) + '</span></button>' +
				'<button type="button" class="button" data-action="move-menu" aria-haspopup="true" aria-expanded="false"><span class="logicoo-form-icon" aria-hidden="true"></span><span class="screen-reader-text">' + esc( i18n.move ) + '</span></button>' +
				'<button type="button" class="button-link-delete" data-action="delete-field"><span class="logicoo-form-icon" aria-hidden="true"></span><span class="screen-reader-text">' + esc( i18n[ 'delete' ] ) + '</span></button>' +
			'</div>' +
		'</div>';
	}

	/**
	 * RP-002 (docs/ARCHITECTURE.md §31.5): un gruppo ripetibile è la sua riga più un riquadro con i figli, un menu per
	 * aggiungervi un campo e una zona di rilascio. Con la funzione spenta (RP-001) il gruppo resta, in grigio.
	 *
	 * @param {Object} field Campo.
	 * @return {string}
	 */
	function fieldBlockHtml( field ) {
		if ( ! LFB.State.isGroup( field ) ) {
			return fieldRowHtml( field, false );
		}

		var i18n = LFB.cfg.i18n;
		var off = ! LFB.Features.isEnabled( 'repeater' );
		var children = Array.isArray( field.fields ) ? field.fields : [];
		var selectId = 'logicoo-form-group-add-' + field.id;
		var typeOptions = ( LFB.cfg.repeaterChildTypes || [] ).filter( function ( key ) {
			return LFB.cfg.fieldTypes[ key ];
		} ).map( function ( key ) {
			return '<option value="' + escAttr( key ) + '">' + esc( LFB.cfg.fieldTypes[ key ].label ) + '</option>';
		} ).join( '' );

		return '<div class="logicoo-form-group-block' + ( off ? ' logicoo-form-group-block--off' : '' ) + '">' +
			fieldRowHtml( field, off ) +
			'<div class="logicoo-form-group-body" data-group-drop="' + escAttr( field.id ) + '">' +
				( children.length
					? children.map( function ( child ) {
						return fieldRowHtml( child, false );
					} ).join( '' )
					: '<p class="logicoo-form-empty-page">' + esc( i18n.groupEmpty ) + '</p>' ) +
				'<div class="logicoo-form-group-add">' +
					'<label for="' + escAttr( selectId ) + '">' + esc( i18n.groupAddField ) + '</label>' +
					'<select id="' + escAttr( selectId ) + '" data-action="group-add-type" data-group-id="' + escAttr( field.id ) + '">' +
						'<option value="">' + esc( i18n.fieldSelectNone ) + '</option>' + typeOptions +
					'</select>' +
				'</div>' +
			'</div>' +
		'</div>';
	}

	function pageCardHtml( page, pageIndex, collapsedSet ) {
		var i18n = LFB.cfg.i18n;
		var collapsed = collapsedSet.has( pageIndex );
		var canDelete = LFB.State.data.pages.length > 1;

		var fieldsHtml = page.fields.length
			? page.fields.map( fieldBlockHtml ).join( '' )
			: '<p class="logicoo-form-empty-page">' + esc( i18n.noFields ) + '</p>';

		/*
		 * PC-002/PC-003: il pulsante "Conditions" c'è dalla seconda pagina in poi e su ogni pagina che ne ha già (anche
		 * la prima dopo un riordino, per poterle togliere); l'avviso segnala una destinazione che non è su una pagina
		 * precedente, senza cambiare nulla. Niente `aria-controls` (basta `aria-expanded`, pattern "disclosure"): con
		 * NVDA + Chrome, sul pulsante che ha il fuoco, all'apertura faceva leggere caselle di altre pagine (TP-323).
		 */
		var hasConditions = Array.isArray( page.conditions ) && page.conditions.length > 0;
		var conditionsOpen = openPageConditions.has( page );
		var conditionsId = 'logicoo-form-page-conditions-' + pageIndex;
		var warningId = 'logicoo-form-page-conditions-warning-' + pageIndex;
		var invalidTarget = hasConditions && LFB.Conditions.pageHasInvalidTarget( pageIndex );
		var label = LFB.PageOrder.pageLabel( i18n, pageIndex, page.title );
		var conditionsButton = pageIndex > 0 || hasConditions
			? '<button type="button" class="button logicoo-form-page-conditions-toggle" data-action="page-conditions" aria-expanded="' + conditionsOpen + '"' +
				( invalidTarget ? ' aria-describedby="' + warningId + '"' : '' ) +
				' aria-label="' + escAttr( i18n.pageConditionsFor.replace( '%s', function () {
					return label;
				} ) ) + '">' + esc( i18n.pageConditions ) + '</button>'
			: '';
		var warningHtml = invalidTarget
			? '<p class="logicoo-form-page-notice" id="' + warningId + '">' + esc( i18n.pageConditionsInvalid ) + '</p>'
			: '';
		var conditionsHtml = conditionsOpen
			? '<fieldset class="logicoo-form-page-conditions" id="' + conditionsId + '">' +
				'<legend>' + esc( i18n.pageConditionsLegend ) + '</legend>' +
				'<div data-page-conditions-editor="' + pageIndex + '"></div>' +
			'</fieldset>'
			: '';

		return '<div class="logicoo-form-page-card' +
				( page.disabled ? ' logicoo-form-page-card--disabled' : '' ) +
				( collapsed ? ' logicoo-form-page-card--collapsed' : '' ) +
				'" data-page-index="' + pageIndex + '">' +
			'<div class="logicoo-form-page-header">' +
				'<button type="button" class="logicoo-form-page-toggle-collapse" data-action="toggle-collapse" aria-expanded="' + ( ! collapsed ) + '">' +
					'<span aria-hidden="true">' + ( collapsed ? '▶' : '▼' ) + '</span>' +
					'<span class="screen-reader-text">' + esc( i18n.pageFieldsToggle.replace( '%d', String( pageIndex + 1 ) ) ) + '</span>' +
				'</button>' +
				'<input type="text" class="logicoo-form-page-title-input" data-action="page-title" placeholder="' + escAttr( i18n.pageTitlePlaceholder ) + '" value="' + escAttr( page.title || '' ) + '">' +
				( page.disabled ? '<span class="logicoo-form-page-badge">' + esc( i18n.pageDisabledBadge ) + '</span>' : '' ) +
				( hasConditions ? '<span class="logicoo-form-page-badge logicoo-form-page-badge--conditional">' + esc( i18n.pageConditionalBadge ) + '</span>' : '' ) +
				'<div class="logicoo-form-page-actions">' +
					conditionsButton +
					LFB.PageOrder.controlsHtml( i18n, pageIndex, LFB.State.data.pages.length, page.title ) +
					'<button type="button" class="button" data-action="toggle-disabled"><span class="screen-reader-text">' + esc( page.disabled ? i18n.enablePage : i18n.disablePage ) + '</span></button>' +
					( canDelete ? '<button type="button" class="button-link-delete" data-action="delete-page"><span class="logicoo-form-icon" aria-hidden="true"></span><span class="screen-reader-text">' + esc( i18n.deletePage ) + '</span></button>' : '' ) +
				'</div>' +
			'</div>' +
			warningHtml +
			conditionsHtml +
			'<div class="logicoo-form-page-body">' + fieldsHtml + '</div>' +
		'</div>';
	}

	function renderCanvasOnly() {
		var i18n = LFB.cfg.i18n;
		var collapsedSet = getCollapsedSet();

		var toolbar = LFB.State.data.pages.length > 1
			? (
				'<div class="logicoo-form-canvas-toolbar">' +
					'<button type="button" class="button" data-action="collapse-all">' + esc( i18n.collapseAll ) + '</button>' +
					'<button type="button" class="button" data-action="expand-all">' + esc( i18n.expandAll ) + '</button>' +
				'</div>'
			)
			: '';

		var pagesHtml = LFB.State.data.pages.map( function ( page, idx ) {
			return pageCardHtml( page, idx, collapsedSet );
		} ).join( '' );

		canvasEl.innerHTML = toolbar + pagesHtml;

		// PC-002: editor delle condizioni nei riquadri aperti, con le etichette collegate come nel pannello.
		canvasEl.querySelectorAll( '[data-page-conditions-editor]' ).forEach( function ( editor ) {
			LFB.Conditions.renderForPage( editor, parseInt( editor.getAttribute( 'data-page-conditions-editor' ), 10 ) );
			linkLabels( editor );
		} );
	}

	function renderProperties() {
		var field = LFB.State.activeFieldId ? LFB.State.getField( LFB.State.activeFieldId ) : null;

		if ( ! field ) {
			propertiesEl.innerHTML =
				'<h3 class="logicoo-form-properties-title">' + esc( LFB.cfg.i18n.propertiesTitle ) + '</h3>' +
				'<p>' + esc( LFB.cfg.i18n.propertiesEmpty ) + '</p>';
			return;
		}

		LFB.Fields.renderPanel( propertiesEl, field );
	}

	/**
	 * Riepilogo campi/condizioni/pagine/notifiche email nella riga del
	 * titolo della meta box. Le condizioni sono contate sommando `field.conditions`
	 * di ogni campo di ogni pagina (incluse le pagine disattivate: la
	 * disattivazione è solo un comportamento a runtime del wizard, la
	 * configurazione del campo esiste comunque). Le notifiche email vivono in
	 * una meta box completamente separata (`assets/admin/js/notifications.js`,
	 * nessuna dipendenza tra i due moduli JS) — il conteggio legge quindi
	 * direttamente il `<textarea hidden>` che quel modulo tiene sincronizzato
	 * ad ogni modifica, invece di accoppiarsi al suo stato interno; resta
	 * corretto qualunque sia l'ordine di inizializzazione dei due moduli.
	 */
	function pluralize( one, other, count ) {
		return ( 1 === count ? one : other ).replace( '%d', String( count ) );
	}

	function countFields() {
		return LFB.State.getAllFieldsDeep().length;
	}

	function countConditions() {
		var onPages = LFB.State.data.pages.reduce( function ( total, page ) {
			return total + ( Array.isArray( page.conditions ) ? page.conditions.length : 0 );
		}, 0 );

		return LFB.State.getAllFieldsDeep().reduce( function ( total, entry ) {
			return total + ( Array.isArray( entry.field.conditions ) ? entry.field.conditions.length : 0 );
		}, onPages );
	}

	function countNotifications() {
		var textarea = document.getElementById( 'logicoo-form-notifications-structure' );

		if ( ! textarea ) {
			return 0;
		}

		try {
			var parsed = JSON.parse( textarea.value || '[]' );
			return Array.isArray( parsed ) ? parsed.length : 0;
		} catch ( error ) {
			return 0;
		}
	}

	function summaryItemHtml( metric, text ) {
		return '<span class="logicoo-form-builder-summary-item" data-metric="' + metric + '">' + esc( text ) + '</span>';
	}

	function renderSummary() {
		/*
		 * Lo span del riepilogo non ha un `id`: WordPress
		 * ristampa la stessa stringa di titolo anche nel pannello "Opzioni
		 * schermata" (`meta_box_prefs()`), duplicando qualunque id vi si
		 * inserisca; `getElementById()` avrebbe risolto alla copia nascosta lì
		 * anziché a quella reale nell'intestazione. Selezione con ambito
		 * esplicito all'id della meta box vera, che non include mai quel
		 * pannello.
		 */
		var summaryEl = document.querySelector( '#logicoo_form_builder .logicoo-form-builder-summary' );

		if ( ! summaryEl ) {
			return;
		}

		var i18n = LFB.cfg.i18n;
		var separator = '<span class="logicoo-form-builder-summary-separator" aria-hidden="true">&middot;</span>';

		summaryEl.innerHTML = [
			summaryItemHtml( 'fields', pluralize( i18n.summaryFieldsOne, i18n.summaryFieldsOther, countFields() ) ),
			summaryItemHtml( 'conditions', pluralize( i18n.summaryConditionsOne, i18n.summaryConditionsOther, countConditions() ) ),
			summaryItemHtml( 'pages', pluralize( i18n.summaryPagesOne, i18n.summaryPagesOther, LFB.State.data.pages.length ) ),
			summaryItemHtml( 'notifications', pluralize( i18n.summaryNotificationsOne, i18n.summaryNotificationsOther, countNotifications() ) )
		].join( separator );
	}

	/*
	 * P-14 — ogni modifica di stato ridisegna canvas e pannello Proprietà per intero (`innerHTML`). Due conseguenze
	 * da evitare per chi usa la tastiera o il mouse:
	 *
	 * 1. Un `change` scatta mentre il fuoco sta lasciando il controllo (Tab, clic su un altro controllo): ridisegnare
	 *    in quel momento distrugge sia il controllo modificato sia quello di destinazione, il fuoco finisce su
	 *    `<body>` e un clic perde il suo bersaglio. Il ridisegno causato da un `change` aspetta quindi che lo
	 *    spostamento del fuoco sia concluso (e, con il pulsante del mouse premuto, che il `click` sia arrivato).
	 * 2. Dopo il ridisegno il controllo che aveva il fuoco non esiste più: si ritrova il suo equivalente nel nuovo
	 *    markup (stessi attributi identificativi, stessa riga di opzione/condizione/pagina/campo, stesso ordine) e
	 *    gli si restituisce il fuoco, con la selezione del testo e quanto digitato e non ancora confermato.
	 *
	 * Gli `id` dei controlli non entrano nella firma: quelli del pannello sono generati a ogni ridisegno
	 * (`linkLabels()`).
	 */
	var FOCUSABLE_SELECTOR = 'input:not([type="hidden"]), select, textarea, button, [tabindex]:not([tabindex="-1"])';
	var OWN_ATTRS = [ 'data-key', 'data-sub-key', 'data-role', 'data-action', 'data-add-type', 'name', 'type', 'value' ];
	var ROW_ATTRS = [ 'data-index', 'data-sub-index', 'data-option-index', 'data-tier-index', 'data-condition-index', 'data-field-id', 'data-page-index' ];
	var changeInProgress = false;
	var lastChangeTarget = null;
	var pointerDown = false;
	var renderPending = false;

	function focusSignature( el, region ) {
		var parts = [ el.tagName ];

		OWN_ATTRS.forEach( function ( attr ) {
			// `value` solo per radio e checkbox di uno stesso gruppo; negli altri controlli cambia mentre si scrive.
			if ( 'value' !== attr || 'radio' === el.type || 'checkbox' === el.type ) {
				parts.push( el.getAttribute( attr ) || '' );
			}
		} );

		/*
		 * Righe che contengono il controllo, fino alla regione. La riga di un campo del canvas basta a identificarlo
		 * (`data-field-id`): la pagina che lo contiene non entra nella firma, così il fuoco segue il campo spostato.
		 */
		for ( var node = el; node && node !== region; node = node.parentElement ) {
			var stop = false;

			ROW_ATTRS.forEach( function ( attr ) {
				if ( node.hasAttribute( attr ) ) {
					parts.push( attr + '=' + node.getAttribute( attr ) );
					stop = stop || 'data-field-id' === attr;
				}
			} );

			if ( stop ) {
				break;
			}
		}

		return parts.join( '|' );
	}

	function focusables( region ) {
		return Array.prototype.filter.call( region.querySelectorAll( FOCUSABLE_SELECTOR ), function ( el ) {
			return ! el.disabled;
		} );
	}

	function isTextControl( el ) {
		return 'TEXTAREA' === el.tagName || ( 'INPUT' === el.tagName && -1 !== [ 'text', 'search', 'url', 'tel', 'email', 'password', 'number' ].indexOf( el.type ) );
	}

	function captureFocus( region ) {
		var active = document.activeElement;

		if ( ! region || ! active || active === region || ! region.contains( active ) ) {
			return null;
		}

		var all = focusables( region );
		var signature = focusSignature( active, region );
		var state = {
			signature: signature,
			ordinal: all.filter( function ( el ) {
				return focusSignature( el, region ) === signature;
			} ).indexOf( active ),
			index: all.indexOf( active ),
			value: null,
			selection: null,
			scrollTop: region.scrollTop
		};

		// Quanto digitato in un controllo diverso da quello appena confermato non è ancora nello stato: non va perso.
		if ( isTextControl( active ) && active !== lastChangeTarget ) {
			state.value = active.value;
		}

		try {
			if ( isTextControl( active ) && null !== active.selectionStart ) {
				state.selection = [ active.selectionStart, active.selectionEnd, active.selectionDirection ];
			}
		} catch ( error ) {
			// `type="number"` e `email` non espongono la selezione in tutti i browser.
		}

		return state;
	}

	function restoreFocus( region, state ) {
		if ( ! state ) {
			return;
		}

		var all = focusables( region );
		var matches = all.filter( function ( el ) {
			return focusSignature( el, region ) === state.signature;
		} );
		var target = matches[ Math.min( Math.max( state.ordinal, 0 ), matches.length - 1 ) ];

		// Il controllo non esiste più (riga eliminata): il fuoco resta nello stesso punto del pannello.
		if ( ! target && all.length && state.index >= 0 ) {
			target = all[ Math.min( state.index, all.length - 1 ) ];
		}

		region.scrollTop = state.scrollTop;

		if ( ! target ) {
			return;
		}

		if ( null !== state.value && isTextControl( target ) && target.value !== state.value ) {
			target.value = state.value;
		}

		target.focus( { preventScroll: true } );

		if ( state.selection ) {
			try {
				target.setSelectionRange( state.selection[ 0 ], state.selection[ 1 ], state.selection[ 2 ] );
			} catch ( error ) {
				// Vedi `captureFocus()`.
			}
		}
	}

	function renderNow() {
		renderPending = false;

		var canvasFocus = captureFocus( canvasEl );
		var propertiesFocus = captureFocus( propertiesEl );

		renderCanvasOnly();
		renderProperties();
		renderSummary();

		restoreFocus( canvasEl, canvasFocus );
		restoreFocus( propertiesEl, propertiesFocus );
		lastChangeTarget = null;

		if ( focusRequest ) {
			var requested = canvasEl.querySelector( '[data-page-index="' + focusRequest.pageIndex + '"] [data-action="' + focusRequest.action + '"]' );
			focusRequest = null;

			if ( requested ) {
				requested.focus();
			}
		}
	}

	function flushRender() {
		if ( ! renderPending ) {
			return;
		}

		/*
		 * Pulsante del mouse ancora premuto: il ridisegno attende il `click` (vedi `pointerup` in `init()`). Se il
		 * `pointerup` non arriva alla pagina (menu nativo di una `<select>`), il ridisegno non resta sospeso.
		 */
		if ( pointerDown ) {
			setTimeout( function () {
				pointerDown = false;
				flushRender();
			}, 1000 );
			return;
		}

		renderNow();
	}

	function renderAll() {
		if ( changeInProgress || renderPending ) {
			if ( ! renderPending ) {
				renderPending = true;
				setTimeout( flushRender, 0 );
			}
			return;
		}

		renderNow();
	}

	function wireCanvasEvents() {
		canvasEl.addEventListener( 'click', function ( event ) {
			/*
			 * I pulsanti icona (↑/↓/Sposta/Elimina/Attiva-Disattiva)
			 * contengono elementi figli (`<span class="logicoo-form-icon">`/
			 * `<span class="screen-reader-text">`): un click sull'icona ha
			 * come `event.target` lo `<span>`, che non porta `data-action`.
			 * Si risale quindi al più vicino antenato con `data-action`
			 * (`closest`), che funziona sia sul `<button>` sia su un suo
			 * discendente.
			 */
			var trigger = event.target.closest( '[data-action]' );
			var action = trigger ? trigger.getAttribute( 'data-action' ) : null;

			if ( ! action ) {
				return;
			}

			if ( 'collapse-all' === action || 'expand-all' === action ) {
				var allSet = 'collapse-all' === action
					? new Set( LFB.State.data.pages.map( function ( p, i ) {
						return i;
					} ) )
					: new Set();
				saveCollapsedSet( allSet );
				renderNow();
				return;
			}

			var pageCard = event.target.closest( '[data-page-index]' );
			var pageIndex = pageCard ? parseInt( pageCard.getAttribute( 'data-page-index' ), 10 ) : -1;

			if ( 'toggle-collapse' === action ) {
				var collapsedSet = getCollapsedSet();

				if ( collapsedSet.has( pageIndex ) ) {
					collapsedSet[ 'delete' ]( pageIndex );
				} else {
					collapsedSet.add( pageIndex );
				}

				saveCollapsedSet( collapsedSet );
				renderNow();
				return;
			}

			if ( 'toggle-disabled' === action ) {
				LFB.State.togglePageDisabled( pageIndex );
				return;
			}

			if ( 'page-conditions' === action ) {
				var page = LFB.State.data.pages[ pageIndex ];

				if ( openPageConditions.has( page ) ) {
					openPageConditions[ 'delete' ]( page );
				} else if ( page ) {
					openPageConditions.add( page );
				}

				renderNow();
				return;
			}

			if ( 'delete-page' === action ) {
				if ( window.confirm( LFB.cfg.i18n.deletePageConfirm ) && LFB.State.data.pages.length > 1 ) {
					remapCollapsedSet( function ( index ) {
						return LFB.PageOrder.indexAfterRemove( index, pageIndex );
					} );
					LFB.State.removePage( pageIndex );
				}
				return;
			}

			if ( 'page-move-up' === action || 'page-move-down' === action ) {
				// `aria-disabled`: su della prima pagina, giù dell'ultima (`LFB.PageOrder.controlsHtml()`).
				if ( 'true' === trigger.getAttribute( 'aria-disabled' ) ) {
					return;
				}

				movePage( pageIndex, pageIndex + ( 'page-move-up' === action ? -1 : 1 ), action );
				return;
			}

			var fieldRow = event.target.closest( '[data-field-id]' );
			var fieldId = fieldRow ? fieldRow.getAttribute( 'data-field-id' ) : null;

			if ( ! fieldId ) {
				return;
			}

			if ( 'edit-field' === action ) {
				LFB.State.activeFieldId = fieldId;
				renderNow();
				return;
			}

			if ( 'move-up' === action ) {
				LFB.State.moveFieldUp( fieldId );
				return;
			}

			if ( 'move-down' === action ) {
				LFB.State.moveFieldDown( fieldId );
				return;
			}

			if ( 'move-menu' === action ) {
				LFB.MoveMenu.toggle( trigger, fieldId );
				return;
			}

			if ( 'delete-field' === action ) {
				var deleting = LFB.State.getField( fieldId );

				if ( window.confirm( LFB.State.isGroup( deleting ) ? LFB.cfg.i18n.deleteGroupConfirm : LFB.cfg.i18n.deleteFieldConfirm ) ) {
					LFB.State.removeField( fieldId );
				}
			}
		} );

		/*
		 * Trascinamento nativo HTML5 di una riga campo per riordinarla —
		 * riusa `LFB.State.moveFieldBefore()`/`moveFieldAfter()` del popover
		 * "Sposta". Consentito solo il rilascio sopra un'altra riga campo
		 * (prima/dopo a seconda della metà superiore/inferiore del
		 * bersaglio), non su una pagina vuota: stesso limite del popover
		 * "Sposta" (nessun `moveFieldToPageStart()`).
		 *
		 * Il punto di partenza si registra su `mousedown`, non in
		 * `dragstart`: in `dragstart` `event.target` è sempre l'elemento
		 * `draggable="true"` più vicino (la riga), non l'elemento premuto, e
		 * la maniglia è una *discendente* della riga, quindi non si
		 * troverebbe risalendo con `.closest()`.
		 */
		var pressStartedOnHandle = false;
		var pressStartedOnPageHandle = false;

		/*
		 * RO-001: la scheda di una pagina è `draggable` solo mentre si preme la sua maniglia (le righe dei campi dentro
		 * restano le uniche `draggable` stabili); dalla maniglia, nell'intestazione, la scheda è l'antenato
		 * `draggable` più vicino, quindi è lei a ricevere `dragstart`.
		 */
		function clearPageDraggable() {
			canvasEl.querySelectorAll( '.logicoo-form-page-card[draggable]' ).forEach( function ( card ) {
				card.removeAttribute( 'draggable' );
			} );
		}

		canvasEl.addEventListener( 'mousedown', function ( event ) {
			var pageHandle = event.target.closest( '[data-action="page-drag-handle"]' );

			clearPageDraggable();
			pressStartedOnHandle = !! event.target.closest( '[data-action="drag-handle"]' );
			pressStartedOnPageHandle = !! pageHandle;

			if ( pageHandle ) {
				pageHandle.closest( '.logicoo-form-page-card' ).setAttribute( 'draggable', 'true' );
			}
		} );

		canvasEl.addEventListener( 'dragstart', function ( event ) {
			if ( pressStartedOnPageHandle ) {
				var card = event.target.closest( '.logicoo-form-page-card' );

				if ( ! card || event.target !== card ) {
					event.preventDefault();
					return;
				}

				draggedPageIndex = parseInt( card.getAttribute( 'data-page-index' ), 10 );
				event.dataTransfer.effectAllowed = 'move';
				event.dataTransfer.setData( 'text/plain', String( draggedPageIndex ) );
				card.classList.add( 'logicoo-form-page-card--dragging' );
				return;
			}

			if ( ! pressStartedOnHandle ) {
				event.preventDefault();
				return;
			}

			var row = event.target.closest( '[data-field-id]' );

			if ( ! row ) {
				event.preventDefault();
				return;
			}

			draggedFieldId = row.getAttribute( 'data-field-id' );
			event.dataTransfer.effectAllowed = 'move';
			event.dataTransfer.setData( 'text/plain', draggedFieldId );
			row.classList.add( 'logicoo-form-field-row--dragging' );
		} );

		/*
		 * Per permettere un rilascio la specifica richiede `preventDefault()`
		 * sia su `dragover` **sia su `dragenter`**: senza `dragenter` il
		 * browser considera la riga sorvolata "non un bersaglio di rilascio
		 * valido" (cursore di divieto) qualunque cosa faccia `dragover`. Le due
		 * funzioni sotto condividono la stessa logica (stesso identificativo
		 * riga/calcolo prima-o-dopo), fattorizzata in `handleDragOverRow()`
		 * invece di duplicarla in due handler quasi identici.
		 */
		function handleDragOverRow( event ) {
			if ( ! draggedFieldId ) {
				return;
			}

			var row = event.target.closest( '[data-field-id]' );

			// RP-002: sopra il riquadro di un gruppo, fuori dalle righe dei figli, il campo entra in fondo al gruppo.
			if ( ! row ) {
				var body = event.target.closest( '[data-group-drop]' );
				var dragged = LFB.State.getField( draggedFieldId );

				if ( body && dragged && LFB.State.canNest( dragged.type ) ) {
					event.preventDefault();
					event.dataTransfer.dropEffect = 'move';
					body.classList.add( 'logicoo-form-group-body--drag-over' );
				}

				return;
			}

			if ( row.getAttribute( 'data-field-id' ) === draggedFieldId ) {
				return;
			}

			event.preventDefault();
			event.dataTransfer.dropEffect = 'move';

			var rect = row.getBoundingClientRect();
			var isBefore = event.clientY < rect.top + rect.height / 2;

			row.classList.toggle( 'logicoo-form-field-row--drag-over-before', isBefore );
			row.classList.toggle( 'logicoo-form-field-row--drag-over-after', ! isBefore );
		}

		canvasEl.addEventListener( 'dragenter', handleDragOverRow );
		canvasEl.addEventListener( 'dragover', handleDragOverRow );

		/*
		 * RO-001: con una pagina trascinata il bersaglio è solo la scheda di un'altra pagina, mai una riga di campo;
		 * metà superiore o inferiore della scheda = prima o dopo (stessa logica della riga di un campo).
		 */
		function pageDropTarget( event, sourceIndex ) {
			var card = event.target.closest( '.logicoo-form-page-card' );

			if ( ! card || parseInt( card.getAttribute( 'data-page-index' ), 10 ) === sourceIndex ) {
				return null;
			}

			var rect = card.getBoundingClientRect();

			return { card: card, index: parseInt( card.getAttribute( 'data-page-index' ), 10 ), isBefore: event.clientY < rect.top + rect.height / 2 };
		}

		function handleDragOverPage( event ) {
			if ( null === draggedPageIndex ) {
				return;
			}

			var target = pageDropTarget( event, draggedPageIndex );

			if ( ! target ) {
				return;
			}

			event.preventDefault();
			event.dataTransfer.dropEffect = 'move';
			target.card.classList.toggle( 'logicoo-form-page-card--drag-over-before', target.isBefore );
			target.card.classList.toggle( 'logicoo-form-page-card--drag-over-after', ! target.isBefore );
		}

		canvasEl.addEventListener( 'dragenter', handleDragOverPage );
		canvasEl.addEventListener( 'dragover', handleDragOverPage );

		canvasEl.addEventListener( 'dragleave', function ( event ) {
			var leftCard = null === draggedPageIndex ? null : event.target.closest( '.logicoo-form-page-card' );

			if ( leftCard && ! leftCard.contains( event.relatedTarget ) ) {
				leftCard.classList.remove( 'logicoo-form-page-card--drag-over-before', 'logicoo-form-page-card--drag-over-after' );
			}

			var row = event.target.closest( '[data-field-id]' );
			var leftBody = event.target.closest( '[data-group-drop]' );

			if ( leftBody && ! leftBody.contains( event.relatedTarget ) ) {
				leftBody.classList.remove( 'logicoo-form-group-body--drag-over' );
			}

			if ( row ) {
				row.classList.remove( 'logicoo-form-field-row--drag-over-before', 'logicoo-form-field-row--drag-over-after' );
			}
		} );

		canvasEl.addEventListener( 'drop', function ( event ) {
			// Azzerato subito, non alla fine: il riordino sotto ri-renderizza
			// l'intero canvas (`LFB.State.notify()`), sostituendo la riga
			// trascinata con un elemento nuovo — `dragend` (sotto) potrebbe
			// non arrivare mai a un nodo ormai staccato dal DOM.
			var sourceFieldId = draggedFieldId;
			var sourcePageIndex = draggedPageIndex;
			draggedFieldId = null;
			draggedPageIndex = null;

			if ( null !== sourcePageIndex ) {
				var pageTarget = pageDropTarget( event, sourcePageIndex );
				clearPageDraggable();

				if ( pageTarget ) {
					event.preventDefault();

					// Posizione d'inserimento fra le pagine attuali, poi indice finale una volta tolta quella spostata.
					var insertAt = pageTarget.index + ( pageTarget.isBefore ? 0 : 1 );
					movePage( sourcePageIndex, insertAt > sourcePageIndex ? insertAt - 1 : insertAt, null );
				}

				return;
			}

			if ( ! sourceFieldId ) {
				return;
			}

			var row = event.target.closest( '[data-field-id]' );

			event.preventDefault();

			if ( ! row ) {
				var body = event.target.closest( '[data-group-drop]' );

				if ( body ) {
					body.classList.remove( 'logicoo-form-group-body--drag-over' );
					LFB.State.moveIntoGroup( sourceFieldId, body.getAttribute( 'data-group-drop' ) );
				}

				return;
			}

			var targetFieldId = row.getAttribute( 'data-field-id' );

			row.classList.remove( 'logicoo-form-field-row--drag-over-before', 'logicoo-form-field-row--drag-over-after' );

			if ( targetFieldId === sourceFieldId ) {
				return;
			}

			var rect = row.getBoundingClientRect();
			var isBefore = event.clientY < rect.top + rect.height / 2;

			if ( isBefore ) {
				LFB.State.moveFieldBefore( sourceFieldId, targetFieldId );
			} else {
				LFB.State.moveFieldAfter( sourceFieldId, targetFieldId );
			}
		} );

		// Ripristino visivo per un trascinamento annullato (rilasciato fuori
		// da qualunque riga, o interrotto con Esc) — nel percorso di
		// successo `drop` ha già azzerato `draggedFieldId`, e la
		// ri-renderizzazione del canvas non porta comunque mai queste classi
		// sui nuovi elementi.
		canvasEl.addEventListener( 'dragend', function () {
			draggedFieldId = null;
			draggedPageIndex = null;
			clearPageDraggable();

			var dragClasses = [
				'logicoo-form-field-row--dragging',
				'logicoo-form-field-row--drag-over-before',
				'logicoo-form-field-row--drag-over-after',
				'logicoo-form-group-body--drag-over',
				'logicoo-form-page-card--dragging',
				'logicoo-form-page-card--drag-over-before',
				'logicoo-form-page-card--drag-over-after'
			];

			canvasEl.querySelectorAll( '.' + dragClasses.join( ', .' ) ).forEach( function ( el ) {
				dragClasses.forEach( function ( name ) {
					el.classList.remove( name );
				} );
			} );
		} );

		canvasEl.addEventListener( 'change', function ( event ) {
			if ( 'group-add-type' === event.target.getAttribute( 'data-action' ) ) {
				if ( event.target.value ) {
					LFB.State.quickAddToGroup( event.target.value, event.target.getAttribute( 'data-group-id' ) );
				}

				return;
			}

			if ( 'page-title' === event.target.getAttribute( 'data-action' ) ) {
				var pageCard = event.target.closest( '[data-page-index]' );
				var pageIndex = parseInt( pageCard.getAttribute( 'data-page-index' ), 10 );
				LFB.State.setPageTitle( pageIndex, event.target.value );
			}
		} );
	}

	var labelSeq = 0;

	/*
	 * Il pannello "Proprietà del campo" e i suoi editor (opzioni, scaglioni, condizioni, campi sorgente, righe
	 * aggiunte dagli addon) scrivono `<label>Testo</label><controllo>` affiancati: senza `for` l'etichetta non dà
	 * un nome al controllo (WCAG 1.3.1, 4.1.2). Ogni etichetta senza `for` e senza un controllo al suo interno si
	 * collega al controllo che la segue. Un `aria-label` già presente sul controllo resta il suo nome.
	 */
	function linkLabels( root ) {
		Array.prototype.forEach.call( root.querySelectorAll( 'label:not([for])' ), function ( label ) {
			var control = label.nextElementSibling;

			if ( label.querySelector( 'input, select, textarea' ) || ! control || ! control.matches( 'input:not([type="hidden"]), select, textarea' ) ) {
				return;
			}

			if ( ! control.id ) {
				labelSeq += 1;
				control.id = 'logicoo-form-prop-' + labelSeq;
			}

			label.htmlFor = control.id;
		} );
	}

	function init() {
		var container = document.getElementById( 'logicoo-form-builder' );

		if ( ! container ) {
			return;
		}

		LFB.State.init( container );

		paletteEl = document.getElementById( 'logicoo-form-builder-palette' );
		canvasEl = document.getElementById( 'logicoo-form-builder-canvas' );
		propertiesEl = document.getElementById( 'logicoo-form-builder-properties' );

		// Gli editor del pannello si ridisegnano da soli: le etichette si collegano a ogni cambiamento del contenuto
		// (`for` e `id` sono attributi, non rimettono in moto l'osservatore).
		new MutationObserver( function () {
			linkLabels( propertiesEl );
		} ).observe( propertiesEl, { childList: true, subtree: true } );

		// P-14: un `change` nel builder rinvia il ridisegno a dopo lo spostamento del fuoco (vedi `renderAll()`).
		container.addEventListener( 'change', function ( event ) {
			changeInProgress = true;
			lastChangeTarget = event.target;
			setTimeout( function () {
				changeInProgress = false;
			}, 0 );
		}, true );

		document.addEventListener( 'pointerdown', function () {
			pointerDown = true;
		}, true );

		[ 'pointerup', 'pointercancel' ].forEach( function ( type ) {
			document.addEventListener( type, function () {
				pointerDown = false;

				// Dopo il `click` che segue questo `pointerup` nello stesso evento d'ingresso.
				setTimeout( flushRender, 0 );
			}, true );
		} );

		renderPalette();
		wireCanvasEvents();
		renderAll();
		LFB.Resize.init();

		LFB.State.onChange( renderAll );

		// La meta box "Notifiche Email" è un modulo indipendente (nessuna dipendenza JS reciproca):
		// solo il conteggio del riepilogo deve reagire ai suoi cambiamenti.
		document.addEventListener( 'logicoo-form:notifications-changed', renderSummary );

		document.addEventListener( 'logicoo-form-builder:feature-changed', function () {
			applyPaletteGates();
			renderAll();
		} );

		// UR-C5: un addon che lega un tipo dopo questo primo disegno aggiorna subito la tavolozza (solo `hidden`).
		LFB.Features.onGatesChange( applyPaletteGates );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )( window.LogicooFormBuilder );
